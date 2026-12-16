<?php
/**
 * Import portfolio_cms.sql into the configured MySQL database (local or remote over TLS).
 *
 * Usage (cmd / PowerShell):
 *   set DB_HOST=... && set DB_PORT=... && set DB_NAME=defaultdb && set DB_USER=avnadmin && set DB_PASS=... && set DB_SSL_CA=ca.pem
 *   C:\xampp\php\php.exe scripts\import_db.php portfolio_cms.sql
 *
 * - Skips CREATE DATABASE / USE statements (managed MySQL accounts cannot create databases).
 * - Removes comments and splits statements with quote-aware parsing.
 * - Uses the same PDO connection code as the app (Config/database.php).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../Config/database.php';

/**
 * Split a SQL script into individual statements (quote/comment aware, no DELIMITER support).
 *
 * @return string[]
 */
function splitSqlStatements(string $sql): array {
    $statements = [];
    $buffer = '';
    $inSingle = $inDouble = $inBacktick = $inLineComment = $inBlockComment = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buffer .= $ch;
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }
        if ($inSingle) {
            $buffer .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buffer .= $next;
                $i++;
            } elseif ($ch === "'") {
                if ($next === "'") {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inSingle = false;
                }
            }
            continue;
        }
        if ($inDouble) {
            $buffer .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buffer .= $next;
                $i++;
            } elseif ($ch === '"') {
                $inDouble = false;
            }
            continue;
        }
        if ($inBacktick) {
            $buffer .= $ch;
            if ($ch === '`') {
                $inBacktick = false;
            }
            continue;
        }

        if ($ch === '-' && $next === '-') {
            $third = $sql[$i + 2] ?? '';
            if ($third === '' || $third === ' ' || $third === "\t" || $third === "\n" || $third === "\r") {
                $inLineComment = true;
                $i++;
                continue;
            }
        }
        if ($ch === '#') {
            $inLineComment = true;
            continue;
        }
        if ($ch === '/' && $next === '*') {
            $inBlockComment = true;
            $i++;
            continue;
        }
        if ($ch === "'") {
            $inSingle = true;
            $buffer .= $ch;
            continue;
        }
        if ($ch === '"') {
            $inDouble = true;
            $buffer .= $ch;
            continue;
        }
        if ($ch === '`') {
            $inBacktick = true;
            $buffer .= $ch;
            continue;
        }
        if ($ch === ';') {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }
        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

$file = $argv[1] ?? (__DIR__ . '/../portfolio_cms.sql');
if (!is_file($file)) {
    fwrite(STDERR, "SQL file not found: $file\n");
    exit(1);
}

$sql = file_get_contents($file);
if ($sql === false) {
    fwrite(STDERR, "Unable to read SQL file: $file\n");
    exit(1);
}

try {
    $database = new Database();
    $pdo = $database->getConnection();
} catch (Throwable $e) {
    fwrite(STDERR, "Connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$statements = splitSqlStatements($sql);
$applied = 0;

foreach ($statements as $idx => $stmt) {
    if (preg_match('/^\s*(CREATE\s+DATABASE|USE\s+)/i', $stmt)) {
        continue;
    }
    try {
        $pdo->exec($stmt);
        $applied++;
    } catch (Throwable $e) {
        fwrite(STDERR, sprintf(
            "Statement #%d failed: %s\n%s\n",
            $idx + 1,
            substr(preg_replace('/\s+/', ' ', $stmt), 0, 100),
            $e->getMessage()
        ));
        exit(1);
    }
}

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$projects = (int) $pdo->query('SELECT COUNT(*) FROM my_projects')->fetchColumn();
$admins = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();

printf(
    "Imported %d statements into '%s' on %s:%s\n",
    $applied,
    getenv('DB_NAME') ?: 'portfolio_cms',
    getenv('DB_HOST') ?: 'localhost',
    getenv('DB_PORT') ?: '3306'
);
printf("Tables: %d (%s)\n", count($tables), implode(', ', $tables));
printf("my_projects rows: %d | admin_users rows: %d\n", $projects, $admins);
