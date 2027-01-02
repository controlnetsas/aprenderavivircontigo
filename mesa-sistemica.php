<?php
// mesa-sistemica.php — Mesa sistémica 3D: la persona (o el terapeuta) coloca figuras en un espacio 3D, las orienta,
// las nombra, ve frases sugeridas y guarda la constelación para verla después.
// Dueño: cada persona ve las suyas; el terapeuta (administrador) puede abrir y ajustar todas.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/guia-sistemica.php';

if (empty($_SESSION['usuario_id'])) {
  if (isset($_GET['api'])) { requiereLoginApi(); }
  $nx = (string)($_SERVER['REQUEST_URI'] ?? ''); if (!preg_match('#^/mesa-sistemica\.php\?id=[0-9]+$#', $nx)) $nx = '/mesa-sistemica.php';
  header('Location: /login.html?next=' . urlencode($nx)); exit;
}
$usuario = usuarioActual();
$esTerapeuta = $usuario && ($usuario['rol'] ?? '') === 'terapeuta';
if (!$usuario || !esMiembroActivo($usuario)) {
  if (isset($_GET['api'])) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['error' => 'Sin acceso']); exit; }
  header('Location: /membresia.php'); exit;
}
$pdo = conexionDB();

// La tabla se crea sola la primera vez (sin tocar phpMyAdmin).
try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS constelaciones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    titulo VARCHAR(150) NOT NULL,
    tema VARCHAR(60) NOT NULL DEFAULT 'familia',
    datos LONGTEXT NOT NULL,
    miniatura MEDIUMTEXT NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (usuario_id)
  ) CHARACTER SET utf8mb4");
} catch (Throwable $e) { error_log('constelaciones: ' . $e->getMessage()); }

// Figuras que el consultante elige y el terapeuta agrega a la mesa
try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS mesa_solicitudes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mesa_id INT NOT NULL,
    aspecto VARCHAR(20) NOT NULL,
    nota VARCHAR(160) NOT NULL DEFAULT '',
    estado VARCHAR(12) NOT NULL DEFAULT 'pendiente',
    creada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atendida_en DATETIME NULL,
    INDEX (mesa_id)
  ) CHARACTER SET utf8mb4");
} catch (Throwable $e) { error_log('mesa_solicitudes: ' . $e->getMessage()); }

try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS mesa_casillas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mesa_id INT NOT NULL,
    numero INT NOT NULL,
    rol VARCHAR(20) NOT NULL,
    nombre VARCHAR(40) NOT NULL DEFAULT '',
    estado VARCHAR(12) NOT NULL DEFAULT 'espera',
    aspecto VARCHAR(20) NULL,
    figura_id INT NULL,
    INDEX (mesa_id)
  ) CHARACTER SET utf8mb4");
} catch (Throwable $e) { error_log('mesa_casillas: ' . $e->getMessage()); }
try { $pdo->exec("UPDATE mesa_casillas SET estado = 'autorizada' WHERE estado = 'espera'"); } catch (Throwable $e) {} // ya no hay paso de autorización aparte

try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS mesa_sala (
    mesa_id INT NOT NULL PRIMARY KEY,
    estado VARCHAR(12) NOT NULL DEFAULT 'esperando',
    ultimo_latido DATETIME NULL,
    solicitud_en DATETIME NULL,
    decidida_en DATETIME NULL
  ) CHARACTER SET utf8mb4");
} catch (Throwable $e) { error_log('mesa_sala: ' . $e->getMessage()); }

// Vista de cámara que el terapeuta comparte en tiempo real (actualizado = segundos Unix)
try { $pdo->exec("CREATE TABLE IF NOT EXISTS mesa_vista (mesa_id INT NOT NULL PRIMARY KEY, activo TINYINT NOT NULL DEFAULT 0, cam TEXT NULL, actualizado INT NOT NULL DEFAULT 0) CHARACTER SET utf8mb4"); } catch (Throwable $e) {}
// Mesas nuevas de consultantes que el terapeuta aún no ha abierto (aparecen como solicitud en su portal)
try { $pdo->exec("CREATE TABLE IF NOT EXISTS mesa_vistas (mesa_id INT NOT NULL PRIMARY KEY, visto_en DATETIME NULL) CHARACTER SET utf8mb4"); } catch (Throwable $e) {}

try { $pdo->exec("ALTER TABLE mesa_sala ADD COLUMN vence_en DATETIME NULL"); } catch (Throwable $e) { /* ya existe */ }
// Confirmación de ingreso: hora en que el consultante entró a la mesa tras ser admitido
try { $pdo->exec("ALTER TABLE mesa_sala ADD COLUMN ingreso_en DATETIME NULL"); } catch (Throwable $e) { /* ya existe */ }
// Mesa cerrada: guardada para revisarla después; el consultante la ve pero no la mueve
try { $pdo->exec("ALTER TABLE constelaciones ADD COLUMN cerrada_en DATETIME NULL"); } catch (Throwable $e) { /* ya existe */ }
define('MESA_HORAS_SESION', 3); // vigencia de la mesa después de que el terapeuta admite al consultante

// ¿Esta mesa pide admisión del terapeuta (sala de espera)? Si el terapeuta no lo fijó, aplica a mesas de consultantes invitados o con casillas.
function mesaSalaRequerida($pdo, $fila, $dd) {
  if (is_array($dd) && array_key_exists('sala', $dd)) return (bool)$dd['sala'];
  try {
    $q = $pdo->prepare("SELECT COUNT(*) FROM fichas_mesa WHERE mesa_id = ?"); $q->execute([(int)$fila['id']]); if ((int)$q->fetchColumn() > 0) return true;
    $q = $pdo->prepare("SELECT COUNT(*) FROM mesa_casillas WHERE mesa_id = ?"); $q->execute([(int)$fila['id']]); if ((int)$q->fetchColumn() > 0) return true;
  } catch (Throwable $e) {}
  return false;
}
// Estado de la sala; si es el consultante quien consulta, registra su "latido" (presencia)
function mesaSala($pdo, $fila, $dd, $esTerapeuta) {
  $req = mesaSalaRequerida($pdo, $fila, $dd); $mid = (int)$fila['id'];
  $q = $pdo->prepare("SELECT estado, ultimo_latido, solicitud_en, vence_en FROM mesa_sala WHERE mesa_id = ?"); $q->execute([$mid]); $r = $q->fetch(PDO::FETCH_ASSOC);
  $ahora = time(); $lat = $r && $r['ultimo_latido'] ? strtotime($r['ultimo_latido']) : 0;
  $vence = $r && !empty($r['vence_en']) ? strtotime($r['vence_en']) : 0; $vencida = $r && $r['estado'] === 'admitido' && $vence && $vence <= $ahora;
  if (!$esTerapeuta && $req) {
    if (!$r) { $pdo->prepare("INSERT INTO mesa_sala (mesa_id, estado, ultimo_latido, solicitud_en) VALUES (?, 'esperando', NOW(), NOW())")->execute([$mid]); $r = ['estado' => 'esperando']; }
    else {
      $est = $r['estado'];
      if ($vencida) { $est = 'esperando'; $pdo->prepare("UPDATE mesa_sala SET estado = 'esperando', solicitud_en = NOW(), vence_en = NULL, ingreso_en = NULL WHERE mesa_id = ?")->execute([$mid]); }
      elseif ($est === 'admitido' && $ahora - $lat > 120) { $est = 'esperando'; $pdo->prepare("UPDATE mesa_sala SET estado = 'esperando', solicitud_en = NOW(), ingreso_en = NULL WHERE mesa_id = ?")->execute([$mid]); }
      elseif ($est === 'esperando' && $ahora - $lat > 60) { $pdo->prepare("UPDATE mesa_sala SET solicitud_en = NOW() WHERE mesa_id = ?")->execute([$mid]); }
      $pdo->prepare("UPDATE mesa_sala SET ultimo_latido = NOW()" . ($est === 'admitido' ? ", ingreso_en = COALESCE(ingreso_en, NOW())" : "") . " WHERE mesa_id = ?")->execute([$mid]);
      $r['estado'] = $est; $lat = $ahora;
    }
  }
  $est = $r['estado'] ?? 'ninguno';
  if (!$esTerapeuta && $vencida) $est = 'esperando';
  elseif ($esTerapeuta && $vencida) $est = 'vencida';
  return ['requerida' => $req, 'estado' => $req ? $est : 'admitido', 'presente' => $lat && ($ahora - $lat) < 15,
          'segundos' => ($req && $est === 'admitido' && $vence > $ahora) ? $vence - $ahora : null, 'vencida' => (bool)$vencida];
}

function mesaTemas() {
  return ['familia' => 'Familia de origen', 'pareja' => 'Pareja', 'hijos' => 'Hijos', 'trabajo' => 'Trabajo y vocación',
          'salud' => 'Salud o síntoma', 'dinero' => 'Dinero y abundancia', 'otro' => 'Otro tema'];
}
function mesaRoles() { return ['yo','padre','madre','hermano','hermana','pareja','hijo','hija','abuelo','abuela','tio','tia','adulto','nino','fallecido','excluido','aborto','culpa','sintoma','otro','salud','enfermedad','dinero','conflicto','lealtad','ancestro']; }
// Lugar de llegada: franja FUERA de la mesa, frente a ella (9 por fila), mirando al centro. Mismo tamaño que el resto (tam 1).
function mesaPosBorde(int $k): array { $f = intdiv($k, 9); $c = $k % 9; $x = -8 + $c * 2.0; $z = 13.4 + $f * 1.6; return [round($x, 2), round($z, 2), round(atan2(-$x, -$z), 3)]; }
// Símbolos del sistema: solo los ve y los mueve el terapeuta (el consultante nunca los recibe).
function mesaRolesSim() { return ['salud','enfermedad','dinero','conflicto','lealtad','ancestro']; }
function mesaSinSimbolos($datos) {
  if (is_array($datos) && isset($datos['figuras']) && is_array($datos['figuras'])) $datos['figuras'] = array_values(array_filter($datos['figuras'], fn($f) => !in_array($f['rol'] ?? '', mesaRolesSim(), true)));
  return $datos;
}
function mesaAspectos() { return ['hombre','mujer','abuelo','abuela','joven_m','joven_f','nino','nina','bebe','neutro']; }
// Una figura sin el rol real (lo que ve el consultante cuando el terapeuta eligió "a ciegas")
function mesaOcultarRoles($datos) {
  if (!is_array($datos) || empty($datos['ciego']) || !empty($datos['revelado'])) return $datos;
  foreach ($datos['figuras'] as $i => $f) { $datos['figuras'][$i]['rol'] = 'otro'; $datos['figuras'][$i]['nombre'] = ''; }
  $datos['oculto'] = true; return $datos;
}
function mesaJson($d, $c = 200) { http_response_code($c); header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function mesaPuede($fila, $u, $esT) { return $fila && ($esT || (int)$fila['usuario_id'] === (int)$u['id']); }

// ---------- API ----------
if (isset($_GET['api'])) {
  $api = $_GET['api'];
  if ($api === 'lista') {
    $sql = "SELECT c.id, c.titulo, c.tema, c.miniatura, c.actualizado_en, c.cerrada_en, c.usuario_id, u.nombre AS dueno, u.rol AS dueno_rol FROM constelaciones c LEFT JOIN usuarios u ON u.id = c.usuario_id"
         . ($esTerapeuta ? '' : ' WHERE c.usuario_id = ?') . " ORDER BY c.actualizado_en DESC LIMIT 100";
    $q = $pdo->prepare($sql); $q->execute($esTerapeuta ? [] : [$usuario['id']]);
    $mesas = $q->fetchAll(PDO::FETCH_ASSOC);
    try {
      $pen = []; foreach ($pdo->query("SELECT mesa_id, COUNT(*) n FROM mesa_solicitudes WHERE estado = 'pendiente' GROUP BY mesa_id")->fetchAll(PDO::FETCH_ASSOC) as $x) $pen[(int)$x['mesa_id']] = (int)$x['n'];
      $esp = []; foreach ($pdo->query("SELECT mesa_id, estado, ultimo_latido FROM mesa_sala")->fetchAll(PDO::FETCH_ASSOC) as $x) $esp[(int)$x['mesa_id']] = ($x['ultimo_latido'] && time() - strtotime($x['ultimo_latido']) < 15) ? $x['estado'] : '';
      $vis = []; foreach ($pdo->query("SELECT mesa_id FROM mesa_vistas")->fetchAll(PDO::FETCH_COLUMN) as $x) $vis[(int)$x] = 1;
      foreach ($mesas as $i => $m) { $mesas[$i]['nueva'] = $esTerapeuta && ($m['dueno_rol'] ?? '') !== 'terapeuta' && empty($vis[(int)$m['id']]); $mesas[$i]['pendientes'] = $esTerapeuta ? ($pen[(int)$m['id']] ?? 0) : 0; $mesas[$i]['sala'] = $esTerapeuta ? ($esp[(int)$m['id']] ?? '') : ''; }
    } catch (Throwable $e) {}
    mesaJson(['mesas' => $mesas]);
  }
  if ($api === 'cargar') {
    $q = $pdo->prepare("SELECT c.*, u.nombre AS dueno, u.email AS dueno_email FROM constelaciones c LEFT JOIN usuarios u ON u.id = c.usuario_id WHERE c.id = ?");
    $q->execute([(int)($_GET['id'] ?? 0)]); $f = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($f, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    if ($esTerapeuta) { try { $uv = $pdo->prepare("UPDATE mesa_vistas SET visto_en = NOW() WHERE mesa_id = ?"); $uv->execute([(int)$f['id']]); if (!$uv->rowCount()) $pdo->prepare("INSERT INTO mesa_vistas (mesa_id, visto_en) VALUES (?, NOW())")->execute([(int)$f['id']]); } catch (Throwable $e) {} }
    $dd = json_decode($f['datos'], true);
    $ficha = null;
    if ($esTerapeuta) { try { $qf = $pdo->prepare("SELECT nombre, edad, sexo, tema_consulta FROM fichas_mesa WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $qf->execute([$f['usuario_id']]); $ficha = $qf->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {} }
    $sala = mesaSala($pdo, $f, $dd, $esTerapeuta); $bloq = !$esTerapeuta && $sala['requerida'] && $sala['estado'] !== 'admitido';
    $meetSala = $bloq ? (string)($dd['meet'] ?? '') : '';
    if (!$esTerapeuta) { $dd = mesaSinSimbolos($dd); $dd = mesaOcultarRoles($dd); if (is_array($dd)) unset($dd['notas_ter']); }
    if ($bloq) $dd = ['figuras' => [], 'ciego' => !empty($dd['ciego']), 'revelado' => false, 'consultante' => '', 'notas' => '', 'meet' => ''];
    mesaJson(['ahora' => time(), 'cerrada' => !empty($f['cerrada_en']), 'id' => (int)$f['id'], 'titulo' => $f['titulo'], 'tema' => $f['tema'], 'dueno' => $f['dueno'], 'mio' => (int)$f['usuario_id'] === (int)$usuario['id'],
              'version' => md5($f['datos'] . $f['actualizado_en'] . $f['titulo'] . ($bloq ? 'b' : '')), 'sala' => $sala, 'sala_activa' => $sala['requerida'], 'meet_sala' => $meetSala, 'dueno_email' => $esTerapeuta ? $f['dueno_email'] : null, 'ficha' => $ficha, 'datos' => $dd]);
  }
  if ($api === 'casillas') {
    $q = $pdo->prepare("SELECT id, usuario_id, datos FROM constelaciones WHERE id = ?"); $q->execute([(int)($_GET['id'] ?? 0)]); $m = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($m, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $dd = json_decode($m['datos'], true) ?: [];
    $verRol = $esTerapeuta || empty($dd['ciego']) || !empty($dd['revelado']);
    $q = $pdo->prepare("SELECT id, numero, rol, nombre, estado, aspecto FROM mesa_casillas WHERE mesa_id = ? ORDER BY numero, id"); $q->execute([$m['id']]);
    $l = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$esTerapeuta) foreach ($l as $i => $c) { $l[$i]['rol'] = ''; if (!$verRol) $l[$i]['nombre'] = ''; }
    mesaJson(['casillas' => $l, 'sala' => mesaSala($pdo, $m + ['id' => $m['id']], $dd, $esTerapeuta)]);
  }
  if ($api === 'avisos') {
    $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([(int)($_GET['id'] ?? 0)]); $m = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($m, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $q = $pdo->prepare("SELECT id, aspecto, nota, estado, creada_en FROM mesa_solicitudes WHERE mesa_id = ? ORDER BY id DESC LIMIT 20"); $q->execute([$m['id']]);
    mesaJson(['avisos' => $q->fetchAll(PDO::FETCH_ASSOC)]);
  }
  if ($api === 'vista') {
    $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([(int)($_GET['id'] ?? 0)]); $m = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($m, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $q = $pdo->prepare("SELECT activo, cam, actualizado FROM mesa_vista WHERE mesa_id = ?"); $q->execute([$m['id']]); $v = $q->fetch(PDO::FETCH_ASSOC);
    $vivo = $v && (int)$v['activo'] === 1 && time() - (int)$v['actualizado'] < 25; // si el terapeuta cerró la pestaña, se apaga sola
    mesaJson(['activo' => $vivo, 'cam' => $vivo ? json_decode((string)$v['cam'], true) : null]);
  }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') mesaJson(['error' => 'Método no permitido'], 405);
  $enviado = $_SERVER['HTTP_X_CSRF'] ?? '';
  if (empty($_SESSION['csrf']) || !is_string($enviado) || !hash_equals($_SESSION['csrf'], $enviado)) mesaJson(['error' => 'Sesión expirada. Recarga la página.'], 403);
  $in = json_decode((string)file_get_contents('php://input', false, null, 0, 400000), true);
  if (!is_array($in)) mesaJson(['error' => 'Datos no válidos'], 400);

  if ($api === 'pedir') {
    $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $m = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($m, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $asp = (string)($in['aspecto'] ?? ''); if (!in_array($asp, mesaAspectos(), true)) mesaJson(['error' => 'Personaje no válido'], 400);
    $n = $pdo->prepare("SELECT COUNT(*) FROM mesa_solicitudes WHERE mesa_id = ? AND estado = 'pendiente'"); $n->execute([$m['id']]);
    if ((int)$n->fetchColumn() >= 15) mesaJson(['error' => 'Ya tienes varias figuras esperando. Tu terapeuta las agregará pronto.'], 400);
    $pdo->prepare("INSERT INTO mesa_solicitudes (mesa_id, aspecto, nota) VALUES (?,?,?)")->execute([$m['id'], $asp, mb_substr(trim((string)($in['nota'] ?? '')), 0, 160)]);
    mesaJson(['ok' => true]);
  }
  if ($api === 'sala_decidir') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta'], 403);
    $mid = (int)($in['id'] ?? 0); $dec = (string)($in['decision'] ?? '');
    $est = ['admitir' => 'admitido', 'rechazar' => 'rechazado', 'sacar' => 'rechazado'][$dec] ?? null; if (!$est) mesaJson(['error' => 'Acción no válida'], 400);
    $vence = $est === 'admitido' ? date('Y-m-d H:i:s', time() + MESA_HORAS_SESION * 3600) : null;
    $u = $pdo->prepare("UPDATE mesa_sala SET estado = ?, decidida_en = NOW(), vence_en = ? WHERE mesa_id = ?"); $u->execute([$est, $vence, $mid]);
    if (!$u->rowCount()) $pdo->prepare("INSERT INTO mesa_sala (mesa_id, estado, solicitud_en, decidida_en, vence_en) VALUES (?, ?, NOW(), NOW(), ?)")->execute([$mid, $est, $vence]);
    mesaJson(['ok' => true]);
  }
  if ($api === 'sala_pedir') {
    $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $m = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($m, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $pdo->prepare("UPDATE mesa_sala SET estado = 'esperando', solicitud_en = NOW(), ultimo_latido = NOW() WHERE mesa_id = ? AND estado = 'rechazado'")->execute([$m['id']]);
    mesaJson(['ok' => true]);
  }
  if ($api === 'guia') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta'], 403);
    $g = guiaSistemica(is_array($in['figuras'] ?? null) ? array_slice($in['figuras'], 0, 60) : [], mb_substr((string)($in['tema'] ?? ''), 0, 600), ['sel' => (int)($in['sel'] ?? 0)]);
    $g['hallazgos'] = array_slice($g['hallazgos'], 0, 14);
    mesaJson($g);
  }
  if ($api === 'vista_set') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta'], 403);
    $mid = (int)($in['id'] ?? 0); $q = $pdo->prepare("SELECT id FROM constelaciones WHERE id = ?"); $q->execute([$mid]); if (!$q->fetchColumn()) mesaJson(['error' => 'No encontrada'], 404);
    $c = is_array($in['cam'] ?? null) ? $in['cam'] : []; $cam = [];
    foreach (['px', 'py', 'pz', 'tx', 'ty', 'tz'] as $k) $cam[$k] = max(-80, min(80, round((float)($c[$k] ?? 0), 2)));
    $act = !empty($in['activo']) ? 1 : 0; $ex = $pdo->prepare("SELECT COUNT(*) FROM mesa_vista WHERE mesa_id = ?"); $ex->execute([$mid]);
    if ((int)$ex->fetchColumn()) $pdo->prepare("UPDATE mesa_vista SET activo = ?, cam = ?, actualizado = ? WHERE mesa_id = ?")->execute([$act, json_encode($cam), time(), $mid]);
    else $pdo->prepare("INSERT INTO mesa_vista (mesa_id, activo, cam, actualizado) VALUES (?,?,?,?)")->execute([$mid, $act, json_encode($cam), time()]);
    mesaJson(['ok' => true]);
  }
  if ($api === 'casilla_nueva') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta'], 403);
    $mid = (int)($in['id'] ?? 0); $rol = (string)($in['rol'] ?? '');
    if (!in_array($rol, mesaRoles(), true)) mesaJson(['error' => 'Rol no válido'], 400);
    $q = $pdo->prepare("SELECT id FROM constelaciones WHERE id = ?"); $q->execute([$mid]); if (!$q->fetchColumn()) mesaJson(['error' => 'No encontrada'], 404);
    $q = $pdo->prepare("SELECT COALESCE(MAX(numero),0), COUNT(*) FROM mesa_casillas WHERE mesa_id = ?"); $q->execute([$mid]); $mx = $q->fetch(PDO::FETCH_NUM);
    if ((int)$mx[1] >= 30) mesaJson(['error' => 'Máximo 30 casillas.'], 400);
    $pdo->prepare("INSERT INTO mesa_casillas (mesa_id, numero, rol, nombre, estado) VALUES (?,?,?,?,'autorizada')")->execute([$mid, (int)$mx[0] + 1, $rol, mb_substr(trim((string)($in['nombre'] ?? '')), 0, 40)]);
    mesaJson(['ok' => true, 'cid' => (int)$pdo->lastInsertId()]);
  }
  if ($api === 'casilla_accion') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta'], 403);
    $mid = (int)($in['id'] ?? 0); $cid = (int)($in['cid'] ?? 0); $ac = (string)($in['accion'] ?? '');
    if ($ac === 'quitar') { $pdo->prepare("DELETE FROM mesa_casillas WHERE id = ? AND mesa_id = ?")->execute([$cid, $mid]); mesaJson(['ok' => true]); }
    if ($ac === 'autorizar') { $pdo->prepare("UPDATE mesa_casillas SET estado = 'autorizada' WHERE id = ? AND mesa_id = ?")->execute([$cid, $mid]); mesaJson(['ok' => true]); }
    if ($ac === 'pausar') { $pdo->prepare("UPDATE mesa_casillas SET estado = 'espera' WHERE id = ? AND mesa_id = ? AND estado = 'autorizada'")->execute([$cid, $mid]); mesaJson(['ok' => true]); }
    mesaJson(['error' => 'Acción no válida'], 400);
  }
  if ($api === 'elegir') {
    $mid = (int)($in['id'] ?? 0);
    $q = $pdo->prepare("SELECT id, usuario_id, datos, cerrada_en FROM constelaciones WHERE id = ?"); $q->execute([$mid]); $m = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($m, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    if (!$esTerapeuta && !empty($m['cerrada_en'])) mesaJson(['error' => 'Esta mesa está cerrada.'], 403);
    $asp = (string)($in['aspecto'] ?? ''); if (!in_array($asp, mesaAspectos(), true)) mesaJson(['error' => 'Personaje no válido'], 400);
    if (!$esTerapeuta) { $sl = mesaSala($pdo, $m, json_decode($m['datos'], true) ?: [], false); if ($sl['requerida'] && $sl['estado'] !== 'admitido') mesaJson(['error' => 'Tu terapeuta aún no te ha admitido a la mesa.'], 403); }
    $q = $pdo->prepare("SELECT * FROM mesa_casillas WHERE mesa_id = ? AND estado = 'autorizada' ORDER BY numero, id LIMIT 1"); $q->execute([$mid]); $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) mesaJson(['error' => 'Tu terapeuta aún no ha creado un representante para ti. Espera su aviso.'], 400);
    $dd = json_decode($m['datos'], true) ?: ['figuras' => []];
    $figs = $dd['figuras'] ?? []; $fid = (int)($c['figura_id'] ?? 0); $hecho = false;
    foreach ($figs as $i => $f) if ($fid && (int)($f['id'] ?? 0) === $fid) { $figs[$i]['aspecto'] = $asp; $hecho = true; }
    if (!$hecho && $c['rol'] === 'yo') { // la figura del consultante ya existe: se viste con el personaje elegido y pasa al borde de la mesa
      foreach ($figs as $i => $f) if (($f['rol'] ?? '') === 'yo') {
        [$x, $z, $rt] = mesaPosBorde((int)$c['numero'] - 1);
        $figs[$i]['aspecto'] = $asp; $figs[$i]['num'] = (int)$c['numero']; $figs[$i]['x'] = $x; $figs[$i]['z'] = $z; $figs[$i]['rot'] = $rt; $figs[$i]['tam'] = 1; $figs[$i]['acostado'] = false;
        if ($c['nombre'] !== '' && ($figs[$i]['nombre'] ?? '') === '') $figs[$i]['nombre'] = $c['nombre'];
        $fid = (int)($f['id'] ?? 0); $hecho = true; break;
      }
    }
    if (!$hecho) {
      if (count($figs) >= 40) mesaJson(['error' => 'Máximo 40 figuras.'], 400);
      $mx = 0; foreach ($figs as $f) $mx = max($mx, (int)($f['id'] ?? 0)); $fid = $mx + 1;
      [$x, $z, $rt] = mesaPosBorde((int)$c['numero'] - 1);
      $figs[] = ['id' => $fid, 'rol' => $c['rol'], 'nombre' => $c['nombre'], 'aspecto' => $asp, 'x' => $x, 'z' => $z, 'rot' => $rt, 'tam' => 1, 'acostado' => false, 'num' => (int)$c['numero']];
    }
    $dd['figuras'] = $figs;
    $pdo->prepare("UPDATE constelaciones SET datos = ?, actualizado_en = NOW() WHERE id = ?")->execute([json_encode($dd, JSON_UNESCAPED_UNICODE), $mid]);
    $pdo->prepare("UPDATE mesa_casillas SET estado = 'colocada', aspecto = ?, figura_id = ? WHERE id = ?")->execute([$asp, $fid, $c['id']]);
    mesaJson(['ok' => true, 'numero' => (int)$c['numero'], 'figura' => $fid]);
  }
  if ($api === 'atender') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta'], 403);
    $est = ($in['estado'] ?? '') === 'descartada' ? 'descartada' : 'agregada';
    $pdo->prepare("UPDATE mesa_solicitudes SET estado = ?, atendida_en = NOW() WHERE id = ? AND mesa_id = ?")->execute([$est, (int)($in['sid'] ?? 0), (int)($in['id'] ?? 0)]);
    mesaJson(['ok' => true]);
  }
  if ($api === 'cerrar') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta puede cerrar o reabrir una mesa.'], 403);
    $mid = (int)($in['id'] ?? 0);
    $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([$mid]); $f = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($f, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $pdo->prepare("UPDATE constelaciones SET cerrada_en = " . (!empty($in['cerrar']) ? "NOW()" : "NULL") . " WHERE id = ?")->execute([$mid]);
    mesaJson(['ok' => true, 'cerrada' => !empty($in['cerrar'])]);
  }
  if ($api === 'borrar') {
    if (!$esTerapeuta) mesaJson(['error' => 'Solo el terapeuta puede borrar una mesa.'], 403);
    $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([(int)($in['id'] ?? 0)]); $f = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($f, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    $pdo->prepare("DELETE FROM constelaciones WHERE id = ?")->execute([$f['id']]);
    mesaJson(['ok' => true]);
  }
  if ($api === 'guardar') {
    $titulo = mb_substr(trim((string)($in['titulo'] ?? '')), 0, 150);
    $tema = isset(mesaTemas()[$in['tema'] ?? '']) ? $in['tema'] : 'otro';
    $d = $in['datos'] ?? null;
    if ($titulo === '' || !is_array($d) || !isset($d['figuras']) || !is_array($d['figuras'])) mesaJson(['error' => 'Escribe un título para tu mesa.'], 400);
    if (count($d['figuras']) > 40) mesaJson(['error' => 'Máximo 40 figuras.'], 400);
    $id = (int)($in['id'] ?? 0);
    $previo = null;
    if ($id) {
      $q = $pdo->prepare("SELECT id, usuario_id, datos, cerrada_en FROM constelaciones WHERE id = ?"); $q->execute([$id]); $previo = $q->fetch(PDO::FETCH_ASSOC);
      if (!mesaPuede($previo, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
      if (!$esTerapeuta && !empty($previo['cerrada_en'])) mesaJson(['error' => 'Esta mesa está cerrada. Puedes verla, pero solo tu terapeuta puede cambiarla o reabrirla.'], 403);
    }
    $dPrev = $previo ? (json_decode($previo['datos'], true) ?: []) : [];
    if ($previo && !$esTerapeuta) { $sl = mesaSala($pdo, $previo, $dPrev, false); if ($sl['requerida'] && $sl['estado'] !== 'admitido') mesaJson(['error' => 'Tu terapeuta aún no te ha admitido a la mesa.'], 403); }
    $ciego = $esTerapeuta ? !empty($d['ciego']) : !empty($dPrev['ciego']);
    $revelado = $esTerapeuta ? !empty($d['revelado']) : !empty($dPrev['revelado']);
    $bloqueado = !$esTerapeuta && $ciego && !$revelado; // el consultante no puede cambiar roles ni agregar/quitar figuras
    $rolesPrev = [];
    foreach (($dPrev['figuras'] ?? []) as $fp) $rolesPrev[(int)($fp['id'] ?? 0)] = $fp;
    $fig = []; $revertido = false;
    foreach ($d['figuras'] as $f) {
      if (!is_array($f)) continue;
      $fid = (int)($f['id'] ?? count($fig) + 1);
      if ($bloqueado) { if (!isset($rolesPrev[$fid])) continue; $rol = $rolesPrev[$fid]['rol']; $nombre = (string)($rolesPrev[$fid]['nombre'] ?? ''); }
      else { if (!in_array($f['rol'] ?? '', mesaRoles(), true)) continue; if (!$esTerapeuta && in_array($f['rol'], mesaRolesSim(), true)) continue; $rol = $f['rol']; $nombre = mb_substr(trim((string)($f['nombre'] ?? '')), 0, 40); }
      $asp = (string)($f['aspecto'] ?? ''); if (!in_array($asp, mesaAspectos(), true)) $asp = 'neutro';
      $nf = ['id' => $fid, 'rol' => $rol, 'nombre' => $nombre, 'aspecto' => $asp,
        'x' => max(-16, min(16, round((float)($f['x'] ?? 0), 3))), 'z' => max(-16, min(16, round((float)($f['z'] ?? 0), 3))),
        'rot' => round(fmod((float)($f['rot'] ?? 0), 6.2832), 3),
        'tam' => max(0.5, min(1.8, round((float)($f['tam'] ?? 1), 2))), 'acostado' => !empty($f['acostado']),
        'desc' => mb_substr(trim((string)($f['desc'] ?? '')), 0, 200),
        'num' => max(0, min(99, (int)(($rolesPrev[$fid]['num'] ?? null) !== null ? $rolesPrev[$fid]['num'] : ($f['num'] ?? 0))))];
      // El consultante puede mover una figura hasta 10 minutos después de su último movimiento; luego solo el terapeuta.
      $pf = $rolesPrev[$fid] ?? null; $mov = isset($pf['mov']) ? (int)$pf['mov'] : 0;
      if (!$esTerapeuta) {
        if (!$pf) { $mov = time(); }
        else {
          $cambio = abs($nf['x'] - (float)($pf['x'] ?? 0)) > 0.001 || abs($nf['z'] - (float)($pf['z'] ?? 0)) > 0.001 || abs($nf['rot'] - (float)($pf['rot'] ?? 0)) > 0.001
                    || abs($nf['tam'] - (float)($pf['tam'] ?? 1)) > 0.001 || $nf['acostado'] !== !empty($pf['acostado']);
          if ($cambio) {
            if ($mov && time() - $mov > 600) { foreach (['x','z','rot','tam'] as $k) $nf[$k] = $pf[$k] ?? $nf[$k]; $nf['acostado'] = !empty($pf['acostado']); $revertido = true; }
            else $mov = time();
          }
        }
      }
      if ($mov) $nf['mov'] = $mov;
      $fig[] = $nf;
    }
    if (!$esTerapeuta) foreach (($dPrev['figuras'] ?? []) as $fp) if (in_array($fp['rol'] ?? '', mesaRolesSim(), true)) $fig[] = $fp; // los símbolos del terapeuta se conservan intactos
    $meet = trim((string)($d['meet'] ?? ''));
    if ($meet !== '' && !preg_match('~^https://meet\.google\.com/[a-z0-9\-]{3,40}(\?[A-Za-z0-9=&_.%\-]{0,100})?$~i', $meet)) mesaJson(['error' => 'El enlace de Meet no es válido. Debe verse así: https://meet.google.com/abc-defg-hij'], 400);
    $datos = json_encode(['figuras' => $fig, 'consultante' => mb_substr(trim((string)($d['consultante'] ?? '')), 0, 80), 'notas' => mb_substr(trim((string)($d['notas'] ?? '')), 0, 2000), 'meet' => $meet,
                          'ciego' => $ciego, 'revelado' => $revelado, 'sala' => $esTerapeuta ? !empty($d['sala']) : (array_key_exists('sala', $dPrev) ? (bool)$dPrev['sala'] : null),
                          'notas_ter' => $esTerapeuta ? mb_substr(trim((string)($d['notas_ter'] ?? '')), 0, 4000) : (string)($dPrev['notas_ter'] ?? '')], JSON_UNESCAPED_UNICODE);
    $duenoNuevo = 0;
    $correo = $esTerapeuta ? mb_strtolower(trim((string)($in['consultante_email'] ?? ''))) : '';
    if ($correo !== '') {
      $qu = $pdo->prepare("SELECT id FROM usuarios WHERE LOWER(email) = ?"); $qu->execute([$correo]); $duenoNuevo = (int)$qu->fetchColumn();
      if (!$duenoNuevo) mesaJson(['error' => 'No encontramos a ningún consultante con ese correo. Debe tener cuenta en la plataforma.'], 400);
    }
    $mini = (string)($in['miniatura'] ?? '');
    if ($mini !== '' && (strpos($mini, 'data:image/jpeg;base64,') !== 0 || strlen($mini) > 80000)) $mini = '';
    if ($id) {
      $dueno = $duenoNuevo ?: (int)$previo['usuario_id'];
      $pdo->prepare("UPDATE constelaciones SET usuario_id = ?, titulo = ?, tema = ?, datos = ?, miniatura = COALESCE(?, miniatura), actualizado_en = NOW() WHERE id = ?")->execute([$dueno, $titulo, $tema, $datos, $mini ?: null, $id]);
    } else {
      if (!$esTerapeuta) mesaJson(['error' => 'Tu terapeuta crea tu mesa y te envía la invitación.'], 403);
      $dueno = $duenoNuevo ?: (int)$usuario['id'];
      $n = $pdo->prepare("SELECT COUNT(*) FROM constelaciones WHERE usuario_id = ?"); $n->execute([$dueno]);
      if ((int)$n->fetchColumn() >= 60) mesaJson(['error' => 'Se llegó al máximo de 60 mesas. Borra alguna para crear otra.'], 400);
      $pdo->prepare("INSERT INTO constelaciones (usuario_id, titulo, tema, datos, miniatura) VALUES (?,?,?,?,?)")->execute([$dueno, $titulo, $tema, $datos, $mini ?: null]);
      $id = (int)$pdo->lastInsertId();
    }
    $qv = $pdo->prepare("SELECT datos, actualizado_en, titulo FROM constelaciones WHERE id = ?"); $qv->execute([$id]); $rv = $qv->fetch(PDO::FETCH_ASSOC);
    mesaJson(['ok' => true, 'revertido' => $revertido, 'id' => $id, 'version' => $rv ? md5($rv['datos'] . $rv['actualizado_en'] . $rv['titulo']) : '']);
  }
  mesaJson(['error' => 'Acción no válida'], 400);
}

// ---------- Página ----------
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$csrf = tokenCsrf();
$modo = isset($_GET['id']) ? 'editor' : 'lista';
if ($modo === 'editor' && (int)$_GET['id'] === 0 && !$esTerapeuta) { header('Location: /mesa-sistemica.php'); exit; }
$cfg = json_encode(['csrf' => $csrf, 'id' => (int)($_GET['id'] ?? 0), 'esTerapeuta' => $esTerapeuta, 'temas' => mesaTemas(), 'nombre' => $usuario['nombre']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?><!DOCTYPE html>
<html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#211A33">
<title>Mesa sistémica 3D · Aprender a Vivir Contigo</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Lora:ital,wght@0,400;0,600;1,400&display=swap" rel="stylesheet">
<style>
:root{--azul:#211A33;--rosa:#C2607D;--oro:#F5C343;--crema:#FDF9F2;--borde:#eadfc9;--txt:#211A33;--mut:#6b6478}
*{box-sizing:border-box}
body{margin:0;font-family:Lora,Georgia,serif;background:var(--crema);color:var(--txt);line-height:1.55}
h1,h2,button,label,.m-btn,.m-marca,.m-vistas{font-family:Poppins,Arial,sans-serif}
.m-top{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 16px;background:#fff;border-bottom:1px solid var(--borde)}
.m-marca{display:flex;align-items:center;gap:10px;text-decoration:none;color:var(--txt);font-weight:600;font-size:15px;line-height:1.15}
.m-marca img{height:36px}.m-marca small{display:block;font-weight:400;color:var(--rosa);font-size:12px;font-family:Lora,serif;font-style:italic}
.m-top nav{display:flex;gap:16px;font-family:Poppins,Arial,sans-serif;font-size:14px}.m-top nav a{color:var(--azul);font-weight:500}
.m-mut{color:var(--mut);font-size:14px}
.m-aviso{font-size:12.5px;color:var(--mut);margin:14px 0 0}
.m-btn{background:var(--oro);color:var(--azul);border:0;border-radius:30px;padding:13px 24px;font-weight:600;font-size:15px;cursor:pointer;text-decoration:none;display:inline-block}
[hidden]{display:none!important}
.m-rol-tag{font:600 12px Poppins,Arial,sans-serif;border-radius:20px;padding:5px 12px;background:#fff0d1;color:#7a5200}
.m-previa{background:#fff;border:1.5px solid var(--azul);color:var(--azul);border-radius:20px;padding:5px 14px;font:600 12.5px Poppins,Arial,sans-serif;cursor:pointer}
body.vista-ter .m-top{background:#211A33;border-bottom-color:#463058}body.vista-ter .m-top .m-marca,body.vista-ter .m-top .m-marca *,body.vista-ter .m-top nav a{color:#fff}
body.vista-ter .m-rol-tag{background:#F5C343;color:#211A33}
body.vista-ter .m-previa{background:transparent;border-color:#F5C343;color:#F5C343}
/* Colores distintos: terapeuta = azul noche y dorado · consultante = rosa y lila */
body.vista-ter{background:#eeeaf5}body.vista-ter .m-panel{border-left:4px solid #211A33}body.vista-ter .m-bloque h2{color:#211A33}
body.vista-con{background:#fbeef3}body.vista-con .m-top{background:#C2607D;border-bottom-color:#a84d69}body.vista-con .m-top .m-marca,body.vista-con .m-top .m-marca *,body.vista-con .m-top nav a{color:#fff}
body.vista-con .m-rol-tag{background:#fff;color:#a84d69}body.vista-con .m-panel{border-left:4px solid #C2607D}body.vista-con .m-bloque h2{color:#a84d69}
body.vista-con .m-btn{background:#C2607D;color:#fff}body.vista-con .m-vistas button{border-color:#C2607D;color:#a84d69}body.vista-con .m-gal button.on{border-color:#C2607D}body.vista-con .m-gal button:hover{border-color:#C2607D;background:#fff5f8}
body.vista-con #m-canvas-wrap{box-shadow:0 0 0 3px #C2607D}body.vista-ter #m-canvas-wrap{box-shadow:0 0 0 3px #211A33}
body:not(.vista-ter) .solo-ter{display:none!important}body.vista-ter .solo-con{display:none!important}
.m-hero-ter{background:linear-gradient(135deg,#211A33,#463058 60%,#C2607D)}.m-btn-sec{background:transparent!important;border:2px solid #F5C343;color:#F5C343!important}
.m-guia{background:#e9f8ef;border-radius:14px;padding:12px 14px;font-size:14.5px}.m-guia b{display:block;font-family:Poppins,Arial,sans-serif;margin-bottom:4px}.m-guia ol{margin:0;padding-left:20px}#m-video .m-btn{margin:6px 8px 6px 0;font-size:14px;padding:10px 18px}#m-video .m-btn-pri{background:var(--azul);color:#fff}#m-video h3{margin:0 0 6px}.m-btn:hover{filter:brightness(.96)}.m-btn.m-sec{background:#fff;border:2px solid var(--azul)}
/* lista */
.m-lista{max-width:1000px;margin:0 auto;padding:22px 18px 60px}
.m-hero{background:linear-gradient(135deg,#211A33,#3a2c55);color:#fff;border-radius:20px;padding:28px 26px;margin-bottom:22px}
.m-hero h1{margin:0 0 8px;font-size:1.7rem}.m-hero p{margin:0 0 18px;color:rgba(255,255,255,.88)}
.m-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:16px}
.m-card{background:#fff;border-radius:16px;box-shadow:0 6px 22px rgba(33,26,51,.07);overflow:hidden;text-decoration:none;color:inherit;display:block}
.m-card .th{height:130px;background:#f3e9d6 center/cover;display:flex;align-items:center;justify-content:center;color:var(--mut);font-size:13px}
.m-card .in{padding:12px 14px}.m-card b{font-family:Poppins,Arial,sans-serif;font-size:15px;display:block}
.m-card span{font-size:13px;color:var(--mut);display:block}
/* editor */
.m-editor{display:grid;grid-template-columns:minmax(0,1fr) 390px;gap:0;height:calc(100vh - 53px)}
.m-escena{display:flex;flex-direction:column;min-width:0;background:#f6efe1}
#m-canvas-wrap{position:relative;flex:1;min-height:320px;background:#000}
#m-desc{width:100%;box-sizing:border-box;border:1.5px solid var(--borde);border-radius:10px;padding:8px 10px;font:14px Lora,Georgia,serif;resize:vertical}
.m-chips{display:flex;flex-wrap:wrap;gap:5px;margin:6px 0 10px}.m-chips button{border:1.5px solid var(--borde);background:#fff;border-radius:14px;padding:3px 9px;font:500 12px Poppins,Arial,sans-serif;color:var(--azul);cursor:pointer}.m-chips button:hover{border-color:var(--oro);background:#fffaf0}
#m-burbuja{position:absolute;left:50%;transform:translateX(-50%);top:58px;max-width:min(86%,460px);z-index:7;background:rgba(255,250,240,.96);color:#211A33;border-radius:14px;padding:8px 14px;font-size:13.5px;box-shadow:0 6px 20px rgba(0,0,0,.3);pointer-events:none;text-align:center}#m-burbuja[hidden]{display:none!important}
#m-full{position:absolute;top:8px;right:8px;z-index:9;width:42px;height:42px;border-radius:12px;border:2px solid rgba(245,195,67,.9);background:rgba(33,26,51,.78);color:#F5C343;font-size:20px;line-height:1;cursor:pointer}
body.vista-con #m-full{border-color:#E08FA0;color:#fff}
body.m-full{overflow:hidden}body.m-full #m-canvas-wrap{position:fixed!important;inset:0;width:100vw!important;height:100vh!important;height:100dvh!important;min-height:0!important;z-index:9000;box-shadow:none!important;flex:none}
#m-canvas{position:absolute;inset:0;width:100%;height:100%;display:block;touch-action:none}
.m-ayuda{position:absolute;left:12px;right:12px;bottom:12px;background:rgba(33,26,51,.82);color:#fff;border-radius:12px;padding:9px 13px;font-size:13px;pointer-events:none;transition:opacity .6s}
.m-vistas{display:flex;flex-wrap:wrap;gap:10px;align-items:center;padding:10px 14px;background:#fff;border-top:1px solid var(--borde);font-size:14px}
.m-vistas button{background:#fff;border:1.5px solid var(--azul);border-radius:20px;padding:7px 14px;font-size:13px;font-weight:500;cursor:pointer}
.m-vistas label{display:flex;gap:6px;align-items:center;font-weight:400;cursor:pointer}
.m-panel{overflow:auto;background:#fff;border-left:1px solid var(--borde);padding:14px 16px 40px}
.m-bloque{border-bottom:1px solid var(--borde);padding:12px 0}.m-bloque:last-of-type{border-bottom:0}
.m-bloque h2{font-size:15px;margin:0 0 10px;color:var(--rosa)}
.m-panel label{display:block;font-size:13px;font-weight:600;margin:10px 0 4px}
.m-panel input[type=text],.m-panel input[type=email],.m-panel input:not([type]),.m-panel select,.m-panel textarea{width:100%;padding:10px 12px;border:1.5px solid #d9cfbd;border-radius:10px;font:inherit;font-size:15px;background:#fff}
.m-panel input:focus,.m-panel select:focus,.m-panel textarea:focus{outline:none;border-color:var(--oro);box-shadow:0 0 0 3px rgba(245,195,67,.35)}
.m-roles{display:flex;flex-wrap:wrap;gap:8px}
.m-modal{position:fixed;inset:0;background:rgba(33,26,51,.55);z-index:9999;display:flex;align-items:center;justify-content:center;padding:16px}.m-modal[hidden]{display:none!important}
.m-modal-caja{background:#fff;border-radius:18px;max-width:440px;width:100%;padding:22px 22px 18px;box-shadow:0 18px 60px rgba(0,0,0,.35)}
.m-modal-caja h3{margin:0 0 8px;font:700 18px Poppins,Arial,sans-serif;color:#211A33}.m-modal-caja p{margin:0 0 16px;color:#4a4560;line-height:1.5;font-size:14.5px}
.m-modal-b{display:flex;flex-direction:column;gap:8px}.m-modal-b button{border-radius:12px;padding:12px 14px;font:600 14px Poppins,Arial,sans-serif;cursor:pointer;border:2px solid #211A33;background:#fff;color:#211A33}
.m-modal-b button.pri{background:#F5C343;border-color:#F5C343}.m-modal-b button.txt{border-color:transparent;color:#7b7590;font-weight:500}
body.vista-con .m-modal-b button.pri{background:#C2607D;border-color:#C2607D;color:#fff}
.m-cerrada{background:#efeaf8;border:1px solid #cfc6e6;border-radius:12px;padding:10px 12px;margin-bottom:10px;display:flex;flex-direction:column;gap:6px;font-size:13.5px;color:#2c2344}.m-cerrada[hidden]{display:none!important}
.m-card .cer{display:inline-block;background:#efeaf8;color:#2c2344;border-radius:10px;padding:2px 8px;font-size:12px;margin-top:4px}
.m-tabs{display:flex;gap:8px;margin:0 0 14px;flex-wrap:wrap}.m-tabs button{border:2px solid #211A33;background:#fff;color:#211A33;border-radius:20px;padding:6px 14px;font:600 13px Poppins,Arial,sans-serif;cursor:pointer}.m-tabs button.on{background:#211A33;color:#fff}
.m-sub-sim{margin:14px 0 8px;font:600 13px Poppins,Arial,sans-serif;color:#7a5200}
.m-rol{display:inline-flex;align-items:center;gap:7px;background:#fff;border:1.5px solid #d9cfbd;border-radius:22px;padding:7px 13px;font:500 13.5px Poppins,Arial,sans-serif;cursor:pointer}
.m-rol i{width:12px;height:12px;border-radius:50%;display:inline-block}.m-rol:hover{border-color:var(--azul);background:#fbf6ea}
.m-giro{display:flex;gap:8px;align-items:center}.m-giro input{flex:1}
.m-giro button{background:#fff;border:1.5px solid var(--azul);border-radius:18px;padding:6px 11px;font-size:13px;cursor:pointer;white-space:nowrap}
.m-peligro{margin-top:12px;background:#fff;border:1.5px solid #c0485a;color:#c0485a;border-radius:20px;padding:7px 14px;font-size:13px;cursor:pointer}
.m-acciones{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}
.m-msg{min-height:22px;font-size:14px;margin:10px 0 0}.m-msg.ok{color:#2e7d4a}.m-msg.err{color:#c0485a}
.m-gfase{background:#211A33;color:#fdf9f2;border-radius:12px;padding:9px 12px;font-size:13px;margin-bottom:8px}.m-gfase b{color:#F5C343}.m-gh{border-left:4px solid #C2607D;background:#fff6f8;border-radius:10px;padding:8px 10px;margin:7px 0;font-size:14px}.m-gh.p3{border-color:#E0A92E;background:#fff6d9}.m-gh.pos{border-color:#5aa469;background:#f0f8f1}.m-gh small{display:block;color:#5b5470;margin-top:3px}.m-gh .fr{font-style:italic;color:#211A33}.m-gpie{font-size:12px;color:#6b6480;margin-top:8px}.m-frase{background:#fdf6e4;border-left:4px solid var(--oro);border-radius:10px;padding:9px 12px;margin:8px 0;font-style:italic;font-size:15px}
.m-frases-t{font-size:14px;margin:0 0 6px}
.m-gal{position:absolute;left:8px;top:8px;bottom:8px;width:96px;overflow-y:auto;background:rgba(255,255,255,.9);border:1px solid var(--borde);border-radius:14px;padding:6px;display:flex;flex-direction:column;gap:6px;z-index:5}
.m-gal h4{margin:2px 0 0;font:600 11px Poppins,Arial,sans-serif;text-align:center;color:var(--mut)}
.m-gal button{background:#fff;border:2px solid transparent;border-radius:12px;padding:2px 2px 4px;cursor:pointer;font:500 11px Poppins,Arial,sans-serif;color:var(--azul);text-align:center}
.m-gal button:hover{border-color:var(--oro);background:#fffaf0}.m-gal button.on{border-color:var(--azul)}
.m-gal img{width:100%;display:block;border-radius:8px}
.m-leyenda{display:flex;flex-wrap:wrap;gap:6px 14px;font-size:12.5px;color:var(--mut);margin:6px 0 0}.m-leyenda i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:5px;vertical-align:-1px}
.m-fila-chk{display:flex;gap:8px;align-items:flex-start;font-weight:400;font-size:14px;margin:8px 0}.m-fila-chk input{margin-top:4px}
.m-tamtxt{font-weight:600;color:var(--rosa)}
@media(max-width:860px){
  /* Celular: la mesa arriba y los controles en una franja propia abajo, sin tapar la mesa */
  #m-canvas-wrap{height:calc(60vh + 168px)!important;min-height:480px!important}
  #m-canvas{top:0!important;bottom:auto!important;height:calc(100% - 168px)!important}
  .m-pad{display:flex!important;left:8px!important;right:8px!important;bottom:112px!important;width:auto!important;gap:6px!important;grid-template-columns:none!important;grid-template-rows:none!important}
  .m-pad button{flex:1;height:48px;order:3;font-size:20px}.m-pad small{display:none}
  .m-pad #p-des{order:1}.m-pad [data-d="-1,0"]{order:2}.m-pad [data-d="0,1"]{order:3}.m-pad [data-d="0,-1"]{order:4}.m-pad [data-d="1,0"]{order:5}.m-pad #p-reh{order:6}
  .m-ayuda{bottom:180px!important}
  .m-pad[hidden]{display:none!important}
  #m-aviso-con{font-size:13px!important;padding:7px 12px!important;max-width:90%!important;top:6px!important}
  .m-gal{top:auto;left:8px;right:8px;bottom:8px;width:auto;height:96px;flex-direction:row;overflow-x:auto;overflow-y:hidden}.m-gal button{min-width:64px}.m-gal h4{display:none}
  .m-editor{display:block;height:auto}
  .m-top{flex-wrap:wrap;padding:8px 12px}.m-top nav{flex-wrap:wrap;gap:6px 14px;font-size:13px;justify-content:flex-start}
  body.vista-ter .m-panel,body.vista-con .m-panel{border-left:0!important;border-top:4px solid #211A33}body.vista-con .m-panel{border-top-color:#C2607D}
  #m-canvas-wrap{flex:none}
  .m-panel{border-left:0;border-top:1px solid var(--borde)}
}

body.vista-con .m-editor{grid-template-columns:minmax(0,1fr) 300px}
#m-avisos{background:#fff3cf;border:2px solid #F5C343;border-radius:16px;animation:avpulso 2.2s ease-in-out infinite}
@keyframes avpulso{0%,100%{box-shadow:0 0 0 0 rgba(245,195,67,.55)}50%{box-shadow:0 0 0 9px rgba(245,195,67,0)}}
.av-it{display:flex;gap:10px;align-items:center;background:#fff;border-radius:12px;padding:8px;margin-top:8px}
.av-it img{width:52px;height:64px;object-fit:cover;object-position:top;border-radius:8px;background:#f6efe1}
.av-it .tx{flex:1;font-size:13.5px;line-height:1.35}.av-it .tx b{display:block;font-family:Poppins,Arial,sans-serif}
.av-it select{width:100%;margin-top:4px;padding:5px;border-radius:8px;border:1px solid var(--borde);font:inherit;font-size:13px}
.av-bt{display:flex;gap:6px;margin-top:6px}.av-bt button{flex:1;border-radius:999px;border:0;padding:7px 10px;font:600 12.5px Poppins,Arial,sans-serif;cursor:pointer}
.av-ok{background:#211A33;color:#F5C343}.av-no{background:#eee;color:#555}
.m-pad{position:absolute;right:10px;bottom:46px;z-index:6;display:grid;grid-template-columns:repeat(3,46px);grid-template-rows:repeat(3,46px);gap:4px;touch-action:none;user-select:none}.m-pad button{border:2px solid #F5C343;background:rgba(33,26,51,.82);color:#F5C343;border-radius:14px;font-size:18px;cursor:pointer;touch-action:none}.m-pad button:active{background:#F5C343;color:#211A33}.m-pad [data-d="0,1"]{grid-column:2;grid-row:1}.m-pad [data-d="-1,0"]{grid-column:1;grid-row:2}.m-pad [data-d="1,0"]{grid-column:3;grid-row:2}.m-pad [data-d="0,-1"]{grid-column:2;grid-row:3}.m-pad .p-h{grid-row:1;font-size:17px}#p-des{grid-column:1}#p-reh{grid-column:3}
#m-vista-con{position:absolute;top:52px;left:50%;transform:translateX(-50%);z-index:6;background:#211A33;color:#F5C343;border:2px solid #F5C343;border-radius:999px;padding:7px 14px;font:600 13px Poppins,Arial,sans-serif;display:flex;gap:10px;align-items:center;white-space:nowrap}#m-vista-con button{background:#F5C343;color:#211A33;border:0;border-radius:999px;padding:4px 10px;font:600 12px Poppins,Arial,sans-serif;cursor:pointer}
.m-vistas button:disabled{opacity:.4;cursor:default}.m-compartir{font-weight:600}
.m-pad small{grid-column:2;grid-row:2;align-self:center;justify-self:center;color:#F5C343;font:600 11px Poppins,Arial,sans-serif}
#m-aviso-flot{position:absolute;top:10px;left:50%;transform:translateX(-50%);z-index:6;background:#211A33;color:#F5C343;border:2px solid #F5C343;border-radius:999px;padding:9px 18px;font:600 14px Poppins,Arial,sans-serif;cursor:pointer;box-shadow:0 8px 26px rgba(0,0,0,.3);animation:avpulso 1.6s infinite}
.el-it{display:flex;justify-content:space-between;gap:8px;font-size:13.5px;padding:5px 0;border-bottom:1px solid var(--borde)}.el-it i{font-style:normal;color:var(--mut)}
.m-card .pen{background:#F5C343;color:#211A33;border-radius:999px;padding:3px 10px;font:700 12px Poppins,Arial,sans-serif;display:inline-block;margin-top:6px}
#m-aviso-con{position:absolute;top:10px;left:50%;transform:translateX(-50%);z-index:6;max-width:92%;text-align:center;background:#F5C343;color:#211A33;border-radius:18px;padding:10px 18px;font:600 14px Poppins,Arial,sans-serif;box-shadow:0 8px 26px rgba(0,0,0,.3);animation:avpulso 1.6s infinite}
.m-gal.llama button{animation:avpulso 1.6s infinite}
.cs-nueva{display:grid;grid-template-columns:1fr 1fr;gap:6px}.cs-nueva select,.cs-nueva input{padding:7px;border-radius:9px;border:1px solid var(--borde);font:inherit;font-size:13px;min-width:0}.cs-nueva button{grid-column:1/3;border-radius:999px;border:0;padding:8px;font:600 13px Poppins,Arial,sans-serif;cursor:pointer}
.cs-it{display:flex;align-items:center;gap:8px;background:#fff;border-radius:12px;padding:7px 9px;margin-top:6px;font-size:13.5px}.cs-it .n{background:#211A33;color:#F5C343;border-radius:50%;min-width:26px;height:26px;display:flex;align-items:center;justify-content:center;font:700 13px Poppins,Arial,sans-serif}
.cs-it .t{flex:1;line-height:1.25}.cs-it .t i{display:block;font-style:normal;color:var(--mut);font-size:12px}.cs-it button{border-radius:999px;border:0;padding:6px 10px;font:600 12px Poppins,Arial,sans-serif;cursor:pointer;background:#eee}.cs-it button.go{background:#211A33;color:#F5C343}.cs-it.aut{outline:2px solid #F5C343}
#m-sala{position:fixed;inset:0;z-index:100;background:radial-gradient(circle at 50% 30%,#1a1426,#000 72%);display:flex;align-items:center;justify-content:center;padding:24px;text-align:center;color:#fff}
#m-sala[hidden]{display:none}.sl-caja{max-width:420px;display:flex;flex-direction:column;align-items:center;gap:14px}.sl-caja h1{font:600 26px Poppins,Arial,sans-serif;margin:0;color:#F5C343}.sl-caja p{margin:0;font-size:16px;line-height:1.5;color:#e7e1f7}.sl-caja small{color:#b9b0e0;margin-top:14px}
.sl-aro{width:110px;height:110px;border-radius:50%;border:3px solid #F5C343;display:flex;align-items:center;justify-content:center;font-size:44px;animation:slpulso 2.4s ease-in-out infinite}
@keyframes slpulso{0%,100%{box-shadow:0 0 0 0 rgba(245,195,67,.5)}50%{box-shadow:0 0 0 26px rgba(245,195,67,0)}}
#m-presencia{position:absolute;top:10px;right:12px;z-index:5;background:rgba(33,26,51,.88);color:#fff;border-radius:999px;padding:7px 14px;font:600 13px Poppins,Arial,sans-serif;display:flex;gap:8px;align-items:center}
#m-presencia[hidden],#m-admision[hidden]{display:none}.pt{width:10px;height:10px;border-radius:50%;background:#9a96a8}.pt.on{background:#3ec96f;box-shadow:0 0 0 4px rgba(62,201,111,.3)}.pt.es{background:#F5C343;animation:avpulso 1.4s infinite}
#m-presencia button{border:0;background:#fff2;color:#fff;border-radius:999px;padding:3px 9px;font:600 11.5px Poppins,Arial,sans-serif;cursor:pointer}
#m-admision{position:absolute;top:56px;right:12px;z-index:7;width:min(310px,88%);background:#fff;color:#211A33;border-radius:18px;padding:14px 16px;box-shadow:0 14px 40px rgba(0,0,0,.35);border:2px solid #F5C343}
#m-admision b{font:600 15px Poppins,Arial,sans-serif;display:block}#m-admision p{margin:4px 0 10px;font-size:13.5px}#m-admision .av-bt button{padding:9px}
</style>
</head><body class="mesa-<?= $modo ?> <?= $esTerapeuta ? 'vista-ter' : 'vista-con' ?>">
<header class="m-top"><a class="m-marca" href="<?= $esTerapeuta ? '/portal-terapeuta.php' : '/membresia.php' ?>"><img src="/assets/img/logo.png" alt=""><span>Aprender a Vivir Contigo<small>Mesa sistémica 3D</small></span></a>
  <nav><span class="m-rol-tag" id="m-rol-tag"><?= $esTerapeuta ? 'Vista del terapeuta' : 'Tu mesa' ?></span><?php if ($modo === 'editor' && $esTerapeuta): ?><button type="button" class="m-previa" id="m-previa">Ver como consultante</button><?php endif; ?><?php if ($modo === 'editor'): ?><a href="/mesa-sistemica.php">← Mis mesas</a><?php endif; ?><a href="<?= $esTerapeuta ? '/portal-terapeuta.php' : '/membresia.php' ?>">Volver</a><a href="/salir.php">Cerrar sesión</a></nav></header>
<div id="m-sala" hidden><div class="sl-caja"><div class="sl-aro"><span>🪑</span></div><h1 id="sl-t">Sala de espera</h1><p id="sl-p">Tu terapeuta recibió tu solicitud y te admitirá a la mesa en un momento.</p><a class="m-btn" id="sl-meet" href="#" target="_blank" rel="noopener" hidden>Unirme a la videollamada</a><button type="button" class="m-btn m-sec" id="sl-reint" hidden>Volver a pedir entrada</button><a href="/salir.php" style="color:#b9b0e0;font-size:13px">Cerrar sesión</a><small>Aprender a Vivir Contigo · Mesa sistémica 3D</small></div></div>
<script>window.MESA = <?= $cfg ?>;</script>
<?php if ($modo === 'lista'): ?>
<main class="m-lista">
<?php if ($esTerapeuta): ?>
  <div class="m-hero m-hero-ter"><h1>Mesas de mis consultantes</h1>
    <p>Panel del terapeuta: abre la mesa de cualquier consultante, trabájala en sesión (por Meet) y usa el modo a ciegas, tus notas privadas y el diagrama de órdenes y lealtades.</p>
    <a class="m-btn" href="/mesa-sistemica.php?id=0">+ Mesa nueva</a> <a class="m-btn m-btn-sec" href="/portal-terapeuta.php">Invitar a un consultante</a></div>
<?php else: ?>
  <div class="m-hero"><h1>Tu mesa sistémica en 3D</h1>
    <p>Un espacio para ver tu familia desde afuera: elige personajes, colócalos, gíralos hacia donde miran y juega con el tamaño. Tu terapeuta puede abrir tu mesa y trabajarla contigo en sesión.</p>
    </div>
<?php endif; ?>
  <div id="m-tabs" class="m-tabs" hidden></div>
  <div id="m-grid" class="m-grid"><p class="m-mut">Cargando…</p></div>
  <p class="m-aviso">Este ejercicio es complementario: no es un tratamiento psicológico ni sustituye un acompañamiento profesional.</p>
</main>
<?php else: ?>
<div id="m-modal" class="m-modal" hidden><div class="m-modal-caja" role="dialog" aria-modal="true" aria-labelledby="m-modal-t"><h3 id="m-modal-t"></h3><p id="m-modal-p"></p><div id="m-modal-b" class="m-modal-b"></div></div></div>
<main class="m-editor">
  <section class="m-escena"><div id="m-canvas-wrap"><canvas id="m-canvas"></canvas><div id="m-burbuja" hidden></div><button type="button" id="m-full" aria-label="Pantalla completa" title="Pantalla completa">⛶</button><button type="button" id="m-aviso-flot" class="solo-ter" hidden></button><div id="m-aviso-con" class="solo-con" hidden></div><div id="m-presencia" class="solo-ter" hidden></div><div id="m-admision" class="solo-ter" hidden></div><div id="m-pad" class="m-pad" hidden aria-label="Mover la figura seleccionada"><button type="button" id="p-des" class="p-h" aria-label="Deshacer">↶</button><button type="button" data-d="0,1" aria-label="Adelante">▲</button><button type="button" id="p-reh" class="p-h" aria-label="Rehacer">↷</button><button type="button" data-d="-1,0" aria-label="Izquierda">◀</button><button type="button" data-d="1,0" aria-label="Derecha">▶</button><button type="button" data-d="0,-1" aria-label="Atrás">▼</button><small>Mover</small></div><div id="m-vista-con" class="solo-con" hidden><span>📡 Tu terapeuta te muestra su vista</span><button type="button" id="m-vista-off">Ver a mi manera</button></div><div id="m-gal" class="m-gal" aria-label="Personajes"><h4>Personajes</h4></div><div id="m-ayuda" class="m-ayuda"><span class="solo-ter">Toca una figura para moverla. Arrastra el piso para girar la vista; con dos dedos o la rueda acercas y alejas.</span><span class="solo-con">La mesa está fija: toca una figura y arrástrala con el dedo (o usa las flechas de abajo). Para girar o acercar la vista toca «🔓 Girar vista».</span></div></div>
    <div class="m-vistas"><button type="button" id="v-arriba">Vista desde arriba</button><button type="button" id="v-frente">Vista de frente</button><label class="solo-vivo solo-ter"><input type="checkbox" id="v-vivo" checked> En vivo <small id="m-vivo-txt" class="m-mut">Cambios compartidos al instante</small></label><button type="button" id="v-fijar" class="solo-con">🔒 Mesa fija</button><button type="button" id="v-inicial">Vista inicial</button><button type="button" id="v-acercar">Acercar a las figuras</button><button type="button" id="v-deshacer" title="Deshacer el último movimiento (Ctrl+Z)" disabled>↶ Deshacer</button><button type="button" id="v-rehacer" title="Rehacer (Ctrl+Y)" disabled>↷ Rehacer</button><label class="solo-ter m-compartir"><input type="checkbox" id="v-compartir"> 📡 Compartir mi vista con el consultante</label><label class="solo-ter"><input type="checkbox" id="v-miradas" checked> Mostrar miradas</label><label class="solo-ter"><input type="checkbox" id="v-nombres" checked> Nombres</label><label class="solo-ter"><input type="checkbox" id="v-galeria" checked> Personajes</label><label class="solo-ter"><input type="checkbox" id="v-simples"> Figuras simples</label></div>
    <div class="m-leyenda" style="padding:0 14px 8px;background:#fff"><span><i style="background:#F5C343"></i>Adelante</span><span><i style="background:#5b7fb5"></i>Atrás</span><span><i style="background:#C2607D"></i>Derecha</span><span><i style="background:#5aa469"></i>Izquierda</span></div></section>
  <aside class="m-panel">
    <div id="m-cerrada-aviso" class="m-cerrada" hidden><b>🔒 Mesa cerrada</b><span>Quedó guardada para revisarla cuando quieras.<span class="solo-con"> Solo tu terapeuta puede cambiarla.</span></span><button type="button" class="m-btn m-sec solo-ter" id="m-reabrir">Reabrir mesa</button></div>
    <div class="m-bloque solo-ter" id="m-casillas"><h2>Representantes por números</h2>
      <p class="m-mut">Crea una casilla por cada persona de la constelación. Al crearla, el consultante recibe el aviso para elegir su personaje y ubicarlo en la mesa.</p>
      <div class="cs-nueva"><select id="cs-rol" aria-label="Rol"></select><input id="cs-nombre" autocomplete="off" maxlength="40" placeholder="Nombre (opcional)" aria-label="Nombre"><button type="button" class="av-ok" id="cs-add">+ Casilla</button></div>
      <button type="button" class="av-no" id="cs-yo" style="width:100%;margin-top:6px">＋ Figura del consultante (aparece afuera, a un lado de la mesa)</button>
      <div id="cs-lista"></div></div>
    <div class="m-bloque solo-ter" id="m-avisos" hidden><h2>🔔 El consultante eligió figuras</h2><p class="m-mut">Agrégalas a la mesa con el rol que corresponda.</p><div id="m-avisos-lista"></div></div>
    <div class="m-bloque"><label for="m-titulo">Título de la mesa</label><input id="m-titulo" autocomplete="off" maxlength="150" placeholder="Ej.: Mi familia de origen">
      <label for="m-tema" class="solo-ter">Tema</label><select id="m-tema" class="solo-ter"></select>
      <div id="m-fila-cons" class="solo-ter"><label for="m-cons">Consultante</label><input id="m-cons" autocomplete="off" maxlength="80" placeholder="Nombre de la persona"></div>
      <div id="m-fila-ter" class="solo-ter">
        <label for="m-email">Correo del consultante</label><input id="m-email" type="email" autocomplete="off" maxlength="120" placeholder="Para que la mesa le aparezca en su cuenta">
        <label class="m-fila-chk"><input type="checkbox" id="m-ciego"><span><b>Representantes a ciegas.</b> El consultante no ve los roles: solo «Representante 1, 2…» y elige qué personaje representa a cada uno.</span></label>
        <label class="m-fila-chk" id="m-fila-rev"><input type="checkbox" id="m-revelado"><span>Revelar los roles al consultante</span></label></div>
      <label class="m-fila-chk solo-ter"><input type="checkbox" id="m-sala-on"><span><b>Sala de espera.</b> El consultante debe esperar a que lo admitas antes de ver la mesa.</span></label>
      <div id="m-ficha" class="m-mut solo-ter" hidden style="background:#fff6d9;border-radius:12px;padding:10px 12px;margin-top:8px"></div>
      <p class="m-mut solo-ter" id="m-dueno"></p></div>
    <div class="m-bloque solo-ter" id="m-b-roles"><h2>1. Agrega figuras</h2><div id="m-roles" class="m-roles"></div><h3 class="m-sub-sim">✦ Símbolos del sistema · solo tú los ves</h3><div id="m-simbolos" class="m-roles"></div></div>
    <p class="m-mut" id="m-ciego-aviso" hidden>Cada representante lleva un rol que solo conoce tu terapeuta. Toca una figura y elige en «Personajes» cuál lo representa; si quieres, puedes cambiarlo después. Muévela arrastrándola o con las flechas.</p>
    <div class="m-bloque" id="m-sel"><h2>2. Figura seleccionada</h2><p class="m-mut" id="m-sel-vacio">Toca una figura en el espacio para editarla.</p>
      <div id="m-sel-form" hidden>
        <div id="m-fila-nombre"><label for="m-nombre">Nombre</label><input id="m-nombre" autocomplete="off" maxlength="40"></div>
        <div id="m-fila-desc"><label for="m-desc">Descripción <span class="m-mut">(emoción, sentimiento, actitud o acción)</span></label><textarea id="m-desc" rows="2" maxlength="200" placeholder="Ej.: siente miedo; da la espalda; quiere protegerme…"></textarea><div id="m-desc-chips" class="m-chips"></div></div>
        <label for="g-tam" class="solo-ter">Tamaño: <span class="m-tamtxt" id="m-tam-txt">mediano</span></label><input class="solo-ter" type="range" id="g-tam" min="50" max="180" step="5" value="100" aria-label="Tamaño de la figura">
        <button type="button" class="m-giro-btn solo-ter" id="g-igualar" style="margin:4px 0 8px;border:1.5px solid var(--azul);background:#fff;border-radius:18px;padding:6px 12px;font:500 13px Poppins,Arial,sans-serif;cursor:pointer">Igualar el tamaño de todas las figuras</button>
        <label class="m-fila-chk solo-ter"><input type="checkbox" id="g-acostado"><span>Acostado/a (en el suelo)</span></label>
        <p class="m-mut solo-ter">Aspecto: toca un personaje en la columna de la izquierda.</p>
        <p class="m-mut solo-con">Para cambiar tu personaje, toca otro en la columna de la izquierda. Para moverlo, arrástralo o usa las flechas sobre la mesa.</p>
        <label class="solo-ter">Hacia dónde mira</label><div class="m-giro solo-ter"><button type="button" id="g-izq" aria-label="Girar a la izquierda">↺ 15°</button><input type="range" id="g-rot" min="0" max="359" aria-label="Orientación"><button type="button" id="g-der" aria-label="Girar a la derecha">↻ 15°</button></div>
        <label for="g-mirar" class="solo-ter">Mirar hacia…</label><select id="g-mirar" class="solo-ter"></select>
        <p class="m-mut solo-ter" id="m-dist"></p>
        <button type="button" class="m-peligro" id="m-quitar">Quitar esta figura <small>(Supr)</small></button></div></div>
    <div class="m-bloque solo-ter" id="m-guia"><h2>🧭 Guía sistémica <span class="m-mut" style="font-weight:400;font-size:13px">(solo tú)</span></h2><div id="m-guia-c"><p class="m-mut">Coloca figuras y anota lo que sienten: aquí verás pistas breves para identificar el conflicto.</p></div></div>
    <div class="m-bloque"><h2>3. Frases para decir</h2><div id="m-frases"><p class="m-mut">Selecciona una figura. Si está mirando a otra, verás frases que le puede decir.</p></div></div>
    <div class="m-bloque" id="m-video"><h3>Videollamada</h3>
      <div id="m-fila-meet" class="solo-ter"><p class="m-mut">Crea la reunión en Google Meet, copia el enlace y pégalo aquí. Quien abra esta mesa verá el botón para unirse.</p>
        <a class="m-btn" href="https://meet.google.com/new" target="_blank" rel="noopener" id="m-meet-nueva">Crear reunión en Meet</a>
        <label for="m-meet">Enlace de la reunión</label><input id="m-meet" autocomplete="off" maxlength="200" placeholder="https://meet.google.com/abc-defg-hij"></div>
      <a class="m-btn m-btn-pri" id="m-meet-unir" href="#" target="_blank" rel="noopener" hidden>Unirme a la videollamada</a>
      <p class="m-mut">Usa Meet para la voz y el video, y mantén esta mesa abierta en tu dispositivo: los cambios se ven al instante en ambas pantallas.</p></div>
    <div class="m-bloque solo-ter"><label for="m-notas-ter">Notas privadas del terapeuta</label><textarea id="m-notas-ter" rows="4" maxlength="4000" placeholder="Solo tú las ves. El consultante no tiene acceso a este espacio."></textarea></div>
    <div class="m-bloque solo-con m-guia"><b>Cómo usar tu mesa</b><ol><li>Tu terapeuta te avisará cuando puedas elegir el personaje de cada representante.</li><li>Elígelo a la izquierda y aparecerá en la mesa.</li><li>Luego arrástralo (o usa las flechas) al lugar donde lo sientes. Si quieres, puedes cambiarle el personaje tocando otro.</li><li>Tu mesa se guarda sola: tu terapeuta la ve en vivo.</li></ol></div>
    <div class="m-bloque solo-con" id="m-elec"><h2>Mis representantes</h2><p class="m-mut" id="cs-vacio">Tu terapeuta irá creando tus representantes uno por uno. Te avisaremos aquí cuando sea el momento de elegir un personaje.</p><div id="m-elec-lista"></div></div></div>
    <div class="m-bloque"><label for="m-notas">Notas de la mesa</label><textarea id="m-notas" rows="3" maxlength="2000" placeholder="Lo que sentiste o notaste al ver la mesa"></textarea></div>
    <div class="m-acciones"><button type="button" class="m-btn solo-ter" id="m-guardar">Guardar mesa</button><button type="button" class="m-btn m-sec" id="m-imagen">Descargar imagen</button><button type="button" class="m-btn m-sec" id="m-informe" hidden>📄 Informe y frases sanadoras</button><button type="button" class="m-btn m-sec solo-ter" id="m-diagrama">Descargar diagrama</button><button type="button" class="m-btn m-sec solo-ter" id="m-cerrar">✔ Cerrar mesa</button><button type="button" class="m-btn m-sec solo-ter" id="m-nueva">＋ Nueva mesa</button><button type="button" class="m-btn m-sec solo-ter" id="m-borrar" hidden>Borrar mesa</button></div>
    <p id="m-msg" class="m-msg" role="status"></p>
    <p class="m-aviso">Ejercicio complementario. Las frases son apoyo para reflexionar y no sustituyen un acompañamiento terapéutico.</p>
  </aside>
</main>
<script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/OrbitControls.js"></script>
<?php endif; ?>
<script>
// Aprender a Vivir Contigo — Mesa sistémica 3D (editor y lista). Usa three.js (assets/js/vendor).
(function () {
  'use strict';
  var CFG = window.MESA || {};
  var TEMAS = CFG.temas || {};

  function api(accion, opciones, qs) {
    opciones = opciones || {};
    var init = { credentials: 'same-origin', headers: { 'X-CSRF': CFG.csrf } };
    if (opciones.cuerpo) { init.method = 'POST'; init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opciones.cuerpo); }
    return fetch('/mesa-sistemica.php?api=' + accion + (qs || ''), init).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error(j.error || 'No se pudo completar la acción.'); return j; });
    });
  }
  function el(tag, cls, txt) { var e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }
  function fechaCorta(s) { var d = new Date((s || '').replace(' ', 'T')); return isNaN(d) ? '' : d.toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' }); }

  /* ================= LISTA ================= */
  if (document.body.classList.contains('mesa-lista')) {
    var grid = document.getElementById('m-grid');
    api('lista').then(function (j) {
      grid.textContent = '';
      if (!j.mesas.length) { grid.appendChild(el('p', 'm-mut', CFG.esTerapeuta ? 'Aún no tienes mesas. Crea la primera con el botón de arriba.' : 'Tu terapeuta te enviará la invitación a tu mesa. Cuando la recibas, aparecerá aquí.')); return; }
      var nCer = j.mesas.filter(function (m) { return m.cerrada_en; }).length, filtro = 'abiertas', tabs = document.getElementById('m-tabs');
      function pintarLista() {
        grid.textContent = '';
        if (nCer) { tabs.hidden = false; tabs.textContent = ''; [['abiertas', 'Abiertas (' + (j.mesas.length - nCer) + ')'], ['cerradas', 'Cerradas (' + nCer + ')'], ['todas', 'Todas (' + j.mesas.length + ')']].forEach(function (t) { var b = el('button', t[0] === filtro ? 'on' : '', t[1]); b.type = 'button'; b.addEventListener('click', function () { filtro = t[0]; pintarLista(); }); tabs.appendChild(b); }); }
        var vis = j.mesas.filter(function (m) { return filtro === 'todas' || (filtro === 'cerradas') === !!m.cerrada_en; });
        if (!vis.length) grid.appendChild(el('p', 'm-mut', filtro === 'cerradas' ? 'No hay mesas cerradas.' : 'No hay mesas abiertas. Las cerradas están en la pestaña «Cerradas».'));
        vis.forEach(pintarMesa);
      }
      function pintarMesa(m) {
        var a = el('a', 'm-card'); a.href = '/mesa-sistemica.php?id=' + m.id;
        var th = el('div', 'th'); if (m.miniatura) th.style.backgroundImage = 'url("' + m.miniatura + '")'; else th.textContent = 'Sin vista previa';
        var inn = el('div', 'in'); inn.appendChild(el('b', '', m.titulo));
        inn.appendChild(el('span', '', (TEMAS[m.tema] || 'Otro tema') + ' · ' + fechaCorta(m.actualizado_en)));
        if (CFG.esTerapeuta && m.dueno) inn.appendChild(el('span', '', 'De: ' + m.dueno));
        if (m.nueva) inn.appendChild(el('span', 'pen', '🆕 Mesa nueva'));
        if (m.pendientes) inn.appendChild(el('span', 'pen', '🔔 ' + m.pendientes + (m.pendientes === 1 ? ' figura por agregar' : ' figuras por agregar')));
        if (m.cerrada_en) inn.appendChild(el('span', 'cer', '🔒 Cerrada · ' + fechaCorta(m.cerrada_en)));
        a.appendChild(th); a.appendChild(inn); grid.appendChild(a);
      }
      pintarLista();
    }).catch(function (e) { grid.textContent = ''; grid.appendChild(el('p', 'm-mut', e.message)); });
    return;
  }

  /* ================= EDITOR ================= */
  var ROLES = {
    yo:       { et: 'Yo',               color: 0xF5C343, g: '' },
    padre:    { et: 'Padre',            color: 0x3b6ea5, g: 'm' },
    madre:    { et: 'Madre',            color: 0xd86a8d, g: 'f' },
    hermano:  { et: 'Hermano',          color: 0x5aa6a0, g: 'm' },
    hermana:  { et: 'Hermana',          color: 0x4f9a9a, g: 'f' },
    pareja:   { et: 'Pareja',           color: 0x8a6bbd, g: '' },
    hijo:     { et: 'Hijo',             color: 0x7bbd8f, g: 'm' },
    hija:     { et: 'Hija',             color: 0x6fb585, g: 'f' },
    abuelo:   { et: 'Abuelo',           color: 0x6f7f95, g: 'm' },
    abuela:   { et: 'Abuela',           color: 0xb98aa0, g: 'f' },
    tio:      { et: 'Tío',              color: 0xc79a5b, g: 'm' },
    tia:      { et: 'Tía',              color: 0xcfa36a, g: 'f' },
    adulto:   { et: 'Adulto',           color: 0x7d7a8c, g: '' },
    nino:     { et: 'Niño/a',           color: 0xf0914a, g: '' },
    fallecido:{ et: 'Fallecido/a',      color: 0x9a94a6, g: '', opaca: 0.55 },
    excluido: { et: 'Excluido/ausente', color: 0xd9d4e0, g: '', opaca: 0.5 },
    aborto:   { et: 'Aborto / no nacido', color: 0xcbb8e8, g: '', opaca: 0.7 },
    culpa:    { et: 'Culpa',            color: 0x3a3640, g: '', roca: true },
    sintoma:  { et: 'Tema o síntoma',   color: 0x8c2f39, g: '', cubo: true },
    otro:     { et: 'Otro',             color: 0x777777, g: '' },
    // Símbolos del sistema (solo el terapeuta los ve): no son personas, son energías o temas que se ponen en la mesa
    salud:     { et: 'Salud',              color: 0x3fb37f, g: '', sim: 'salud',     emo: '✚' },
    enfermedad:{ et: 'Enfermedad',         color: 0x6b5b73, g: '', sim: 'enfermedad',emo: '☣' },
    dinero:    { et: 'Dinero',             color: 0xE0A92E, g: '', sim: 'dinero',    emo: '$' },
    conflicto: { et: 'Conflicto de pareja',color: 0xc2453d, g: '', sim: 'conflicto', emo: '⚡' },
    lealtad:   { et: 'Lealtad familiar',   color: 0xa8743c, g: '', sim: 'lealtad',   emo: '∞' },
    ancestro:  { et: 'Ancestro excluido',  color: 0xcfc6e6, g: '', sim: 'ancestro',  emo: '☽', opaca: 0.6 }
  };
  // Personajes (aspectos). alto = escala del cuerpo; hs = tamaño de la cabeza (más grande = más tierno)
  var PERS = {
    hombre:  { et: 'Hombre',  g: 'm', alto: 1.0,  hs: 1.12, piel: 0xf0c9a4, pelo: 0x3a2a22, pe: 'corto', ropa: 0x3f7d5a, pant: 0x2b3a55, lentes: true },
    mujer:   { et: 'Mujer',   g: 'f', alto: 0.94, hs: 1.12, piel: 0xf3cfb0, pelo: 0xd9a441, pe: 'largo', ropa: 0xe0788f, falda: true },
    abuelo:  { et: 'Abuelo',  g: 'm', alto: 0.93, hs: 1.12, piel: 0xe9c2a0, pelo: 0xcfcfd6, pe: 'calvo', ropa: 0x6f7f95, pant: 0x4a4a55, bigote: true },
    abuela:  { et: 'Abuela',  g: 'f', alto: 0.88, hs: 1.12, piel: 0xe9c2a0, pelo: 0xd5d5dc, pe: 'mono',  ropa: 0xb98aa0, falda: true },
    joven_m: { et: 'Joven',   g: 'm', alto: 0.86, hs: 1.2,  piel: 0xe8bf9a, pelo: 0x5a3a28, pe: 'corto', ropa: 0x5aa6a0, pant: 0x3b4660 },
    joven_f: { et: 'Joven',   g: 'f', alto: 0.84, hs: 1.2,  piel: 0xf1cbb0, pelo: 0x20202a, pe: 'largo', ropa: 0x8a6bbd, pant: 0x3b3b55 },
    nino:    { et: 'Niño',    g: 'm', alto: 0.62, hs: 1.4,  piel: 0xf0c9a4, pelo: 0x7a4a2a, pe: 'corto', ropa: 0xf0914a, pant: 0x4a5a7a },
    nina:    { et: 'Niña',    g: 'f', alto: 0.6,  hs: 1.4,  piel: 0xe8bf9a, pelo: 0x20202a, pe: 'largo', ropa: 0xe58aa8, falda: true },
    bebe:    { et: 'Bebé',    g: '',  alto: 0.34, hs: 1.7,  piel: 0xf6dcc8, pelo: 0xe8c9a0, pe: 'calvo', ropa: 0xf3ecff, pant: 0xf3ecff },
    neutro:  { et: 'Neutro',  g: '',  alto: 0.95, hs: 1.12, piel: 0xe8d5c0, pelo: 0x8a8594, pe: 'calvo', ropa: 0xb7b2c2, pant: 0x8f8aa0 }
  };
  // Todas las figuras miden lo mismo (cuerpo y cabeza), sea cual sea el personaje
  Object.keys(PERS).forEach(function (k) { PERS[k].alto = 1; PERS[k].hs = 1.12; });
  var ASP_ORDEN = ['hombre', 'mujer', 'abuelo', 'abuela', 'joven_m', 'joven_f', 'nino', 'nina', 'bebe', 'neutro'];
  var ASP_DEF = { yo: 'neutro', padre: 'hombre', madre: 'mujer', hermano: 'joven_m', hermana: 'joven_f', pareja: 'neutro', hijo: 'nino', hija: 'nina',
    abuelo: 'abuelo', abuela: 'abuela', tio: 'hombre', tia: 'mujer', adulto: 'neutro', nino: 'nino', fallecido: 'neutro', excluido: 'neutro', aborto: 'bebe', otro: 'neutro' };
  function aspectoDe(f) { return PERS[f.aspecto] ? f.aspecto : (ASP_DEF[f.rol] || 'neutro'); }
  function look(f) { var p = {}, b = PERS[aspectoDe(f)]; for (var k in b) p[k] = b[k]; if (f.rol === 'yo') p.ropa = 0xF5C343; return p; }
  function genero(f) { var g = ROLES[f.rol].g; if (g) return g; return (PERS[aspectoDe(f)] || {}).g || ''; }
  var FRASES = {
    padre: ['Querido papá, te veo.', 'Tú eres grande y yo soy pequeño/a. Te honro como mi papá.', 'Gracias por la vida: la tomo, con todo lo que costó.', 'Lo que es tuyo lo dejo contigo, con amor. Yo hago lo mío.'],
    madre: ['Querida mamá, te veo.', 'Tú eres grande y yo soy pequeño/a. Te honro como mi mamá.', 'Gracias por la vida: la tomo, con todo lo que costó.', 'Te tomo como mi mamá y tomo mi vida de ti.'],
    hermano: ['Tú eres mi hermano/a y yo soy tu hermano/a. Te veo.', 'Tú llegaste antes o después que yo, y cada uno tiene su lugar. Yo tomo el mío.', 'Tienes un lugar en mi corazón.'],
    pareja: ['Te veo y te tomo como eres.', 'Lo que me das lo tomo; lo que nos pasó lo pongo en su lugar.', 'Tú eres mi pareja, no mi mamá ni mi papá, y yo no soy el tuyo.'],
    hijo: ['Tú eres mi hijo/a y yo soy tu mamá/papá. Te veo.', 'Tienes un lugar en mi corazón. Lo mío lo cargo yo; tú puedes ser pequeño/a.', 'Te dejo ir a tu camino, con amor.'],
    abuelo: ['Te veo: eres parte de mi historia.', 'Lo que viviste lo honro. Yo tomo mi lugar.', 'Gracias por lo que me llegó a través de ti.'],
    abuela: ['Te veo: eres parte de mi historia.', 'Lo que viviste lo honro. Yo tomo mi lugar.', 'Gracias por lo que me llegó a través de ti.'],
    tio: ['Te veo y te doy un lugar.', 'Lo que te pasó es tuyo; yo lo miro con respeto.'],
    fallecido: ['Te veo. Tú ya no estás y yo sigo aquí.', 'Tienes un lugar en mi corazón.', 'Honro tu destino. Yo me quedo con la vida y la cuido en tu honor.', 'Descansa en paz.'],
    excluido: ['Te veo. Perteneces a esta familia.', 'Aquí tienes un lugar y lo que se dijo de ti ya no te deja afuera.', 'Eres parte de mi corazón y de este sistema.'],
    sintoma: ['Te veo y te reconozco. ¿A quién me recuerdas?', '¿Qué viniste a mostrarme? Estoy escuchando.', 'Gracias por avisarme. Voy a mirar lo que me dices.'],
    yo: ['Te veo: tú también tienes tu lugar.', 'Aquí estás. Te miro.'],
    aborto: ['Te veo. Eres mi hermano/a y tienes un lugar en mi corazón.', 'Tú eres el primero/la primera, yo vengo después. Te honro.', 'Lo que pasó fue de los grandes. Tú no estás solo/a.', 'Descansa. Yo me quedo con la vida.'],
    culpa: ['Te veo. ¿De quién eres?', 'Lo que no es mío lo devuelvo con respeto.', 'Yo no cargo con lo que no me corresponde. Cada uno lleva lo suyo.', 'Pongo esta carga en su lugar y me quedo con lo que sí es mío.'],
    adulto: ['Tú eres grande y yo soy pequeño/a. Te veo.', 'Lo que es tuyo lo dejo contigo.'],
    nino: ['Tú eres pequeño/a. Yo me ocupo de lo mío; tú puedes ser niño/a.', 'Te veo y tienes un lugar.'],
    hermana: ['Tú eres mi hermana y yo soy tu hermano/a. Te veo.', 'Cada uno tiene su lugar. Yo tomo el mío.', 'Tienes un lugar en mi corazón.'],
    hija: ['Tú eres mi hija. Te veo y tienes un lugar en mi corazón.', 'Lo mío lo cargo yo; tú puedes ser pequeña.', 'Te dejo ir a tu camino, con amor.'],
    tia: ['Te veo y te doy un lugar.', 'Lo que te pasó es tuyo; yo lo miro con respeto.'],
    otro: ['Te veo.', 'Tienes un lugar en este sistema.']
  };
  var PROPIAS = {
    yo: ['Ocupo mi lugar.', 'Soy pequeño/a frente a lo que viene de atrás, y eso está bien.', 'Tomo la vida tal como me llegó.'],
    _: ['Aquí estoy. Esto es lo que siento: …', 'Miro a quién tengo delante y le digo lo que no he dicho.']
  };

  var state = { id: CFG.id || 0, figuras: [], sel: null, sig: 1, sucio: false, miradas: true, nombres: true, simples: false, ciego: false, revelado: false, previa: false, version: '', vivo: true };
  var objs = {}; // id -> {grupo, sprite, anillo, mirada}
  var $ = function (id) { return document.getElementById(id); };

  // ---------- escena ----------
  var wrap = $('m-canvas-wrap'), canvas = $('m-canvas');
  var renderer, scene, camera, controls, raycaster = new THREE.Raycaster(), plano = new THREE.Plane(new THREE.Vector3(0, 1, 0), 0);
  var figGrupo = new THREE.Group();
  var objetivoCam = null, objetivoTar = null, escena = null;

  function iniciarEscena() {
    renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, preserveDrawingBuffer: true });
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    renderer.shadowMap.enabled = true;
    scene = new THREE.Scene();
    // Espacio negro con polvo de estrellas doradas
    var cs = document.createElement('canvas'); cs.width = 1024; cs.height = 1024; var gs = cs.getContext('2d');
    gs.fillStyle = '#000'; gs.fillRect(0, 0, 1024, 1024);
    for (var ei = 0; ei < 150; ei++) { var er = Math.random() < 0.12 ? 2.4 : (Math.random() < 0.4 ? 1.6 : 1); gs.fillStyle = 'rgba(' + (200 + Math.random() * 40 | 0) + ',' + (160 + Math.random() * 40 | 0) + ',70,' + (0.35 + Math.random() * 0.55) + ')'; gs.beginPath(); gs.arc(Math.random() * 1024, Math.random() * 1024, er, 0, 6.283); gs.fill(); }
    scene.background = new THREE.CanvasTexture(cs); scene.fog = new THREE.Fog(0x000000, 50, 130);
    camera = new THREE.PerspectiveCamera(45, 1, 0.1, 220); camera.position.set(0, 8.5, 13);
    scene.add(new THREE.HemisphereLight(0xfff1d6, 0x2b2540, 0.85));
    var sol = new THREE.DirectionalLight(0xfff1d8, 0.7); sol.position.set(6, 12, 7); sol.castShadow = true;
    sol.shadow.mapSize.set(2048, 2048); sol.shadow.radius = 4; var sc = sol.shadow.camera; sc.left = -17; sc.right = 17; sc.top = 17; sc.bottom = -17; scene.add(sol);
    var relleno = new THREE.DirectionalLight(0xdbe6ff, 0.35); relleno.position.set(-7, 5, -6); scene.add(relleno);
    var L = 11.5; // la mesa es un cuadrado de 23 x 23
    // Tierra / pasto suave alrededor, con anillos de energía
    var suelo = new THREE.Mesh(new THREE.CircleGeometry(110, 64), new THREE.MeshStandardMaterial({ color: 0x050407, roughness: 1 }));
    suelo.rotation.x = -Math.PI / 2; suelo.position.y = -0.32; suelo.receiveShadow = true; scene.add(suelo);
    [21, 30, 42, 56].forEach(function (r, k) { var an = new THREE.Mesh(new THREE.RingGeometry(r, r + 0.12, 96), new THREE.MeshBasicMaterial({ color: 0xd9a93a, transparent: true, opacity: 0.45 - k * 0.09, side: THREE.DoubleSide }));
      an.rotation.x = -Math.PI / 2; an.position.y = -0.3; scene.add(an); });
    // Base de madera y tapete de lino con mandala
    var base = new THREE.Mesh(new THREE.BoxGeometry(2 * L + 1.2, 0.32, 2 * L + 1.2), new THREE.MeshStandardMaterial({ color: 0x9c7149, roughness: 0.8 }));
    base.position.y = -0.17; base.receiveShadow = true; base.castShadow = true; scene.add(base);
    var tc = document.createElement('canvas'); tc.width = tc.height = 1024; var tg = tc.getContext('2d'), C = 512;
    tg.fillStyle = '#cfc4e6'; tg.fillRect(0, 0, 1024, 1024);
    for (var q = 0; q < 6000; q++) { tg.fillStyle = 'rgba(190,170,130,' + (Math.random() * 0.06) + ')'; tg.fillRect(Math.random() * 1024, Math.random() * 1024, 2, 2); } // fibra del lino
    var rg = tg.createRadialGradient(C, C, 20, C, C, 520); rg.addColorStop(0, 'rgba(245,195,67,.28)'); rg.addColorStop(0.55, 'rgba(245,195,67,.07)'); rg.addColorStop(1, 'rgba(245,195,67,0)'); tg.fillStyle = rg; tg.fillRect(0, 0, 1024, 1024);
    function circ(x, y, r, col, w) { tg.beginPath(); tg.arc(x, y, r, 0, 7); tg.strokeStyle = col; tg.lineWidth = w || 2; tg.stroke(); }
    [60, 130, 200, 270, 340, 410].forEach(function (r, k) { circ(C, C, r, k % 2 ? 'rgba(194,96,125,.30)' : 'rgba(201,160,60,.45)', k % 2 ? 2 : 3); });
    var rp = 70; circ(C, C, rp, 'rgba(201,160,60,.55)', 2.5); // flor de la vida
    for (var k2 = 0; k2 < 6; k2++) { var a = k2 * Math.PI / 3; circ(C + Math.cos(a) * rp, C + Math.sin(a) * rp, rp, 'rgba(201,160,60,.5)', 2.5); circ(C + Math.cos(a) * rp * 2, C + Math.sin(a) * rp * 2, rp, 'rgba(194,96,125,.28)', 2); }
    for (var k3 = 0; k3 < 16; k3++) { var b = k3 * Math.PI / 8; tg.save(); tg.translate(C, C); tg.rotate(b); tg.beginPath(); tg.moveTo(280, 0); tg.quadraticCurveTo(325, 26, 370, 0); tg.quadraticCurveTo(325, -26, 280, 0);
      tg.fillStyle = k3 % 2 ? 'rgba(194,96,125,.22)' : 'rgba(90,164,105,.20)'; tg.fill(); tg.strokeStyle = 'rgba(201,160,60,.4)'; tg.lineWidth = 1.5; tg.stroke(); tg.restore(); }
    for (var k4 = 0; k4 < 4; k4++) { var c4 = k4 * Math.PI / 2; tg.save(); tg.translate(C, C); tg.rotate(c4); circ(0, -455, 18, 'rgba(201,160,60,.6)', 3); circ(0, -455, 7, 'rgba(194,96,125,.6)', 3); tg.restore(); }
    var ttx = new THREE.CanvasTexture(tc); ttx.anisotropy = 8;
    var piso = new THREE.Mesh(new THREE.PlaneGeometry(2 * L, 2 * L), new THREE.MeshStandardMaterial({ map: ttx, color: 0x8f86c0, roughness: 0.95 }));
    piso.rotation.x = -Math.PI / 2; piso.receiveShadow = true; scene.add(piso);
    // Marco: cuatro bandas de color (adelante, atrás, derecha, izquierda)
    var LADOS = [
      { t: 'ADELANTE',  c: 0xE9B53A, x: 0,  z: -L, w: 2 * L, h: 0.55 },
      { t: 'ATRÁS',     c: 0x5b7fb5, x: 0,  z: L,  w: 2 * L, h: 0.55 },
      { t: 'DERECHA',   c: 0xC2607D, x: L,  z: 0,  w: 0.55, h: 2 * L },
      { t: 'IZQUIERDA', c: 0x5aa469, x: -L, z: 0,  w: 0.55, h: 2 * L }
    ];
    LADOS.forEach(function (l) {
      var b = new THREE.Mesh(new THREE.BoxGeometry(l.w, 0.12, l.h), new THREE.MeshStandardMaterial({ color: l.c, roughness: 0.55 }));
      b.position.set(l.x * (l.w > l.h ? 1 : 0.968), 0.06, l.z * (l.w > l.h ? 0.968 : 1)); b.castShadow = true; scene.add(b);
      var c = document.createElement('canvas'); c.width = 512; c.height = 96; var g = c.getContext('2d');
      g.font = '700 54px Poppins, Arial, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillStyle = '#' + ('000000' + l.c.toString(16)).slice(-6); g.fillText(l.t, 256, 50);
      var tx = new THREE.CanvasTexture(c), sp = new THREE.Mesh(new THREE.PlaneGeometry(4.6, 0.86), new THREE.MeshBasicMaterial({ map: tx, transparent: true }));
      sp.rotation.x = -Math.PI / 2; sp.position.set(l.x * (l.w > l.h ? 0 : 1.12), 0.02, l.z * (l.w > l.h ? 1.12 : 0));
      if (l.w < l.h) sp.rotation.z = (l.x > 0) ? Math.PI / 2 : -Math.PI / 2;
      scene.add(sp);
    });
    // Entorno: velas, plantas, cristales y piedras
    var velas = [];
    function vela(x, z) {
      var gv = new THREE.Group(); gv.position.set(x, 0, z);
      var cera = new THREE.Mesh(new THREE.CylinderGeometry(0.2, 0.22, 0.7, 16), new THREE.MeshStandardMaterial({ color: 0xfff3dc, roughness: 0.7 })); cera.position.y = 0.35; cera.castShadow = true; gv.add(cera);
      var llama = new THREE.Mesh(new THREE.SphereGeometry(0.11, 12, 10), new THREE.MeshBasicMaterial({ color: 0xffd36b })); llama.scale.set(0.8, 1.5, 0.8); llama.position.y = 0.86; gv.add(llama);
      var halo = new THREE.Mesh(new THREE.SphereGeometry(0.32, 14, 12), new THREE.MeshBasicMaterial({ color: 0xffe0a0, transparent: true, opacity: 0.22 })); halo.position.y = 0.88; gv.add(halo);
      scene.add(gv); velas.push(llama);
    }
    function planta(x, z, k) {
      var gp = new THREE.Group(); gp.position.set(x, 0, z);
      var maceta = new THREE.Mesh(new THREE.CylinderGeometry(0.55, 0.42, 0.7, 18), new THREE.MeshStandardMaterial({ color: 0xc98a62, roughness: 0.8 })); maceta.position.y = 0.35; maceta.castShadow = true; gp.add(maceta);
      for (var n = 0; n < 9; n++) { var h = 1.1 + (n % 3) * 0.45 * k, hoja = new THREE.Mesh(new THREE.ConeGeometry(0.17, h, 8), new THREE.MeshStandardMaterial({ color: n % 2 ? 0x5e9a62 : 0x79b073, roughness: 0.7 }));
        var an = n * 0.7; hoja.position.set(Math.cos(an) * 0.22, 0.7 + h / 2 - 0.05, Math.sin(an) * 0.22); hoja.rotation.set(Math.sin(an) * 0.45, 0, -Math.cos(an) * 0.45); hoja.castShadow = true; gp.add(hoja); }
      scene.add(gp);
    }
    function cristal(x, z, col, esc) {
      var m = new THREE.Mesh(new THREE.OctahedronGeometry(0.45 * esc, 0), new THREE.MeshStandardMaterial({ color: col, roughness: 0.15, metalness: 0.2, transparent: true, opacity: 0.85 }));
      m.scale.y = 1.9; m.position.set(x, 0.45 * esc * 1.9, z); m.rotation.y = x; m.castShadow = true; scene.add(m);
    }
    function piedras(x, z) {
      [[0.55, 0.22, 0], [0.4, 0.17, 0.3], [0.26, 0.13, 0.52]].forEach(function (d, i) {
        var m = new THREE.Mesh(new THREE.SphereGeometry(d[0], 16, 12), new THREE.MeshStandardMaterial({ color: i % 2 ? 0x9a9690 : 0xb5b0a6, roughness: 0.9 })); m.scale.y = 0.55; m.position.set(x + i * 0.06, d[2] + d[1], z); m.castShadow = true; scene.add(m); });
    }
    var E = L + 2.3;
    [[-E, -E], [E, -E], [-E, E], [E, E]].forEach(function (c) { vela(c[0], c[1]); });
    planta(-E - 1.6, 0.0, 1); planta(E + 1.6, -3, 1.2); planta(-E - 0.2, -E - 2, 1); planta(E + 0.5, E + 2, 0.9);
    cristal(-E, -3.4, 0xb18ce0, 1); cristal(-E, 3.6, 0xe39bc4, 0.8); cristal(E, 4, 0x8fd1c4, 1); cristal(3.2, -E, 0xf0c35a, 0.8);
    piedras(0, E + 1.2); piedras(-3.6, -E - 0.8);
    // Motas de luz que flotan suavemente
    var np = 160, pos = new Float32Array(np * 3);
    for (var pi = 0; pi < np; pi++) { pos[pi * 3] = (Math.random() - 0.5) * 50; pos[pi * 3 + 1] = 0.5 + Math.random() * 11; pos[pi * 3 + 2] = (Math.random() - 0.5) * 50; }
    var pg = new THREE.BufferGeometry(); pg.setAttribute('position', new THREE.BufferAttribute(pos, 3));
    var motas = new THREE.Points(pg, new THREE.PointsMaterial({ color: 0xe6b84a, size: 0.14, transparent: true, opacity: 0.8, depthWrite: false }));
    scene.add(motas);
    escena = { motas: motas, velas: velas };
    scene.add(figGrupo);
    canvas.addEventListener('pointerdown', alBajar); // antes que OrbitControls, para poder desactivarlo al arrastrar una figura
    controls = new THREE.OrbitControls(camera, canvas);
    controls.enableDamping = true; controls.enablePan = false; controls.minDistance = 3; controls.maxDistance = 44;
    controls.maxPolarAngle = Math.PI / 2 - 0.04; controls.target.set(0, 0.2, 0);
    canvas.addEventListener('pointermove', alMover); window.addEventListener('pointerup', alSoltar); canvas.addEventListener('pointercancel', alSoltar);
    controls.enabled = !!CFG.esTerapeuta;
    window.addEventListener('resize', ajustar); ajustar();
    (function bucle() {
      if (objetivoCam) {
        camera.position.lerp(objetivoCam, 0.14); if (objetivoTar) controls.target.lerp(objetivoTar, 0.14);
        if (camera.position.distanceTo(objetivoCam) < 0.03) { objetivoCam = null; objetivoTar = null; }
      }
      var tt = performance.now() / 1000;
      if (escena) { escena.motas.rotation.y = tt * 0.015; var pa = escena.motas.geometry.attributes.position; for (var q2 = 0; q2 < pa.count; q2 += 3) pa.array[q2 * 3 + 1] += Math.sin(tt + q2) * 0.0016; pa.needsUpdate = true;
        escena.velas.forEach(function (l, k) { l.scale.y = 1.5 + Math.sin(tt * 7 + k * 2) * 0.18; }); }
      actualizarMiradas();
      controls.update(); renderer.render(scene, camera); requestAnimationFrame(bucle);
    })();
  }
  function ajustar() {
    var w = canvas.clientWidth || wrap.clientWidth, h = canvas.clientHeight || wrap.clientHeight; if (!w || !h) return;
    renderer.setSize(w, h, false); camera.aspect = w / h; camera.updateProjectionMatrix();
  }

  // ---------- figuras ----------
  function esT() { return CFG.esTerapeuta && !state.previa; }
  function oculto() { return state.ciego && !state.revelado && !esT(); }
  function indice(f) { return state.figuras.indexOf(f); }
  function etiqueta(f) {
    if (oculto()) return 'Representante ' + (f.num || indice(f) + 1);
    var n = (f.nombre || ROLES[f.rol].et) + (f.desc ? ' 💬' : '');
    return (state.ciego && esT()) ? (f.num || indice(f) + 1) + ' · ' + n : n;
  }
  function crearSprite(texto) {
    var c = document.createElement('canvas'); c.width = 384; c.height = 96; var g = c.getContext('2d');
    g.font = '600 44px Poppins, Arial, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
    var w = Math.min(374, g.measureText(texto).width + 36);
    g.fillStyle = 'rgba(33,26,51,.88)'; var x = (384 - w) / 2, y = 18, h = 60, r = 28;
    g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r); g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath(); g.fill();
    g.fillStyle = '#fff'; g.fillText(texto, 192, 49, 340);
    var t = new THREE.CanvasTexture(c); t.anisotropy = 4;
    var s = new THREE.Sprite(new THREE.SpriteMaterial({ map: t, transparent: true, depthTest: false }));
    s.scale.set(2.5, 0.62, 1); s.renderOrder = 10; return s;
  }
  var FIG = 1.7, haces = {}, cintas = {};
  // Contorno suave (estilo caricatura) para que cada personaje se destaque del piso
  function contorno(grp) {
    var lista = []; grp.traverse(function (m) { if (m.isMesh && !m.userData.cont) lista.push(m); });
    lista.forEach(function (m) {
      var pr = m.geometry.parameters; if (pr && pr.radius && pr.radius < 0.07) return;
      var o = new THREE.Mesh(m.geometry, new THREE.MeshBasicMaterial({ color: 0x2a2140, side: THREE.BackSide }));
      o.userData.cont = true; o.position.copy(m.position); o.rotation.copy(m.rotation); o.scale.set(m.scale.x * 1.07, m.scale.y * 1.07, m.scale.z * 1.07); m.parent.add(o);
    });
  }
  // Mirada entre figuras: haz de luz hacia quien miran (dorado si se miran mutuamente) y campo visual en el piso
  function actualizarMiradas() {
    var vivos = {}; var Y = new THREE.Vector3(0, 1, 0);
    state.figuras.forEach(function (f) {
      var o = objs[f.id], R = ROLES[f.rol]; if (!o) return; var ok = state.miradas && !f.acostado && !R.cubo && !R.roca && !R.sim; vivos[f.id] = 1;
      var t = ok ? objetivoDeMirada(f) : null, h = haces[f.id];
      if (!t) { o.mirada.material.color.setHex(0x2c2344); o.mirada.material.opacity = 0.22; if (h) h.g.visible = false; if (cintas[f.id]) cintas[f.id].visible = false; return; }
      var mutua = objetivoDeMirada(t) === f;
      var col = mutua ? 0xF5C343 : 0xE0708E; // dorado = se miran · rojo rosado = mira uno solo
      o.mirada.material.color.setHex(col); o.mirada.material.opacity = mutua ? 0.38 : 0.4;
      if (!h) {
        var gh = new THREE.Group(), nuc = new THREE.Mesh(new THREE.CylinderGeometry(0.045, 0.045, 1, 10), new THREE.MeshBasicMaterial({ color: col, transparent: true, opacity: 0.95 })),
            ha = new THREE.Mesh(new THREE.CylinderGeometry(0.13, 0.13, 1, 12), new THREE.MeshBasicMaterial({ color: col, transparent: true, opacity: 0.22, depthWrite: false })),
            pu = new THREE.Mesh(new THREE.ConeGeometry(0.2, 0.48, 14), new THREE.MeshBasicMaterial({ color: col }));
        gh.add(nuc); gh.add(ha); gh.add(pu); figGrupo.add(gh); h = haces[f.id] = { g: gh, nuc: nuc, ha: ha, pu: pu };
      }
      var to = objs[t.id], a = new THREE.Vector3(f.x + Math.sin(f.rot) * 0.3, o.ojos * (f.tam || 1) * FIG, f.z + Math.cos(f.rot) * 0.3),
          b = new THREE.Vector3(t.x, to.ojos * 0.85 * (t.tam || 1) * FIG, t.z), d = b.clone().sub(a), L2 = d.length(); if (L2 < 0.5) { h.g.visible = false; if (cintas[f.id]) cintas[f.id].visible = false; return; }
      var u = d.clone().normalize(); b.sub(u.clone().multiplyScalar(0.6)); d = b.clone().sub(a); L2 = d.length();
      h.g.visible = true; h.nuc.material.color.setHex(col); h.ha.material.color.setHex(col); h.pu.material.color.setHex(col);
      var mid = a.clone().add(b).multiplyScalar(0.5), q = new THREE.Quaternion().setFromUnitVectors(Y, u);
      [h.nuc, h.ha].forEach(function (m) { m.position.copy(mid); m.quaternion.copy(q); m.scale.set(1, L2, 1); });
      h.pu.position.copy(b).add(u.clone().multiplyScalar(0.22)); h.pu.quaternion.copy(q);
    });
    Object.keys(haces).forEach(function (k) { if (!vivos[k]) haces[k].g.visible = false; });
    Object.keys(cintas).forEach(function (k) { if (!vivos[k]) cintas[k].visible = false; });
  }
  // Acerca la cámara a la figura seleccionada, conservando el ángulo de vista
  function enfocar(id) {
    var f = porId(id); if (!f || !controls) return;
    var tg = new THREE.Vector3(f.x, 1.1, f.z), dir = camera.position.clone().sub(controls.target); dir.y = Math.max(dir.y, dir.length() * 0.45); dir.normalize();
    objetivoTar = tg; objetivoCam = tg.clone().add(dir.multiplyScalar(8.5));
  }
  // Encuadra la cámara sobre las figuras para que se aprecien bien
  // Vista inicial fija: la mesa de frente, alineada a la pantalla, con la zona de llegada visible (se puede volver a ella cuando se quiera)
  function vistaInicial(directo) {
    if (!controls) return;
    var vf = camera.fov * Math.PI / 180, asp = camera.aspect || 1, hf = 2 * Math.atan(Math.tan(vf / 2) * asp);
    var d = Math.max(14.5 / Math.tan(hf / 2), 17.5 / Math.tan(vf / 2)) * 1.06; d = Math.min(d, controls.maxDistance - 1);
    var ang = 52 * Math.PI / 180, tar = new THREE.Vector3(0, 0, 4.2), pos = new THREE.Vector3(0, d * Math.sin(ang), 4.2 + d * Math.cos(ang));
    if (directo) { camera.position.copy(pos); controls.target.copy(tar); objetivoCam = null; objetivoTar = null; controls.update(); }
    else { objetivoTar = tar; objetivoCam = pos; }
  }
  function encuadrar() {
    if (!state.figuras.length || !controls) return;
    var cx = 0, cz = 0; state.figuras.forEach(function (f) { cx += f.x; cz += f.z; }); cx /= state.figuras.length; cz /= state.figuras.length;
    var r = 0; state.figuras.forEach(function (f) { r = Math.max(r, Math.hypot(f.x - cx, f.z - cz)); });
    var d = Math.max(9, Math.min(24, 7 + r * 1.2));
    objetivoTar = new THREE.Vector3(cx, 0.9, cz); objetivoCam = new THREE.Vector3(cx, d * 0.62, cz + d);
  }
  // ---- personaje 3D estilo caricatura ----
  function mkHumano(p, opaca) {
    var G = new THREE.Group();
    function M(c) { return new THREE.MeshStandardMaterial({ color: c, roughness: 0.62, transparent: !!opaca, opacity: opaca || 1 }); }
    var piel = M(p.piel), ropa = M(p.ropa), pant = M(p.pant || 0x3a3a4a), pelo = M(p.pelo), negro = new THREE.MeshStandardMaterial({ color: 0x211A33, roughness: 0.5 });
    function add(par, geo, mat, x, y, z) { var m = new THREE.Mesh(geo, mat); m.position.set(x, y, z); par.add(m); return m; }
    if (p.falda) {
      add(G, new THREE.CylinderGeometry(0.2, 0.38, 0.62, 24), ropa, 0, 0.62, 0);
      add(G, new THREE.CylinderGeometry(0.065, 0.06, 0.36, 12), piel, -0.1, 0.18, 0); add(G, new THREE.CylinderGeometry(0.065, 0.06, 0.36, 12), piel, 0.1, 0.18, 0);
    } else {
      add(G, new THREE.CylinderGeometry(0.095, 0.085, 0.76, 14), pant, -0.1, 0.38, 0); add(G, new THREE.CylinderGeometry(0.095, 0.085, 0.76, 14), pant, 0.1, 0.38, 0);
    }
    add(G, new THREE.BoxGeometry(0.17, 0.08, 0.26), negro, -0.1, 0.04, 0.04); add(G, new THREE.BoxGeometry(0.17, 0.08, 0.26), negro, 0.1, 0.04, 0.04);
    add(G, new THREE.CylinderGeometry(0.22, 0.25, 0.72, 24), ropa, 0, 1.12, 0);
    [-1, 1].forEach(function (sg) {
      var a = add(G, new THREE.CylinderGeometry(0.062, 0.056, 0.62, 12), ropa, sg * 0.32, 1.15, 0); a.rotation.z = sg * 0.18;
      add(G, new THREE.SphereGeometry(0.068, 12, 10), piel, sg * 0.375, 0.83, 0);
    });
    var H = new THREE.Group(); H.position.set(0, 1.5, 0); H.scale.setScalar(p.hs || 1.12); G.add(H);
    var cy = 0.3;
    add(H, new THREE.SphereGeometry(0.27, 28, 20), piel, 0, cy, 0);
    [-1, 1].forEach(function (sg) { add(H, new THREE.SphereGeometry(0.05, 10, 8), piel, sg * 0.27, cy, 0);
      add(H, new THREE.SphereGeometry(0.052, 12, 10), M(0xffffff), sg * 0.095, cy + 0.03, 0.235);
      add(H, new THREE.SphereGeometry(0.03, 10, 8), negro, sg * 0.095, cy + 0.03, 0.275); });
    add(H, new THREE.SphereGeometry(0.036, 10, 8), M(p.piel === 0xf6dcc8 ? 0xefc7ae : 0xd9a98a), 0, cy - 0.03, 0.27);
    var boca = add(H, new THREE.TorusGeometry(0.06, 0.011, 8, 14, Math.PI), negro, 0, cy - 0.085, 0.255); boca.rotation.z = Math.PI;
    if (p.pe !== 'calvo') {
      var cap = add(H, new THREE.SphereGeometry(0.29, 26, 16, 0, Math.PI * 2, 0, Math.PI * 0.5), pelo, 0, cy, -0.01); cap.rotation.x = -0.45;
      if (p.pe === 'largo') { var l = add(H, new THREE.SphereGeometry(0.27, 20, 16), pelo, 0, cy - 0.12, -0.13); l.scale.set(1.08, 1.45, 0.72); }
      if (p.pe === 'mono') add(H, new THREE.SphereGeometry(0.1, 14, 12), pelo, 0, cy + 0.3, -0.12);
    } else if (p.pelo === 0xcfcfd6) {
      [-1, 1].forEach(function (sg) { add(H, new THREE.SphereGeometry(0.075, 10, 8), pelo, sg * 0.25, cy + 0.02, -0.04); });
    }
    if (p.bigote) { var b = add(H, new THREE.SphereGeometry(0.07, 10, 8), pelo, 0, cy - 0.065, 0.27); b.scale.set(1.5, 0.45, 0.5); }
    if (p.lentes) { [-1, 1].forEach(function (sg) { add(H, new THREE.TorusGeometry(0.075, 0.012, 8, 20), negro, sg * 0.095, cy + 0.03, 0.285); }); add(H, new THREE.BoxGeometry(0.05, 0.012, 0.012), negro, 0, cy + 0.04, 0.29); }
    G.scale.setScalar(p.alto * 0.95);
    G.userData.tope = (1.5 + 0.3 * (p.hs || 1.12) + 0.3 * (p.hs || 1.12)) * p.alto * 0.95; // altura aproximada
    return G;
  }
  // Figuras simbólicas (solo terapeuta): cada una con su propia forma, distinta a las personas
  function mkSimbolo(tipo, R) {
    var G = new THREE.Group(), M = function (c, o) { var a = { color: c, roughness: 0.45 }; if (o) for (var k in o) a[k] = o[k]; return new THREE.MeshStandardMaterial(a); };
    function add(geo, mat, x, y, z) { var m = new THREE.Mesh(geo, mat); m.position.set(x || 0, y || 0, z || 0); G.add(m); return m; }
    if (tipo === 'salud') {            // esfera esmeralda luminosa con cruz blanca
      add(new THREE.SphereGeometry(0.5, 32, 24), M(0x3fb37f, { emissive: 0x1d7a52, emissiveIntensity: 0.55, roughness: 0.25 }), 0, 0.85, 0);
      add(new THREE.BoxGeometry(0.62, 0.17, 0.17), M(0xffffff, { emissive: 0xffffff, emissiveIntensity: 0.4 }), 0, 0.85, 0.47);
      add(new THREE.BoxGeometry(0.17, 0.62, 0.17), M(0xffffff, { emissive: 0xffffff, emissiveIntensity: 0.4 }), 0, 0.85, 0.47);
      add(new THREE.TorusGeometry(0.68, 0.03, 10, 48), M(0x9fe3c4, { emissive: 0x3fb37f, emissiveIntensity: 0.5 }), 0, 0.85, 0).rotation.x = Math.PI / 2;
      G.userData.tope = 1.55;
    } else if (tipo === 'enfermedad') { // bola oscura con púas
      add(new THREE.SphereGeometry(0.42, 20, 16), M(0x4d4256, { roughness: 0.8 }), 0, 0.8, 0);
      for (var i = 0; i < 14; i++) {
        var a = Math.acos(1 - 2 * (i + 0.5) / 14), b = Math.PI * (1 + Math.sqrt(5)) * (i + 0.5), n = new THREE.Vector3(Math.sin(a) * Math.cos(b), Math.cos(a), Math.sin(a) * Math.sin(b));
        var c = add(new THREE.ConeGeometry(0.09, 0.32, 8), M(0xa0344a, { roughness: 0.6 }), n.x * 0.55, 0.8 + n.y * 0.55, n.z * 0.55);
        c.quaternion.setFromUnitVectors(new THREE.Vector3(0, 1, 0), n);
      }
      G.userData.tope = 1.5;
    } else if (tipo === 'dinero') {    // pila de monedas doradas
      var al = [0, 0.13, 0.26, 0.39, 0.52]; al.forEach(function (y, i) { var m = add(new THREE.CylinderGeometry(0.42, 0.42, 0.11, 32), M(i % 2 ? 0xf2c14e : 0xe0a92e, { metalness: 0.7, roughness: 0.3 }), (i % 2 ? 0.03 : -0.02), 0.16 + y, 0); });
      var mo = add(new THREE.CylinderGeometry(0.4, 0.4, 0.07, 32), M(0xF5C343, { metalness: 0.8, roughness: 0.25, emissive: 0x6a4a00, emissiveIntensity: 0.4 }), 0.02, 1.05, 0.1); mo.rotation.x = 1.2;
      G.userData.tope = 1.4;
    } else if (tipo === 'conflicto') {  // dos puntas enfrentadas con un rayo en medio
      var c1 = add(new THREE.ConeGeometry(0.3, 0.95, 16), M(0xc2453d), -0.5, 0.75, 0); c1.rotation.z = -Math.PI / 2;
      var c2 = add(new THREE.ConeGeometry(0.3, 0.95, 16), M(0x8a6bbd), 0.5, 0.75, 0); c2.rotation.z = Math.PI / 2;
      var ray = new THREE.Shape(); ray.moveTo(0.06, 0.55); ray.lineTo(-0.16, 0.05); ray.lineTo(0.0, 0.05); ray.lineTo(-0.08, -0.5); ray.lineTo(0.2, 0.1); ray.lineTo(0.03, 0.1); ray.lineTo(0.06, 0.55);
      add(new THREE.ExtrudeGeometry(ray, { depth: 0.1, bevelEnabled: false }), M(0xffd84a, { emissive: 0xffb300, emissiveIntensity: 0.8 }), 0, 1.22, -0.05);
      G.userData.tope = 1.7;
    } else if (tipo === 'lealtad') {    // nudo de bronce: atadura invisible
      add(new THREE.TorusKnotGeometry(0.34, 0.1, 96, 12, 2, 3), M(0xa8743c, { metalness: 0.55, roughness: 0.35 }), 0, 0.95, 0);
      G.userData.tope = 1.5;
    } else {                            // ancestro excluido: estela translúcida con halo
      add(new THREE.BoxGeometry(0.5, 1.5, 0.22), M(0xcfc6e6, { transparent: true, opacity: 0.6, emissive: 0x8d80b8, emissiveIntensity: 0.35 }), 0, 0.85, 0);
      add(new THREE.SphereGeometry(0.25, 20, 16), M(0xe9e3f7, { transparent: true, opacity: 0.6, emissive: 0x8d80b8, emissiveIntensity: 0.35 }), 0, 1.78, 0);
      add(new THREE.TorusGeometry(0.4, 0.025, 8, 40), M(0xF5C343, { emissive: 0xF5C343, emissiveIntensity: 0.6 }), 0, 2.15, 0).rotation.x = Math.PI / 2;
      G.userData.tope = 2.3;
    }
    return G;
  }
  function construir(f) {
    var R = ROLES[f.rol], g = new THREE.Group(); g.userData.figId = f.id;
    var colBase = oculto() ? 0xb9b4c4 : R.color;
    var mat = new THREE.MeshStandardMaterial({ color: R.color, roughness: 0.55, transparent: !!R.opaca, opacity: R.opaca || 1 });
    var baseMat = new THREE.MeshStandardMaterial({ color: colBase, roughness: 0.55 });
    var base = new THREE.Mesh(new THREE.CylinderGeometry(0.55, 0.58, 0.1, 40), baseMat); base.position.y = 0.05; base.receiveShadow = true; g.add(base);
    var cuerpo = new THREE.Group(), tope = 2.0, ojos = 1.8, esc = 1;
    if (R.sim) {
      var sm = mkSimbolo(R.sim, R); cuerpo.add(sm); tope = sm.userData.tope; ojos = tope * 0.6;
    } else if (R.cubo) {
      var cubo = new THREE.Mesh(new THREE.BoxGeometry(0.8, 0.8, 0.8), mat); cubo.position.y = 0.5; cubo.rotation.y = 0.6; cuerpo.add(cubo); tope = 1.2; ojos = 0.5;
    } else if (R.roca) {
      var roca = new THREE.Mesh(new THREE.DodecahedronGeometry(0.55, 0), mat); roca.position.y = 0.6; roca.scale.set(1, 0.85, 1); cuerpo.add(roca);
      var roca2 = new THREE.Mesh(new THREE.DodecahedronGeometry(0.28, 0), mat); roca2.position.set(0.42, 0.28, 0.2); cuerpo.add(roca2); tope = 1.3; ojos = 0.6;
    } else if (state.simples) {
      var mc = new THREE.MeshStandardMaterial({ color: R.color, roughness: 0.55, transparent: !!R.opaca, opacity: R.opaca || 1 });
      var co = new THREE.Mesh(new THREE.ConeGeometry(0.37, 1.15, 28), mc); co.position.y = 0.655; cuerpo.add(co);
      var ca = new THREE.Mesh(new THREE.SphereGeometry(0.24, 24, 18), mc); ca.position.y = 1.5; cuerpo.add(ca);
      var na = new THREE.Mesh(new THREE.ConeGeometry(0.075, 0.24, 14), new THREE.MeshStandardMaterial({ color: 0x211A33 }));
      na.rotation.x = Math.PI / 2; na.position.set(0, 1.5, 0.3); cuerpo.add(na); tope = 1.85; ojos = 1.5;
      esc = ROLES[f.rol].esc || 1;
    } else {
      var h = mkHumano(look(f), R.opaca); cuerpo.add(h); tope = h.userData.tope; ojos = tope * 0.88;
    }
    cuerpo.traverse(function (m) { if (m.isMesh) m.castShadow = true; });
    if (!R.opaca && !R.sim) contorno(cuerpo);
    g.add(cuerpo);
    var anillo = new THREE.Mesh(new THREE.RingGeometry(0.68, 0.86, 48), new THREE.MeshBasicMaterial({ color: 0xF5C343, side: THREE.DoubleSide, transparent: true, opacity: 0.95 }));
    anillo.rotation.x = -Math.PI / 2; anillo.position.y = 0.02; anillo.visible = false; g.add(anillo);
    var mirada = new THREE.Mesh(new THREE.CircleGeometry(3.6, 32, -Math.PI / 2 - 0.42, 0.84), new THREE.MeshBasicMaterial({ color: 0x2c2344, transparent: true, opacity: 0.22, side: THREE.DoubleSide, depthWrite: false }));
    mirada.rotation.x = -Math.PI / 2; mirada.position.y = 0.04; g.add(mirada);
    var sprite = crearSprite(etiqueta(f)); g.add(sprite);
    figGrupo.add(g);
    objs[f.id] = { grupo: g, cuerpo: cuerpo, sprite: sprite, anillo: anillo, mirada: mirada, base: base, tope: tope, ojos: ojos };
    aplicarForma(f);
  }
  // tamaño, postura (de pie o acostada), mirada y etiqueta
  function aplicarForma(f) {
    var o = objs[f.id]; if (!o) return; var R = ROLES[f.rol], t = f.tam || 1;
    o.grupo.scale.setScalar(t * FIG); // tamaño 100 % para todas salvo que el terapeuta lo cambie (la seleccionada se distingue por su aro dorado)
    var ac = !!f.acostado;
    o.cuerpo.rotation.x = ac ? -Math.PI / 2 : 0;
    o.cuerpo.position.set(0, ac ? 0.3 : 0, ac ? o.tope * 0.5 : 0);
    o.mirada.visible = state.miradas && !ac && !R.cubo && !R.roca && !R.sim;
    o.sprite.position.set(0, ac ? 0.9 : o.tope + 0.35, ac ? 0 : 0);
    o.sprite.visible = state.nombres;
    colocar(f);
  }
  function colocar(f) { var o = objs[f.id]; o.grupo.position.set(f.x, 0, f.z); o.grupo.rotation.y = f.rot; }
  function reconstruir(f) { var o = objs[f.id]; if (o) { figGrupo.remove(o.grupo); delete objs[f.id]; } construir(f); o = objs[f.id]; o.anillo.visible = (state.sel === f.id); }
  function reconstruirTodo() { state.figuras.forEach(reconstruir); }
  // Bloqueo: el consultante mueve cada figura hasta 10 min después de su último movimiento; después solo el terapeuta.
  var LIM_MOV = 600;
  function ahoraS() { return Date.now() / 1000 + (state.desfase || 0); }
  function bloqueada(f) { return !!(f && !CFG.esTerapeuta && (state.cerrada || (f.mov && ahoraS() - f.mov > LIM_MOV))); }
  function avisoBloqueo() { if (state.cerrada) { mensaje('Esta mesa está cerrada: puedes verla, pero solo tu terapeuta puede cambiarla.', true); return; } mensaje('Esta figura ya quedó fija: pasaron 10 minutos desde su último movimiento. Solo tu terapeuta puede moverla.', true); }
  function porId(id) { for (var i = 0; i < state.figuras.length; i++) if (state.figuras[i].id === id) return state.figuras[i]; return null; }
  function refrescarEtiqueta(f) {
    var o = objs[f.id]; o.grupo.remove(o.sprite); o.sprite.material.map.dispose(); o.sprite.material.dispose();
    o.sprite = crearSprite(etiqueta(f)); o.grupo.add(o.sprite); aplicarForma(f);
  }
  function refrescarEtiquetas() { state.figuras.forEach(refrescarEtiqueta); }
  function posLibre() {
    for (var r = 2.2; r < 7.2; r += 1.0) for (var a = 0; a < 12; a++) {
      var ang = a * Math.PI / 6 + r, x = Math.sin(ang) * r, z = Math.cos(ang) * r, ok = true;
      for (var i = 0; i < state.figuras.length; i++) if (Math.hypot(state.figuras[i].x - x, state.figuras[i].z - z) < 1.1) { ok = false; break; }
      if (ok) return { x: x, z: z };
    }
    return { x: 0, z: 0 };
  }
  function agregar(rol, datos) {
    if (state.figuras.length >= 40) { mensaje('Máximo 40 figuras.', true); return null; }
    if (!datos && oculto()) return null;
    var p = posLibre();
    var f = datos || { id: state.sig, rol: rol, nombre: '', x: p.x, z: p.z, rot: Math.atan2(-p.x, -p.z), tam: 1, acostado: false, aspecto: state.ciego ? 'neutro' : (ASP_DEF[rol] || 'neutro') };
    if (f.tam == null) f.tam = 1; f.acostado = !!f.acostado; if (!PERS[f.aspecto]) f.aspecto = ASP_DEF[f.rol] || 'neutro';
    if (f.id >= state.sig) state.sig = f.id + 1;
    state.figuras.push(f); construir(f);
    if (!datos) { marcar(); seleccionar(f.id); }
    return f;
  }
  function quitar(id) {
    var o = objs[id]; if (!o) return; figGrupo.remove(o.grupo); delete objs[id];
    state.figuras = state.figuras.filter(function (f) { return f.id !== id; });
    state.sel = null; marcar(); refrescarEtiquetas(); panelSel(); frases();
  }

  // ---------- selección y arrastre ----------
  var arrastre = null, inicioClic = null;
  function rayo(ev) {
    var r = canvas.getBoundingClientRect();
    raycaster.setFromCamera(new THREE.Vector2(((ev.clientX - r.left) / r.width) * 2 - 1, -((ev.clientY - r.top) / r.height) * 2 + 1), camera);
  }
  // Consultante: la mesa queda fija mientras mueve figuras (solo gira la vista si él activa «Girar vista»)
  var vistaLibre = false;
  function camLibre() { return !!CFG.esTerapeuta || vistaLibre; }
  // Tolerancia al dedo: si no se tocó exactamente la figura, toma la más cercana en pantalla (hasta 44 px)
  function figuraCercana(ev) {
    var r = canvas.getBoundingClientRect(), mejor = null, md = 44, v = new THREE.Vector3();
    state.figuras.forEach(function (f) {
      var o = objs[f.id]; if (!o) return; v.set(f.x, 0.8 * (f.tam || 1), f.z).project(camera);
      var d = Math.hypot(r.left + (v.x + 1) / 2 * r.width - ev.clientX, r.top + (1 - v.y) / 2 * r.height - ev.clientY); if (d < md) { md = d; mejor = f.id; }
    });
    return mejor;
  }
  function figuraBajo(ev) {
    var id = figuraExacta(ev); if (id == null && ev.pointerType === 'touch') id = figuraCercana(ev); return id;
  }
  function figuraExacta(ev) {
    rayo(ev); var hits = raycaster.intersectObjects(figGrupo.children, true);
    for (var i = 0; i < hits.length; i++) {
      if (hits[i].object.isSprite) { var o = hits[i].object; while (o && o.userData.figId == null) o = o.parent; if (o) return o.userData.figId; continue; }
      var p = hits[i].object; while (p && p.userData.figId == null) p = p.parent; if (p) return p.userData.figId;
    }
    return null;
  }
  function alBajar(ev) {
    if (ev.button > 0) return;
    var id = figuraBajo(ev); inicioClic = { x: ev.clientX, y: ev.clientY, id: id };
    if (id != null) {
      paso(); seleccionar(id);
      var pt = new THREE.Vector3(); rayo(ev); raycaster.ray.intersectPlane(plano, pt);
      var f = porId(id); if (bloqueada(f)) { avisoBloqueo(); return; } arrastre = { id: id, dx: f.x - pt.x, dz: f.z - pt.z };
      controls.enabled = false; try { canvas.setPointerCapture(ev.pointerId); } catch (e) {}
      ocultarAyuda();
    }
  }
  function alMover(ev) {
    if (!arrastre) { canvas.style.cursor = figuraBajo(ev) != null ? 'grab' : ''; return; }
    var pt = new THREE.Vector3(); rayo(ev); if (!raycaster.ray.intersectPlane(plano, pt)) return;
    var f = porId(arrastre.id), x = pt.x + arrastre.dx, z = pt.z + arrastre.dz; if (!CFG.esTerapeuta) f.mov = ahoraS();
    x = Math.max(-15, Math.min(15, x)); z = Math.max(-15, Math.min(15, z));
    f.x = x; f.z = z; colocar(f); marcar(); canvas.style.cursor = 'grabbing'; distancias(); frases();
  }
  // ---------- deshacer / rehacer movimientos ----------
  var pasos = [], rehacerP = [];
  function instantanea() { return JSON.stringify(state.figuras.map(function (f) { return { id: f.id, rol: f.rol, num: f.num || 0, mov: f.mov || 0, x: f.x, z: f.z, rot: f.rot, tam: f.tam, acostado: !!f.acostado, aspecto: f.aspecto, nombre: f.nombre }; })); }
  function botonesPasos() { var d = !pasos.length, r = !rehacerP.length; ['v-deshacer', 'p-des'].forEach(function (i) { if ($(i)) $(i).disabled = d; }); ['v-rehacer', 'p-reh'].forEach(function (i) { if ($(i)) $(i).disabled = r; }); }
  function paso() { var a = instantanea(); if (pasos.length && pasos[pasos.length - 1] === a) return; pasos.push(a); if (pasos.length > 60) pasos.shift(); rehacerP = []; botonesPasos(); }
  function aplicarInstantanea(txt) {
    var lista = JSON.parse(txt), ids = {};
    lista.forEach(function (o) { ids[o.id] = 1; });
    state.figuras.slice().forEach(function (f) { if (!ids[f.id] && objs[f.id]) { figGrupo.remove(objs[f.id].grupo); delete objs[f.id]; state.figuras = state.figuras.filter(function (g) { return g.id !== f.id; }); if (state.sel === f.id) state.sel = null; } });
    lista.forEach(function (o) {
      var f = porId(o.id);
      if (!f) { if (CFG.esTerapeuta && ROLES[o.rol]) { var nf = {}; for (var k in o) nf[k] = o[k]; if (!nf.mov) delete nf.mov; agregar(o.rol, nf); } return; }
      if (bloqueada(f)) return; var cambia = f.aspecto !== o.aspecto;
      f.x = o.x; f.z = o.z; f.rot = o.rot; f.tam = o.tam; f.acostado = o.acostado; f.nombre = o.nombre; f.aspecto = o.aspecto;
      if (cambia) reconstruir(f); else { colocar(f); aplicarForma(f); }
    });
    refrescarEtiquetas(); marcar(); panelSel(); distancias(); frases();
  }
  function deshacer() { var act = instantanea(); while (pasos.length && pasos[pasos.length - 1] === act) pasos.pop(); if (!pasos.length || state.previa) { botonesPasos(); return; } rehacerP.push(act); aplicarInstantanea(pasos.pop()); botonesPasos(); mensaje('Movimiento deshecho.'); }
  function rehacer() { if (!rehacerP.length || state.previa) return; pasos.push(instantanea()); aplicarInstantanea(rehacerP.pop()); botonesPasos(); }
  function moverSel(ax, ay) {
    var f = porId(state.sel); if (!f || state.previa) return;
    if (bloqueada(f)) { avisoBloqueo(); return; } if (!CFG.esTerapeuta) f.mov = ahoraS();
    var t = controls.target, fx = t.x - camera.position.x, fz = t.z - camera.position.z, L = Math.hypot(fx, fz);
    if (L < 0.05) { fx = 0; fz = -1; } else { fx /= L; fz /= L; }
    var rx = -fz, rz = fx, paso = 0.4;
    f.x = Math.max(-15, Math.min(15, f.x + (fx * ay + rx * ax) * paso)); f.z = Math.max(-15, Math.min(15, f.z + (fz * ay + rz * ax) * paso));
    colocar(f); marcar(); distancias(); frases();
  }
  (function () {
    var pad = $('m-pad'), rep = null, tm = null;
    function parar() { clearInterval(rep); clearTimeout(tm); rep = tm = null; }
    pad.querySelectorAll('button[data-d]').forEach(function (b) {
      var d = b.dataset.d.split(',').map(Number);
      b.addEventListener('pointerdown', function (e) { e.preventDefault(); e.stopPropagation(); paso(); moverSel(d[0], d[1]); parar(); tm = setTimeout(function () { rep = setInterval(function () { moverSel(d[0], d[1]); }, 70); }, 350); });
      ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) { b.addEventListener(ev, parar); });
    });
    pad.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
  })();
  function alSoltar(ev) {
    if (arrastre && inicioClic && ev && Math.hypot(ev.clientX - inicioClic.x, ev.clientY - inicioClic.y) < 5 && camLibre()) enfocar(arrastre.id);
    if (arrastre) { arrastre = null; controls.enabled = camLibre(); canvas.style.cursor = ''; }
    if (inicioClic && inicioClic.id == null && ev && Math.hypot(ev.clientX - inicioClic.x, ev.clientY - inicioClic.y) < 5) seleccionar(null);
    inicioClic = null;
  }
  function seleccionar(id) {
    state.sel = id;
    Object.keys(objs).forEach(function (k) { objs[k].anillo.visible = (+k === id); });
    state.figuras.forEach(aplicarForma);
    panelSel(); frases();
  }

  // ---------- panel ----------
  // Descripción de cada figura: emociones, sentimientos, actitudes, acciones
  var CHIPS_DESC = ['Miedo', 'Tristeza', 'Rabia', 'Culpa', 'Vergüenza', 'Soledad', 'Amor', 'Alivio', 'Da la espalda', 'Mira hacia otro lado', 'Protege', 'Exige', 'Se sacrifica', 'Quiere irse', 'Quiere acercarse', 'Acusa', 'Cuida', 'Llora'];
  function burbuja(f) {
    var b = $('m-burbuja'); if (!b) return;
    if (f && f.desc && !oculto()) { b.textContent = '💬 ' + (f.nombre || ROLES[f.rol].et) + ': ' + f.desc; b.hidden = false; } else b.hidden = true;
  }
  function panelSel() {
    var f = porId(state.sel), form = $('m-sel-form');
    $('m-sel-vacio').hidden = !!f; form.hidden = !f; var pd = $('m-pad'); if (pd) pd.hidden = !f || !!state.previa; if (!f) { burbuja(null); return; }
    $('m-fila-nombre').hidden = oculto(); $('m-quitar').hidden = oculto();
    $('m-nombre').value = f.nombre; $('m-nombre').placeholder = ROLES[f.rol].et; $('m-desc').value = f.desc || ''; burbuja(f);
    $('g-tam').value = Math.round((f.tam || 1) * 100); textoTam(f); $('g-acostado').checked = !!f.acostado;
    document.querySelectorAll('#m-gal button').forEach(function (b) { b.classList.toggle('on', b.dataset.asp === aspectoDe(f)); });
    $('g-rot').value = Math.round(((f.rot * 180 / Math.PI) % 360 + 360) % 360);
    var s = $('g-mirar'); s.textContent = ''; s.appendChild(new Option('Elegir figura…', ''));
    state.figuras.forEach(function (o) { if (o.id !== f.id) s.appendChild(new Option(etiqueta(o), String(o.id))); });
    distancias();
  }
  function textoTam(f) {
    var t = f.tam || 1, w = t < 0.75 ? 'muy pequeño/a' : t < 0.93 ? 'pequeño/a' : t <= 1.12 ? 'mediano/a' : t <= 1.35 ? 'grande' : 'muy grande';
    $('m-tam-txt').textContent = w + ' (' + Math.round(t * 100) + '%)';
  }
  function distancias() {
    var f = porId(state.sel), p = $('m-dist'); if (!f) return;
    var lista = state.figuras.filter(function (o) { return o.id !== f.id; }).map(function (o) { return { n: etiqueta(o), d: Math.hypot(o.x - f.x, o.z - f.z) }; })
      .sort(function (a, b) { return a.d - b.d; }).slice(0, 4);
    p.textContent = lista.length ? 'Distancias (en pasos): ' + lista.map(function (x) { return x.n + ' ' + x.d.toFixed(1).replace('.', ','); }).join(' · ') : '';
  }
  function setRot(f, rad) { f.rot = rad; colocar(f); $('g-rot').value = Math.round(((rad * 180 / Math.PI) % 360 + 360) % 360); marcar(); frases(); }
  function objetivoDeMirada(f) {
    var mejor = null, mejorAng = 0.95; // ~55°
    var fx = Math.sin(f.rot), fz = Math.cos(f.rot);
    state.figuras.forEach(function (o) {
      if (o.id === f.id) return; var dx = o.x - f.x, dz = o.z - f.z, d = Math.hypot(dx, dz); if (d < 0.2 || d > 14) return;
      var ang = Math.acos(Math.max(-1, Math.min(1, (dx * fx + dz * fz) / d)));
      if (ang < mejorAng) { mejorAng = ang; mejor = o; }
    });
    return mejor;
  }
  // ---------- guía sistémica (solo terapeuta; criterios de Colodrón / Hellinger en guia-sistemica.php) ----------
  var guiaT = null, guiaVer = 0;
  function pedirGuia() {
    if (!CFG.esTerapeuta || !$('m-guia-c')) return;
    clearTimeout(guiaT); guiaT = setTimeout(function () {
      var fs = state.figuras.map(function (f) { return { id: f.id, rol: f.rol, nombre: f.nombre || '', x: f.x, z: f.z, rot: f.rot, desc: f.desc || '' }; });
      var v = ++guiaVer;
      api('guia', { cuerpo: { figuras: fs, tema: state.tema || '', sel: state.sel || 0 } }).then(function (g) { if (v === guiaVer) pintarGuia(g); }).catch(function () {});
    }, 700);
  }
  function pintarGuia(g) {
    var c = $('m-guia-c'); c.textContent = '';
    var fs = el('div', 'm-gfase'); var b = el('b', null, 'Fase ' + g.fase.n + '/5 · ' + g.fase.titulo + '. '); fs.appendChild(b); fs.appendChild(document.createTextNode(g.fase.tip)); c.appendChild(fs);
    if (g.faltan && g.faltan.length) c.appendChild(el('p', 'm-mut', 'Temas de consulta sin figura en la mesa: ' + g.faltan.join(', ') + '.'));
    if (!g.hallazgos.length) c.appendChild(el('p', 'm-mut', 'Aún no hay pistas. Ubica a «Yo» y a las personas clave, y escribe qué expresa cada figura.'));
    g.hallazgos.slice(0, 8).forEach(function (h) {
      var d = el('div', 'm-gh' + (h.pos ? ' pos' : h.prio >= 3 ? ' p3' : '')); d.appendChild(el('div', null, '👁 ' + h.ter));
      if (h.preg) d.appendChild(el('small', null, '❓ ' + h.preg));
      if (h.frases && h.frases[0]) d.appendChild(el('small', 'fr', '🗣 «' + h.frases[0][1] + '»'));
      if (h.orden) d.appendChild(el('small', null, '🧭 ' + h.orden));
      c.appendChild(d);
    });
    c.appendChild(el('p', 'm-gpie', 'Guía para tu criterio, no un diagnóstico. Propón con «me parece que…», no interpretes ni discutas; si algo no resuena, suéltalo. Al cerrar: recapitula, advierte de posibles efectos y retírate.'));
  }
  function frases() {
    pedirGuia();
    var cont = $('m-frases'), f = porId(state.sel); cont.textContent = '';
    if (!f) { cont.appendChild(el('p', 'm-mut', 'Selecciona una figura. Si está mirando a otra, verás frases que le puede decir.')); return; }
    if (oculto()) { cont.appendChild(el('p', 'm-mut', 'Las frases aparecen cuando tu terapeuta revele los roles de los representantes.')); return; }
    var b = objetivoDeMirada(f), lista, titulo;
    if (b) { titulo = etiqueta(f) + ' mira a ' + etiqueta(b) + '. Puede decirle, en voz alta y con calma:'; lista = FRASES[b.rol] || FRASES.otro; }
    else { titulo = etiqueta(f) + ' no mira a nadie en particular. Frases para empezar:'; lista = PROPIAS[f.rol] || PROPIAS._; }
    cont.appendChild(el('p', 'm-frases-t', titulo));
    lista.forEach(function (t) { cont.appendChild(el('div', 'm-frase', '«' + t + '»')); });
  }

  // ---------- galería de personajes (miniaturas 3D) ----------
  // ---------- figuras que elige el consultante y avisos al terapeuta ----------
  var avisosPrev = -1, avisosT = null;
  function miniDe(asp) { var b = document.querySelector('#m-gal button[data-asp="' + asp + '"] img'); return b ? b.src : ''; }
  function pedirFigura(a) {
    if (!state.id) { mensaje('Guarda tu mesa una vez para poder elegir figuras.', true); return; }
    api('pedir', { cuerpo: { id: state.id, aspecto: a, nota: $('m-nota-pedido').value } }).then(function () {
      $('m-nota-pedido').value = ''; mensaje('Elegiste «' + PERS[a].et + '». Tu terapeuta la agregará a la mesa.'); leerAvisos();
    }).catch(function (e) { mensaje(e.message, true); });
  }
  function sonido() {
    try { var C = window.AudioContext || window.webkitAudioContext, c = new C(), t = c.currentTime;
      [880, 1320].forEach(function (fr, i) { var o = c.createOscillator(), g = c.createGain(); o.type = 'sine'; o.frequency.value = fr; o.connect(g); g.connect(c.destination);
        g.gain.setValueAtTime(0.0001, t + i * 0.18); g.gain.exponentialRampToValueAtTime(0.18, t + i * 0.18 + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + i * 0.18 + 0.4); o.start(t + i * 0.18); o.stop(t + i * 0.18 + 0.45); });
    } catch (e) {}
  }
  function rolSugerido(a) { return { hombre: 'padre', mujer: 'madre', abuelo: 'abuelo', abuela: 'abuela', joven_m: 'hermano', joven_f: 'hermana', nino: 'hijo', nina: 'hija', bebe: 'aborto', neutro: 'otro' }[a] || 'otro'; }
  function pintarAvisos(lista) {
    var pend = lista.filter(function (x) { return x.estado === 'pendiente'; });
    if (CFG.esTerapeuta && !state.previa) {
      var caja = $('m-avisos'), cont = $('m-avisos-lista'), fl = $('m-aviso-flot'); cont.textContent = ''; caja.hidden = !pend.length;
      pend.slice().reverse().forEach(function (x) {
        var it = el('div', 'av-it'), im = el('img'); im.src = miniDe(x.aspecto); im.alt = '';
        var tx = el('div', 'tx'); tx.appendChild(el('b', '', 'Eligió: ' + ((PERS[x.aspecto] || {}).et || x.aspecto)));
        if (x.nota) tx.appendChild(el('span', 'm-mut', '“' + x.nota + '”'));
        var sel = el('select'); sel.setAttribute('aria-label', 'Rol de la figura');
        Object.keys(ROLES).forEach(function (k) { if (ROLES[k].sim) return; var o = el('option', '', ROLES[k].et); o.value = k; sel.appendChild(o); }); sel.value = rolSugerido(x.aspecto);
        tx.appendChild(sel);
        var bt = el('div', 'av-bt'), ok = el('button', 'av-ok', 'Agregar a la mesa'), no = el('button', 'av-no', 'Descartar'); ok.type = no.type = 'button';
        ok.addEventListener('click', function () {
          var f = agregar(sel.value); if (!f) return; f.aspecto = x.aspecto; reconstruir(f); marcar(); panelSel();
          api('atender', { cuerpo: { id: state.id, sid: x.id, estado: 'agregada' } }).then(leerAvisos);
          mensaje('Figura agregada. Recuerda guardar la mesa.');
        });
        no.addEventListener('click', function () { api('atender', { cuerpo: { id: state.id, sid: x.id, estado: 'descartada' } }).then(leerAvisos); });
        bt.appendChild(ok); bt.appendChild(no); tx.appendChild(bt); it.appendChild(im); it.appendChild(tx); cont.appendChild(it);
      });
      if (pend.length > avisosPrev && avisosPrev !== -1) { sonido(); mensaje('🔔 El consultante eligió una figura.'); }
      fl.hidden = !pend.length; fl.textContent = '🔔 ' + pend.length + (pend.length === 1 ? ' figura elegida por agregar' : ' figuras elegidas por agregar');
      fl.onclick = function () { caja.scrollIntoView({ behavior: 'smooth', block: 'start' }); };
      document.title = (pend.length ? '(' + pend.length + ') ' : '') + 'Mesa sistémica 3D';
      avisosPrev = pend.length;
    } else {
      var l = $('m-elec-lista'); l.textContent = '';
      lista.slice(0, 8).forEach(function (x) { var d = el('div', 'el-it'); d.appendChild(el('span', '', (PERS[x.aspecto] || {}).et || x.aspecto)); d.appendChild(el('i', '', x.estado === 'pendiente' ? 'Esperando a tu terapeuta' : x.estado === 'agregada' ? 'Ya está en la mesa' : 'No usada')); l.appendChild(d); });
    }
  }
  var casPrev = null;
  function pintarCasillas(lista) {
    var aut = lista.filter(function (c) { return c.estado === 'autorizada'; });
    if (CFG.esTerapeuta && !state.previa) {
      var cont = $('cs-lista'); cont.textContent = '';
      lista.forEach(function (c) {
        var it = el('div', 'cs-it' + (c.estado === 'autorizada' ? ' aut' : '')); it.appendChild(el('span', 'n', c.numero));
        var t = el('span', 't', (ROLES[c.rol] ? ROLES[c.rol].et : c.rol) + (c.nombre ? ' · ' + c.nombre : ''));
        t.appendChild(el('i', '', c.estado === 'colocada' ? 'Colocada · ' + ((PERS[c.aspecto] || {}).et || '') : 'El consultante está eligiendo su personaje'));
        it.appendChild(t);
        var q = el('button', '', '✕'); q.type = 'button'; q.title = 'Quitar casilla'; q.addEventListener('click', function () { accionCasilla(c.id, 'quitar'); }); it.appendChild(q);
        cont.appendChild(it);
      });
      if (casPrev) lista.forEach(function (c) { var a = casPrev[c.id]; if (a === 'autorizada' && c.estado === 'colocada') { sonido(); mensaje('🔔 El consultante eligió el personaje del representante ' + c.numero + '.'); sincronizar(true); } });
    } else {
      var l = $('m-elec-lista'); l.textContent = ''; $('cs-vacio').hidden = lista.length > 0;
      lista.forEach(function (c) { var d = el('div', 'el-it'); d.appendChild(el('span', '', 'Representante ' + c.numero));
        d.appendChild(el('i', '', c.estado === 'espera' ? 'Esperando autorización' : c.estado === 'autorizada' ? '¡Elige su personaje!' : 'Colocado · muévelo a su lugar')); l.appendChild(d); });
      var av = $('m-aviso-con'), pri = aut[0]; state.hayAut = !!pri; av.hidden = !pri; $('m-gal').classList.toggle('llama', !!pri);
      if (pri) av.textContent = '👉 Tu terapeuta creó al Representante ' + pri.numero + '. Elige su personaje en la columna de personajes.';
      if (pri && casPrev && casPrev[pri.id] !== 'autorizada') { sonido(); mensaje('🔔 Es tu turno: elige un personaje.'); }
    }
    casPrev = {}; lista.forEach(function (c) { casPrev[c.id] = c.estado; });
  }
  function accionCasilla(cid, accion) { api('casilla_accion', { cuerpo: { id: state.id, cid: cid, accion: accion } }).then(leerCasillas).catch(function (e) { mensaje(e.message, true); }); }
  var salaPrev = null;
  function tiempoTxt(sg) { var h = Math.floor(sg / 3600), m = Math.ceil((sg % 3600) / 60); if (m === 60) { h++; m = 0; } return (h ? h + ' h ' : '') + m + ' min'; }
  function nombreCons() { return ($('m-cons').value || '').trim() || 'El consultante'; }
  function pintarSala(sa) {
    if (!sa) return;
    if (CFG.esTerapeuta) {
      var pi = $('m-presencia'), ad = $('m-admision'); if (state.previa || !sa.requerida) { pi.hidden = true; ad.hidden = true; salaPrev = sa.estado; return; }
      var n = nombreCons(); pi.hidden = false; pi.textContent = '';
      var pt = el('span', 'pt'), tx = el('span'); pi.appendChild(pt); pi.appendChild(tx);
      if (sa.estado === 'vencida') { tx.textContent = 'Sesión vencida (' + n + ')'; var rn = el('button', '', 'Admitir 3 h'); rn.type = 'button'; rn.addEventListener('click', function () { decidirSala('admitir'); }); pi.appendChild(rn); }
      else if (sa.estado === 'admitido' && sa.presente) { pt.className = 'pt on'; tx.textContent = n + ' está en la mesa' + (sa.segundos ? ' · quedan ' + tiempoTxt(sa.segundos) : ''); var mas = el('button', '', '+3 h'); mas.type = 'button'; mas.title = 'Renovar la vigencia 3 horas'; mas.addEventListener('click', function () { decidirSala('admitir'); }); pi.appendChild(mas); var sc = el('button', '', 'Sacar'); sc.type = 'button'; sc.addEventListener('click', function () { decidirSala('sacar'); }); pi.appendChild(sc); }
      else if (sa.estado === 'esperando' && sa.presente) { pt.className = 'pt es'; tx.textContent = n + ' está en la sala de espera'; }
      else if (sa.estado === 'rechazado') { tx.textContent = 'Entrada rechazada'; var ad2 = el('button', '', 'Admitir'); ad2.type = 'button'; ad2.addEventListener('click', function () { decidirSala('admitir'); }); pi.appendChild(ad2); }
      else tx.textContent = n + ' no está conectado/a';
      var pide = sa.estado === 'esperando' && sa.presente; ad.hidden = !pide;
      if (pide) {
        ad.textContent = ''; ad.appendChild(el('b', '', '🚪 ' + n + ' quiere entrar a la mesa')); ad.appendChild(el('p', '', 'Está en la sala de espera. ¿Lo/la admites?'));
        var bt = el('div', 'av-bt'), ok = el('button', 'av-ok', 'Admitir'), no = el('button', 'av-no', 'Rechazar'); ok.type = no.type = 'button';
        ok.addEventListener('click', function () { decidirSala('admitir'); }); no.addEventListener('click', function () { decidirSala('rechazar'); }); bt.appendChild(ok); bt.appendChild(no); ad.appendChild(bt);
        if (salaPrev !== 'esperando' || ad.dataset.sono !== '1') { sonido(); ad.dataset.sono = '1'; }
      } else ad.dataset.sono = '';
      salaPrev = sa.estado; return;
    }
    if (state.previa) return;
    var tg = $('m-rol-tag'); if (tg) tg.textContent = 'Tu mesa' + (sa.requerida && sa.segundos ? ' · quedan ' + tiempoTxt(sa.segundos) : '');
    var ov = $('m-sala'), bloq = sa.requerida && sa.estado !== 'admitido'; if (!bloq) state.estuvoDentro = true;
    if (bloq) {
      ov.hidden = false; var rech = sa.estado === 'rechazado';
      $('sl-t').textContent = rech ? 'Tu terapeuta no pudo admitirte ahora' : ((sa.vencida || state.estuvoDentro) ? 'Tu sesión terminó' : 'Sala de espera');
      $('sl-p').textContent = rech ? 'Puedes volver a pedir la entrada cuando estés listo/a.' : ((sa.vencida || state.estuvoDentro) ? 'Pasaron las 3 horas de tu sesión. Tu terapeuta puede admitirte de nuevo cuando lo necesiten.' : 'Tu terapeuta recibió tu solicitud y te admitirá a la mesa en un momento.' + (state.meetSala ? ' Puedes unirte a la videollamada mientras tanto.' : ''));
      $('sl-reint').hidden = !rech; var mt = $('sl-meet'); mt.hidden = !(state.meetSala && !rech); if (state.meetSala) mt.href = state.meetSala;
    } else if (!ov.hidden) {
      ov.hidden = true; sonido(); mensaje('Tu terapeuta te admitió a la mesa ✨'); sincronizar(true);
    }
    salaPrev = sa.estado;
  }
  function decidirSala(d) { api('sala_decidir', { cuerpo: { id: state.id, decision: d } }).then(leerCasillas).catch(function (e) { mensaje(e.message, true); }); }
  function leerCasillas() { if (!state.id) return; return api('casillas', {}, '&id=' + state.id).then(function (j) { pintarCasillas(j.casillas || []); pintarSala(j.sala); }).catch(function () {}); }
  function elegirCasilla(a) {
    if (!state.id) { mensaje('Guarda tu mesa una vez para continuar.', true); return; }
    var previo = state.sucio ? guardar(true) : Promise.resolve();
    previo.then(function () { return api('elegir', { cuerpo: { id: state.id, aspecto: a } }); }).then(function (j) {
      mensaje('Listo: tu figura apareció afuera, a un lado de la mesa. Tócala y llévala adentro (arrastrándola o con las flechas) al lugar que sientes.');
      return api('cargar', {}, '&id=' + state.id).then(function (r) { aplicarRemoto(r); state.version = r.version; seleccionar(null); leerCasillas(); });
    }).catch(function (e) { mensaje(e.message, true); });
  }
  function leerAvisos() { if (!state.id) return; return api('avisos', {}, '&id=' + state.id).then(function (j) { pintarAvisos(j.avisos || []); }).catch(function () {}); }
  function iniciarAvisos() { leerCasillas(); clearInterval(avisosT); avisosT = setInterval(function () { if (!document.hidden) leerCasillas(); }, 3000); }
  function construirGaleria() {
    var gal = $('m-gal'), r;
    try { r = new THREE.WebGLRenderer({ antialias: true, alpha: true, preserveDrawingBuffer: true }); } catch (e) { gal.hidden = true; return; }
    r.setSize(150, 190, false); r.setClearColor(0xf6efe1, 1);
    var sc = new THREE.Scene(); sc.add(new THREE.HemisphereLight(0xffffff, 0xd9c9a8, 1.0));
    var dl = new THREE.DirectionalLight(0xffffff, 0.8); dl.position.set(3, 5, 6); sc.add(dl);
    var cam = new THREE.PerspectiveCamera(30, 150 / 190, 0.1, 50);
    ASP_ORDEN.forEach(function (a) {
      var h = mkHumano(PERS[a]), t = h.userData.tope; sc.add(h);
      var d = Math.max(t * 1.5, 1.6) / (2 * Math.tan(15 * Math.PI / 180)) * 1.25;
      cam.position.set(d * 0.38, t * 0.55, d); cam.lookAt(0, t * 0.46, 0); r.render(sc, cam);
      var b = el('button'); b.type = 'button'; b.dataset.asp = a; b.title = PERS[a].et;
      var im = el('img'); im.alt = PERS[a].et; im.src = r.domElement.toDataURL('image/png'); b.appendChild(im); b.appendChild(document.createTextNode(PERS[a].et));
      b.addEventListener('click', function () {
        if (!esT() && !CFG.esTerapeuta) {
          var fs = porId(state.sel);
          if (!state.hayAut && fs && fs.num) { paso(); fs.aspecto = a; reconstruir(fs); marcar(); panelSel(); mensaje('Cambiaste tu personaje: ' + (PERS[a] || {}).et + '.'); return; }
          if (!state.hayAut && !fs) { mensaje('Toca tu figura en la mesa y luego elige otro personaje para cambiarla.', true); return; }
          elegirCasilla(a); return;
        }
        if (!esT()) { mensaje('En la vista previa no se envían figuras.', true); return; }
        var f = porId(state.sel); if (!f) { mensaje('Primero toca una figura en la mesa y luego elige su personaje.', true); return; }
        paso(); f.aspecto = a; reconstruir(f); marcar(); panelSel();
      });
      gal.appendChild(b); sc.remove(h);
    });
    if (CFG.esTerapeuta) {   // símbolos del sistema: solo en la galería del terapeuta; al tocar uno se agrega a la mesa
      gal.appendChild(el('h4', '', '✦ Símbolos'));
      Object.keys(ROLES).filter(function (k) { return ROLES[k].sim; }).forEach(function (k) {
        var h = mkSimbolo(ROLES[k].sim, ROLES[k]), t = h.userData.tope; sc.add(h);
        var d = Math.max(t * 1.5, 1.6) / (2 * Math.tan(15 * Math.PI / 180)) * 1.25;
        cam.position.set(d * 0.38, t * 0.55, d); cam.lookAt(0, t * 0.46, 0); r.render(sc, cam);
        var b = el('button'); b.type = 'button'; b.dataset.sim = k; b.title = ROLES[k].et + ' (solo tú lo ves)';
        var im = el('img'); im.alt = ROLES[k].et; im.src = r.domElement.toDataURL('image/png'); b.appendChild(im); b.appendChild(document.createTextNode(ROLES[k].et));
        b.addEventListener('click', function () { if (!esT()) { mensaje('En la vista previa no se agregan figuras.', true); return; } paso(); agregar(k); });
        gal.appendChild(b); sc.remove(h);
      });
    }
    r.dispose(); if (r.forceContextLoss) r.forceContextLoss();
  }

  // ---------- diagrama descargable (estilo caricatura) ----------
  function hexc(c) { return '#' + ('000000' + c.toString(16)).slice(-6); }
  function rr(g, x, y, w, h, r) { g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r); g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath(); }
  function envolver(g, texto, maxW) {
    var pal = String(texto).split(' '), ln = [], act = '';
    pal.forEach(function (w) { var t = act ? act + ' ' + w : w; if (g.measureText(t).width > maxW && act) { ln.push(act); act = w; } else act = t; });
    if (act) ln.push(act); return ln;
  }
  var INK = '#211A33';
  function avatar2D(g, cx, y, u, f, nitido) {
    var R = ROLES[f.rol], t = f.tam || 1, op = R.opaca || 1;
    g.save(); g.translate(cx, y); g.globalAlpha = op; g.lineJoin = 'round'; g.lineCap = 'round';
    if (f.acostado) { g.translate(0, -u * 0.35 * t); g.rotate(-Math.PI / 2); g.translate(0, 0); }
    g.scale(t, t); g.lineWidth = 3.2 / t; g.strokeStyle = INK;
    if (R.roca) {
      g.fillStyle = '#3a3640'; g.beginPath(); [[-.6, 0], [-.7, -.55], [-.2, -1.0], [.45, -.9], [.7, -.4], [.55, 0]].forEach(function (p, i) { g[i ? 'lineTo' : 'moveTo'](p[0] * u * .6, p[1] * u * .9); }); g.closePath(); g.fill(); g.stroke();
      g.fillStyle = '#fff'; g.font = '700 ' + u * .5 + 'px Poppins,Arial'; g.textAlign = 'center'; g.fillText('!', 0, -u * .3); g.restore(); return;
    }
    if (R.sim) { g.fillStyle = '#' + ('000000' + R.color.toString(16)).slice(-6); g.beginPath(); g.arc(0, -u * .45, u * .42, 0, 6.2832); g.fill(); g.stroke(); g.fillStyle = '#fff'; g.font = '700 ' + u * .5 + 'px Poppins,Arial'; g.textAlign = 'center'; g.fillText(R.emo, 0, -u * .28); g.restore(); return; }
    if (R.cubo) { g.fillStyle = '#8c2f39'; rr(g, -u * .3, -u * .6, u * .6, u * .6, 8); g.fill(); g.stroke(); g.restore(); return; }
    var p = look(f), a = Math.max(p.alto, 0.5), hs = p.hs || 1.1, S = u * a; // S = altura de referencia
    var piel = hexc(p.piel), ropa = hexc(p.ropa), pant = hexc(p.pant || 0x3a3a4a), pelo = hexc(p.pelo);
    var legL = S * 0.36, torsoH = S * 0.38, hr = S * 0.15 * hs;
    // piernas / falda
    if (p.falda) { g.fillStyle = piel; [-1, 1].forEach(function (sg) { rr(g, sg * S * .07 - S * .03, -legL, S * .06, legL, 4); g.fill(); g.stroke(); });
      g.fillStyle = ropa; g.beginPath(); g.moveTo(-S * .12, -legL - torsoH * .1); g.lineTo(S * .12, -legL - torsoH * .1); g.lineTo(S * .22, -legL * .75); g.lineTo(-S * .22, -legL * .75); g.closePath(); g.fill(); g.stroke(); }
    else { g.fillStyle = pant; [-1, 1].forEach(function (sg) { rr(g, sg * S * .065 - S * .05, -legL, S * .1, legL, 5); g.fill(); g.stroke(); }); }
    g.fillStyle = INK; [-1, 1].forEach(function (sg) { rr(g, sg * S * .065 - S * .06, -S * .03, S * .12, S * .04, 3); g.fill(); });
    // brazos
    g.strokeStyle = INK; [-1, 1].forEach(function (sg) {
      g.lineWidth = S * 0.085 + 3.2; g.beginPath(); g.moveTo(sg * S * .14, -legL - torsoH * .88); g.lineTo(sg * S * .26, -legL - torsoH * .12); g.stroke();
      g.strokeStyle = ropa; g.lineWidth = S * 0.085; g.beginPath(); g.moveTo(sg * S * .14, -legL - torsoH * .88); g.lineTo(sg * S * .26, -legL - torsoH * .12); g.stroke(); g.strokeStyle = INK;
      g.fillStyle = piel; g.lineWidth = 3; g.beginPath(); g.arc(sg * S * .26, -legL - torsoH * .08, S * .045, 0, 7); g.fill(); g.stroke(); });
    // torso
    g.lineWidth = 3.2 / t; g.fillStyle = ropa; rr(g, -S * .16, -legL - torsoH, S * .32, torsoH, S * .08); g.fill(); g.stroke();
    // cabeza
    var hy = -legL - torsoH - hr * 0.85;
    if (p.pe === 'largo') { g.fillStyle = pelo; rr(g, -hr * 1.12, hy - hr * .9, hr * 2.24, hr * 2.7, hr * .8); g.fill(); g.stroke(); }
    if (p.pe === 'mono') { g.fillStyle = pelo; g.beginPath(); g.arc(0, hy - hr * 1.1, hr * .38, 0, 7); g.fill(); g.stroke(); }
    g.fillStyle = piel; g.beginPath(); g.arc(0, hy, hr, 0, 7); g.fill(); g.stroke();
    if (p.pe !== 'calvo') { g.fillStyle = pelo; g.beginPath(); g.arc(0, hy, hr * 1.02, Math.PI * 1.02, Math.PI * 1.98); g.quadraticCurveTo(hr * .4, hy - hr * .55, -hr * 1.0, hy - hr * .2); g.closePath(); g.fill(); g.stroke(); }
    else if (p.pelo === 0xcfcfd6) { g.fillStyle = pelo; [-1, 1].forEach(function (sg) { g.beginPath(); g.arc(sg * hr * .98, hy - hr * .1, hr * .24, 0, 7); g.fill(); g.stroke(); }); }
    // cara
    var ey = hy + hr * .05;
    [-1, 1].forEach(function (sg) { g.fillStyle = '#fff'; g.lineWidth = 2; g.beginPath(); g.arc(sg * hr * .38, ey, hr * .26, 0, 7); g.fill(); g.stroke(); g.fillStyle = INK; g.beginPath(); g.arc(sg * hr * .38, ey + hr * .02, hr * .12, 0, 7); g.fill(); });
    g.lineWidth = 2.4; g.beginPath(); g.arc(0, hy + hr * .32, hr * .28, 0.15 * Math.PI, 0.85 * Math.PI); g.stroke();
    g.fillStyle = 'rgba(224,120,143,.35)'; [-1, 1].forEach(function (sg) { g.beginPath(); g.arc(sg * hr * .62, hy + hr * .3, hr * .15, 0, 7); g.fill(); });
    if (p.lentes) { g.lineWidth = 2.6; [-1, 1].forEach(function (sg) { g.beginPath(); g.arc(sg * hr * .38, ey, hr * .34, 0, 7); g.stroke(); }); g.beginPath(); g.moveTo(-hr * .04, ey); g.lineTo(hr * .04, ey); g.stroke(); }
    if (p.bigote) { g.fillStyle = pelo; g.beginPath(); g.ellipse(0, hy + hr * .25, hr * .32, hr * .1, 0, 0, 7); g.fill(); }
    g.restore();
  }

  function analizar() {
    var F = state.figuras, yo = null, r = { orden: [], lealtad: [], excl: { m: [], f: [], n: [] }, flechas: [] };
    F.forEach(function (f) { if (!yo && f.rol === 'yo') yo = f; });
    var GEN = { abuelo: 0, abuela: 0, padre: 1, madre: 1, tio: 1, tia: 1, adulto: 1, yo: 2, hermano: 2, hermana: 2, pareja: 2, hijo: 3, hija: 3, nino: 3 };
    var dist = function (a, b) { return Math.hypot(a.x - b.x, a.z - b.z); };
    var ang = function (a, b) { var dx = b.x - a.x, dz = b.z - a.z, d = Math.hypot(dx, dz); if (d < 0.01) return 0; return Math.acos(Math.max(-1, Math.min(1, (dx * Math.sin(a.rot) + dz * Math.cos(a.rot)) / d))) * 180 / Math.PI; };
    var sin = { excluido: 1, fallecido: 1, aborto: 1 };
    F.forEach(function (a) { F.forEach(function (b) {
      if (a === b || GEN[a.rol] == null || GEN[b.rol] == null) return;
      if (GEN[a.rol] < GEN[b.rol] && a.z < b.z - 1.0) r.orden.push(etiqueta(a) + ' (generación anterior) está más adelante que ' + etiqueta(b) + ': los que llegaron primero van detrás.');
    }); });
    F.forEach(function (f) {
      var rz = [], nm = etiqueta(f);
      if (f.rol === 'excluido') rz.push('excluido/a o ausente'); if (f.rol === 'fallecido') rz.push('fallecido/a'); if (f.rol === 'aborto') rz.push('no nacido (aborto)');
      if (f.acostado) rz.push('acostado/a'); if (yo && f !== yo && dist(f, yo) >= 5.5) rz.push('lejos de «Yo»'); if (yo && f !== yo && dist(f, yo) > .2 && ang(f, yo) > 120) rz.push('de espaldas a «Yo»');
      if (rz.length) { var g = genero(f); r.excl[g === 'm' ? 'm' : g === 'f' ? 'f' : 'n'].push(nm + ': ' + rz.join(', ')); }
      if ((f.tam || 1) >= 1.3) r.orden.push(nm + ' se ve grande (' + Math.round(f.tam * 100) + '%): puede indicar peso o poder en el sistema.');
      if ((f.tam || 1) <= 0.75) r.orden.push(nm + ' se ve pequeño/a (' + Math.round(f.tam * 100) + '%): puede indicar que se siente chico/a o menos tenido/a en cuenta.');
      F.forEach(function (e) {
        if (e === f || !sin[e.rol]) return; var d = dist(f, e);
        if (ang(f, e) < 40 && d > .2) { r.lealtad.push(nm + ' mira a ' + etiqueta(e) + ': posible lealtad oculta con quien no tiene lugar.'); r.flechas.push([f.id, e.id]); }
        else if (d <= 1.8) r.lealtad.push(nm + ' está muy cerca de ' + etiqueta(e) + ': acompaña a quien fue excluido/a.');
      });
      F.forEach(function (c) { if (c.rol === 'culpa' && c !== f && dist(f, c) <= 2 && ang(f, c) < 60) r.lealtad.push(nm + ' está junto a la culpa: puede estar cargando algo que no es suyo.'); });
    });
    F.forEach(function (a) { if (a.rol === 'padre') F.forEach(function (b) { if (b.rol === 'madre') { var d = dist(a, b);
      if (d >= 5) r.orden.push('Padre y madre están lejos entre sí: la pareja parental está distanciada.'); if (ang(a, b) > 110 && ang(b, a) > 110) r.orden.push('Padre y madre se dan la espalda.'); } }); });
    return r;
  }

  function diagrama() {
    var ocu = oculto(), F = state.figuras.slice(), A = ocu ? { orden: [], lealtad: [], excl: { m: [], f: [], n: [] }, flechas: [] } : analizar();
    var FILAS = ocu ? [{ t: 'Representantes', r: null }] : [
      { t: 'Abuelos y ancestros', r: ['abuelo', 'abuela'] }, { t: 'Padres y su generación', r: ['padre', 'madre', 'tio', 'tia', 'adulto'] },
      { t: 'Mi generación', r: ['yo', 'hermano', 'hermana', 'pareja'] }, { t: 'Hijos', r: ['hijo', 'hija', 'nino'] },
      { t: 'Sin lugar visible', r: ['fallecido', 'excluido', 'aborto'] }, { t: 'Cargas y temas', r: ['culpa', 'sintoma', 'otro'] }, { t: 'Símbolos del sistema', r: ['salud', 'enfermedad', 'dinero', 'conflicto', 'lealtad', 'ancestro'] }];
    FILAS.forEach(function (fl) { fl.f = F.filter(function (f) { return fl.r ? fl.r.indexOf(f.rol) >= 0 : true; }); });
    FILAS = FILAS.filter(function (fl) { return fl.f.length; });
    var W = 1500, ROWH = 310, M = 48, top = 170, med = document.createElement('canvas').getContext('2d'); med.font = '400 19px Lora,Georgia,serif';
    // tarjetas de texto
    var tarjetas = [];
    if (!ocu) {
      var rec = function (l) { l = l.filter(function (x, i) { return l.indexOf(x) === i; }); return l.length > 8 ? l.slice(0, 8).concat(['…y ' + (l.length - 8) + ' observaciones más en la mesa.']) : l; };
      A.orden = rec(A.orden); A.lealtad = rec(A.lealtad);
      tarjetas.push({ t: 'Orden y alteraciones', c: '#C2607D', l: A.orden.length ? A.orden : ['No se ven alteraciones claras en el orden de la mesa.'] });
      tarjetas.push({ t: 'Lealtades familiares', c: '#7a5aa8', l: A.lealtad.length ? A.lealtad : ['No se ven lealtades evidentes hacia personas excluidas.'] });
    }
    var cw = (W - 2 * M - 30) / 2, hT = 0;
    function altoT(c) { var n = 0; c.l.forEach(function (x) { n += envolver(med, '• ' + x, cw - 44).length; }); return 64 + n * 27 + 16; }
    var altosT = tarjetas.map(altoT); for (var q = 0; q < tarjetas.length; q += 2) hT += Math.max(altosT[q], altosT[q + 1] || 0) + 22;
    var exc = null; if (!ocu) {
      var cm = { t: 'Exclusiones masculinas (' + A.excl.m.length + ')', c: '#3b6ea5', l: A.excl.m.length ? A.excl.m : ['Ninguna visible.'] };
      var cf = { t: 'Exclusiones femeninas (' + A.excl.f.length + ')', c: '#d86a8d', l: A.excl.f.length ? A.excl.f : ['Ninguna visible.'] };
      exc = [cm, cf]; if (A.excl.n.length) exc.push({ t: 'Sin género definido (' + A.excl.n.length + ')', c: '#7d7a8c', l: A.excl.n });
      var h2 = 0; exc.forEach(function (c) { c.h = altoT(c); }); for (var k = 0; k < exc.length; k += 2) h2 += Math.max(exc[k].h, exc[k + 1] ? exc[k + 1].h : 0) + 22; hT += h2 + 60;
    }
    var H = top + FILAS.length * ROWH + hT + 130;
    var cv = document.createElement('canvas'); cv.width = W; cv.height = H; var g = cv.getContext('2d');
    var bg = g.createLinearGradient(0, 0, W, H); bg.addColorStop(0, '#fff8ec'); bg.addColorStop(1, '#f3ecfb'); g.fillStyle = bg; g.fillRect(0, 0, W, H);
    // confeti (gotas de colores)
    var cols = ['#4aa3a0', '#f0914a', '#3b6ea5', '#6fb585', '#e58aa8', '#F5C343'];
    for (var i = 0; i < 26; i++) { var px = (i * 197 + 60) % W, py = 190 + (i * 331) % (H - 330); g.fillStyle = cols[i % 6]; g.globalAlpha = .16; g.beginPath(); g.moveTo(px, py - 16); g.quadraticCurveTo(px + 14, py + 4, px, py + 16); g.quadraticCurveTo(px - 14, py + 4, px, py - 16); g.fill(); }
    g.globalAlpha = 1;
    // encabezado
    var hg = g.createLinearGradient(0, 0, W, 0); hg.addColorStop(0, '#211A33'); hg.addColorStop(.6, '#463058'); hg.addColorStop(1, '#C2607D'); g.fillStyle = hg; g.fillRect(0, 0, W, 138);
    g.fillStyle = '#fff'; g.textBaseline = 'alphabetic'; g.font = '700 38px Poppins,Arial'; g.fillText('Diagrama de orden y lealtades familiares', M, 62);
    g.font = '400 20px Lora,Georgia,serif'; g.fillStyle = 'rgba(255,255,255,.9)';
    var sub = [($('m-titulo').value.trim() || 'Mesa sistémica'), $('m-cons').value.trim(), new Date().toLocaleDateString('es-CO', { day: 'numeric', month: 'long', year: 'numeric' })].filter(Boolean).join('  ·  ');
    g.fillText(sub, M, 100); g.font = '600 16px Poppins,Arial'; g.fillStyle = '#F5C343'; g.textAlign = 'right'; g.fillText('Aprender a Vivir Contigo · Reconoce tu esencia', W - M, 100); g.textAlign = 'left';
    // filas
    var centros = {}, y0 = top;
    FILAS.forEach(function (fl, ri) {
      var y = y0 + ri * ROWH;
      g.fillStyle = 'rgba(255,255,255,.78)'; rr(g, M, y, W - 2 * M, ROWH - 22, 26); g.fill(); g.strokeStyle = '#eadfc9'; g.lineWidth = 2; g.stroke();
      g.fillStyle = '#211A33'; rr(g, M + 16, y + 14, 250, 34, 17); g.fill(); g.fillStyle = '#F5C343'; g.font = '600 16px Poppins,Arial'; g.fillText(fl.t, M + 32, y + 37);
      if (ri < FILAS.length - 1) { g.fillStyle = '#C2607D'; g.beginPath(); g.moveTo(W / 2 - 14, y + ROWH - 22); g.lineTo(W / 2 + 14, y + ROWH - 22); g.lineTo(W / 2, y + ROWH - 4); g.closePath(); g.fill(); }
      var n = fl.f.length, sp = Math.min(210, (W - 2 * M - 120) / n), x0 = W / 2 - sp * (n - 1) / 2;
      fl.f.forEach(function (f, i) {
        var cx = x0 + i * sp, base = y + 240; centros[f.id] = { x: cx, y: base - 95 };
        g.save(); g.fillStyle = 'rgba(33,26,51,.12)'; g.beginPath(); g.ellipse(cx, base + 2, 56 * (f.tam || 1), 10, 0, 0, 7); g.fill(); g.restore();
        avatar2D(g, cx, base, 116, f);
        g.textAlign = 'center'; g.fillStyle = INK; g.font = '600 17px Poppins,Arial'; g.fillText(etiqueta(f), cx, base + 26, sp - 8);
        var tags = []; if (f.acostado) tags.push('acostado/a'); if ((f.tam || 1) >= 1.3) tags.push('grande'); if ((f.tam || 1) <= .75) tags.push('pequeño/a');
        var o = (ocu ? null : f); if (o && A.flechas.some(function (a) { return a[0] === f.id; })) tags.push('lealtad');
        if (tags.length) { g.font = '500 13px Poppins,Arial'; g.fillStyle = '#C2607D'; g.fillText(tags.join(' · '), cx, base + 44, sp - 8); }
        g.textAlign = 'left';
      });
    });
    // flechas de lealtad
    g.setLineDash([9, 7]); g.strokeStyle = '#C2607D'; g.lineWidth = 3;
    A.flechas.forEach(function (fl) { var a = centros[fl[0]], b = centros[fl[1]]; if (!a || !b) return;
      g.beginPath(); g.moveTo(a.x, a.y); g.quadraticCurveTo((a.x + b.x) / 2 + 60, (a.y + b.y) / 2 - 40, b.x, b.y); g.stroke();
      var ang0 = Math.atan2(b.y - a.y, b.x - a.x); g.setLineDash([]); g.fillStyle = '#C2607D'; g.beginPath(); g.moveTo(b.x, b.y); g.lineTo(b.x - 14 * Math.cos(ang0 - .4), b.y - 14 * Math.sin(ang0 - .4)); g.lineTo(b.x - 14 * Math.cos(ang0 + .4), b.y - 14 * Math.sin(ang0 + .4)); g.fill(); g.setLineDash([9, 7]); });
    g.setLineDash([]);
    // tarjetas
    function tarjeta(c, x, y, w) {
      g.fillStyle = '#fff'; rr(g, x, y, w, c.h || altoT(c), 22); g.fill(); g.strokeStyle = c.c; g.lineWidth = 3; g.stroke();
      g.fillStyle = c.c; rr(g, x, y, w, 46, 22); g.fill(); g.fillRect(x, y + 24, w, 22);
      g.fillStyle = '#fff'; g.font = '700 19px Poppins,Arial'; g.fillText(c.t, x + 20, y + 31);
      g.fillStyle = INK; g.font = '400 19px Lora,Georgia,serif'; var yy = y + 78;
      c.l.forEach(function (t) { envolver(g, '• ' + t, w - 44).forEach(function (ln) { g.fillText(ln, x + 22, yy); yy += 27; }); });
    }
    var yy = top + FILAS.length * ROWH + 10;
    function bloque(arr, hs) { for (var k = 0; k < arr.length; k += 2) { var h0 = Math.max(hs[k], hs[k + 1] || 0); arr[k].h = h0; tarjeta(arr[k], M, yy, cw); if (arr[k + 1]) { arr[k + 1].h = h0; tarjeta(arr[k + 1], M + cw + 30, yy, cw); } yy += h0 + 22; } }
    if (!ocu) { bloque(tarjetas, altosT); yy += 8;
      g.fillStyle = INK; g.font = '700 22px Poppins,Arial'; g.fillText('Exclusiones según el género', M, yy + 22); yy += 40;
      bloque(exc, exc.map(function (c) { return c.h; }));
      var nm = A.excl.m.length, nf = A.excl.f.length; g.font = 'italic 400 19px Lora,Georgia,serif'; g.fillStyle = '#6b6478';
      g.fillText(nm === nf ? 'Hay un balance entre exclusiones masculinas y femeninas.' : (nm > nf ? 'Predominan las exclusiones masculinas.' : 'Predominan las exclusiones femeninas.'), M, yy + 18); yy += 34;
    } else { g.fillStyle = '#6b6478'; g.font = 'italic 400 19px Lora,Georgia,serif'; g.fillText('Los roles están ocultos: el diagrama de órdenes y lealtades se completa cuando tu terapeuta los revele.', M, yy + 20); yy += 40; }
    g.fillStyle = '#6b6478'; g.font = '400 14px Lora,Georgia,serif';
    g.fillText('Ejercicio complementario y de reflexión: no es un diagnóstico clínico ni reemplaza un acompañamiento terapéutico. El tamaño de cada personaje muestra cómo lo percibió la persona.', M, H - 34, W - 2 * M);
    var a = document.createElement('a'); a.download = ($('m-titulo').value.trim() || 'mesa-sistemica').replace(/[^\w\-áéíóúñÁÉÍÓÚÑ ]+/g, '').replace(/\s+/g, '-') + '-diagrama.png';
    a.href = cv.toDataURL('image/png'); document.body.appendChild(a); a.click(); a.remove();
  }

  // ---------- guardar ----------
  var msgT;
  function mensaje(t, err) { var m = $('m-msg'); m.textContent = t; m.className = 'm-msg ' + (err ? 'err' : 'ok'); clearTimeout(msgT); if (!err) msgT = setTimeout(function () { m.textContent = ''; }, 4000); }
  var autoT = null;
  function marcar() { pedirGuia(); state.sucio = true; if (state.vivo && state.id && !state.previa) { clearTimeout(autoT); autoT = setTimeout(function () { if (state.sucio && !arrastre) guardar(true); else if (state.sucio) autoT = setTimeout(function () { guardar(true); }, 1500); }, 2500); } }
  // Sincronización en vivo: trae los cambios que hizo la otra persona
  function aplicarRemoto(j) {
    var d = j.datos || {}, selPrev = state.sel; if (j.ahora) state.desfase = j.ahora - Date.now() / 1000; state.cerrada = !!j.cerrada; pintarCerrada();
    Object.keys(objs).forEach(function (k) { figGrupo.remove(objs[k].grupo); delete objs[k]; });
    state.figuras = []; state.sig = 1;
    state.ciego = !!d.ciego; state.revelado = !!d.revelado;
    (d.figuras || []).forEach(function (f) { if (ROLES[f.rol]) agregar(f.rol, f); });
    var act = document.activeElement;
    if (act !== $('m-notas') && act !== $('m-notas-ter') && act !== $('m-meet')) { $('m-notas').value = d.notas || ''; if (CFG.esTerapeuta) $('m-notas-ter').value = d.notas_ter || ''; $('m-meet').value = d.meet || ''; }
    $('m-ciego').checked = state.ciego; $('m-revelado').checked = state.revelado; $('m-sala-on').checked = !!j.sala_activa; $('m-fila-rev').hidden = !state.ciego; $('m-ciego-aviso').hidden = !oculto(); $('m-b-roles').hidden = oculto();
    refrescarEtiquetas(); if (selPrev && porId(selPrev)) seleccionar(selPrev); else { state.sel = null; panelSel(); frases(); }
    $('m-meet').dispatchEvent(new Event('input'));
  }
  function sincronizar(forzar) {
    if ((!state.vivo && forzar !== true) || !state.id || state.sucio || arrastre || state.previa || (document.hidden && forzar !== true)) return;
    api('cargar', {}, '&id=' + state.id).then(function (j) {
      if (state.sucio || arrastre) return;
      if (state.version && j.version !== state.version) { aplicarRemoto(j); mensaje('Mesa actualizada ✨'); }
      state.version = j.version;
    }).catch(function () {});
  }
  function miniatura() {
    renderer.render(scene, camera);
    var c = document.createElement('canvas'); c.width = 280; c.height = 160; var g = c.getContext('2d');
    var sw = canvas.width, sh = canvas.height, r = 280 / 160, w = Math.min(sw, sh * r), h = w / r;
    g.drawImage(canvas, (sw - w) / 2, (sh - h) / 2, w, h, 0, 0, 280, 160);
    return c.toDataURL('image/jpeg', 0.7);
  }
  function guardar(auto) {
    var titulo = $('m-titulo').value.trim(); if (!titulo) { if (auto !== true) { mensaje('Escribe un título para tu mesa.', true); $('m-titulo').focus(); } return Promise.resolve(); }
    var b = $('m-guardar'); b.disabled = true;
    return api('guardar', { cuerpo: { id: state.id, titulo: titulo, tema: $('m-tema').value, miniatura: (auto === true) ? '' : miniatura(), consultante_email: CFG.esTerapeuta ? $('m-email').value.trim() : '',
      datos: { figuras: state.figuras.map(function (f) { return { id: f.id, rol: f.rol, nombre: f.nombre, x: f.x, z: f.z, rot: f.rot, tam: f.tam, acostado: !!f.acostado, aspecto: aspectoDe(f), desc: f.desc || '', num: f.num || 0 }; }),
               ciego: state.ciego, revelado: state.revelado, sala: $('m-sala-on').checked, consultante: $('m-cons').value.trim(), notas: $('m-notas').value.trim(), notas_ter: $('m-notas-ter').value.trim(), meet: $('m-meet').value.trim() } } })
      .then(function (j) { state.id = j.id; state.sucio = false; if (j.version) state.version = j.version; if (j.revertido) state.version = 'x'; history.replaceState(null, '', '/mesa-sistemica.php?id=' + j.id); $('m-borrar').hidden = false; if (auto !== true) mensaje('Mesa guardada.'); })
      .catch(function (e) { mensaje(e.message, true); }).then(function () { b.disabled = false; });
  }
  function ocultarAyuda() { var a = $('m-ayuda'); if (a) a.style.opacity = 0; }

  // ---------- arranque ----------
  function arrancar() {
    iniciarEscena();
    var sT = $('m-tema'); Object.keys(TEMAS).forEach(function (k) { sT.appendChild(new Option(TEMAS[k], k)); });
    $('m-fila-cons').hidden = !CFG.esTerapeuta; $('m-fila-meet').hidden = !CFG.esTerapeuta; $('m-fila-ter').hidden = !CFG.esTerapeuta;
    construirGaleria();
    var roles = $('m-roles');
    Object.keys(ROLES).forEach(function (k) {
      var b = el('button', 'm-rol'); b.type = 'button'; var i = el('i'); i.style.background = '#' + ('000000' + ROLES[k].color.toString(16)).slice(-6);
      b.appendChild(i); b.appendChild(document.createTextNode(ROLES[k].et)); b.addEventListener('click', function () { paso(); agregar(k); }); (ROLES[k].sim ? $('m-simbolos') : roles).appendChild(b);
    });
    (function () {
      var cont = $('m-desc-chips'), ta = $('m-desc');
      function cambio() { var f = porId(state.sel); if (!f || state.previa) return; f.desc = ta.value.trim().slice(0, 200); refrescarEtiqueta(f); burbuja(f); marcar(); }
      CHIPS_DESC.forEach(function (t) { var b = el('button', '', t); b.type = 'button'; b.addEventListener('click', function () { var v = ta.value.trim(); if (v.toLowerCase().indexOf(t.toLowerCase()) >= 0) return; ta.value = (v ? v.replace(/[,;.]\s*$/, '') + ', ' : '') + t.toLowerCase(); if (ta.value.length > 200) ta.value = ta.value.slice(0, 200); cambio(); }); cont.appendChild(b); });
      ta.addEventListener('input', cambio);
    })();
    $('m-nombre').addEventListener('input', function () { var f = porId(state.sel); if (!f) return; f.nombre = this.value.trim(); refrescarEtiqueta(f); marcar(); frases(); });
    $('g-rot').addEventListener('input', function () { var f = porId(state.sel); if (f) setRot(f, this.value * Math.PI / 180); });
    ['g-tam', 'g-rot', 'g-izq', 'g-der', 'g-acostado'].forEach(function (i) { $(i).addEventListener('pointerdown', paso); });
    $('g-mirar').addEventListener('focus', paso);
    $('g-igualar').addEventListener('click', function () { paso(); state.figuras.forEach(function (f) { f.tam = 1; aplicarForma(f); }); marcar(); panelSel(); mensaje('Todas las figuras quedaron del mismo tamaño.'); });
    $('v-deshacer').addEventListener('click', deshacer); $('v-rehacer').addEventListener('click', rehacer); $('p-des').addEventListener('click', deshacer); $('p-reh').addEventListener('click', rehacer);
    ['p-des', 'p-reh'].forEach(function (i) { $(i).addEventListener('pointerdown', function (e) { e.stopPropagation(); }); });
    // Tecla Supr: solo el terapeuta elimina la figura seleccionada
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Delete' || !CFG.esTerapeuta || !esT() || state.sel == null || oculto() || /INPUT|TEXTAREA|SELECT/.test((e.target.tagName || ''))) return;
      e.preventDefault(); var f = porId(state.sel); var nom = f ? (f.nombre || ROLES[f.rol].et) : ''; paso(); quitar(state.sel); mensaje('Figura eliminada' + (nom ? ': ' + nom : '') + '.');
    });
    document.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey) || /INPUT|TEXTAREA|SELECT/.test((e.target.tagName || ''))) return;
      var k = (e.key || '').toLowerCase(); if (k === 'z' && !e.shiftKey) { e.preventDefault(); deshacer(); } else if (k === 'y' || (k === 'z' && e.shiftKey)) { e.preventDefault(); rehacer(); }
    });
    // Vista compartida: el terapeuta muestra su cámara; el consultante la sigue mientras esté activada
    (function () {
      var ultimo = '', ultimoT = 0, sig = true, activa = false, ban = $('m-vista-con'), off = $('m-vista-off');
      function cam() { var p = camera.position, t = controls.target, r = function (n) { return Math.round(n * 100) / 100; }; return { px: r(p.x), py: r(p.y), pz: r(p.z), tx: r(t.x), ty: r(t.y), tz: r(t.z) }; }
      if (CFG.esTerapeuta) {
        var chk = $('v-compartir');
        function enviar(act) { if (!state.id) return; var c = cam(); ultimo = JSON.stringify(c); ultimoT = Date.now(); api('vista_set', { cuerpo: { id: state.id, activo: act ? 1 : 0, cam: c } }).catch(function () {}); }
        chk.addEventListener('change', function () { if (!state.id) { chk.checked = false; mensaje('Guarda la mesa primero para compartir tu vista.', true); return; } enviar(chk.checked); mensaje(chk.checked ? 'Tu vista se está mostrando al consultante.' : 'Dejaste de compartir tu vista.'); });
        setInterval(function () { if (!chk.checked || state.previa || !state.id) return; var k = JSON.stringify(cam()); if (k !== ultimo || Date.now() - ultimoT > 8000) enviar(true); }, 400);
        window.addEventListener('pagehide', function () { if (chk.checked && state.id) { try { fetch('/mesa-sistemica.php?api=vista_set', { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'X-CSRF': CFG.csrf, 'Content-Type': 'application/json' }, body: JSON.stringify({ id: state.id, activo: 0, cam: cam() }) }); } catch (e) {} } });
      } else {
        off.addEventListener('click', function () { sig = !sig; off.textContent = sig ? 'Ver a mi manera' : 'Seguir su vista'; controls.enabled = !sig && camLibre(); });
        setInterval(function () {
          if (!state.id || document.hidden) return;
          api('vista', {}, '&id=' + state.id).then(function (j) {
            if (j.activo && j.cam) {
              if (!activa) { activa = true; sig = true; off.textContent = 'Ver a mi manera'; }
              ban.hidden = false;
              if (sig) { controls.enabled = false; objetivoTar = new THREE.Vector3(j.cam.tx, j.cam.ty, j.cam.tz); objetivoCam = new THREE.Vector3(j.cam.px, j.cam.py, j.cam.pz); }
            } else if (activa) { activa = false; ban.hidden = true; controls.enabled = camLibre(); }
          }).catch(function () {});
        }, 800);
      }
    })();
    $('g-izq').addEventListener('click', function () { var f = porId(state.sel); if (f) setRot(f, f.rot + Math.PI / 12); });
    $('g-der').addEventListener('click', function () { var f = porId(state.sel); if (f) setRot(f, f.rot - Math.PI / 12); });
    $('g-mirar').addEventListener('change', function () {
      var f = porId(state.sel), o = porId(+this.value); if (!f || !o) return;
      setRot(f, Math.atan2(o.x - f.x, o.z - f.z)); this.value = '';
    });
    $('m-quitar').addEventListener('click', function () { if (state.sel != null) { paso(); quitar(state.sel); } });
    $('v-arriba').addEventListener('click', function () { controls.target.set(0, 0.2, 0); objetivoCam = new THREE.Vector3(0, 30, 0.01); });
    $('v-acercar').addEventListener('click', encuadrar); $('v-inicial').addEventListener('click', function () { vistaInicial(false); });
    $('v-frente').addEventListener('click', function () { controls.target.set(0, 0.9, 0); objetivoCam = new THREE.Vector3(0, 6.5, 15); });
    $('v-miradas').addEventListener('change', function () { state.miradas = this.checked; state.figuras.forEach(aplicarForma); });
    $('v-nombres').addEventListener('change', function () { state.nombres = this.checked; state.figuras.forEach(aplicarForma); });
    $('v-galeria').addEventListener('change', function () { $('m-gal').hidden = !this.checked; });
    $('v-simples').addEventListener('change', function () { state.simples = this.checked; reconstruirTodo(); });
    $('g-tam').addEventListener('input', function () { var f = porId(state.sel); if (!f) return; f.tam = this.value / 100; aplicarForma(f); textoTam(f); marcar(); });
    $('g-acostado').addEventListener('change', function () { var f = porId(state.sel); if (!f) return; f.acostado = this.checked; aplicarForma(f); marcar(); frases(); });
    $('m-email').addEventListener('input', marcar);
    function modoCiego() {
      $('m-fila-rev').hidden = !state.ciego; $('m-ciego-aviso').hidden = !oculto(); $('m-b-roles').hidden = oculto();
      refrescarEtiquetas(); reconstruirTodo(); panelSel(); frases();
    }
    $('m-ciego').addEventListener('change', function () {
      state.ciego = this.checked; if (!this.checked) { state.revelado = false; $('m-revelado').checked = false; }
      else { state.figuras.forEach(function (f) { f.aspecto = 'neutro'; }); mensaje('Las figuras quedaron neutras para que el consultante elija cada personaje.'); }
      marcar(); modoCiego();
    });
    $('m-revelado').addEventListener('change', function () { state.revelado = this.checked; marcar(); modoCiego(); });
    $('m-diagrama').addEventListener('click', diagrama);
    if ($('m-previa')) $('m-previa').addEventListener('click', function () {
      state.previa = !state.previa;
      document.body.classList.toggle('vista-ter', !state.previa);
      document.body.classList.toggle('vista-con', state.previa);
      this.textContent = state.previa ? 'Volver a vista de terapeuta' : 'Ver como consultante';
      $('m-rol-tag').textContent = state.previa ? 'Así lo ve el consultante' : 'Vista del terapeuta';
      modoCiego();
      mensaje(state.previa ? 'Vista previa: así ve la mesa el consultante.' : 'Volviste a tu vista de terapeuta.');
    });
    $('m-guardar').addEventListener('click', function () { guardar(); });
    $('m-sala-on').addEventListener('change', marcar);
    $('v-vivo').addEventListener('change', function () { state.vivo = this.checked; $('m-vivo-txt').textContent = this.checked ? 'Cambios compartidos al instante' : 'Sincronización apagada'; });
    setInterval(sincronizar, 4000);
    $('sl-reint').addEventListener('click', function () { api('sala_pedir', { cuerpo: { id: state.id } }).then(leerCasillas); });
    var csr = $('cs-rol'); Object.keys(ROLES).forEach(function (k) { if (ROLES[k].sim) return; var o = el('option', '', ROLES[k].et); o.value = k; csr.appendChild(o); }); csr.value = 'madre';
    $('cs-yo').addEventListener('click', function () {
      function crearYo() {
        var nm = ($('m-cons').value || '').trim();
        api('casilla_nueva', { cuerpo: { id: state.id, rol: 'yo', nombre: nm } }).then(function () {
          if (!$('m-sala-on').checked) { $('m-sala-on').checked = true; marcar(); }
        }).then(function () { mensaje('Listo: el consultante recibió el aviso para elegir su propia figura.'); leerCasillas(); }).catch(function (e) { mensaje(e.message, true); });
      }
      if (state.id) { crearYo(); return; }
      if (!$('m-titulo').value.trim()) $('m-titulo').value = 'Mesa de ' + (($('m-cons').value || '').trim() || 'consultante');
      guardar().then(function () { if (state.id) crearYo(); });
    });
    $('cs-add').addEventListener('click', function () {
      function crear() {
        api('casilla_nueva', { cuerpo: { id: state.id, rol: csr.value, nombre: $('cs-nombre').value } }).then(function () { $('cs-nombre').value = ''; if (!$('m-sala-on').checked) { $('m-sala-on').checked = true; marcar(); } mensaje('Casilla creada. El consultante ya recibió el aviso para elegir su personaje.'); leerCasillas(); }).catch(function (e) { mensaje(e.message, true); });
      }
      if (state.id) { crear(); return; }
      // La mesa aún no está guardada: se guarda sola para poder crear la casilla
      if (!$('m-titulo').value.trim()) $('m-titulo').value = 'Mesa de ' + (($('m-cons').value || '').trim() || 'consultante');
      guardar().then(function () { if (state.id) crear(); });
    });
    ['m-titulo', 'm-tema', 'm-cons', 'm-notas', 'm-notas-ter', 'm-meet'].forEach(function (i) { $(i).addEventListener('input', marcar); });
    function actualizaMeet() { var v = $('m-meet').value.trim(), ok = /^https:\/\/meet\.google\.com\//i.test(v), b = $('m-meet-unir'); b.hidden = !ok; if (ok) b.href = v; }
    $('m-meet').addEventListener('input', actualizaMeet); actualizaMeet();
    $('m-informe').addEventListener('click', function () { if (state.id) window.open('/mesa-informe.php?id=' + state.id, '_blank'); });
    $('m-imagen').addEventListener('click', function () {
      renderer.render(scene, camera); var a = document.createElement('a');
      a.download = ($('m-titulo').value.trim() || 'mesa-sistemica').replace(/[^\w\-áéíóúñÁÉÍÓÚÑ ]+/g, '').replace(/\s+/g, '-') + '.png';
      a.href = canvas.toDataURL('image/png'); document.body.appendChild(a); a.click(); a.remove();
    });
    $('m-borrar').addEventListener('click', function () {
      if (!state.id || !confirm('¿Borrar esta mesa para siempre?')) return;
      api('borrar', { cuerpo: { id: state.id } }).then(function () { state.sucio = false; location.href = '/mesa-sistemica.php'; }).catch(function (e) { mensaje(e.message, true); });
    });
    // ---------- cerrar mesa, mesa nueva y aviso al salir ----------
    function modal(titulo, texto, botones) {
      $('m-modal-t').textContent = titulo; $('m-modal-p').textContent = texto; var cont = $('m-modal-b'); cont.textContent = '';
      botones.forEach(function (b) { var x = el('button', b.c || '', b.t); x.type = 'button'; x.addEventListener('click', function () { $('m-modal').hidden = true; if (b.f) b.f(); }); cont.appendChild(x); });
      $('m-modal').hidden = false; var pri = cont.querySelector('.pri'); if (pri) pri.focus();
    }
    $('m-modal').addEventListener('click', function (e) { if (e.target === this) this.hidden = true; });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('m-modal').hidden) $('m-modal').hidden = true; });
    window.pintarCerrada = pintarCerrada;
    function pintarCerrada() {
      $('m-cerrada-aviso').hidden = !state.cerrada; $('m-cerrar').hidden = !!state.cerrada;
      if (state.cerrada && !CFG.esTerapeuta) { document.body.classList.add('mesa-cerrada'); irAMesaNueva(); }
    }
    // Si el terapeuta cerró esta mesa y abrió otra, el consultante pasa a la mesa abierta (ahí están sus casillas autorizadas)
    var buscandoNueva = false;
    function irAMesaNueva() {
      if (buscandoNueva || CFG.esTerapeuta) return; buscandoNueva = true;
      api('lista').then(function (j) {
        var ab = (j.mesas || []).filter(function (m) { return !m.cerrada_en && +m.id !== +state.id; })[0];
        if (!ab) { buscandoNueva = false; return; }
        var av = $('m-cerrada-aviso'), bt = el('button', 'm-btn'); bt.type = 'button'; bt.textContent = 'Ir a la mesa nueva →';
        bt.addEventListener('click', function () { location.href = '/mesa-sistemica.php?id=' + ab.id; });
        av.appendChild(bt); setTimeout(function () { location.href = '/mesa-sistemica.php?id=' + ab.id; }, 4000);
      }).catch(function () { buscandoNueva = false; });
    }
    // Guarda si hace falta; resuelve true si quedó guardada
    function asegurarGuardada() {
      if (!state.id && !state.figuras.length) return Promise.resolve(true);
      if (!state.sucio && state.id) return Promise.resolve(true);
      return Promise.resolve(guardar(true)).then(function () { return !!state.id && !state.sucio; });
    }
    function ir(url) { state.sucio = false; location.href = url; }
    function cerrarMesa(destino) {
      asegurarGuardada().then(function (ok) {
        if (!ok) { mensaje('No se pudo guardar la mesa. Revisa el título e inténtalo de nuevo.', true); return; }
        if (!state.id) { ir(destino); return; }
        return api('cerrar', { cuerpo: { id: state.id, cerrar: 1 } }).then(function () { state.cerrada = true; ir(destino); });
      }).catch(function (e) { mensaje(e.message, true); });
    }
    function guardarYIr(destino) {
      asegurarGuardada().then(function (ok) { if (ok) ir(destino); else mensaje('No se pudo guardar la mesa. Revisa el título e inténtalo de nuevo.', true); });
    }
    // Pantalla completa (pantalla real si el navegador lo permite; si no, la mesa ocupa toda la ventana)
    (function () {
      var bt = $('m-full'), de = document.documentElement;
      function estado(on) { document.body.classList.toggle('m-full', on); bt.textContent = on ? '✕' : '⛶'; bt.title = bt.ariaLabel = on ? 'Salir de pantalla completa' : 'Pantalla completa'; setTimeout(ajustar, 60); setTimeout(ajustar, 400); }
      bt.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
      bt.addEventListener('click', function () {
        var on = !document.body.classList.contains('m-full');
        if (on) { estado(true); try { if (de.requestFullscreen) de.requestFullscreen().catch(function () {}); else if (de.webkitRequestFullscreen) de.webkitRequestFullscreen(); } catch (e) {} }
        else { estado(false); try { if (document.fullscreenElement) document.exitFullscreen(); else if (document.webkitFullscreenElement) document.webkitExitFullscreen(); } catch (e) {} }
      });
      document.addEventListener('fullscreenchange', function () { if (!document.fullscreenElement && document.body.classList.contains('m-full')) estado(false); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && document.body.classList.contains('m-full') && !document.fullscreenElement) estado(false); });
    })();
    $('v-fijar').addEventListener('click', function () {
      vistaLibre = !vistaLibre; controls.enabled = camLibre(); this.textContent = vistaLibre ? '🔓 Girar vista' : '🔒 Mesa fija'; this.classList.toggle('on', vistaLibre);
      mensaje(vistaLibre ? 'Vista libre: arrastra el piso para girar; con dos dedos acercas y alejas. Toca de nuevo para fijar la mesa.' : 'Mesa fija: ahora puedes mover tus figuras sin que la vista se mueva.');
    });
    $('m-cerrar').addEventListener('click', function () {
      if (state.previa) return;
      modal('¿Cerrar esta mesa?', 'Se guarda y queda en «Mis mesas» como Cerrada, para que la revises cuando quieras. El consultante podrá verla pero no moverla, y tú puedes reabrirla en cualquier momento.', [
        { t: 'Cerrar y volver a mis mesas', c: 'pri', f: function () { cerrarMesa('/mesa-sistemica.php'); } },
        { t: 'Cerrar y crear una mesa nueva', f: function () { cerrarMesa('/mesa-sistemica.php?id=0'); } },
        { t: 'Cancelar', c: 'txt' }]);
    });
    $('m-nueva').addEventListener('click', function () {
      if (state.previa) return;
      if (state.cerrada || (!state.id && !state.figuras.length)) { ir('/mesa-sistemica.php?id=0'); return; }
      modal('Crear una mesa nueva', 'Esta mesa no se pierde: se guarda y la encuentras en «Mis mesas». ¿La dejas abierta o la cierras?', [
        { t: 'Cerrar esta mesa y crear la nueva', c: 'pri', f: function () { cerrarMesa('/mesa-sistemica.php?id=0'); } },
        { t: 'Guardar (queda abierta) y crear la nueva', f: function () { guardarYIr('/mesa-sistemica.php?id=0'); } },
        { t: 'Cancelar', c: 'txt' }]);
    });
    $('m-reabrir').addEventListener('click', function () {
      api('cerrar', { cuerpo: { id: state.id, cerrar: 0 } }).then(function () { state.cerrada = false; pintarCerrada(); mensaje('Mesa reabierta.'); }).catch(function (e) { mensaje(e.message, true); });
    });
    // Aviso al salir (Mis mesas / Volver / Cerrar sesión)
    function salirConAviso(url) {
      if (state.previa) { ir(url); return; }
      var sinNada = !state.id && !state.figuras.length;
      if (sinNada) { ir(url); return; }
      if (!CFG.esTerapeuta) {
        if (state.cerrada) { ir(url); return; }
        modal('Guarda tu mesa', 'Tu mesa se guarda para que puedas revisarla después desde «Mis mesas». ¿Guardamos y salimos?', [
          { t: 'Guardar y salir', c: 'pri', f: function () { guardarYIr(url); } },
          { t: 'Seguir en la mesa', c: 'txt' }]);
        return;
      }
      if (state.cerrada) { if (state.sucio) guardarYIr(url); else ir(url); return; }
      var b = [{ t: 'Cerrar la mesa y salir', c: 'pri', f: function () { cerrarMesa(url); } }, { t: 'Guardar y salir (la mesa queda abierta)', f: function () { guardarYIr(url); } }];
      if (state.sucio) b.push({ t: 'Salir sin guardar', f: function () { ir(url); } });
      b.push({ t: 'Seguir en la mesa', c: 'txt' });
      modal(state.sucio ? 'Tienes cambios sin guardar' : 'Antes de salir', 'Guarda la mesa para poder revisarla después. Si ya terminaste con este consultante, ciérrala para que no quede pendiente; si no, déjala abierta y sigues cuando quieras.', b);
    }
    document.querySelectorAll('header.m-top nav a[href]').forEach(function (a) {
      a.addEventListener('click', function (e) { if (e.ctrlKey || e.metaKey || e.shiftKey || e.button > 0) return; e.preventDefault(); salirConAviso(a.getAttribute('href')); });
    });
    window.addEventListener('beforeunload', function (e) { if (state.sucio) { e.preventDefault(); e.returnValue = ''; } });

    if (state.id) {
      api('cargar', {}, '&id=' + state.id).then(function (j) {
        $('m-titulo').value = j.titulo; $('m-tema').value = j.tema; $('m-cons').value = (j.datos && j.datos.consultante) || ''; $('m-notas').value = (j.datos && j.datos.notas) || ''; $('m-notas-ter').value = (j.datos && j.datos.notas_ter) || ''; $('m-meet').value = (j.datos && j.datos.meet) || ''; actualizaMeet();
        state.ciego = !!j.datos.ciego; state.revelado = !!j.datos.revelado; $('m-ciego').checked = state.ciego; $('m-revelado').checked = state.revelado;
        $('m-fila-rev').hidden = !state.ciego; $('m-ciego-aviso').hidden = !oculto(); $('m-b-roles').hidden = oculto();
        if (j.ahora) state.desfase = j.ahora - Date.now() / 1000; state.cerrada = !!j.cerrada; pintarCerrada(); (j.datos.figuras || []).forEach(function (f) { if (ROLES[f.rol]) agregar(f.rol, f); }); setTimeout(function () { vistaInicial(true); }, 300); iniciarAvisos(); state.version = j.version || ''; state.meetSala = j.meet_sala || ''; $('m-sala-on').checked = !!j.sala_activa; pintarSala(j.sala);
        refrescarEtiquetas();
        if (CFG.esTerapeuta && !j.mio) $('m-email').value = j.dueno_email || '';
        if (j.ficha && j.ficha.nombre) { // el nombre del consultante sale de sus datos de registro
          var nr = String(j.ficha.nombre).trim(), pt = $('m-titulo').value.trim();
          if ($('m-cons').value.trim() !== nr) { $('m-cons').value = nr; state.sucio = true; }
          if (!pt || /^Mesa de (consultante|la persona)?$/i.test(pt) || /^Mesa de /i.test(pt) && pt.length < 40 && (j.datos.consultante || '') !== '' && pt === 'Mesa de ' + j.datos.consultante) { $('m-titulo').value = 'Mesa de ' + nr; state.sucio = true; }
          refrescarEtiquetas();
        }
        state.tema = j.ficha ? (j.ficha.tema_consulta || '') : ''; pedirGuia();
        if (j.ficha) { var fx = $('m-ficha'); fx.hidden = false; fx.textContent = ''; var sx = { mujer: 'Mujer', hombre: 'Hombre', otro: 'Otro' };
          fx.appendChild(el('b', null, 'Datos del consultante: ')); fx.appendChild(document.createTextNode(j.ficha.nombre + ' · ' + (j.ficha.edad || '?') + ' años · ' + (sx[j.ficha.sexo] || '') + ' · Tema: ' + j.ficha.tema_consulta));
          // Figura del consultante según su sexo (el terapeuta puede cambiarla)
          var yo = state.figuras.filter(function (f) { return f.rol === 'yo'; })[0];
          if (yo) {
            var cx = el('div', null); cx.style.marginTop = '8px'; cx.appendChild(el('b', null, 'Figura del consultante: '));
            var ss = el('select'); [['hombre', 'Hombre'], ['mujer', 'Mujer'], ['neutro', 'Neutra']].forEach(function (o) { var op = el('option', null, o[1]); op.value = o[0]; ss.appendChild(op); });
            if (yo.aspecto === 'neutro' && (j.ficha.sexo === 'hombre' || j.ficha.sexo === 'mujer')) { yo.aspecto = j.ficha.sexo; reconstruir(yo); marcar(); }
            ss.value = ['hombre', 'mujer'].indexOf(yo.aspecto) >= 0 ? yo.aspecto : 'neutro';
            ss.addEventListener('change', function () { yo.aspecto = ss.value; reconstruir(yo); marcar(); });
            cx.appendChild(ss); fx.appendChild(cx);
          }
        }
        $('m-borrar').hidden = false; $('m-informe').hidden = false;
        if (CFG.esTerapeuta && j.dueno) $('m-dueno').textContent = 'Mesa de ' + j.dueno + '.';
        state.sucio = false;
      }).catch(function (e) { mensaje(e.message, true); });
    } else {
      $('m-fila-rev').hidden = true;
      agregar('yo', { id: 1, rol: 'yo', nombre: '', x: 0, z: 3, rot: Math.PI, tam: 1, acostado: false, aspecto: 'neutro' }); setTimeout(function () { vistaInicial(true); }, 300);
      state.sig = 2; $('m-titulo').value = ''; state.sucio = false;
    }
    panelSel(); frases(); setTimeout(ocultarAyuda, 14000);
  }
  arrancar();
})();

</script>
</body></html>
