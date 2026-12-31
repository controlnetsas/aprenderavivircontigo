<?php
// perfil.php — cada persona ve y actualiza sus datos básicos, cambia su contraseña o cierra sesión.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
requiereLogin();
$pdo = conexionDB();
$u = usuarioActual();
if (!$u) { header('Location: /login.html'); exit; }
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verificaCsrf();
  $nombre = trim($_POST['nombre'] ?? ''); $tel = trim($_POST['telefono'] ?? ''); $dig = preg_replace('/\D+/', '', $tel);
  if (mb_strlen($nombre) < 3) $msg = '<div class="ua-av er">Escribe tu nombre completo.</div>';
  elseif ($tel !== '' && (strlen($dig) < 10 || strlen($dig) > 15)) $msg = '<div class="ua-av er">El celular debe tener entre 10 y 15 dígitos.</div>';
  else { $pdo->prepare("UPDATE usuarios SET nombre = ?, telefono = ? WHERE id = ?")->execute([mb_substr($nombre, 0, 120), $tel, $u['id']]); $u = usuarioActual(); $msg = '<div class="ua-av ok">Datos actualizados ✔</div>'; }
}
$ficha = null;
try { $q = $pdo->prepare("SELECT nombre, edad, sexo, tema_consulta FROM fichas_mesa WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $q->execute([$u['id']]); $ficha = $q->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {}
$volver = ($u['rol'] ?? '') === 'terapeuta' ? '/portal-terapeuta.php' : '/membresia.php';
paginaInicio('Mi perfil');
?>
<style>.ua-av{padding:12px 16px;border-radius:12px;margin:12px 0}.ua-av.ok{background:#dff5e7;color:#1d6b3e}.ua-av.er{background:#fdeaea;color:#8a1f1f}.pf label{display:block;font-weight:600;margin:12px 0 4px}.pf input{width:100%;padding:10px 12px;border:1px solid #e3d6c3;border-radius:10px;font:inherit}</style>
<div class="card pf" style="max-width:560px;margin:0 auto">
  <p><a href="<?= h($volver) ?>">← Volver</a></p>
  <h1>Mi perfil</h1>
  <?= $msg ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>">
    <label for="pf-n">Nombre completo</label><input id="pf-n" name="nombre" value="<?= h($u['nombre']) ?>" required>
    <label>Correo</label><input value="<?= h($u['email']) ?>" disabled>
    <label for="pf-t">Celular</label><input id="pf-t" name="telefono" value="<?= h($u['telefono'] ?? '') ?>" inputmode="tel">
    <p style="margin-top:16px"><button class="btn btn-primary" type="submit">Guardar cambios</button></p>
  </form>
  <?php if ($ficha): ?><hr><p class="mut"><strong>Tu ficha en la mesa 3D:</strong> <?= (int)$ficha['edad'] ?: '—' ?> años · <?= h(['mujer' => 'Mujer', 'hombre' => 'Hombre', 'otro' => 'Otro'][$ficha['sexo']] ?? '—') ?> · Tema: <?= h($ficha['tema_consulta']) ?></p><?php endif; ?>
  <hr>
  <p><a class="btn btn-outline-dark" href="/cambiar-clave.php">Cambiar contraseña</a> &nbsp; <a class="btn btn-outline-dark" href="/salir.php">Cerrar sesión</a></p>
</div>
<?php paginaFin();
