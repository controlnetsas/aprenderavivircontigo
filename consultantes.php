<?php
// consultantes.php — Portal de consultantes: busca por nombre, correo o celular y gestiona sus datos y mesas.
// Solo terapeuta. Las acciones (editar, cerrar/reabrir, mesa nueva, reenviar) se envían a portal-terapeuta.php y regresan aquí.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';

if (empty($_SESSION['usuario_id'])) { header('Location: /login.html?next=' . urlencode('/consultantes.php')); exit; }
$terapeuta = usuarioActual();
if (!$terapeuta || ($terapeuta['rol'] ?? '') !== 'terapeuta') {
  http_response_code(403); paginaInicio('Acceso restringido');
  echo '<div class="card"><h1>Acceso solo para el terapeuta</h1><p><a class="btn btn-primary" href="/membresia.php">Ir a mi cuenta</a></p></div>'; paginaFin(); exit;
}
$pdo = conexionDB();
try { $pdo->exec("ALTER TABLE constelaciones ADD COLUMN cerrada_en DATETIME NULL"); } catch (Throwable $e) {}

$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$q = trim((string)($_GET['q'] ?? '')); $filtro = (string)($_GET['f'] ?? ''); $uid = (int)($_GET['u'] ?? 0);
$pag = max(1, (int)($_GET['p'] ?? 1)); $POR = 15;
$SEXO = ['mujer' => 'Mujer', 'hombre' => 'Hombre', 'otro' => 'Otro'];
$csrf = '<input type="hidden" name="csrf" value="' . h(tokenCsrf()) . '">';
$qs = function(array $x) use ($q, $filtro) { return '/consultantes.php?' . http_build_query(array_filter(array_merge(['q' => $q, 'f' => $filtro], $x), fn($v) => $v !== '' && $v !== null && $v !== 0)); };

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

// ───── Detalle de un consultante ─────
if ($uid) {
  $st = $pdo->prepare("SELECT u.id, u.nombre, u.email, u.telefono, u.email_verificado, u.token_verificacion, u.estado_membresia, u.rol FROM usuarios u WHERE u.id = ?"); $st->execute([$uid]); $u = $st->fetch(PDO::FETCH_ASSOC);
  if (!$u) { echo '<div class="card"><p>No encontré a ese usuario.</p></div>'; paginaFin(); exit; }
  $sf = $pdo->prepare("SELECT * FROM fichas_mesa WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $sf->execute([$uid]); $f = $sf->fetch(PDO::FETCH_ASSOC) ?: [];
  $sm = $pdo->prepare("SELECT id, titulo, tema, actualizado_en, cerrada_en FROM constelaciones WHERE usuario_id = ? ORDER BY id DESC LIMIT 50"); $sm->execute([$uid]); $mesas = $sm->fetchAll(PDO::FETCH_ASSOC);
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
  echo '<a class="btn btn-outline-dark" href="/usuarios-admin.php">Administrar cuenta (confirmar correo, eliminar…)</a></div>';

  echo '<h3>Mesas (' . count($mesas) . ')</h3>';
  if (!$mesas) echo '<p class="mut">Todavía no tiene mesas.</p>';
  foreach ($mesas as $m) {
    $actual = $f && (int)$f['mesa_id'] === (int)$m['id'];
    echo '<div class="cn-fila" style="cursor:default"><div class="cn-top"><strong>' . h($m['titulo']) . '</strong><span class="mut">' . h($m['actualizado_en']) . '</span></div><div>'
       . (!empty($m['cerrada_en']) ? '<span class="est" style="background:#efeaf8;color:#2c2344">🔒 Cerrada</span>' : '<span class="est e-activo">Abierta</span>') . ($actual ? ' <span class="chip">Mesa actual</span>' : '')
       . ' <a class="btn btn-outline-dark" href="/mesa-sistemica.php?id=' . (int)$m['id'] . '">Abrir</a> <a class="btn btn-outline-dark" target="_blank" href="/mesa-informe.php?id=' . (int)$m['id'] . '">Informe</a></div></div>';
  }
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
$ct = $pdo->prepare("SELECT COUNT(*) " . $BASE . $cond); $ct->execute($par); $total = (int)$ct->fetchColumn();
$paginas = max(1, (int)ceil($total / $POR)); $pag = min($pag, $paginas);
$ls = $pdo->prepare("SELECT u.id, u.nombre, u.email, u.telefono, u.email_verificado, f.edad, f.sexo, f.tema_consulta, f.mesa_id, c.cerrada_en, (SELECT COUNT(*) FROM constelaciones x WHERE x.usuario_id = u.id) AS n_mesas "
                  . $BASE . $cond . " ORDER BY u.id DESC LIMIT " . (int)$POR . " OFFSET " . (int)(($pag - 1) * $POR));
$ls->execute($par); $filas = $ls->fetchAll(PDO::FETCH_ASSOC);

echo '<div class="card"><h2 style="margin-top:0">Consultantes</h2>'
   . '<form method="get" style="display:flex;gap:8px;flex-wrap:wrap"><input class="campo" type="search" name="q" value="' . h($q) . '" placeholder="Buscar por nombre, correo o celular" autofocus style="flex:1;min-width:220px">'
   . ($filtro !== '' ? '<input type="hidden" name="f" value="' . h($filtro) . '">' : '') . '<button class="btn btn-primary" type="submit">Buscar</button>' . ($q !== '' ? '<a class="btn btn-outline-dark" href="' . h($qs(['q' => ''])) . '">Limpiar</a>' : '') . '</form>';
echo '<div class="cn-chips" style="margin-top:10px">';
foreach (['' => 'Todos', 'abierta' => 'Mesa abierta', 'cerrada' => 'Mesa cerrada', 'sinmesa' => 'Sin mesa', 'sinconfirmar' => 'Correo sin confirmar'] as $k => $v)
  echo '<a class="' . ($filtro === $k ? 'on' : '') . '" href="' . h('/consultantes.php?' . http_build_query(array_filter(['q' => $q, 'f' => $k]))) . '">' . $v . '</a>';
echo '</div><p class="mut">' . $total . ' resultado' . ($total === 1 ? '' : 's') . ($q !== '' ? ' para «' . h($q) . '»' : '') . '</p>';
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
