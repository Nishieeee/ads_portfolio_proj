<?php
/**
 * Shared admin session bootstrap.
 * Cookie is HttpOnly, SameSite=Lax, and Secure whenever the request arrived over HTTPS.
 */
function startAdminSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $isHttps,
    ]);

    session_start();
}
