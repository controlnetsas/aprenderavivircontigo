<?php
// mesa-sistemica.php — Mesa sistémica 3D: la persona (o el terapeuta) coloca figuras en un espacio 3D, las orienta,
// las nombra, ve frases sugeridas y guarda la constelación para verla después.
// Dueño: cada persona ve las suyas; el terapeuta (administrador) puede abrir y ajustar todas.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';

if (empty($_SESSION['usuario_id'])) {
  if (isset($_GET['api'])) { requiereLoginApi(); }
  header('Location: /login.html?next=' . urlencode('/mesa-sistemica.php')); exit;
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

function mesaTemas() {
  return ['familia' => 'Familia de origen', 'pareja' => 'Pareja', 'hijos' => 'Hijos', 'trabajo' => 'Trabajo y vocación',
          'salud' => 'Salud o síntoma', 'dinero' => 'Dinero y abundancia', 'otro' => 'Otro tema'];
}
function mesaRoles() { return ['yo','padre','madre','hermano','pareja','hijo','abuelo','abuela','tio','fallecido','excluido','sintoma','otro']; }
function mesaJson($d, $c = 200) { http_response_code($c); header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function mesaPuede($fila, $u, $esT) { return $fila && ($esT || (int)$fila['usuario_id'] === (int)$u['id']); }

// ---------- API ----------
if (isset($_GET['api'])) {
  $api = $_GET['api'];
  if ($api === 'lista') {
    $sql = "SELECT c.id, c.titulo, c.tema, c.miniatura, c.actualizado_en, c.usuario_id, u.nombre AS dueno FROM constelaciones c LEFT JOIN usuarios u ON u.id = c.usuario_id"
         . ($esTerapeuta ? '' : ' WHERE c.usuario_id = ?') . " ORDER BY c.actualizado_en DESC LIMIT 100";
    $q = $pdo->prepare($sql); $q->execute($esTerapeuta ? [] : [$usuario['id']]);
    mesaJson(['mesas' => $q->fetchAll(PDO::FETCH_ASSOC)]);
  }
  if ($api === 'cargar') {
    $q = $pdo->prepare("SELECT c.*, u.nombre AS dueno FROM constelaciones c LEFT JOIN usuarios u ON u.id = c.usuario_id WHERE c.id = ?");
    $q->execute([(int)($_GET['id'] ?? 0)]); $f = $q->fetch(PDO::FETCH_ASSOC);
    if (!mesaPuede($f, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
    mesaJson(['id' => (int)$f['id'], 'titulo' => $f['titulo'], 'tema' => $f['tema'], 'dueno' => $f['dueno'], 'datos' => json_decode($f['datos'], true)]);
  }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') mesaJson(['error' => 'Método no permitido'], 405);
  $enviado = $_SERVER['HTTP_X_CSRF'] ?? '';
  if (empty($_SESSION['csrf']) || !is_string($enviado) || !hash_equals($_SESSION['csrf'], $enviado)) mesaJson(['error' => 'Sesión expirada. Recarga la página.'], 403);
  $in = json_decode((string)file_get_contents('php://input', false, null, 0, 400000), true);
  if (!is_array($in)) mesaJson(['error' => 'Datos no válidos'], 400);

  if ($api === 'borrar') {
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
    $fig = [];
    foreach ($d['figuras'] as $f) {
      if (!is_array($f) || !in_array($f['rol'] ?? '', mesaRoles(), true)) continue;
      $fig[] = ['id' => (int)($f['id'] ?? count($fig) + 1), 'rol' => $f['rol'],
        'nombre' => mb_substr(trim((string)($f['nombre'] ?? '')), 0, 40),
        'x' => max(-12, min(12, round((float)($f['x'] ?? 0), 3))), 'z' => max(-12, min(12, round((float)($f['z'] ?? 0), 3))),
        'rot' => round(fmod((float)($f['rot'] ?? 0), 6.2832), 3)];
    }
    $datos = json_encode(['figuras' => $fig, 'consultante' => mb_substr(trim((string)($d['consultante'] ?? '')), 0, 80), 'notas' => mb_substr(trim((string)($d['notas'] ?? '')), 0, 2000)], JSON_UNESCAPED_UNICODE);
    $mini = (string)($in['miniatura'] ?? '');
    if ($mini !== '' && (strpos($mini, 'data:image/jpeg;base64,') !== 0 || strlen($mini) > 80000)) $mini = '';
    $id = (int)($in['id'] ?? 0);
    if ($id) {
      $q = $pdo->prepare("SELECT id, usuario_id FROM constelaciones WHERE id = ?"); $q->execute([$id]); $f = $q->fetch(PDO::FETCH_ASSOC);
      if (!mesaPuede($f, $usuario, $esTerapeuta)) mesaJson(['error' => 'No encontrada'], 404);
      $pdo->prepare("UPDATE constelaciones SET titulo = ?, tema = ?, datos = ?, miniatura = ?, actualizado_en = NOW() WHERE id = ?")->execute([$titulo, $tema, $datos, $mini ?: null, $id]);
    } else {
      $n = $pdo->prepare("SELECT COUNT(*) FROM constelaciones WHERE usuario_id = ?"); $n->execute([$usuario['id']]);
      if ((int)$n->fetchColumn() >= 60) mesaJson(['error' => 'Llegaste al máximo de 60 mesas. Borra alguna para crear otra.'], 400);
      $pdo->prepare("INSERT INTO constelaciones (usuario_id, titulo, tema, datos, miniatura) VALUES (?,?,?,?,?)")->execute([$usuario['id'], $titulo, $tema, $datos, $mini ?: null]);
      $id = (int)$pdo->lastInsertId();
    }
    mesaJson(['ok' => true, 'id' => $id]);
  }
  mesaJson(['error' => 'Acción no válida'], 400);
}

// ---------- Página ----------
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$csrf = tokenCsrf();
$modo = isset($_GET['id']) ? 'editor' : 'lista';
$cfg = json_encode(['csrf' => $csrf, 'id' => (int)($_GET['id'] ?? 0), 'esTerapeuta' => $esTerapeuta, 'temas' => mesaTemas(), 'nombre' => $usuario['nombre']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?><!DOCTYPE html>
<html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#211A33">
<title>Mesa sistémica 3D · Aprender a Vivir Contigo</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Lora:ital,wght@0,400;0,600;1,400&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/mesa-3d.css">
</head><body class="mesa-<?= $modo ?>">
<header class="m-top"><a class="m-marca" href="<?= $esTerapeuta ? '/portal-terapeuta.php' : '/membresia.php' ?>"><img src="/assets/img/logo.png" alt=""><span>Aprender a Vivir Contigo<small>Mesa sistémica 3D</small></span></a>
  <nav><?php if ($modo === 'editor'): ?><a href="/mesa-sistemica.php">← Mis mesas</a><?php endif; ?><a href="<?= $esTerapeuta ? '/portal-terapeuta.php' : '/membresia.php' ?>">Volver</a></nav></header>
<script>window.MESA = <?= $cfg ?>;</script>
<?php if ($modo === 'lista'): ?>
<main class="m-lista">
  <div class="m-hero"><h1>Tu mesa sistémica en 3D</h1>
    <p>Un espacio para ver tu sistema familiar desde afuera: coloca a las personas, gíralas hacia donde miran, mira las distancias y lee frases que pueden ayudarte a reflexionar. <?= $esTerapeuta ? 'Como terapeuta ves las mesas de todas las personas y puedes ajustarlas.' : 'Tu terapeuta puede abrir tu mesa y trabajarla contigo en sesión.' ?></p>
    <a class="m-btn" href="/mesa-sistemica.php?id=0">+ Crear una mesa nueva</a></div>
  <div id="m-grid" class="m-grid"><p class="m-mut">Cargando…</p></div>
  <p class="m-aviso">Este ejercicio es complementario: no es un tratamiento psicológico ni sustituye un acompañamiento profesional.</p>
</main>
<?php else: ?>
<main class="m-editor">
  <section class="m-escena"><div id="m-canvas-wrap"><canvas id="m-canvas"></canvas><div id="m-ayuda" class="m-ayuda">Toca una figura para moverla. Arrastra el piso para girar la vista; con dos dedos o la rueda acercas y alejas.</div></div>
    <div class="m-vistas"><button type="button" id="v-arriba">Vista desde arriba</button><button type="button" id="v-frente">Vista de frente</button><label><input type="checkbox" id="v-miradas" checked> Mostrar miradas</label><label><input type="checkbox" id="v-nombres" checked> Nombres</label></div></section>
  <aside class="m-panel">
    <div class="m-bloque"><label for="m-titulo">Título de la mesa</label><input id="m-titulo" autocomplete="off" maxlength="150" placeholder="Ej.: Mi familia de origen">
      <label for="m-tema">Tema</label><select id="m-tema"></select>
      <div id="m-fila-cons"><label for="m-cons">Consultante</label><input id="m-cons" autocomplete="off" maxlength="80" placeholder="Nombre de la persona"></div>
      <p class="m-mut" id="m-dueno"></p></div>
    <div class="m-bloque"><h2>1. Agrega figuras</h2><div id="m-roles" class="m-roles"></div></div>
    <div class="m-bloque" id="m-sel"><h2>2. Figura seleccionada</h2><p class="m-mut" id="m-sel-vacio">Toca una figura en el espacio para editarla.</p>
      <div id="m-sel-form" hidden>
        <label for="m-nombre">Nombre</label><input id="m-nombre" autocomplete="off" maxlength="40">
        <label>Hacia dónde mira</label><div class="m-giro"><button type="button" id="g-izq" aria-label="Girar a la izquierda">↺ 15°</button><input type="range" id="g-rot" min="0" max="359" aria-label="Orientación"><button type="button" id="g-der" aria-label="Girar a la derecha">↻ 15°</button></div>
        <label for="g-mirar">Mirar hacia…</label><select id="g-mirar"></select>
        <p class="m-mut" id="m-dist"></p>
        <button type="button" class="m-peligro" id="m-quitar">Quitar esta figura</button></div></div>
    <div class="m-bloque"><h2>3. Frases para decir</h2><div id="m-frases"><p class="m-mut">Selecciona una figura. Si está mirando a otra, verás frases que le puede decir.</p></div></div>
    <div class="m-bloque"><label for="m-notas">Notas de la mesa</label><textarea id="m-notas" rows="3" maxlength="2000" placeholder="Lo que sentiste o notaste al ver la mesa"></textarea></div>
    <div class="m-acciones"><button type="button" class="m-btn" id="m-guardar">Guardar mesa</button><button type="button" class="m-btn m-sec" id="m-imagen">Descargar imagen</button><button type="button" class="m-btn m-sec" id="m-borrar" hidden>Borrar mesa</button></div>
    <p id="m-msg" class="m-msg" role="status"></p>
    <p class="m-aviso">Ejercicio complementario. Las frases son apoyo para reflexionar y no sustituyen un acompañamiento terapéutico.</p>
  </aside>
</main>
<script src="/assets/js/vendor/three.min.js"></script>
<script src="/assets/js/vendor/OrbitControls.js"></script>
<?php endif; ?>
<script src="/assets/js/mesa-3d.js"></script>
</body></html>
