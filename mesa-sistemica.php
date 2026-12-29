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
.m-btn:hover{filter:brightness(.96)}.m-btn.m-sec{background:#fff;border:2px solid var(--azul)}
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
#m-canvas-wrap{position:relative;flex:1;min-height:320px}
#m-canvas{position:absolute;inset:0;width:100%;height:100%;display:block;touch-action:none}
.m-ayuda{position:absolute;left:12px;right:12px;bottom:12px;background:rgba(33,26,51,.82);color:#fff;border-radius:12px;padding:9px 13px;font-size:13px;pointer-events:none;transition:opacity .6s}
.m-vistas{display:flex;flex-wrap:wrap;gap:10px;align-items:center;padding:10px 14px;background:#fff;border-top:1px solid var(--borde);font-size:14px}
.m-vistas button{background:#fff;border:1.5px solid var(--azul);border-radius:20px;padding:7px 14px;font-size:13px;font-weight:500;cursor:pointer}
.m-vistas label{display:flex;gap:6px;align-items:center;font-weight:400;cursor:pointer}
.m-panel{overflow:auto;background:#fff;border-left:1px solid var(--borde);padding:14px 16px 40px}
.m-bloque{border-bottom:1px solid var(--borde);padding:12px 0}.m-bloque:last-of-type{border-bottom:0}
.m-bloque h2{font-size:15px;margin:0 0 10px;color:var(--rosa)}
.m-panel label{display:block;font-size:13px;font-weight:600;margin:10px 0 4px}
.m-panel input[type=text],.m-panel input:not([type]),.m-panel select,.m-panel textarea{width:100%;padding:10px 12px;border:1.5px solid #d9cfbd;border-radius:10px;font:inherit;font-size:15px;background:#fff}
.m-panel input:focus,.m-panel select:focus,.m-panel textarea:focus{outline:none;border-color:var(--oro);box-shadow:0 0 0 3px rgba(245,195,67,.35)}
.m-roles{display:flex;flex-wrap:wrap;gap:8px}
.m-rol{display:inline-flex;align-items:center;gap:7px;background:#fff;border:1.5px solid #d9cfbd;border-radius:22px;padding:7px 13px;font:500 13.5px Poppins,Arial,sans-serif;cursor:pointer}
.m-rol i{width:12px;height:12px;border-radius:50%;display:inline-block}.m-rol:hover{border-color:var(--azul);background:#fbf6ea}
.m-giro{display:flex;gap:8px;align-items:center}.m-giro input{flex:1}
.m-giro button{background:#fff;border:1.5px solid var(--azul);border-radius:18px;padding:6px 11px;font-size:13px;cursor:pointer;white-space:nowrap}
.m-peligro{margin-top:12px;background:#fff;border:1.5px solid #c0485a;color:#c0485a;border-radius:20px;padding:7px 14px;font-size:13px;cursor:pointer}
.m-acciones{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}
.m-msg{min-height:22px;font-size:14px;margin:10px 0 0}.m-msg.ok{color:#2e7d4a}.m-msg.err{color:#c0485a}
.m-frase{background:#fdf6e4;border-left:4px solid var(--oro);border-radius:10px;padding:9px 12px;margin:8px 0;font-style:italic;font-size:15px}
.m-frases-t{font-size:14px;margin:0 0 6px}
@media(max-width:860px){
  .m-editor{display:block;height:auto}
  #m-canvas-wrap{height:62vh;min-height:340px;flex:none}
  .m-panel{border-left:0;border-top:1px solid var(--borde)}
}

</style>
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
      if (!j.mesas.length) { grid.appendChild(el('p', 'm-mut', 'Aún no tienes mesas. Crea la primera con el botón de arriba.')); return; }
      j.mesas.forEach(function (m) {
        var a = el('a', 'm-card'); a.href = '/mesa-sistemica.php?id=' + m.id;
        var th = el('div', 'th'); if (m.miniatura) th.style.backgroundImage = 'url("' + m.miniatura + '")'; else th.textContent = 'Sin vista previa';
        var inn = el('div', 'in'); inn.appendChild(el('b', '', m.titulo));
        inn.appendChild(el('span', '', (TEMAS[m.tema] || 'Otro tema') + ' · ' + fechaCorta(m.actualizado_en)));
        if (CFG.esTerapeuta && m.dueno) inn.appendChild(el('span', '', 'De: ' + m.dueno));
        a.appendChild(th); a.appendChild(inn); grid.appendChild(a);
      });
    }).catch(function (e) { grid.textContent = ''; grid.appendChild(el('p', 'm-mut', e.message)); });
    return;
  }

  /* ================= EDITOR ================= */
  var ROLES = {
    yo:       { et: 'Yo',               color: 0xF5C343, esc: 1 },
    padre:    { et: 'Padre',            color: 0x3b6ea5, esc: 1 },
    madre:    { et: 'Madre',            color: 0xd86a8d, esc: 1 },
    hermano:  { et: 'Hermano/a',        color: 0x5aa6a0, esc: 0.95 },
    pareja:   { et: 'Pareja',           color: 0x8a6bbd, esc: 1 },
    hijo:     { et: 'Hijo/a',           color: 0x7bbd8f, esc: 0.75 },
    abuelo:   { et: 'Abuelo',           color: 0x6f7f95, esc: 1.05 },
    abuela:   { et: 'Abuela',           color: 0xb98aa0, esc: 1.05 },
    tio:      { et: 'Tío/a',            color: 0xc79a5b, esc: 1 },
    fallecido:{ et: 'Fallecido/a',      color: 0x9a94a6, esc: 1, opaca: 0.55 },
    excluido: { et: 'Excluido/ausente', color: 0xd9d4e0, esc: 1, opaca: 0.5 },
    sintoma:  { et: 'Tema o síntoma',   color: 0x8c2f39, esc: 1, cubo: true },
    otro:     { et: 'Otro',             color: 0x777777, esc: 1 }
  };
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
    otro: ['Te veo.', 'Tienes un lugar en este sistema.']
  };
  var PROPIAS = {
    yo: ['Ocupo mi lugar.', 'Soy pequeño/a frente a lo que viene de atrás, y eso está bien.', 'Tomo la vida tal como me llegó.'],
    _: ['Aquí estoy. Esto es lo que siento: …', 'Miro a quién tengo delante y le digo lo que no he dicho.']
  };

  var state = { id: CFG.id || 0, figuras: [], sel: null, sig: 1, sucio: false, miradas: true, nombres: true };
  var objs = {}; // id -> {grupo, sprite, anillo, mirada}
  var $ = function (id) { return document.getElementById(id); };

  // ---------- escena ----------
  var wrap = $('m-canvas-wrap'), canvas = $('m-canvas');
  var renderer, scene, camera, controls, raycaster = new THREE.Raycaster(), plano = new THREE.Plane(new THREE.Vector3(0, 1, 0), 0);
  var figGrupo = new THREE.Group();
  var objetivoCam = null;

  function iniciarEscena() {
    renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, preserveDrawingBuffer: true });
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    renderer.shadowMap.enabled = true;
    scene = new THREE.Scene(); scene.background = new THREE.Color(0xf6efe1);
    camera = new THREE.PerspectiveCamera(45, 1, 0.1, 100); camera.position.set(0, 7.5, 10.5);
    scene.add(new THREE.HemisphereLight(0xffffff, 0xd9c9a8, 0.85));
    var sol = new THREE.DirectionalLight(0xffffff, 0.7); sol.position.set(5, 10, 6); sol.castShadow = true;
    sol.shadow.mapSize.set(1024, 1024); var sc = sol.shadow.camera; sc.left = -10; sc.right = 10; sc.top = 10; sc.bottom = -10; scene.add(sol);
    var piso = new THREE.Mesh(new THREE.CircleGeometry(8.4, 80), new THREE.MeshStandardMaterial({ color: 0xfbf4e4, roughness: 1 }));
    piso.rotation.x = -Math.PI / 2; piso.receiveShadow = true; scene.add(piso);
    [2, 4, 6, 8].forEach(function (r) {
      var anillo = new THREE.Mesh(new THREE.RingGeometry(r - 0.015, r + 0.015, 96), new THREE.MeshBasicMaterial({ color: 0xcdb98f, transparent: true, opacity: 0.8 }));
      anillo.rotation.x = -Math.PI / 2; anillo.position.y = 0.005; scene.add(anillo);
    });
    scene.add(figGrupo);
    canvas.addEventListener('pointerdown', alBajar); // antes que OrbitControls, para poder desactivarlo al arrastrar una figura
    controls = new THREE.OrbitControls(camera, canvas);
    controls.enableDamping = true; controls.enablePan = false; controls.minDistance = 4; controls.maxDistance = 24;
    controls.maxPolarAngle = Math.PI / 2 - 0.04; controls.target.set(0, 0.6, 0);
    canvas.addEventListener('pointermove', alMover); window.addEventListener('pointerup', alSoltar); canvas.addEventListener('pointercancel', alSoltar);
    window.addEventListener('resize', ajustar); ajustar();
    (function bucle() {
      if (objetivoCam) {
        camera.position.lerp(objetivoCam, 0.14);
        if (camera.position.distanceTo(objetivoCam) < 0.03) objetivoCam = null;
      }
      controls.update(); renderer.render(scene, camera); requestAnimationFrame(bucle);
    })();
  }
  function ajustar() {
    var w = wrap.clientWidth, h = wrap.clientHeight; if (!w || !h) return;
    renderer.setSize(w, h, false); camera.aspect = w / h; camera.updateProjectionMatrix();
  }

  // ---------- figuras ----------
  function etiqueta(f) { return f.nombre || ROLES[f.rol].et; }
  function crearSprite(texto) {
    var c = document.createElement('canvas'); c.width = 384; c.height = 96; var g = c.getContext('2d');
    g.font = '600 38px Poppins, Arial, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
    var w = Math.min(366, g.measureText(texto).width + 34);
    g.fillStyle = 'rgba(33,26,51,.88)'; var x = (384 - w) / 2, y = 18, h = 60, r = 28;
    g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r); g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath(); g.fill();
    g.fillStyle = '#fff'; g.fillText(texto, 192, 49, 340);
    var t = new THREE.CanvasTexture(c); t.anisotropy = 4;
    var s = new THREE.Sprite(new THREE.SpriteMaterial({ map: t, transparent: true, depthTest: false }));
    s.scale.set(2.4, 0.6, 1); s.renderOrder = 10; return s;
  }
  function construir(f) {
    var R = ROLES[f.rol], g = new THREE.Group(); g.userData.figId = f.id;
    var mat = new THREE.MeshStandardMaterial({ color: R.color, roughness: 0.55, transparent: !!R.opaca, opacity: R.opaca || 1 });
    var base = new THREE.Mesh(new THREE.CylinderGeometry(0.44, 0.46, 0.08, 32), mat); base.position.y = 0.04; g.add(base);
    if (R.cubo) {
      var cubo = new THREE.Mesh(new THREE.BoxGeometry(0.8, 0.8, 0.8), mat); cubo.position.y = 0.5; cubo.rotation.y = 0.6; g.add(cubo);
    } else {
      var cuerpo = new THREE.Mesh(new THREE.ConeGeometry(0.37, 1.15, 28), mat); cuerpo.position.y = 0.655; g.add(cuerpo);
      var cabeza = new THREE.Mesh(new THREE.SphereGeometry(0.24, 24, 18), mat); cabeza.position.y = 1.5; g.add(cabeza);
      var nariz = new THREE.Mesh(new THREE.ConeGeometry(0.075, 0.24, 14), new THREE.MeshStandardMaterial({ color: 0x211A33 }));
      nariz.rotation.x = Math.PI / 2; nariz.position.set(0, 1.5, 0.3); g.add(nariz);
    }
    g.traverse(function (m) { if (m.isMesh) m.castShadow = true; });
    g.scale.setScalar(R.esc);
    var anillo = new THREE.Mesh(new THREE.RingGeometry(0.56, 0.7, 40), new THREE.MeshBasicMaterial({ color: 0x211A33, side: THREE.DoubleSide }));
    anillo.rotation.x = -Math.PI / 2; anillo.position.y = 0.02; anillo.visible = false; g.add(anillo);
    var geo = new THREE.BufferGeometry().setFromPoints([new THREE.Vector3(0, 1.5, 0.34), new THREE.Vector3(0, 1.5, 2.6)]);
    var mirada = new THREE.Line(geo, new THREE.LineBasicMaterial({ color: 0xC2607D, transparent: true, opacity: 0.75 }));
    mirada.visible = !R.cubo && state.miradas; g.add(mirada);
    var sprite = crearSprite(etiqueta(f)); sprite.position.set(0, 2.25, 0); g.add(sprite);
    sprite.visible = state.nombres;
    figGrupo.add(g); objs[f.id] = { grupo: g, sprite: sprite, anillo: anillo, mirada: mirada, mat: mat };
    colocar(f);
  }
  function colocar(f) { var o = objs[f.id]; o.grupo.position.set(f.x, 0, f.z); o.grupo.rotation.y = f.rot; }
  function porId(id) { for (var i = 0; i < state.figuras.length; i++) if (state.figuras[i].id === id) return state.figuras[i]; return null; }
  function refrescarEtiqueta(f) {
    var o = objs[f.id]; o.grupo.remove(o.sprite); o.sprite.material.map.dispose(); o.sprite.material.dispose();
    o.sprite = crearSprite(etiqueta(f)); o.sprite.position.set(0, 2.25, 0); o.sprite.visible = state.nombres; o.grupo.add(o.sprite);
  }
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
    var p = posLibre();
    var f = datos || { id: state.sig, rol: rol, nombre: '', x: p.x, z: p.z, rot: Math.atan2(-p.x, -p.z) };
    if (f.id >= state.sig) state.sig = f.id + 1;
    state.figuras.push(f); construir(f);
    if (!datos) { marcar(); seleccionar(f.id); }
    return f;
  }
  function quitar(id) {
    var o = objs[id]; if (!o) return; figGrupo.remove(o.grupo); delete objs[id];
    state.figuras = state.figuras.filter(function (f) { return f.id !== id; });
    state.sel = null; marcar(); panelSel(); frases();
  }

  // ---------- selección y arrastre ----------
  var arrastre = null, inicioClic = null;
  function rayo(ev) {
    var r = canvas.getBoundingClientRect();
    raycaster.setFromCamera(new THREE.Vector2(((ev.clientX - r.left) / r.width) * 2 - 1, -((ev.clientY - r.top) / r.height) * 2 + 1), camera);
  }
  function figuraBajo(ev) {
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
      seleccionar(id);
      var pt = new THREE.Vector3(); rayo(ev); raycaster.ray.intersectPlane(plano, pt);
      var f = porId(id); arrastre = { id: id, dx: f.x - pt.x, dz: f.z - pt.z };
      controls.enabled = false; try { canvas.setPointerCapture(ev.pointerId); } catch (e) {}
      ocultarAyuda();
    }
  }
  function alMover(ev) {
    if (!arrastre) { canvas.style.cursor = figuraBajo(ev) != null ? 'grab' : ''; return; }
    var pt = new THREE.Vector3(); rayo(ev); if (!raycaster.ray.intersectPlane(plano, pt)) return;
    var f = porId(arrastre.id), x = pt.x + arrastre.dx, z = pt.z + arrastre.dz, d = Math.hypot(x, z);
    if (d > 7.7) { x *= 7.7 / d; z *= 7.7 / d; }
    f.x = x; f.z = z; colocar(f); marcar(); canvas.style.cursor = 'grabbing'; distancias(); frases();
  }
  function alSoltar(ev) {
    if (arrastre) { arrastre = null; controls.enabled = true; canvas.style.cursor = ''; }
    if (inicioClic && inicioClic.id == null && ev && Math.hypot(ev.clientX - inicioClic.x, ev.clientY - inicioClic.y) < 5) seleccionar(null);
    inicioClic = null;
  }
  function seleccionar(id) {
    state.sel = id;
    Object.keys(objs).forEach(function (k) { objs[k].anillo.visible = (+k === id); });
    panelSel(); frases();
  }

  // ---------- panel ----------
  function panelSel() {
    var f = porId(state.sel), form = $('m-sel-form');
    $('m-sel-vacio').hidden = !!f; form.hidden = !f; if (!f) return;
    $('m-nombre').value = f.nombre; $('m-nombre').placeholder = ROLES[f.rol].et;
    $('g-rot').value = Math.round(((f.rot * 180 / Math.PI) % 360 + 360) % 360);
    var s = $('g-mirar'); s.textContent = ''; s.appendChild(new Option('Elegir figura…', ''));
    state.figuras.forEach(function (o) { if (o.id !== f.id) s.appendChild(new Option(etiqueta(o), String(o.id))); });
    distancias();
  }
  function distancias() {
    var f = porId(state.sel), p = $('m-dist'); if (!f) return;
    var lista = state.figuras.filter(function (o) { return o.id !== f.id; }).map(function (o) { return { n: etiqueta(o), d: Math.hypot(o.x - f.x, o.z - f.z) }; })
      .sort(function (a, b) { return a.d - b.d; }).slice(0, 4);
    p.textContent = lista.length ? 'Distancias (en pasos): ' + lista.map(function (x) { return x.n + ' ' + x.d.toFixed(1).replace('.', ','); }).join(' · ') : '';
  }
  function setRot(f, rad) { f.rot = rad; colocar(f); $('g-rot').value = Math.round(((rad * 180 / Math.PI) % 360 + 360) % 360); marcar(); frases(); }
  function objetivoDeMirada(f) {
    var mejor = null, mejorAng = 0.7; // ~40°
    var fx = Math.sin(f.rot), fz = Math.cos(f.rot);
    state.figuras.forEach(function (o) {
      if (o.id === f.id) return; var dx = o.x - f.x, dz = o.z - f.z, d = Math.hypot(dx, dz); if (d < 0.2 || d > 9) return;
      var ang = Math.acos(Math.max(-1, Math.min(1, (dx * fx + dz * fz) / d)));
      if (ang < mejorAng) { mejorAng = ang; mejor = o; }
    });
    return mejor;
  }
  function frases() {
    var cont = $('m-frases'), f = porId(state.sel); cont.textContent = '';
    if (!f) { cont.appendChild(el('p', 'm-mut', 'Selecciona una figura. Si está mirando a otra, verás frases que le puede decir.')); return; }
    var b = objetivoDeMirada(f), lista, titulo;
    if (b) { titulo = etiqueta(f) + ' mira a ' + etiqueta(b) + '. Puede decirle, en voz alta y con calma:'; lista = FRASES[b.rol] || FRASES.otro; }
    else { titulo = etiqueta(f) + ' no mira a nadie en particular. Frases para empezar:'; lista = PROPIAS[f.rol] || PROPIAS._; }
    cont.appendChild(el('p', 'm-frases-t', titulo));
    lista.forEach(function (t) { cont.appendChild(el('div', 'm-frase', '«' + t + '»')); });
  }

  // ---------- guardar ----------
  var msgT;
  function mensaje(t, err) { var m = $('m-msg'); m.textContent = t; m.className = 'm-msg ' + (err ? 'err' : 'ok'); clearTimeout(msgT); if (!err) msgT = setTimeout(function () { m.textContent = ''; }, 4000); }
  function marcar() { state.sucio = true; }
  function miniatura() {
    renderer.render(scene, camera);
    var c = document.createElement('canvas'); c.width = 280; c.height = 160; var g = c.getContext('2d');
    var sw = canvas.width, sh = canvas.height, r = 280 / 160, w = Math.min(sw, sh * r), h = w / r;
    g.drawImage(canvas, (sw - w) / 2, (sh - h) / 2, w, h, 0, 0, 280, 160);
    return c.toDataURL('image/jpeg', 0.7);
  }
  function guardar() {
    var titulo = $('m-titulo').value.trim(); if (!titulo) { mensaje('Escribe un título para tu mesa.', true); $('m-titulo').focus(); return; }
    var b = $('m-guardar'); b.disabled = true;
    api('guardar', { cuerpo: { id: state.id, titulo: titulo, tema: $('m-tema').value, miniatura: miniatura(),
      datos: { figuras: state.figuras.map(function (f) { return { id: f.id, rol: f.rol, nombre: f.nombre, x: f.x, z: f.z, rot: f.rot }; }),
               consultante: $('m-cons').value.trim(), notas: $('m-notas').value.trim() } } })
      .then(function (j) { state.id = j.id; state.sucio = false; history.replaceState(null, '', '/mesa-sistemica.php?id=' + j.id); $('m-borrar').hidden = false; mensaje('Mesa guardada.'); })
      .catch(function (e) { mensaje(e.message, true); }).then(function () { b.disabled = false; });
  }
  function ocultarAyuda() { var a = $('m-ayuda'); if (a) a.style.opacity = 0; }

  // ---------- arranque ----------
  function arrancar() {
    iniciarEscena();
    var sT = $('m-tema'); Object.keys(TEMAS).forEach(function (k) { sT.appendChild(new Option(TEMAS[k], k)); });
    $('m-fila-cons').hidden = !CFG.esTerapeuta;
    var roles = $('m-roles');
    Object.keys(ROLES).forEach(function (k) {
      var b = el('button', 'm-rol'); b.type = 'button'; var i = el('i'); i.style.background = '#' + ('000000' + ROLES[k].color.toString(16)).slice(-6);
      b.appendChild(i); b.appendChild(document.createTextNode(ROLES[k].et)); b.addEventListener('click', function () { agregar(k); }); roles.appendChild(b);
    });
    $('m-nombre').addEventListener('input', function () { var f = porId(state.sel); if (!f) return; f.nombre = this.value.trim(); refrescarEtiqueta(f); marcar(); frases(); });
    $('g-rot').addEventListener('input', function () { var f = porId(state.sel); if (f) setRot(f, this.value * Math.PI / 180); });
    $('g-izq').addEventListener('click', function () { var f = porId(state.sel); if (f) setRot(f, f.rot + Math.PI / 12); });
    $('g-der').addEventListener('click', function () { var f = porId(state.sel); if (f) setRot(f, f.rot - Math.PI / 12); });
    $('g-mirar').addEventListener('change', function () {
      var f = porId(state.sel), o = porId(+this.value); if (!f || !o) return;
      setRot(f, Math.atan2(o.x - f.x, o.z - f.z)); this.value = '';
    });
    $('m-quitar').addEventListener('click', function () { if (state.sel != null) quitar(state.sel); });
    $('v-arriba').addEventListener('click', function () { objetivoCam = new THREE.Vector3(0, 17, 0.01); });
    $('v-frente').addEventListener('click', function () { objetivoCam = new THREE.Vector3(0, 5.5, 12.5); });
    $('v-miradas').addEventListener('change', function () { state.miradas = this.checked; Object.keys(objs).forEach(function (k) { var f = porId(+k); objs[k].mirada.visible = this.checked && !ROLES[f.rol].cubo; }, this); });
    $('v-nombres').addEventListener('change', function () { state.nombres = this.checked; Object.keys(objs).forEach(function (k) { objs[k].sprite.visible = this.checked; }, this); });
    $('m-guardar').addEventListener('click', guardar);
    ['m-titulo', 'm-tema', 'm-cons', 'm-notas'].forEach(function (i) { $(i).addEventListener('input', marcar); });
    $('m-imagen').addEventListener('click', function () {
      renderer.render(scene, camera); var a = document.createElement('a');
      a.download = ($('m-titulo').value.trim() || 'mesa-sistemica').replace(/[^\w\-áéíóúñÁÉÍÓÚÑ ]+/g, '').replace(/\s+/g, '-') + '.png';
      a.href = canvas.toDataURL('image/png'); document.body.appendChild(a); a.click(); a.remove();
    });
    $('m-borrar').addEventListener('click', function () {
      if (!state.id || !confirm('¿Borrar esta mesa para siempre?')) return;
      api('borrar', { cuerpo: { id: state.id } }).then(function () { state.sucio = false; location.href = '/mesa-sistemica.php'; }).catch(function (e) { mensaje(e.message, true); });
    });
    window.addEventListener('beforeunload', function (e) { if (state.sucio) { e.preventDefault(); e.returnValue = ''; } });

    if (state.id) {
      api('cargar', {}, '&id=' + state.id).then(function (j) {
        $('m-titulo').value = j.titulo; $('m-tema').value = j.tema; $('m-cons').value = (j.datos && j.datos.consultante) || ''; $('m-notas').value = (j.datos && j.datos.notas) || '';
        (j.datos.figuras || []).forEach(function (f) { if (ROLES[f.rol]) agregar(f.rol, f); });
        $('m-borrar').hidden = false;
        if (CFG.esTerapeuta && j.dueno) $('m-dueno').textContent = 'Mesa de ' + j.dueno + '.';
        state.sucio = false;
      }).catch(function (e) { mensaje(e.message, true); });
    } else {
      agregar('yo', { id: 1, rol: 'yo', nombre: '', x: 0, z: 3, rot: Math.PI });
      state.sig = 2; $('m-titulo').value = ''; state.sucio = false;
    }
    panelSel(); frases(); setTimeout(ocultarAyuda, 14000);
  }
  arrancar();
})();

</script>
</body></html>
