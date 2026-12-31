<?php
require_once __DIR__ . '/db.php';
if (session_status() === PHP_SESSION_NONE) session_start();

$token = $_GET['token'] ?? '';

if ($token) {
  $pdo = conexionDB();
  $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE token_verificacion = ?");
  $stmt->execute([$token]);
  $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

  if ($usuario) {
    $pdo->prepare("UPDATE usuarios SET email_verificado = 1, token_verificacion = NULL WHERE id = ?")
        ->execute([$usuario['id']]);
    $_SESSION['usuario_id'] = $usuario['id'];
    // Un solo destino para todos: el panel (si tiene una evaluación pendiente, ahí le aparece destacada).
    $destino = '/membresia.php?correo-confirmado=1';
    try { // si se registró con una invitación a la mesa, ve su panel con el enlace destacado para entrar a esa mesa
      $fm = $pdo->prepare("SELECT mesa_id FROM fichas_mesa WHERE usuario_id = ? AND mesa_id IS NOT NULL ORDER BY id DESC LIMIT 1");
      $fm->execute([$usuario['id']]); $mid = (int)$fm->fetchColumn();
      if ($mid) $destino = '/membresia.php?correo-confirmado=1&mesa=' . $mid;
    } catch (Throwable $e) { /* sin tabla: sigue al panel */ }
    header('Location: ' . $destino);
    exit;
  }
}

header('Location: /login.html?error=token-invalido');
exit;
