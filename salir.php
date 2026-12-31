<?php
// salir.php — cierra la sesión y vuelve a la pantalla de ingreso.
require_once __DIR__ . '/db.php';
if (session_status() === PHP_SESSION_NONE) session_start();
$_SESSION = [];
if (ini_get('session.use_cookies')) { $c = session_get_cookie_params(); setcookie(session_name(), '', time() - 42000, $c['path'], $c['domain'], $c['secure'], $c['httponly']); }
session_destroy();
header('Location: /login.html');
exit;
