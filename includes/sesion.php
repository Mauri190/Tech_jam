<?php
// Sesión y token CSRF
declare(strict_types=1);

// La sesión dura 24 h para no perder mensajes pendientes tras un corte largo.
ini_set('session.gc_maxlifetime', '86400');
session_set_cookie_params(['lifetime' => 86400, 'httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
session_name('redvecinal');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
