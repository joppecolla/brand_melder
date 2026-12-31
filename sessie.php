<?php
// Start de sessie veilig. Elke pagina gebruikt dit bestand in plaats van session_start().
$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
ini_set('session.use_strict_mode', '1');       // alleen sessies die de server zelf gemaakt heeft
session_set_cookie_params([
    'path'     => '/',
    'secure'   => $https,                      // cookie alleen over https (lokaal testen kan zonder)
    'httponly' => true,                        // JavaScript kan de cookie niet lezen
    'samesite' => 'Lax',                       // andere websites kunnen geen formulieren namens jou versturen
]);
session_start();

header('X-Frame-Options: DENY');               // de site kan niet in een andere site verstopt worden
header('X-Content-Type-Options: nosniff');
header_remove('X-Powered-By');

// Token tegen nagemaakte formulieren van andere websites (CSRF)
function csrfToken(): string {
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}
function csrfKlopt(): bool {
    return !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));
}
