<?php
/**
 * Read-only smoke test for a deployed (or local) instance.
 * Writes nothing except the admin auth token (login/logout), so it is safe against production.
 *
 * Usage (cmd / PowerShell):
 *   set APP_URL=https://your-app.onrender.com
 *   set ADMIN_USER=admin
 *   set ADMIN_PASS=your-password
 *   C:\xampp\php\php.exe scripts\smoke_test.php
 *
 * Defaults: APP_URL=http://localhost/myprojects/ads_portfolio_proj, admin/adminpassword123
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$baseUrl = rtrim(getenv('APP_URL') ?: 'http://localhost/myprojects/ads_portfolio_proj', '/');
$adminUser = getenv('ADMIN_USER') ?: 'admin';
$adminPass = getenv('ADMIN_PASS') ?: 'adminpassword123';

$passCount = 0;
$failCount = 0;

/**
 * @return array{status:int, raw:string, json:mixed, error:string}
 */
function http(string $method, string $url, ?array $payload = null, ?string $token = null): array {
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];

    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($token !== null && $token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_FOLLOWLOCATION => false,
    ]);

    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }

    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'status' => $status,
        'raw'    => $raw,
        'json'   => json_decode($raw, true),
        'error'  => $error,
    ];
}

function check(string $name, bool $ok, string $detail = ''): void {
    global $passCount, $failCount;
    if ($ok) {
        $passCount++;
        echo "  [PASS] {$name}\n";
    } else {
        $failCount++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

echo "============================================================\n";
echo "  PORTFOLIO CMS - READ-ONLY SMOKE TEST\n";
echo "  Target: {$baseUrl}\n";
echo "============================================================\n\n";

// 1. Public HTML pages
echo "1. Public pages:\n";
$home = http('GET', $baseUrl . '/');
check('GET / returns 200', $home['status'] === 200, "status {$home['status']} {$home['error']}");
check('GET / renders hero section', str_contains($home['raw'], 'hero-section'));
$navCount = preg_match_all('/class="nav-link"/', $home['raw']);
check('GET / renders navigation from page_sections', $navCount > 0, "found {$navCount} nav links (DB sections not loaded?)");

$admin = http('GET', $baseUrl . '/admin/');
check('GET /admin/ returns 200', $admin['status'] === 200, "status {$admin['status']}");
check('GET /admin/ shows login form when anonymous', str_contains($admin['raw'], 'id="loginForm"'));
check('GET /admin/ does not leak dashboard data', !str_contains($admin['raw'], 'Dashboard Overview'));

// 2. Public read endpoints
echo "\n2. Public read endpoints (DB connectivity):\n";
$reads = [
    '/api/'            => 'router',
    '/api/projects'    => 'my_projects',
    '/api/experience'  => 'my_experience',
    '/api/skills'      => 'my_skills',
    '/api/education'   => 'my_education',
    '/api/certificates' => 'my_certificates',
    '/api/contact-info' => 'my_contact_info',
    '/api/basic-info'  => 'my_basic_info',
    '/api/settings'    => 'site_settings',
    '/api/sections'    => 'page_sections',
];

$rowCounts = [];
foreach ($reads as $path => $label) {
    $res = http('GET', $baseUrl . $path);
    $ok = $res['status'] === 200 && (($res['json']['success'] ?? false) === true);
    $detail = $res['status'] !== 200
        ? "status {$res['status']} " . substr($res['raw'], 0, 120)
        : (($res['json']['success'] ?? false) ? '' : substr($res['raw'], 0, 120));
    check("GET {$path} -> 200 success", $ok, $detail);

    $data = $res['json']['data'] ?? null;
    if (is_array($data) && array_is_list($data)) {
        $rowCounts[$label] = count($data);
    }
}

echo "\n3. Content rows currently in the database:\n";
foreach ($rowCounts as $label => $count) {
    printf("  %-16s %d%s\n", $label, $count, $count === 0 ? '   (empty - add content or run tests\\seed_database.php)' : '');
}

// 4. Authentication lifecycle (no content written)
echo "\n4. Authentication:\n";
$badLogin = http('POST', $baseUrl . '/api/auth/login', ['username' => $adminUser, 'password' => 'definitely-wrong']);
check('POST /api/auth/login with wrong password -> 401', $badLogin['status'] === 401, "status {$badLogin['status']}");

$login = http('POST', $baseUrl . '/api/auth/login', ['username' => $adminUser, 'password' => $adminPass]);
$token = $login['json']['data']['token'] ?? null;
check('POST /api/auth/login with valid credentials -> 200 + token', $login['status'] === 200 && is_string($token), "status {$login['status']}");

if (is_string($token)) {
    $me = http('GET', $baseUrl . '/api/auth/me', null, $token);
    check('GET /api/auth/me with token -> 200', $me['status'] === 200, "status {$me['status']}");

    $logout = http('POST', $baseUrl . '/api/auth/logout', null, $token);
    check('POST /api/auth/logout -> 200', $logout['status'] === 200, "status {$logout['status']}");

    $meAfter = http('GET', $baseUrl . '/api/auth/me', null, $token);
    check('GET /api/auth/me after logout -> 401 (token revoked)', $meAfter['status'] === 401, "status {$meAfter['status']}");
}

// 5. Write protection (no rows created)
echo "\n5. Write protection (unauthenticated requests must be rejected):\n";
$cases = [
    ['POST', '/api/projects', ['project_name' => 'smoke-test-should-not-exist', 'description' => 'x', 'technologies' => 'x', 'date_start' => '2026-01-01']],
    ['PUT', '/api/settings', ['theme' => 'smoke']],
    ['DELETE', '/api/projects/999999', null],
    ['PATCH', '/api/sections/1/toggle-visibility', null],
    ['GET', '/api/inquiries', null],
];
foreach ($cases as [$method, $path, $payload]) {
    $res = http($method, $baseUrl . $path, $payload);
    check("{$method} {$path} without auth -> 401", $res['status'] === 401, "status {$res['status']}");
}

// 6. Validation without persisting (invalid inquiry must be rejected)
echo "\n6. Input validation (no row created):\n";
$invalid = http('POST', $baseUrl . '/api/inquiries', ['sender_name' => '']);
check('POST /api/inquiries with empty payload -> 400/422', in_array($invalid['status'], [400, 422], true), "status {$invalid['status']}");

// 7. Exposure hardening
echo "\n7. Blocked paths (must be 403/404):\n";
foreach (['/portfolio_cms.sql', '/Config/database.php', '/Config/certs/aiven-ca.pem', '/App/Controller/AuthController.php', '/tests/test_all_endpoints.php', '/portfolio_data.json'] as $path) {
    $res = http('GET', $baseUrl . $path);
    check("GET {$path} blocked", in_array($res['status'], [403, 404], true), "status {$res['status']}");
}

echo "\n============================================================\n";
printf("  RESULT: %d passed, %d failed\n", $passCount, $failCount);
echo "============================================================\n";

exit($failCount === 0 ? 0 : 1);
