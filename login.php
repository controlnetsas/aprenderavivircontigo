<?php
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $email = trim($_POST['correo'] ?? '');
  $password = $_POST['password'] ?? '';

  $stmt = conexionDB()->prepare("SELECT id, password_hash, email_verificado, rol FROM usuarios WHERE email = ?");
  $stmt->execute([$email]);
  $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

  if ($usuario && $usuario['password_hash'] && password_verify($password, $usuario['password_hash'])) {
    if ((int)$usuario['email_verificado'] !== 1) {
      if (session_status() === PHP_SESSION_NONE) session_start();
      $_SESSION['pend_confirmar'] = $email; // para prellenar la página de reenvío
      header('Location: /login.html?error=no-verificado');
      exit;
    }
    if (session_status() === PHP_SESSION_NONE) session_start();
    $_SESSION['usuario_id'] = $usuario['id'];
    $destino = '/membresia.php';
    // Si venía de un enlace de evaluación o de invitación a la mesa 3D, regresa ahí (solo se acepta ese formato exacto).
    $next = $_POST['next'] ?? '';
    if (is_string($next) && (preg_match('#^/evaluacion\.php\?t=[a-f0-9]{64}$#', $next) || preg_match('#^/mesa-invitacion\.php\?t=[a-f0-9]{64}$#', $next) || preg_match('#^/mesa-sistemica\.php\?id=[0-9]+$#', $next) || $next === '/portal-terapeuta.php')) $destino = $next;
    elseif (($usuario['rol'] ?? '') === 'terapeuta') $destino = '/portal-terapeuta.php';
    header('Location: ' . $destino);
    exit;
  }
}
header('Location: /login.html?error=1');
exit;
