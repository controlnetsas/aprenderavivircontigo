<?php
// consultantes.php — Portal de consultantes: busca por nombre, correo o celular y gestiona sus datos y mesas.
// Solo terapeuta. Las acciones (editar, cerrar/reabrir, mesa nueva, reenviar) se envían a portal-terapeuta.php y regresan aquí.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/enlaces-evaluacion.php';
require_once __DIR__ . '/mesa-enlaces.php';
require_once __DIR__ . '/guia-sistemica.php';

if (empty($_SESSION['usuario_id'])) { header('Location: /login.html?next=' . urlencode('/consultantes.php')); exit; }
$terapeuta = usuarioActual();
if (!$terapeuta || ($terapeuta['rol'] ?? '') !== 'terapeuta') {
  http_response_code(403); paginaInicio('Acceso restringido');
  echo '<div class="card"><h1>Acceso solo para el terapeuta</h1><p><a class="btn btn-primary" href="/membresia.php">Ir a mi cuenta</a></p></div>'; paginaFin(); exit;
}
$pdo = conexionDB();
try { $pdo->exec("ALTER TABLE constelaciones ADD COLUMN cerrada_en DATETIME NULL"); } catch (Throwable $e) {}

// Borra, si existen, los datos de una cuenta (cada paso es independiente)
if (!function_exists('borrarDatosUsuario')) {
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
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verificaCsrf();
  if (($_POST['accion'] ?? '') === 'eliminar_usuario') {
    $du = (int)($_POST['uid'] ?? 0);
    $qx = $pdo->prepare("SELECT id, nombre, email, rol FROM usuarios WHERE id = ?"); $qx->execute([$du]); $ux = $qx->fetch(PDO::FETCH_ASSOC);
    if (!$ux) { $_SESSION['flash'] = ['err', 'No encontré esa cuenta.']; }
    elseif ((int)$ux['id'] === (int)$terapeuta['id'] || ($ux['rol'] ?? '') === 'terapeuta') { $_SESSION['flash'] = ['err', 'Las cuentas de terapeuta no se pueden eliminar.']; }
    elseif (mb_strtolower(trim((string)($_POST['confirma'] ?? ''))) !== mb_strtolower((string)$ux['email'])) { $_SESSION['flash'] = ['err', 'Para eliminar, escribe el correo exacto de la cuenta.']; header('Location: /consultantes.php?u=' . $du); exit; }
    else {
      try { $pdo->beginTransaction(); borrarDatosUsuario($pdo, $du); $pdo->prepare("DELETE FROM usuarios WHERE id = ?")->execute([$du]); $pdo->commit(); $_SESSION['flash'] = ['ok', 'Cuenta eliminada: ' . $ux['email'] . '. Ya puede registrarse de nuevo con ese correo.']; }
      catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('consultantes eliminar: ' . $e->getMessage()); $_SESSION['flash'] = ['err', 'No se pudo eliminar: la cuenta tiene datos vinculados.']; header('Location: /consultantes.php?u=' . $du); exit; }
    }
    header('Location: /consultantes.php'); exit;
  }
}
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$q = trim((string)($_GET['q'] ?? '')); $filtro = (string)($_GET['f'] ?? ''); $uid = (int)($_GET['u'] ?? 0);
$pag = max(1, (int)($_GET['p'] ?? 1)); $POR = 15;
$v = in_array($_GET['v'] ?? '', ['invitaciones', 'evaluaciones', 'enlaces'], true) ? $_GET['v'] : '';
$SEXO = ['mujer' => 'Mujer', 'hombre' => 'Hombre', 'otro' => 'Otro'];
$csrf = '<input type="hidden" name="csrf" value="' . h(tokenCsrf()) . '">';
$qs = function(array $x) use ($q, $filtro, $v) { return '/consultantes.php?' . http_build_query(array_filter(array_merge(['q' => $q, 'f' => $filtro, 'v' => $v], $x), fn($z) => $z !== '' && $z !== null && $z !== 0)); };

// Base de la consulta: todos los usuarios que no son terapeutas, con su ficha más reciente
$BASE = "FROM usuarios u LEFT JOIN fichas_mesa f ON f.id = (SELECT MAX(id) FROM fichas_mesa WHERE usuario_id = u.id) LEFT JOIN constelaciones c ON c.id = f.mesa_id WHERE COALESCE(u.rol, '') <> 'terapeuta'";
$par = []; $cond = '';
if ($q !== '') {
  $dig = preg_replace('/\D/', '', $q); $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
  $partes = ["u.nombre LIKE ?", "u.email LIKE ?", "f.nombre LIKE ?", "f.tema_consulta LIKE ?"]; $par = [$like, $like, $like, $like];
  if (strlen($dig) >= 3) { $partes[] = "REPLACE(REPLACE(REPLACE(REPLACE(u.telefono,' ',''),'-',''),'+',''),'(','') LIKE ?"; $par[] = '%' . $dig . '%'; }
  $cond .= ' AND (' . implode(' OR ', $partes) . ')';
}
if ($filtro === 'sinconfirmar') $cond .= ' AND COALESCE(u.email_verificado, 0) <> 1';
elseif ($filtro === 'abierta') $cond .= ' AND f.mesa_id IS NOT NULL AND c.cerrada_en IS NULL';
elseif ($filtro === 'cerrada') $cond .= ' AND f.mesa_id IS NOT NULL AND c.cerrada_en IS NOT NULL';
elseif ($filtro === 'sinmesa') $cond .= ' AND (SELECT COUNT(*) FROM constelaciones x WHERE x.usuario_id = u.id) = 0';

paginaInicio('Consultantes');
echo '<style>.cn-fila{display:block;padding:10px 12px;border:1px solid #eadfc9;border-radius:12px;margin:8px 0;background:#fff;text-decoration:none;color:inherit}.cn-fila:hover{border-color:#E0A92E;background:#fffaf0}.cn-top{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:baseline}.cn-chips a{display:inline-block;padding:5px 12px;border-radius:999px;border:1px solid #d9c9a3;margin:0 6px 6px 0;text-decoration:none;color:#211A33;font-size:.9rem}.cn-chips a.on{background:#211A33;color:#F5C343;border-color:#211A33}.cn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px 12px}.cn-acc form{display:inline}</style>';
echo '<p class="mut no-imprimir"><a href="/portal-terapeuta.php">← Portal del terapeuta</a></p>';
if ($flash) echo aviso($flash[0], h($flash[1]));


// Pestañas del portal de consultantes
$pest = ['' => 'Consultantes', 'invitaciones' => 'Invitaciones a la mesa', 'evaluaciones' => 'Evaluaciones', 'enlaces' => 'Enlaces de evaluación'];
if (!$uid) {
  echo '<div class="cn-chips no-imprimir">';
  foreach ($pest as $k => $n) echo '<a class="' . ($v === $k ? 'on' : '') . '" href="' . h('/consultantes.php' . ($k !== '' ? '?v=' . $k : '')) . '">' . $n . '</a>';
  echo '</div>';
}
if (!$uid && $v !== '') {
  $volverV = '/consultantes.php?' . http_build_query(array_filter(['v' => $v, 'q' => $q]));
  echo '<div class="card"><h2 style="margin-top:0">' . h($pest[$v]) . '</h2><form method="get" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="v" value="' . h($v) . '"><input class="campo" type="search" name="q" value="' . h($q) . '" placeholder="Buscar por nombre, correo o celular" autofocus style="flex:1;min-width:220px"><button class="btn btn-primary" type="submit">Buscar</button>' . ($q !== '' ? '<a class="btn btn-outline-dark" href="/consultantes.php?v=' . h($v) . '">Limpiar</a>' : '') . '</form>';
  if ($q === '') { echo '<p class="mut" style="margin-top:12px">Escribe un nombre, correo o celular para ver la información. Así el portal se mantiene liviano.</p></div>'; paginaFin(); exit; }
  $coin = function(array $vals) use ($q) { $dq = preg_replace('/\D/', '', $q); foreach ($vals as $x) { $x = (string)$x; if ($x === '') continue; if (mb_stripos($x, $q) !== false) return true; if (strlen($dq) >= 3 && strpos(preg_replace('/\D/', '', $x), $dq) !== false) return true; } return false; };
  prepararBaseEvaluaciones($pdo); prepararBaseMesaEnlaces($pdo);
  if ($v === 'invitaciones') {
    $fichaPorEnlace = []; $salaMesa = []; $ingresoMesa = [];
    try {
      $fichasMesa = $pdo->query("SELECT f.*, u.email, u.telefono FROM fichas_mesa f JOIN usuarios u ON u.id = f.usuario_id ORDER BY f.id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
      foreach ($fichasMesa as $fx) if (!empty($fx['enlace_id']) && empty($fichaPorEnlace[$fx['enlace_id']])) $fichaPorEnlace[$fx['enlace_id']] = $fx;
      foreach ($pdo->query("SELECT mesa_id, estado, ultimo_latido, ingreso_en FROM mesa_sala")->fetchAll(PDO::FETCH_ASSOC) as $sx) { $salaMesa[(int)$sx['mesa_id']] = ($sx['ultimo_latido'] && time() - strtotime($sx['ultimo_latido']) < 15) ? $sx['estado'] : ''; if (!empty($sx['ingreso_en']) && $sx['estado'] === 'admitido') $ingresoMesa[(int)$sx['mesa_id']] = strtotime($sx['ingreso_en']); }
    } catch (Throwable $e) {}
    $enlacesMesa = array_values(array_filter($pdo->query("SELECT * FROM enlaces_mesa ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC), function($e) use ($coin, $fichaPorEnlace) { $fx = $fichaPorEnlace[$e['id']] ?? []; return $coin([$e['nombre_destino'], $e['correo_destino'], $e['celular_destino'] ?? '', $fx['nombre'] ?? '', $fx['email'] ?? '', $fx['telefono'] ?? '']); }));
    ?>
  <?php if (!$enlacesMesa): ?><p class="mut">No hay invitaciones que coincidan.</p><?php else: ?>
  <h3 style="margin:22px 0 6px">Invitaciones enviadas</h3>
  <div style="overflow-x:auto"><table class="tabla" style="min-width:520px">
    <tr><th>Para</th><th>Estado</th><th>Vence</th><th>Usos</th><th></th></tr>
    <?php foreach ($enlacesMesa as $e): $st = estadoEnlace($e); $lk = SITIO_URL . '/mesa-invitacion.php?t=' . $e['token']; ?>
    <tr>
      <td><?= $e['nombre_destino'] || $e['correo_destino'] ? '<strong>' . h($e['nombre_destino'] ?: $e['correo_destino']) . '</strong>' : '<span class="mut">Sin destinatario</span>' ?><br><span class="mut" style="font-size:13px">Creada <?= h(date('d/m H:i', strtotime($e['creado_en']))) ?></span></td>
      <?php $fx0 = $fichaPorEnlace[$e['id']] ?? null; $uso = (int)$e['usos'];
        if ($st === 'activo') { $etqSt = $uso === 0 ? '⏳ Esperando registro' : 'Activo · ' . $uso . ' registrado(s)'; }
        elseif ($st === 'usado') { $etqSt = $fx0 ? '✔ Registrado' : 'Usado · cuenta eliminada'; }
        else { $etqSt = ucfirst($st); } ?>
      <td><span class="est e-<?= h($st) ?>"><?= h($etqSt) ?></span></td>
      <td class="mut"><?= h(textoVence($e['expira_en'])) ?></td>
      <td class="mut"><?= $uso ?> / <?= (int)$e['usos_max'] ?></td>
      <td><?php $fx = $fichaPorEnlace[$e['id']] ?? null; if ($fx && $fx['mesa_id']): $se = $salaMesa[(int)$fx['mesa_id']] ?? ''; ?>
        <?php if ($se === 'esperando'): ?><div style="margin-bottom:6px"><span class="est" style="background:#fff3cf;color:#8a6200">🚪 En sala de espera</span></div>
        <a class="btn btn-primary" href="/mesa-sistemica.php?id=<?= (int)$fx['mesa_id'] ?>">Entrar a esta mesa y admitir</a>
        <?php else: ?><a class="btn btn-outline-dark" href="/mesa-sistemica.php?id=<?= (int)$fx['mesa_id'] ?>">Abrir su mesa</a><?php endif; ?>
        <div class="mut" style="font-size:13px;margin-top:4px"><?= h($fx['nombre']) ?> se registró<?= $se === 'esperando' ? ' · <strong style="color:#b07d00">🚪 esperando admisión</strong>' : ($se === 'admitido' ? ' · <strong style="color:#2a9d5b">✅ ingresó a la mesa' . (!empty($ingresoMesa[(int)$fx['mesa_id']]) ? ' a las ' . date('H:i', $ingresoMesa[(int)$fx['mesa_id']]) : '') . ' · ● en la mesa</strong>' : '') ?></div>
      <?php elseif ($st === 'activo'): ?><div class="mut" style="font-size:13px;margin-bottom:4px">La mesa se crea cuando se registre.</div><?php endif; ?>
      <?php if ($st === 'activo'): ?>
        <button class="btn btn-outline-dark" type="button" onclick="navigator.clipboard.writeText('<?= h($lk) ?>');this.textContent='¡Copiado!'">Copiar</button>
        <a class="btn btn-outline-dark" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode("Hola, soy Carlos de Aprender a Vivir Contigo. Te invito a tu mesa sistémica 3D. Entra a este enlace personal:\n" . $lk) ?>">WhatsApp</a>
        <?php if (!empty($e['correo_destino'])): ?><form method="post" action="/portal-terapeuta.php" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="tipo" value="mesa"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-outline-dark" type="submit">Reenviar correo</button></form><?php else: ?><form method="post" action="/portal-terapeuta.php" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="tipo" value="mesa"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><input class="campo" type="email" name="correo" required placeholder="Correo para enviarla" maxlength="190" style="flex:1;min-width:170px"><button class="btn btn-outline-dark" type="submit">Enviar por correo</button></form><?php endif; ?>
        <form method="post" action="/portal-terapeuta.php" style="display:inline" onsubmit="return confirm('Esta invitación dejará de funcionar. ¿Desactivarla?')"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="mesa_revocar"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-outline-dark" type="submit">Desactivar</button></form>
        <?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
    <?php
  } elseif ($v === 'evaluaciones') {
    $l = $pdo->query("SELECT e.id, e.estado, e.creado_en, e.completada_en, u.id uid, u.nombre, u.email, u.telefono, u.email_verificado, u.fecha_vencimiento FROM evaluaciones e JOIN usuarios u ON u.id = e.usuario_id ORDER BY e.id DESC LIMIT 400");
    $lista = array_values(array_filter($l->fetchAll(PDO::FETCH_ASSOC), fn($r) => $coin([$r['nombre'], $r['email'], $r['telefono']])));
    ?>
  <?php if (!$lista): ?><p class="mut">No hay evaluaciones que coincidan.</p><?php else: ?>
  <div style="overflow-x:auto;-webkit-overflow-scrolling:touch"><table class="tabla" style="min-width:560px">
    <tr><th>Persona</th><th>Estado</th><th>Fecha</th><th>Acceso al club</th><th></th></tr>
    <?php foreach ($lista as $r):
      $estado = $r['estado'] === 'completada' ? 'Completada' : ((int)$r['email_verificado'] !== 1 ? 'Correo sin confirmar' : ($r['estado'] === 'en_curso' ? 'En curso' : 'Registrada')); ?>
    <tr>
      <td><strong><?= h($r['nombre']) ?></strong><br><span class="mut"><?= h($r['email']) ?> · <?= h($r['telefono']) ?></span></td>
      <td><span class="chip"><?= h($estado) ?></span></td>
      <td class="mut"><?= h(substr((string)($r['completada_en'] ?: $r['creado_en']), 0, 10)) ?></td>
      <td class="mut"><?= !empty($r['fecha_vencimiento']) ? (strtotime($r['fecha_vencimiento']) >= time() ? 'hasta ' : 'terminó ') . h(date('d/m/Y', strtotime($r['fecha_vencimiento']))) : '—' ?></td>
      <td><a class="btn btn-primary" href="/consultante.php?id=<?= (int)$r['id'] ?>">Ver consultante</a>
        <?php if ((int)$r['email_verificado'] !== 1): ?><form method="post" action="/portal-terapeuta.php" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_confirmacion"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="uid" value="<?= (int)$r['uid'] ?>"><button class="btn btn-outline-dark" type="submit">Reenviar confirmación</button></form><?php endif; ?>
        <?php if ($r['estado'] === 'completada'): ?> <a class="btn btn-outline-dark" href="/informe.php?id=<?= (int)$r['id'] ?>">Informe</a><?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
    <?php
  } else {
    $enlaces = array_values(array_filter($pdo->query("SELECT * FROM enlaces_evaluacion WHERE activo = 1 ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC), fn($e) => $coin([$e['nombre_destino'], $e['correo_destino'], $e['celular_destino'] ?? ''])));
    ?>
  <?php if (!$enlaces): ?><p class="mut">No hay enlaces que coincidan.</p><?php else: ?>
  <div style="overflow-x:auto;-webkit-overflow-scrolling:touch"><table class="tabla" style="min-width:560px">
    <tr><th>Para</th><th>Tests</th><th>Estado</th><th>Vence</th><th>Usos</th><th></th></tr>
    <?php foreach ($enlaces as $e): $st = estadoEnlace($e); ?>
    <tr>
      <td><?= $e['nombre_destino'] || $e['correo_destino'] ? '<strong>' . h($e['nombre_destino'] ?: $e['correo_destino']) . '</strong>' . ($e['nombre_destino'] && $e['correo_destino'] ? '<br><span class="mut">' . h($e['correo_destino']) . '</span>' : '') : '<span class="mut">Enlace sin destinatario</span>' ?>
        <br><span class="mut" style="font-size:13px">Creado <?= h(date('d/m H:i', strtotime($e['creado_en']))) ?></span></td>
      <td class="mut" style="font-size:13px"><?= h(implode(', ', array_map(fn($k) => partesEvaluacionCatalogo()[$k], partesDeEvaluacion($e)))) ?></td>
      <td><span class="est e-<?= h($st) ?>"><?= h(ucfirst($st)) ?></span></td>
      <td class="mut"><?= h(textoVence($e['expira_en'])) ?></td>
      <td class="mut"><?= (int)$e['usos'] ?> / <?= (int)$e['usos_max'] ?></td>
      <td>
        <?php if ($st === 'activo'): $lk = SITIO_URL . '/bienvenida.php?t=' . $e['token']; ?>
          <button class="btn btn-outline-dark" type="button" onclick="navigator.clipboard.writeText('<?= h($lk) ?>');this.textContent='¡Copiado!'">Copiar</button>
          <a class="btn btn-outline-dark" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode("Hola, soy Carlos de Aprender a Vivir Contigo. Entra a este enlace personal para tu evaluación inicial:\n" . $lk) ?>">WhatsApp</a>
          <?php if (!empty($e['correo_destino'])): ?><form method="post" action="/portal-terapeuta.php" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="tipo" value="eval"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-outline-dark" type="submit">Reenviar correo</button></form><?php else: ?><form method="post" action="/portal-terapeuta.php" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="tipo" value="eval"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><input class="campo" type="email" name="correo" required placeholder="Correo para enviarla" maxlength="190" style="flex:1;min-width:170px"><button class="btn btn-outline-dark" type="submit">Enviar por correo</button></form><?php endif; ?>
          <form method="post" action="/portal-terapeuta.php" style="display:inline" onsubmit="return confirm('Este enlace dejará de funcionar. ¿Desactivarlo?')">
            <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="revocar"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
            <button class="btn btn-outline-dark" type="submit">Desactivar</button></form>
        <?php elseif ($st === 'vencido' || $st === 'revocado'): if ((int)$e['usos'] < (int)$e['usos_max']): ?>
          <form method="post" action="/portal-terapeuta.php" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="extender"><input type="hidden" name="volver" value="<?= h($volverV) ?>"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
            <button class="btn btn-outline-dark" type="submit">Reactivar 3 días</button></form>
        <?php endif; endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
    <?php
  }
  echo '</div>'; paginaFin(); exit;
}

// ───── Detalle de un consultante ─────
if ($uid) {
  $st = $pdo->prepare("SELECT u.id, u.nombre, u.email, u.telefono, u.email_verificado, u.token_verificacion, u.estado_membresia, u.rol FROM usuarios u WHERE u.id = ?"); $st->execute([$uid]); $u = $st->fetch(PDO::FETCH_ASSOC);
  if (!$u) { echo '<div class="card"><p>No encontré a ese usuario.</p></div>'; paginaFin(); exit; }
  $sf = $pdo->prepare("SELECT * FROM fichas_mesa WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $sf->execute([$uid]); $f = $sf->fetch(PDO::FETCH_ASSOC) ?: [];
  $sm = $pdo->prepare("SELECT id, titulo, tema, datos, actualizado_en, cerrada_en FROM constelaciones WHERE usuario_id = ? ORDER BY id DESC LIMIT 50"); $sm->execute([$uid]); $mesas = $sm->fetchAll(PDO::FETCH_ASSOC);
  $tests = []; $evId = 0; $catT = testsCatalogo();
  try { $qt = $pdo->prepare("SELECT test, resumen, creado_en FROM resultados_tests WHERE usuario_id = ? ORDER BY id DESC LIMIT 30"); $qt->execute([$uid]); $tests = $qt->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
  try { $qe = $pdo->prepare("SELECT id FROM evaluaciones WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $qe->execute([$uid]); $evId = (int)$qe->fetchColumn(); } catch (Throwable $e) {}
  $ver = (int)$u['email_verificado'] === 1;
  $dg = preg_replace('/\D+/', '', (string)$u['telefono']); if (strlen($dg) === 10 && $dg[0] === '3') $dg = '57' . $dg;
  $volver = '/consultantes.php?' . http_build_query(array_filter(['u' => $uid, 'q' => $q, 'f' => $filtro]));
  $vol = '<input type="hidden" name="volver" value="' . h($volver) . '">';
  echo '<p class="no-imprimir"><a href="' . h($qs(['u' => 0])) . '">← Volver a la lista</a></p>';
  echo '<div class="card"><h2 style="margin-top:0">' . h($u['nombre']) . '</h2>';
  echo '<p class="mut">' . h($u['email']) . ' · ' . h($u['telefono'] ?: 'sin celular') . '</p><p>'
     . ($ver ? '<span class="est e-activo">✔ Correo confirmado</span>' : '<span class="est" style="background:#fff3cf;color:#8a6200">⏳ Correo sin confirmar</span>') . '</p>';

  echo '<h3>Datos del consultante</h3><form method="post" action="/portal-terapeuta.php">' . $csrf . $vol . '<input type="hidden" name="accion" value="consultante_editar"><input type="hidden" name="uid" value="' . (int)$uid . '"><div class="cn-grid">'
     . '<div><label class="etq">Nombre completo</label><input class="campo" name="nombre" required maxlength="150" value="' . h($f['nombre'] ?? $u['nombre']) . '"></div>'
     . '<div><label class="etq">Edad</label><input class="campo" name="edad" type="number" min="1" max="120" value="' . h($f['edad'] ?? '') . '"></div>'
     . '<div><label class="etq">Sexo</label><select class="campo" name="sexo"><option value="">—</option>';
  foreach ($SEXO as $k => $v) echo '<option value="' . $k . '"' . (($f['sexo'] ?? '') === $k ? ' selected' : '') . '>' . $v . '</option>';
  echo '</select></div><div><label class="etq">Celular</label><input class="campo" name="celular" type="tel" maxlength="30" value="' . h($u['telefono']) . '"></div>'
     . '<div><label class="etq">Correo (acceso, no editable)</label><input class="campo" value="' . h($u['email']) . '" disabled></div></div>'
     . '<label class="etq" style="margin-top:8px">Tema a consultar</label><textarea class="campo" name="tema" rows="3" maxlength="600">' . h($f['tema_consulta'] ?? '') . '</textarea>'
     . '<button class="btn btn-primary" type="submit" style="margin-top:8px">Guardar cambios</button></form>';

  echo '<h3>Contacto</h3><div class="cn-acc">';
  if ($f && $f['mesa_id']) {
    $lk = $ver ? SITIO_URL . '/mesa-sistemica.php?id=' . (int)$f['mesa_id'] : SITIO_URL . '/confirmar-correo.php?token=' . $u['token_verificacion'];
    $tx = 'Hola ' . explode(' ', trim($u['nombre']))[0] . ', tu mesa sistémica 3D está lista. ' . ($ver ? 'Entra aquí: ' : 'Primero confirma tu correo aquí: ') . $lk;
    if ($dg) echo '<a class="btn btn-outline-dark" target="_blank" rel="noopener" href="https://wa.me/' . h($dg) . '?text=' . rawurlencode($tx) . '">Enviar por WhatsApp</a> ';
    echo '<form method="post" action="/portal-terapeuta.php">' . $csrf . $vol . '<input type="hidden" name="accion" value="mesa_reenviar"><input type="hidden" name="ficha" value="' . (int)$f['id'] . '"><button class="btn btn-outline-dark" type="submit">' . ($ver ? 'Reenviar enlace por correo' : 'Reenviar confirmación de correo') . '</button></form> ';
  } elseif ($dg) echo '<a class="btn btn-outline-dark" target="_blank" rel="noopener" href="https://wa.me/' . h($dg) . '">Escribir por WhatsApp</a> ';
  echo '<a class="btn btn-outline-dark" href="/usuarios-admin.php">Confirmar correo / administrar cuenta</a></div>';
  if (($u['rol'] ?? '') !== 'terapeuta' && (int)$u['id'] !== (int)$terapeuta['id']) {
    echo '<details style="margin-top:18px;border:1px solid #e6b8b8;border-radius:12px;padding:10px 12px;background:#fff6f6"><summary style="cursor:pointer;color:#a33;font-weight:600">Eliminar usuario</summary>'
       . '<form method="post" style="margin-top:8px" onsubmit="return confirm(\'Se borrará la cuenta y TODOS sus datos (mesas, evaluaciones, informes). No se puede deshacer. ¿Eliminar?\')">' . $csrf
       . '<input type="hidden" name="accion" value="eliminar_usuario"><input type="hidden" name="uid" value="' . (int)$uid . '">'
       . '<p class="mut" style="margin:0 0 6px">Se elimina la cuenta de <strong>' . h($u['nombre']) . '</strong> con sus mesas, evaluaciones e informes. Para confirmar, escribe su correo: <strong>' . h($u['email']) . '</strong></p>'
       . '<input class="campo" name="confirma" autocomplete="off" required placeholder="Escribe el correo exacto">'
       . '<button class="btn btn-outline-dark" type="submit" style="margin-top:8px;border-color:#a33;color:#a33">Eliminar definitivamente</button></form></details>';
  }

  echo '<h3>Mesas (' . count($mesas) . ')</h3>';
  if (!$mesas) echo '<p class="mut">Todavía no tiene mesas.</p>';
  foreach ($mesas as $m) {
    $actual = $f && (int)$f['mesa_id'] === (int)$m['id'];
    echo '<div class="cn-fila" style="cursor:default"><div class="cn-top"><strong>' . h($m['titulo']) . '</strong><span class="mut">' . h($m['actualizado_en']) . '</span></div><div>'
       . (!empty($m['cerrada_en']) ? '<span class="est" style="background:#efeaf8;color:#2c2344">🔒 Cerrada</span>' : '<span class="est e-activo">Abierta</span>') . ($actual ? ' <span class="chip">Mesa actual</span>' : '')
       . ' <a class="btn btn-outline-dark" href="/mesa-sistemica.php?id=' . (int)$m['id'] . '">Abrir</a> <a class="btn btn-outline-dark" target="_blank" href="/mesa-informe.php?id=' . (int)$m['id'] . '">Informe</a></div></div>';
  }
  // Tests guardados
  echo '<h3>Tests guardados (' . count($tests) . ')</h3>';
  if (!$tests) echo '<p class="mut">Aún no ha guardado tests.</p>';
  else { echo '<ul style="padding-left:18px">'; foreach ($tests as $t) echo '<li><strong>' . h($catT[$t['test']]['nombre'] ?? $t['test']) . '</strong> <span class="mut">· ' . h(substr((string)$t['creado_en'], 0, 10)) . '</span>' . ($t['resumen'] ? '<br><span class="mut">' . h(mb_strimwidth((string)$t['resumen'], 0, 220, '…')) . '</span>' : '') . '</li>'; echo '</ul>'; }
  if ($evId) echo '<p><a class="btn btn-outline-dark" href="/consultante.php?id=' . $evId . '">Evaluación completa</a> <a class="btn btn-outline-dark" href="/informe-integral.php?id=' . $evId . '">Informe integral</a></p>';
  // Recomendaciones y ejercicios sugeridos en los ejercicios sistémicos (una por mesa guardada)
  echo '<h3>Recomendaciones y ejercicios de las mesas</h3>';
  $hayRec = false;
  foreach ($mesas as $m) {
    $dm = json_decode((string)($m['datos'] ?? ''), true) ?: []; $fgs = is_array($dm['figuras'] ?? null) ? $dm['figuras'] : [];
    if (count($fgs) < 2) continue;
    $hayRec = true;
    $g = guiaSistemica($fgs, (string)($f['tema_consulta'] ?? ''), ['consultante' => true]);
    echo '<details style="border:1px solid #eadfc9;border-radius:12px;padding:8px 12px;margin:8px 0;background:#fff"><summary style="cursor:pointer"><strong>' . h($m['titulo']) . '</strong> <span class="mut">· ' . h(substr((string)$m['actualizado_en'], 0, 10)) . ' · ' . count($g['hallazgos']) . ' pistas</span></summary>'
       . '<div style="margin-top:8px">' . guiaInformeConsultante($g) . '<p><a class="btn btn-outline-dark" target="_blank" href="/mesa-informe.php?id=' . (int)$m['id'] . '">Abrir informe completo</a></p></div></details>';
  }
  if (!$hayRec) echo '<p class="mut">Aún no hay mesas con figuras suficientes para generar recomendaciones.</p>';
  if ($f) {
    $mAct = null; foreach ($mesas as $m) if ((int)$m['id'] === (int)$f['mesa_id']) $mAct = $m;
    echo '<div class="cn-acc" style="margin-top:10px">';
    if ($mAct) echo '<form method="post" action="/portal-terapeuta.php" style="margin-right:6px">' . $csrf . $vol . '<input type="hidden" name="accion" value="mesa_cerrar"><input type="hidden" name="ficha" value="' . (int)$f['id'] . '"><input type="hidden" name="cerrar" value="' . (empty($mAct['cerrada_en']) ? 1 : 0) . '"><button class="btn btn-outline-dark" type="submit">' . (empty($mAct['cerrada_en']) ? '✔ Cerrar mesa actual' : 'Reabrir mesa actual') . '</button></form>';
    echo '<details style="display:inline-block;vertical-align:top"><summary class="btn btn-outline-dark" style="cursor:pointer;list-style:none">＋ Nueva mesa</summary>'
       . '<form method="post" action="/portal-terapeuta.php" style="margin-top:8px;padding:10px;border:1px solid #e0d6bf;border-radius:10px;background:#fffaf0;max-width:380px" onsubmit="return confirm(\'Se crea una mesa nueva y la actual se cierra (queda guardada). ¿Continuar?\')">' . $csrf . $vol
       . '<input type="hidden" name="accion" value="mesa_nueva"><input type="hidden" name="ficha" value="' . (int)$f['id'] . '"><p class="mut" style="margin:0 0 6px"><b>Datos del consultante</b> (todos obligatorios)</p>'
       . '<label class="etq">Nombre completo</label><input class="campo" name="nombre" required maxlength="150" value="' . h($f['nombre']) . '">'
       . '<label class="etq">Edad</label><input class="campo" name="edad" type="number" min="1" max="120" required value="' . h($f['edad'] ?? '') . '">'
       . '<label class="etq">Sexo</label><select class="campo" name="sexo" required><option value="">Selecciona…</option>';
    foreach ($SEXO as $k => $v) echo '<option value="' . $k . '"' . (($f['sexo'] ?? '') === $k ? ' selected' : '') . '>' . $v . '</option>';
    echo '</select><label class="etq">Tema a consultar (de esta mesa)</label><textarea class="campo" name="tema" rows="2" required maxlength="600">' . h($f['tema_consulta'] ?? '') . '</textarea>'
       . '<label class="etq">Correo electrónico</label><input class="campo" name="correo" type="email" required maxlength="120" value="' . h($u['email']) . '">'
       . '<label class="etq">Celular</label><input class="campo" name="celular" type="tel" required maxlength="30" value="' . h($u['telefono']) . '">'
       . '<button class="btn btn-primary" type="submit" style="margin-top:8px">Crear mesa nueva</button></form></details></div>';
  } else echo '<p class="mut">Este usuario no llegó por una invitación a la mesa. Para crearle una mesa, envíale una invitación desde el portal.</p>';
  echo '</div>'; paginaFin(); exit;
}

// ───── Lista con búsqueda ─────
$sinBuscar = ($q === '' && $filtro === '');
if ($sinBuscar) { $total = 0; $filas = []; $paginas = 1; $pag = 1; $totalTodos = (int)$pdo->query("SELECT COUNT(*) " . $BASE)->fetchColumn(); }
else {
$ct = $pdo->prepare("SELECT COUNT(*) " . $BASE . $cond); $ct->execute($par); $total = (int)$ct->fetchColumn();
$paginas = max(1, (int)ceil($total / $POR)); $pag = min($pag, $paginas);
$ls = $pdo->prepare("SELECT u.id, u.nombre, u.email, u.telefono, u.email_verificado, f.edad, f.sexo, f.tema_consulta, f.mesa_id, c.cerrada_en, (SELECT COUNT(*) FROM constelaciones x WHERE x.usuario_id = u.id) AS n_mesas "
                  . $BASE . $cond . " ORDER BY u.id DESC LIMIT " . (int)$POR . " OFFSET " . (int)(($pag - 1) * $POR));
$ls->execute($par); $filas = $ls->fetchAll(PDO::FETCH_ASSOC);
}

echo '<div class="card"><h2 style="margin-top:0">Consultantes</h2>'
   . '<form method="get" style="display:flex;gap:8px;flex-wrap:wrap"><input class="campo" type="search" name="q" value="' . h($q) . '" placeholder="Buscar por nombre, correo o celular" autofocus style="flex:1;min-width:220px">'
   . ($filtro !== '' ? '<input type="hidden" name="f" value="' . h($filtro) . '">' : '') . '<button class="btn btn-primary" type="submit">Buscar</button>' . ($q !== '' ? '<a class="btn btn-outline-dark" href="' . h($qs(['q' => ''])) . '">Limpiar</a>' : '') . '</form>';
echo '<div class="cn-chips" style="margin-top:10px">';
foreach (['' => 'Todos', 'abierta' => 'Mesa abierta', 'cerrada' => 'Mesa cerrada', 'sinmesa' => 'Sin mesa', 'sinconfirmar' => 'Correo sin confirmar'] as $k => $v)
  echo '<a class="' . ($filtro === $k ? 'on' : '') . '" href="' . h('/consultantes.php?' . http_build_query(array_filter(['q' => $q, 'f' => $k]))) . '">' . $v . '</a>';
echo '</div>';
if ($sinBuscar) { echo '<p class="mut" style="margin-top:12px">Hay ' . $totalTodos . ' consultante' . ($totalTodos === 1 ? '' : 's') . ' registrados. Escribe un nombre, correo o celular, o elige un filtro, para ver su información.</p></div>'; paginaFin(); exit; }
echo '<p class="mut">' . $total . ' resultado' . ($total === 1 ? '' : 's') . ($q !== '' ? ' para «' . h($q) . '»' : '') . '</p>';
if (!$filas) echo '<p class="mut">No encontré a nadie con ese criterio.</p>';
foreach ($filas as $r) {
  $ver = (int)$r['email_verificado'] === 1;
  echo '<a class="cn-fila" href="' . h($qs(['u' => (int)$r['id'], 'p' => $pag])) . '"><div class="cn-top"><strong>' . h($r['nombre']) . '</strong><span class="mut">' . h($r['email']) . ($r['telefono'] ? ' · ' . h($r['telefono']) : '') . '</span></div><div style="margin-top:4px">'
     . ($ver ? '<span class="est e-activo">✔ Correo</span>' : '<span class="est" style="background:#fff3cf;color:#8a6200">⏳ Sin confirmar</span>') . ' '
     . ($r['mesa_id'] ? (!empty($r['cerrada_en']) ? '<span class="est" style="background:#efeaf8;color:#2c2344">🔒 Mesa cerrada</span>' : '<span class="est e-activo">Mesa abierta</span>') : '<span class="mut">Sin mesa</span>')
     . ' <span class="mut">· ' . (int)$r['n_mesas'] . ' mesa' . ((int)$r['n_mesas'] === 1 ? '' : 's') . ($r['edad'] ? ' · ' . (int)$r['edad'] . ' años' : '') . ($r['sexo'] ? ' · ' . h($SEXO[$r['sexo']] ?? '') : '') . '</span></div>'
     . ($r['tema_consulta'] ? '<div class="mut" style="margin-top:4px">' . h(mb_strimwidth(preg_replace('/\s+/', ' ', $r['tema_consulta']), 0, 140, '…')) . '</div>' : '') . '</a>';
}
if ($paginas > 1) {
  echo '<p class="no-imprimir" style="display:flex;gap:10px;align-items:center;justify-content:center;margin-top:12px">';
  if ($pag > 1) echo '<a class="btn btn-outline-dark" href="' . h($qs(['p' => $pag - 1])) . '">← Anterior</a>';
  echo '<span class="mut">Página ' . $pag . ' de ' . $paginas . '</span>';
  if ($pag < $paginas) echo '<a class="btn btn-outline-dark" href="' . h($qs(['p' => $pag + 1])) . '">Siguiente →</a>';
  echo '</p>';
}
echo '</div>';
paginaFin();
