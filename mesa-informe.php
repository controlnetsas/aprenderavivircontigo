<?php
// mesa-informe.php — Informe descargable de UNA mesa sistémica: imagen vista desde arriba, lo que se evidenció,
// frases sanadoras, recomendaciones para cambiar la mirada y pasos para sanar o resolver.
// Lo ve el dueño de la mesa (consultante) y el terapeuta. Los símbolos del terapeuta nunca aparecen en el informe del consultante.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/guia-sistemica.php';
requiereLogin();
$pdo = conexionDB();
$usuario = usuarioActual();
$esT = $usuario && ($usuario['rol'] ?? '') === 'terapeuta';

$q = $pdo->prepare("SELECT id, usuario_id, titulo, tema, datos, actualizado_en FROM constelaciones WHERE id = ?");
$q->execute([(int)($_GET['id'] ?? 0)]);
$m = $q->fetch(PDO::FETCH_ASSOC);
if (!$m || !$usuario || (!$esT && (int)$m['usuario_id'] !== (int)$usuario['id'])) {
  http_response_code(404); paginaInicio('No encontrado'); echo '<div class="card"><p>No encontramos esa mesa.</p></div>'; paginaFin(); exit;
}
$d = json_decode((string)$m['datos'], true) ?: [];
$figsTodas = is_array($d['figuras'] ?? null) ? $d['figuras'] : [];
$persona = '';
$tema = '';
try {
  $qf = $pdo->prepare("SELECT nombre, tema_consulta FROM fichas_mesa WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $qf->execute([(int)$m['usuario_id']]);
  if ($f = $qf->fetch(PDO::FETCH_ASSOC)) { $persona = (string)$f['nombre']; $tema = (string)$f['tema_consulta']; }
} catch (Throwable $e) {}
if ($persona === '') { try { $qu = $pdo->prepare("SELECT nombre FROM usuarios WHERE id = ?"); $qu->execute([(int)$m['usuario_id']]); $persona = (string)$qu->fetchColumn(); } catch (Throwable $e) {} }

// Mesa «a ciegas»: mientras el terapeuta no revele los roles, el consultante no puede ver el informe.
$oculto = !$esT && !empty($d['ciego']) && empty($d['revelado']);

$ET = ['yo'=>'Yo','padre'=>'Padre','madre'=>'Madre','hermano'=>'Hermano','hermana'=>'Hermana','pareja'=>'Pareja','hijo'=>'Hijo','hija'=>'Hija','abuelo'=>'Abuelo','abuela'=>'Abuela','tio'=>'Tío','tia'=>'Tía','adulto'=>'Adulto','nino'=>'Niño/a','excluido'=>'Excluido/ausente','aborto'=>'No nacido','culpa'=>'Culpa','sintoma'=>'Tema o síntoma','otro'=>'Otro','fallecido'=>'Fallecido/a','salud'=>'Salud','enfermedad'=>'Enfermedad','dinero'=>'Dinero','conflicto'=>'Conflicto de pareja','lealtad'=>'Lealtad familiar','ancestro'=>'Ancestro excluido'];
$COL = ['yo'=>'#F5C343','padre'=>'#3b6ea5','madre'=>'#d86a8d','hermano'=>'#5aa469','hermana'=>'#5aa469','pareja'=>'#9a6fc4','hijo'=>'#6fd0a0','hija'=>'#6fd0a0','abuelo'=>'#5d7c99','abuela'=>'#c98aa0','tio'=>'#8d8f5a','tia'=>'#8d8f5a','fallecido'=>'#8a8a96','excluido'=>'#a07a5a','aborto'=>'#b7a6c9','culpa'=>'#3a3640','sintoma'=>'#c2453d'];

paginaInicio('Informe de tu mesa');
echo '<style>.card h3{font-size:1.2rem;margin:1.6em 0 .4em;padding-top:.6em;border-top:1px solid #eadfc9}.card li{margin:.35em 0}@media print{.no-imprimir{display:none!important}}</style>';
$volver = $esT ? '/mesa-sistemica.php?id=' . (int)$m['id'] : '/mesa-sistemica.php?id=' . (int)$m['id'];
echo '<p class="mut no-imprimir"><a href="' . h($volver) . '">← Volver a la mesa</a> · <a href="#" onclick="window.print();return false">Imprimir / guardar como PDF</a></p>';
echo '<div class="card"><h2 style="margin-top:0">Informe de tu mesa sistémica</h2><p class="mut">' . h($persona) . ' · ' . h($m['titulo']) . ' · ' . h(date('d/m/Y', strtotime($m['actualizado_en'] ?: 'now'))) . '</p>';

if ($oculto) {
  echo '<p>Tu terapeuta aún no ha revelado los roles de tu mesa. Cuando lo haga, aquí podrás descargar tu informe completo.</p></div>';
  paginaFin(); exit;
}

$figs = $figsTodas;
if (!$esT) $figs = array_values(array_filter($figs, fn($f) => !in_array($f['rol'] ?? '', guiaRolesSimbolo(), true)));
if (!$figs) { echo '<p class="mut">Tu mesa todavía no tiene figuras. Colócalas y vuelve a descargar el informe.</p></div>'; paginaFin(); exit; }

// Vista desde arriba (SVG)
$ext = 8.5; foreach ($figs as $f) $ext = max($ext, abs((float)($f['x'] ?? 0)) + 1.2, abs((float)($f['z'] ?? 0)) + 1.2);
$S = 380; $c = $S / 2; $esc = ($c - 26) / $ext;
echo '<p class="mut" style="margin-bottom:0">Así quedó tu imagen vista desde arriba. La línea oscura muestra hacia dónde mira cada figura.</p>';
echo '<svg viewBox="0 0 ' . $S . ' ' . $S . '" style="max-width:400px;width:100%;display:block;margin:8px auto" role="img" aria-label="Vista desde arriba de la mesa">'
   . '<circle cx="' . $c . '" cy="' . $c . '" r="' . (8.5 * $esc) . '" fill="#f7efe0" stroke="#d9c9a3"/><circle cx="' . $c . '" cy="' . $c . '" r="' . (4.2 * $esc) . '" fill="none" stroke="#e5d8b8"/>';
foreach ($figs as $f) {
  $x = $c + (float)$f['x'] * $esc; $y = $c + (float)$f['z'] * $esc; $rol = $f['rol'] ?? 'otro'; $col = $COL[$rol] ?? '#777'; $rot = (float)($f['rot'] ?? 0);
  $x2 = $x + sin($rot) * 24; $y2 = $y + cos($rot) * 24;
  echo '<line x1="' . round($x, 1) . '" y1="' . round($y, 1) . '" x2="' . round($x2, 1) . '" y2="' . round($y2, 1) . '" stroke="#211A33" stroke-width="2.5" stroke-linecap="round"/>'
     . '<circle cx="' . round($x2, 1) . '" cy="' . round($y2, 1) . '" r="3.2" fill="#211A33"/>'
     . '<circle cx="' . round($x, 1) . '" cy="' . round($y, 1) . '" r="11" fill="' . $col . '" stroke="#211A33" stroke-width="1.2"/>'
     . '<text x="' . round($x, 1) . '" y="' . round($y + 25 * (cos($rot) > 0.6 ? -0.9 : 1), 1) . '" font-size="10" text-anchor="middle" font-family="Poppins,Arial" fill="#211A33">' . h(($f['nombre'] ?? '') !== '' ? $f['nombre'] : ($ET[$rol] ?? '')) . '</text>';
}
echo '</svg>';

// Lo que cada figura expresó
$desc = array_filter($figs, fn($f) => trim((string)($f['desc'] ?? '')) !== '');
if ($desc) { echo '<h3>Lo que se expresó de cada figura</h3><ul>'; foreach ($desc as $f) echo '<li><strong>' . h(($f['nombre'] ?? '') !== '' ? $f['nombre'] : ($ET[$f['rol']] ?? '')) . ':</strong> ' . h($f['desc']) . '</li>'; echo '</ul>'; }

$g = guiaSistemica($figs, $tema, ['consultante' => true]);
echo guiaInformeConsultante($g);
echo '</div>';
paginaFin();
