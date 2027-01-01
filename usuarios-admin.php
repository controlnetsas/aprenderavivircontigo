<?php
// usuarios-admin.php — el terapeuta revisa las cuentas registradas, confirma correos y elimina cuentas (con sus datos).
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';

if (empty($_SESSION['usuario_id'])) { header('Location: /login.html?next=' . urlencode('/portal-terapeuta.php')); exit; }
$yo = usuarioActual();
if (!$yo || ($yo['rol'] ?? '') !== 'terapeuta') { http_response_code(403); paginaInicio('Acceso restringido'); echo '<div class="card"><h1>Acceso solo para el terapeuta</h1></div>'; paginaFin(); exit; }
$pdo = conexionDB();
$aviso = ''; $esError = false;

// Borra, si existen, los datos de una cuenta. Cada paso es independiente: una tabla que no exista simplemente se omite.
function borrarDatosUsuario(PDO $pdo, int $uid): void {
  $paso = function (string $sql, array $p) use ($pdo) { try { $pdo->prepare($sql)->execute($p); } catch (Throwable $e) { /* tabla o columna inexistente */ } };
  // Mesas 3D y todo lo que cuelga de ellas
  $ids = [];
  try { $q = $pdo->prepare("SELECT id FROM constelaciones WHERE usuario_id = ?"); $q->execute([$uid]); $ids = $q->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}
  foreach ($ids as $mid) foreach (['mesa_casillas', 'mesa_sala', 'mesa_solicitudes'] as $t) $paso("DELETE FROM $t WHERE mesa_id = ?", [(int)$mid]);
  $paso("DELETE FROM fichas_mesa WHERE usuario_id = ?", [$uid]);
  $paso("DELETE FROM constelaciones WHERE usuario_id = ?", [$uid]);
  // Consultas y su avance
  $cons = [];
  try { $q = $pdo->prepare("SELECT id FROM consultas WHERE usuario_id = ?"); $q->execute([$uid]); $cons = $q->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}
  foreach ($cons as $cid) { $paso("DELETE FROM progreso_ejercicios WHERE consulta_id = ?", [(int)$cid]); $paso("DELETE FROM envios_ejercicios WHERE consulta_id = ?", [(int)$cid]); }
  $paso("DELETE FROM consultas WHERE usuario_id = ?", [$uid]);
  // Evaluación inicial, tests e informes
  $evs = [];
  try { $q = $pdo->prepare("SELECT id FROM evaluaciones WHERE usuario_id = ?"); $q->execute([$uid]); $evs = $q->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}
  foreach ($evs as $eid) $paso("DELETE FROM informes_integrales WHERE evaluacion_id = ?", [(int)$eid]);
  foreach (['informes_evaluacion', 'notas_seguimiento', 'resultados_tests', 'consultante_talleres', 'citas', 'evaluaciones'] as $t) $paso("DELETE FROM $t WHERE usuario_id = ?", [$uid]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verificaCsrf();
  $accion = $_POST['accion'] ?? ''; $uid = (int)($_POST['uid'] ?? 0);
  $q = $pdo->prepare("SELECT id, nombre, email, rol FROM usuarios WHERE id = ?"); $q->execute([$uid]); $u = $q->fetch(PDO::FETCH_ASSOC);
  if (!$u) { $aviso = 'No encontré esa cuenta.'; $esError = true; }
  elseif ($accion === 'wa_confirmar') {
    // Enlace de confirmación nuevo, enviado por WhatsApp (no depende del correo)
    $tk = bin2hex(random_bytes(32)); $pdo->prepare("UPDATE usuarios SET token_verificacion = ? WHERE id = ?")->execute([$tk, $uid]);
    $t = $pdo->prepare("SELECT telefono FROM usuarios WHERE id = ?"); $t->execute([$uid]); $dg = preg_replace('/\D+/', '', (string)$t->fetchColumn());
    if (strlen($dg) === 10 && $dg[0] === '3') $dg = '57' . $dg;
    $tx = 'Hola ' . explode(' ', trim($u['nombre']))[0] . ', soy Carlos de Aprender a Vivir Contigo. Confirma tu correo con este enlace y entras directo a tu cuenta: ' . SITIO_URL . '/confirmar-correo.php?token=' . $tk;
    header('Location: https://wa.me/' . $dg . '?text=' . rawurlencode($tx)); exit;
  } elseif ($accion === 'confirmar') {
    $pdo->prepare("UPDATE usuarios SET email_verificado = 1, token_verificacion = NULL WHERE id = ?")->execute([$uid]);
    $aviso = 'Correo confirmado para ' . $u['email'] . '.';
  } elseif ($accion === 'eliminar') {
    if ((int)$u['id'] === (int)$yo['id']) { $aviso = 'No puedes eliminar tu propia cuenta.'; $esError = true; }
    elseif (($u['rol'] ?? '') === 'terapeuta') { $aviso = 'Las cuentas de terapeuta no se eliminan desde aquí.'; $esError = true; }
    elseif (trim((string)($_POST['confirma'] ?? '')) !== $u['email']) { $aviso = 'Para eliminar, escribe el correo exacto de la cuenta.'; $esError = true; }
    else {
      try {
        $pdo->beginTransaction(); borrarDatosUsuario($pdo, $uid);
        $pdo->prepare("DELETE FROM usuarios WHERE id = ?")->execute([$uid]); $pdo->commit();
        $aviso = 'Cuenta eliminada: ' . $u['email'] . '. Ya puede registrarse de nuevo con ese correo.';
      } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('usuarios-admin: ' . $e->getMessage()); $aviso = 'No se pudo eliminar: la cuenta tiene datos vinculados. Avísame para ajustarlo.'; $esError = true; }
    }
  }
}

$bus = trim($_GET['q'] ?? '');
if ($bus !== '') { $q = $pdo->prepare("SELECT id, nombre, email, telefono, rol, estado_membresia, email_verificado FROM usuarios WHERE nombre LIKE ? OR email LIKE ? OR telefono LIKE ? ORDER BY id DESC LIMIT 200"); $like = '%' . $bus . '%'; $q->execute([$like, $like, $like]); }
else { $q = $pdo->query("SELECT id, nombre, email, telefono, rol, estado_membresia, email_verificado FROM usuarios ORDER BY id DESC LIMIT 200"); }
$lista = $q->fetchAll(PDO::FETCH_ASSOC);
$cuenta = function (string $sql, int $uid) use ($pdo) { try { $s = $pdo->prepare($sql); $s->execute([$uid]); return (int)$s->fetchColumn(); } catch (Throwable $e) { return 0; } };

paginaInicio('Usuarios registrados');
?>
<style>
.ua-tabla{width:100%;border-collapse:collapse;font-size:14px}.ua-tabla th{text-align:left;color:#6b6478;font-weight:600;padding:8px 6px;border-bottom:1px solid #eadfd0}
.ua-tabla td{padding:10px 6px;border-bottom:1px solid #f1e8da;vertical-align:top}.ua-chip{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600}
.ua-ok{background:#dff5e7;color:#1d6b3e}.ua-no{background:#fdeaea;color:#8a1f1f}.ua-ter{background:#ece3f7;color:#4b3f8f}.ua-ac{display:flex;flex-direction:column;gap:6px;min-width:210px}
.ua-ac input[type=text]{padding:6px 9px;border:1px solid #e3d6c3;border-radius:8px;font:inherit;font-size:13px}.ua-ac button{border-radius:999px;padding:6px 12px;font:600 12.5px Poppins,Arial,sans-serif;cursor:pointer;border:1px solid #211A33;background:#fff;color:#211A33}
.ua-ac button.pel{background:#8a1f1f;border-color:#8a1f1f;color:#fff}.ua-av{padding:12px 16px;border-radius:12px;margin:12px 0}.ua-av.ok{background:#dff5e7;color:#1d6b3e}.ua-av.er{background:#fdeaea;color:#8a1f1f}
</style>
<div class="card">
  <p><a href="/portal-terapeuta.php">← Portal del terapeuta</a></p>
  <h1>Usuarios registrados</h1>
  <p class="mut">Revisa quién ya tiene cuenta, confirma correos que no llegaron y elimina cuentas de prueba o duplicadas. Al eliminar, se borran también sus mesas 3D, tests y evaluaciones; el correo queda libre para registrarse de nuevo.</p>
  <?php if ($aviso): ?><div class="ua-av <?= $esError ? 'er' : 'ok' ?>"><?= h($aviso) ?></div><?php endif; ?>
  <form method="get" style="display:flex;gap:8px;margin:14px 0"><input type="text" name="q" value="<?= h($bus) ?>" placeholder="Buscar por nombre, correo o celular" style="flex:1;padding:10px 14px;border:1px solid #e3d6c3;border-radius:999px;font:inherit"><button class="btn btn-primary" type="submit">Buscar</button><?php if ($bus !== ''): ?><a class="btn btn-outline-dark" href="/usuarios-admin.php">Ver todos</a><?php endif; ?></form>
  <p class="mut"><?= count($lista) ?> cuenta(s)<?= $bus !== '' ? ' para «' . h($bus) . '»' : ' (las 200 más recientes)' ?></p>
  <div style="overflow-x:auto"><table class="ua-tabla">
    <tr><th>Cuenta</th><th>Estado</th><th>Datos</th><th>Acciones</th></tr>
    <?php foreach ($lista as $u): $ter = ($u['rol'] ?? '') === 'terapeuta'; $uid = (int)$u['id'];
      $nm = $cuenta("SELECT COUNT(*) FROM constelaciones WHERE usuario_id = ?", $uid); $ne = $cuenta("SELECT COUNT(*) FROM evaluaciones WHERE usuario_id = ?", $uid); $nt = $cuenta("SELECT COUNT(*) FROM resultados_tests WHERE usuario_id = ?", $uid); ?>
    <tr>
      <td><strong><?= h($u['nombre']) ?></strong><br><span class="mut"><?= h($u['email']) ?><?= $u['telefono'] ? '<br>' . h($u['telefono']) : '' ?></span></td>
      <td><?php if ($ter): ?><span class="ua-chip ua-ter">Terapeuta</span><br><?php endif; ?>
        <span class="ua-chip <?= (int)$u['email_verificado'] === 1 ? 'ua-ok' : 'ua-no' ?>"><?= (int)$u['email_verificado'] === 1 ? 'Correo confirmado' : 'Correo sin confirmar' ?></span><br>
        <span class="mut" style="font-size:12.5px">Membresía: <?= h($u['estado_membresia'] ?: '—') ?></span></td>
      <td class="mut"><?= $nm ?> mesa(s) 3D<br><?= $ne ?> evaluación(es)<br><?= $nt ?> resultado(s) de tests</td>
      <td><div class="ua-ac">
        <?php if ((int)$u['email_verificado'] !== 1): ?>
        <form method="post"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="confirmar"><input type="hidden" name="uid" value="<?= $uid ?>"><button type="submit">Confirmar correo</button></form>
        <form method="post" target="_blank"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="wa_confirmar"><input type="hidden" name="uid" value="<?= $uid ?>"><button type="submit">Enviar enlace por WhatsApp</button></form>
        <?php endif; ?>
        <?php if (!$ter): ?>
        <form method="post" onsubmit="return confirm('Se eliminará la cuenta y todos sus datos. Esta acción no se puede deshacer. ¿Continuar?')"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="uid" value="<?= $uid ?>">
          <input type="text" name="confirma" placeholder="Escribe el correo para eliminar" autocomplete="off" aria-label="Correo para confirmar"><button type="submit" class="pel" style="margin-top:6px">Eliminar cuenta</button></form>
        <?php endif; ?>
      </div></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php paginaFin();
