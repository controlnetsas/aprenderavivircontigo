<?php
// informe-integral.php — Informe integral: une los tests de la evaluación con la mesa sistémica 3D de la persona.
// Terapeuta: ve todo y escribe la síntesis. Consultante: ve su propio informe (la síntesis solo si el terapeuta la marca como visible).
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/informe-evaluacion.php';
requiereLogin();
$pdo = conexionDB();
$usuario = usuarioActual();
$esT = $usuario && ($usuario['rol'] ?? '') === 'terapeuta';

$s = $pdo->prepare("SELECT e.*, u.nombre AS persona, u.email, u.telefono FROM evaluaciones e JOIN usuarios u ON u.id = e.usuario_id WHERE e.id = ?");
$s->execute([(int)($_GET['id'] ?? $_POST['id'] ?? 0)]);
$ev = $s->fetch(PDO::FETCH_ASSOC);
if (!$ev || !$usuario || (!$esT && (int)$ev['usuario_id'] !== (int)$usuario['id'])) {
  http_response_code(404); paginaInicio('No encontrado'); echo '<div class="card"><p>No encontramos ese informe.</p></div>'; paginaFin(); exit;
}
$uid = (int)$ev['usuario_id'];

try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS informes_integrales (evaluacion_id INT NOT NULL PRIMARY KEY, sintesis TEXT NULL, visible TINYINT NOT NULL DEFAULT 0, actualizado_en DATETIME NULL)");
} catch (Throwable $e) { error_log('integral tabla: ' . $e->getMessage()); }

$guardado = false;
if ($esT && $_SERVER['REQUEST_METHOD'] === 'POST') {
  verificaCsrf();
  try {
    $txt = mb_substr(trim($_POST['sintesis'] ?? ''), 0, 8000); $vis = empty($_POST['visible']) ? 0 : 1;
    $ex = $pdo->prepare("SELECT 1 FROM informes_integrales WHERE evaluacion_id = ?"); $ex->execute([$ev['id']]);
    if ($ex->fetchColumn()) $pdo->prepare("UPDATE informes_integrales SET sintesis = ?, visible = ?, actualizado_en = ? WHERE evaluacion_id = ?")->execute([$txt, $vis, date('Y-m-d H:i:s'), $ev['id']]);
    else $pdo->prepare("INSERT INTO informes_integrales (evaluacion_id, sintesis, visible, actualizado_en) VALUES (?,?,?,?)")->execute([$ev['id'], $txt, $vis, date('Y-m-d H:i:s')]);
  } catch (Throwable $e) { error_log('integral guardar: ' . $e->getMessage()); }
  $mq = !empty($_POST['mesa']) ? '&mesa=' . (int)$_POST['mesa'] : '';
  header('Location: /informe-integral.php?id=' . (int)$ev['id'] . $mq . '&ok=1'); exit;
}
$guardado = !empty($_GET['ok']);
$sint = ['sintesis' => '', 'visible' => 0];
try { $q = $pdo->prepare("SELECT sintesis, visible FROM informes_integrales WHERE evaluacion_id = ?"); $q->execute([$ev['id']]); $sint = $q->fetch(PDO::FETCH_ASSOC) ?: $sint; } catch (Throwable $e) {}

// ---- Mesas de la persona ----
$mesas = [];
try { $q = $pdo->prepare("SELECT id, titulo, tema, datos, actualizado_en FROM constelaciones WHERE usuario_id = ? ORDER BY actualizado_en DESC LIMIT 20"); $q->execute([$uid]); $mesas = $q->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
$mesa = null;
foreach ($mesas as $m) if (empty($_GET['mesa']) || (int)$_GET['mesa'] === (int)$m['id']) { $mesa = $m; break; }
$figs = $mesa ? (json_decode((string)$mesa['datos'], true) ?: []) : [];
$notasMesa = (string)($figs['notas'] ?? ''); $figs = $figs['figuras'] ?? [];
if (!$esT) $figs = array_values(array_filter($figs, fn($f) => !in_array($f['rol'] ?? '', ['salud','enfermedad','dinero','conflicto','lealtad','ancestro'], true))); // símbolos: solo terapeuta

$ET = ['yo'=>'Yo','padre'=>'Padre','madre'=>'Madre','hermano'=>'Hermano/a','pareja'=>'Pareja','hijo'=>'Hijo/a','abuelo'=>'Abuelo','abuela'=>'Abuela','tio'=>'Tío/a','fallecido'=>'Fallecido/a','excluido'=>'Excluido/ausente','sintoma'=>'Tema o síntoma','otro'=>'Otro','hermana'=>'Hermana','hija'=>'Hija','tia'=>'Tía','adulto'=>'Adulto','nino'=>'Niño/a','aborto'=>'Aborto / no nacido','culpa'=>'Culpa','salud'=>'Salud','enfermedad'=>'Enfermedad','dinero'=>'Dinero','conflicto'=>'Conflicto de pareja','lealtad'=>'Lealtad familiar','ancestro'=>'Ancestro excluido'];
$COL = ['yo'=>'#F5C343','padre'=>'#3b6ea5','madre'=>'#d86a8d','hermano'=>'#5aa469','pareja'=>'#9a6fc4','hijo'=>'#6fd0a0','abuelo'=>'#5d7c99','abuela'=>'#c98aa0','tio'=>'#8d8f5a','fallecido'=>'#8a8a96','excluido'=>'#b0765a','sintoma'=>'#c0392b','otro'=>'#777','hermana'=>'#4f9a9a','hija'=>'#6fb585','tia'=>'#cfa36a','adulto'=>'#7d7a8c','nino'=>'#f0914a','aborto'=>'#cbb8e8','culpa'=>'#3a3640','salud'=>'#3fb37f','enfermedad'=>'#6b5b73','dinero'=>'#E0A92E','conflicto'=>'#c2453d','lealtad'=>'#a8743c','ancestro'=>'#cfc6e6'];
$tm = function($f) use ($ET) { $n = trim((string)($f['nombre'] ?? '')); $r = $ET[$f['rol'] ?? 'otro'] ?? 'Otro'; return $n !== '' ? $n . ' (' . $r . ')' : $r; };
$dist = fn($a, $b) => hypot($a['x'] - $b['x'], $a['z'] - $b['z']);
// ángulo entre hacia dónde mira $a y la dirección hacia $b (0 = lo mira de frente, 180° = le da la espalda)
$ang = function($a, $b) { $dx = $b['x'] - $a['x']; $dz = $b['z'] - $a['z']; $d = hypot($dx, $dz); if ($d < 0.01) return 0;
  return rad2deg(acos(max(-1, min(1, ($dx * sin($a['rot']) + $dz * cos($a['rot'])) / $d)))); };

// ---- Observaciones de la mesa ----
$obs = []; $claves = []; // claves: etiquetas para cruzar con los tests
$yo = null; foreach ($figs as $f) if (($f['rol'] ?? '') === 'yo') { $yo = $f; break; }
$por = function($rol) use ($figs) { return array_values(array_filter($figs, fn($f) => ($f['rol'] ?? '') === $rol)); };
if ($yo) {
  foreach ($figs as $f) {
    if ($f === $yo) continue;
    $d = $dist($yo, $f); $aYo = $ang($yo, $f); $aF = $ang($f, $yo); $n = $tm($f);
    if ($d >= 5.5) { $obs[] = $n . ' está lejos de «Yo» (distancia ' . round($d, 1) . ').'; $claves[] = 'lejos:' . $f['rol']; }
    elseif ($d <= 1.6) { $obs[] = $n . ' está muy cerca de «Yo».'; $claves[] = 'cerca:' . $f['rol']; }
    if ($aYo > 120 && $d > 0.2) { $obs[] = '«Yo» le da la espalda a ' . $n . '.'; $claves[] = 'espalda_yo:' . $f['rol']; }
    elseif ($aYo < 35) $obs[] = '«Yo» mira de frente a ' . $n . '.';
    if ($aF > 120 && $d > 0.2) { $obs[] = $n . ' le da la espalda a «Yo».'; $claves[] = 'espalda_a_yo:' . $f['rol']; }
    elseif ($aF < 35) $obs[] = $n . ' mira de frente a «Yo».';
  }
}
foreach ($por('padre') as $pa) foreach ($por('madre') as $ma) {
  $d = $dist($pa, $ma); $a1 = $ang($pa, $ma); $a2 = $ang($ma, $pa);
  if ($d >= 5) { $obs[] = 'Padre y madre están lejos entre sí (distancia ' . round($d, 1) . ').'; $claves[] = 'padres_lejos'; }
  if ($a1 > 110 && $a2 > 110) { $obs[] = 'Padre y madre se dan la espalda.'; $claves[] = 'padres_espalda'; }
  elseif ($a1 < 40 && $a2 < 40) $obs[] = 'Padre y madre se miran de frente.';
}
foreach (['excluido' => 'una figura excluida o ausente', 'fallecido' => 'una figura fallecida', 'aborto' => 'una figura de aborto o no nacido', 'culpa' => 'la figura de la culpa', 'sintoma' => 'la figura del tema o síntoma'] as $rol => $txt) {
  foreach ($por($rol) as $f) { $obs[] = 'En la mesa aparece ' . $txt . ': ' . $tm($f) . ($yo ? ' (a distancia ' . round($dist($yo, $f), 1) . ' de «Yo»)' : '') . '.'; $claves[] = 'presente:' . $rol; }
}
if ($figs && !$yo) $obs[] = 'La mesa no incluye la figura «Yo».';

// ---- Resultados de los tests (reutiliza lo que ya guarda el informe de evaluación) ----
$partes = partesDeEvaluacion($ev);
$gen = ultimoResultado($pdo, $uid, 'genealogia'); $ene = ultimoResultado($pdo, $uid, 'reconocete', 'eneatipo');
$her = ultimoResultado($pdo, $uid, 'reconocete', 'herida'); $vie = ultimoResultado($pdo, $uid, 'vientre');
$tests = []; $pistasTest = [];
if (in_array('eneatipo', $partes, true)) $tests[] = ['Eneatipos', $ene, 'predominan', 'Predomina'];
if (in_array('herida', $partes, true)) $tests[] = ['Heridas de la infancia', $her, 'predominan', 'Predomina'];
if (in_array('vientre', $partes, true)) $tests[] = ['Regresando al Vientre', $vie, 'predominan', 'Mayor carga'];
$txtTests = '';
foreach ($tests as [$nom, $r, $k, $rot]) {
  $txtTests .= '<h4>' . h($nom) . '</h4>';
  if (!$r) { $txtTests .= '<p class="mut">No realizado.</p>'; continue; }
  $pred = $r['datos'][$k] ?? [];
  $txtTests .= '<p><strong>' . $rot . ':</strong> ' . h($pred ? implode(' / ', $pred) : 'sin patrón claro') . '</p>' . barrasInforme($r['datos']['categorias'] ?? []);
  foreach ($pred as $p) $pistasTest[] = $p;
}
if (in_array('genealogia', $partes, true)) {
  $txtTests .= '<h4>Genealogía</h4>';
  if (!$gen) $txtTests .= '<p class="mut">No realizado.</p>';
  else {
    $temas = $gen['datos']['temas'] ?? []; $txtTests .= barrasInforme($temas);
    $top = array_filter($temas, fn($t) => ($t['si'] ?? 0) > 0); usort($top, fn($a, $b) => $b['si'] <=> $a['si']);
    foreach (array_slice($top, 0, 3) as $t) $pistasTest[] = $t['nombre'];
  }
}

// ---- Cruce automático (pistas para conversar, no conclusiones) ----
$norm = fn($t) => mb_strtolower(strtr((string)$t, ['Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']));
$tiene = function(array $palabras) use ($pistasTest, $norm) { $hit = [];
  foreach ($pistasTest as $p) foreach ($palabras as $w) if (strpos($norm($p), $w) !== false) { $hit[$p] = 1; break; } return array_keys($hit); };
$cruces = [];
$has = fn($pref) => count(array_filter($claves, fn($c) => strpos($c, $pref) === 0)) > 0;
if (($h = $tiene(['abandon'])) && ($has('lejos:madre') || $has('lejos:padre') || $has('espalda_a_yo:madre') || $has('espalda_a_yo:padre')))
  $cruces[] = 'En los tests destaca «' . implode(', ', $h) . '» y en la mesa hay una figura parental lejos o de espaldas a «Yo». Puede valer la pena preguntar cómo vivió la presencia de sus padres.';
if (($h = $tiene(['rechaz'])) && ($has('espalda_a_yo') || $has('lejos')))
  $cruces[] = 'El test señala «' . implode(', ', $h) . '» y en la mesa hay figuras que miran hacia otro lado o están lejos de «Yo». Explorar dónde siente que no es bienvenido/a.';
if (($h = $tiene(['traici', 'injust', 'humill'])) && ($has('padres_espalda') || $has('padres_lejos')))
  $cruces[] = 'Aparece «' . implode(', ', $h) . '» y en la mesa los padres están distanciados o de espaldas entre sí. Puede relacionarse con lo que presenció en la pareja de sus padres.';
if (($h = $tiene(['madre', 'vientre', 'gestaci', 'nacimiento', 'embarazo'])) && ($has('lejos:madre') || $has('espalda_a_yo:madre') || $has('espalda_yo:madre')))
  $cruces[] = 'Los temas «' . implode(', ', $h) . '» coinciden con una distancia o un giro entre «Yo» y la madre en la mesa. Conversar sobre el vínculo temprano con ella.';
if (($h = $tiene(['muert', 'fallec', 'duelo', 'aborto', 'excluid', 'secreto', 'ancest', 'genealog', 'lealtad'])) && ($has('presente:fallecido') || $has('presente:excluido')))
  $cruces[] = 'La mesa incluye una figura fallecida o excluida y en los tests aparecen «' . implode(', ', $h) . '». Invitar a nombrar y dar lugar a esa persona.';
if ($has('presente:sintoma') && $yo) {
  $cruces[] = 'La figura del tema o síntoma está en la mesa' . ($pistasTest ? '; los tests destacan: ' . implode(', ', array_slice(array_unique($pistasTest), 0, 4)) . '. Observar con quién se relaciona esa figura.' : '. Observar con quién se relaciona.');
}
if (!$cruces && $pistasTest && $figs) $cruces[] = 'No se detectan coincidencias claras entre los tests y la mesa; la lectura queda para la conversación en sesión.';

paginaInicio('Informe integral · ' . $ev['persona']);
echo '<style>.card h3{font-size:1.2rem;margin:1.6em 0 .4em;padding-top:.6em;border-top:1px solid #eadfc9}.card h4{font-size:.98rem;margin:1.1em 0 .3em}</style>';
$volver = $esT ? '/consultante.php?id=' . (int)$ev['id'] : '/mi-evaluacion.php';
echo '<p class="mut no-imprimir"><a href="' . h($volver) . '">← Volver</a> · <a href="#" onclick="window.print();return false">Imprimir / guardar PDF</a></p>';
echo '<div class="card"><h2 style="margin-top:0">Informe integral</h2><p class="mut">' . h($ev['persona']) . ' · ' . h(date('d/m/Y')) . '</p>'
   . '<p>Une tres miradas: lo que la persona respondió en los tests, lo que dispuso en su mesa sistémica y la lectura del terapeuta.</p>';

echo '<h3>1. Los tests</h3>' . ($txtTests ?: '<p class="mut">La evaluación no incluye tests.</p>');

echo '<h3>2. La mesa sistémica</h3>';
if (!$mesa) echo '<p class="mut">La persona todavía no ha guardado ninguna mesa. Puede crearla en <a href="/mesa-sistemica.php">Mesa sistémica 3D</a>.</p>';
else {
  if ($esT && count($mesas) > 1) {
    echo '<form method="get" class="no-imprimir"><input type="hidden" name="id" value="' . (int)$ev['id'] . '"><label class="etq" for="sel-mesa">Mesa a usar</label><select class="campo" id="sel-mesa" name="mesa" onchange="this.form.submit()">';
    foreach ($mesas as $m) echo '<option value="' . (int)$m['id'] . '"' . ((int)$m['id'] === (int)$mesa['id'] ? ' selected' : '') . '>' . h($m['titulo'] . ' · ' . $m['actualizado_en']) . '</option>';
    echo '</select></form>';
  }
  echo '<p><strong>' . h($mesa['titulo']) . '</strong> <span class="chip">' . h(['familia'=>'Familia de origen','pareja'=>'Pareja','hijos'=>'Hijos','trabajo'=>'Trabajo y vocación','salud'=>'Salud o síntoma','dinero'=>'Dinero y abundancia','otro'=>'Otro tema'][$mesa['tema'] ?? 'otro'] ?? '') . '</span> <span class="mut">guardada ' . h($mesa['actualizado_en']) . '</span></p>';
  // Vista desde arriba (SVG)
  $S = 360; $esc = ($S / 2 - 24) / 8.5; $c = $S / 2;
  echo '<svg viewBox="0 0 ' . $S . ' ' . $S . '" style="max-width:380px;width:100%;display:block;margin:8px auto" role="img" aria-label="Vista desde arriba de la mesa">'
     . '<circle cx="' . $c . '" cy="' . $c . '" r="' . (8.5 * $esc) . '" fill="#f7efe0" stroke="#d9c9a3"/><circle cx="' . $c . '" cy="' . $c . '" r="' . (4.2 * $esc) . '" fill="none" stroke="#e5d8b8"/>';
  foreach ($figs as $f) {
    $x = $c + $f['x'] * $esc; $y = $c + $f['z'] * $esc; $col = $COL[$f['rol'] ?? 'otro'] ?? '#777';
    $x2 = $x + sin($f['rot']) * 26; $y2 = $y + cos($f['rot']) * 26;
    echo '<line x1="' . round($x, 1) . '" y1="' . round($y, 1) . '" x2="' . round($x2, 1) . '" y2="' . round($y2, 1) . '" stroke="#211A33" stroke-width="2.5" stroke-linecap="round"/>'
       . '<circle cx="' . round($x2, 1) . '" cy="' . round($y2, 1) . '" r="3.2" fill="#211A33"/>'
       . '<circle cx="' . round($x, 1) . '" cy="' . round($y, 1) . '" r="11" fill="' . $col . '" stroke="#211A33" stroke-width="1.2"/>'
       . '<text x="' . round($x, 1) . '" y="' . round($y + 25 * (cos($f['rot']) > 0.6 ? -0.9 : 1), 1) . '" font-size="10" text-anchor="middle" font-family="Poppins,Arial" fill="#211A33">' . h(($f['nombre'] ?? '') !== '' ? $f['nombre'] : ($ET[$f['rol']] ?? '')) . '</text>';
  }
  echo '</svg><p class="mut" style="text-align:center">Vista desde arriba. La línea oscura muestra hacia dónde mira cada figura.</p>';
  echo '<h4>Lo que se observa</h4>' . ($obs ? '<ul><li>' . implode('</li><li>', array_map('h', $obs)) . '</li></ul>' : '<p class="mut">Sin observaciones destacadas.</p>');
  $descF = array_filter($figs, fn($f) => trim((string)($f['desc'] ?? '')) !== '');
  if ($descF) { echo '<h4>Lo que se expresó de cada figura</h4><ul>'; foreach ($descF as $f) echo '<li><strong>' . h($tm($f)) . ':</strong> ' . h($f['desc']) . '</li>'; echo '</ul>'; }
  if (trim($notasMesa) !== '') echo '<h4>Notas de la persona sobre su mesa</h4><p>' . nl2br(h($notasMesa)) . '</p>';
}

echo '<h3>3. Lo que se cruza entre ambas miradas</h3>';
echo $cruces ? '<ul><li>' . implode('</li><li>', array_map('h', $cruces)) . '</li></ul>' : '<p class="mut">' . ($mesa && $pistasTest ? 'Sin coincidencias destacadas.' : 'Se necesita al menos un test y una mesa guardada para cruzar la información.') . '</p>';
echo '<p class="mut">Son pistas automáticas para conversar en sesión, no conclusiones.</p>';

echo '<h3>4. Lectura del terapeuta</h3>';
if ($esT) {
  if ($guardado) echo aviso('ok', 'Lectura guardada.');
  echo '<form method="post" class="no-imprimir"><input type="hidden" name="csrf" value="' . h(tokenCsrf()) . '"><input type="hidden" name="id" value="' . (int)$ev['id'] . '">'
     . ($mesa ? '<input type="hidden" name="mesa" value="' . (int)$mesa['id'] . '">' : '')
     . '<label class="etq" for="sintesis">Síntesis y plan de proceso</label><textarea class="campo" id="sintesis" name="sintesis" rows="9" maxlength="8000" placeholder="Escribe aquí tu lectura integrada y los próximos pasos del proceso.">' . h($sint['sintesis']) . '</textarea>'
     . '<label class="ej" style="margin:12px 0"><input type="checkbox" name="visible" value="1"' . (!empty($sint['visible']) ? ' checked' : '') . '><span>Mostrar esta lectura a la persona en su informe</span></label>'
     . '<button class="btn btn-primary" type="submit">Guardar lectura</button></form>';
  if (trim((string)$sint['sintesis']) !== '') echo '<div class="mut" style="margin-top:14px">Vista previa:</div><p>' . nl2br(h($sint['sintesis'])) . '</p>';
} else {
  echo (!empty($sint['visible']) && trim((string)$sint['sintesis']) !== '') ? '<p>' . nl2br(h($sint['sintesis'])) . '</p>' : '<p class="mut">Tu terapeuta aún no ha compartido su lectura.</p>';
}
echo '<p class="mut" style="margin-top:24px">Informe orientativo y de reflexión. Los tests y la mesa sistémica son ejercicios complementarios: no constituyen un diagnóstico clínico ni reemplazan atención médica o psicológica.</p></div>';
paginaFin();
