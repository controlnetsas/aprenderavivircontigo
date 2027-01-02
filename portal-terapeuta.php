<?php
// portal-terapeuta.php — portal del terapeuta: enviar enlaces de evaluación temporales y revisar las evaluaciones.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/enlaces-evaluacion.php';
require_once __DIR__ . '/mesa-enlaces.php';

// Acceso: sin sesión -> ingresar y volver aquí; con sesión pero sin rol de terapeuta -> aviso claro.
if (empty($_SESSION['usuario_id'])) { header('Location: /login.html?next=' . urlencode('/portal-terapeuta.php')); exit; }
$terapeuta = usuarioActual();
if (!$terapeuta || ($terapeuta['rol'] ?? '') !== 'terapeuta') {
  http_response_code(403);
  paginaInicio('Acceso restringido');
  echo '<div class="card"><h1>Acceso solo para el terapeuta</h1><p>Esta cuenta (' . h($terapeuta['email'] ?? '') . ') no tiene permisos de terapeuta.</p>'
     . '<p><a class="btn btn-primary" href="/membresia.php">Ir a mi cuenta</a> &nbsp; <a href="/terapeuta-registro.php">Soy terapeuta: activar mi portal</a></p></div>';
  paginaFin(); exit;
}
$pdo = conexionDB();
prepararBaseEvaluaciones($pdo); // agrega solo las columnas nuevas (sin phpMyAdmin)
prepararBaseMesaEnlaces($pdo);   // tablas de invitaciones a la mesa
try { $pdo->exec("ALTER TABLE constelaciones ADD COLUMN cerrada_en DATETIME NULL"); } catch (Throwable $e) { /* ya existe */ }
try { $pdo->exec("ALTER TABLE mesa_sala ADD COLUMN ingreso_en DATETIME NULL"); } catch (Throwable $e) { /* ya existe */ }
$tid = (int)$terapeuta['id'];

function consultantesEsperando(PDO $pdo): array {
  $r = [];
  try {
    $q = $pdo->query("SELECT f.nombre, f.mesa_id, s.ultimo_latido FROM mesa_sala s JOIN fichas_mesa f ON f.mesa_id = s.mesa_id WHERE s.estado = 'esperando'");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) if ($x['ultimo_latido'] && time() - strtotime($x['ultimo_latido']) < 15) $r[(int)$x['mesa_id']] = ['mesa_id' => (int)$x['mesa_id'], 'nombre' => $x['nombre']];
  } catch (Throwable $e) {}
  return array_values($r);
}
// Consultantes que ya ingresaron (admitidos y presentes ahora) — confirma el ingreso al terapeuta
function consultantesIngresados(PDO $pdo): array {
  $r = [];
  try {
    $q = $pdo->query("SELECT f.nombre, f.mesa_id, s.ultimo_latido, s.ingreso_en FROM mesa_sala s JOIN fichas_mesa f ON f.mesa_id = s.mesa_id WHERE s.estado = 'admitido' AND s.ingreso_en IS NOT NULL");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) if ($x['ultimo_latido'] && time() - strtotime($x['ultimo_latido']) < 15) $r[] = ['mesa_id' => (int)$x['mesa_id'], 'nombre' => $x['nombre'], 'hora' => date('H:i', strtotime($x['ingreso_en']))];
  } catch (Throwable $e) {}
  return $r;
}
if (($_GET['ingresos'] ?? '') === '1') { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(consultantesIngresados($pdo)); exit; }
if (($_GET['esperando'] ?? '') === '1') { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(consultantesEsperando($pdo)); exit; }

$VIGENCIAS = ['+24 hours' => '24 horas', '+3 days' => '3 días', '+7 days' => '7 días', '+30 days' => '30 días'];
$USOS = [1 => 'Una persona', 5 => 'Hasta 5 personas', 20 => 'Hasta 20 personas'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verificaCsrf();
  $accion = $_POST['accion'] ?? '';
  // Las acciones de consultantes pueden pedir volver al buscador (solo rutas internas de consultantes.php)
  $volver = preg_match('~^/consultantes\.php(\?[A-Za-z0-9=&_%.\-]{0,80})?$~', (string)($_POST['volver'] ?? '')) ? (string)$_POST['volver'] : '/portal-terapeuta.php';

  if ($accion === 'crear') {
    $nom = trim($_POST['nombre'] ?? ''); $mail = trim($_POST['correo'] ?? ''); $cel = trim($_POST['celular'] ?? '');
    $vig = $_POST['vigencia'] ?? '+3 days'; if (!isset($VIGENCIAS[$vig])) $vig = '+3 days';
    $usos = (int)($_POST['usos'] ?? 1); if (!isset($USOS[$usos])) $usos = 1;
    if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
      $_SESSION['flash'] = ['err', 'El correo no es válido.'];
    } else {
      $tok = bin2hex(random_bytes(32));
      $expira = ahoraBogota($vig);
      $sel = array_values(array_intersect(array_keys(partesEvaluacionCatalogo()), (array)($_POST['tests'] ?? [])));
      if (!$sel) $sel = ['genealogia', 'eneatipo', 'herida'];
      $testsCsv = implode(',', $sel);
      try {
        $pdo->prepare("INSERT INTO enlaces_evaluacion (terapeuta_usuario_id, token, nombre_destino, correo_destino, celular_destino, expira_en, usos_max, tests) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$tid, $tok, $nom ?: null, $mail ?: null, $cel ?: null, $expira, $usos, $testsCsv]);
      } catch (PDOException $e) { // aún sin migracion-tests-eval.sql: se crea con las tres de siempre
        $pdo->prepare("INSERT INTO enlaces_evaluacion (terapeuta_usuario_id, token, nombre_destino, correo_destino, celular_destino, expira_en, usos_max) VALUES (?,?,?,?,?,?,?)")
            ->execute([$tid, $tok, $nom ?: null, $mail ?: null, $cel ?: null, $expira, $usos]);
      }
      $nombresTests = implode(', ', array_map(fn($k) => partesEvaluacionCatalogo()[$k], $sel));
      $lnk = SITIO_URL . '/bienvenida.php?t=' . $tok;
      $primer = $nom !== '' ? explode(' ', $nom)[0] : '';
      $msg = 'Enlace creado (' . $nombresTests . '): vence ' . textoVence($expira) . '.';
      if ($mail !== '' && !empty($_POST['enviar_correo'])) {
        $ok = enviarCorreo($mail, $nom ?: $mail, 'Tu evaluación inicial — Aprender a Vivir Contigo',
          '<h2 style="margin-top:0;">Hola' . ($primer ? ', ' . textoSeguro($primer) : '') . '</h2>'
          . '<p>Gracias por pedir tu terapia: dar este paso es un acto de valentía. Entra con el botón: ahí te doy la bienvenida y te cuento cómo será el proceso. Para prepararlo, necesito que completes tu evaluación inicial:</p>'
          . '<ol><li><strong>Crea tu cuenta</strong> (nombre completo, correo, celular y contraseña).</li>'
          . '<li><strong>Confirma tu correo</strong> con el mensaje que te llegará.</li>'
          . '<li><strong>Llena tu ficha</strong> y <strong>haz tus tests</strong>: ' . textoSeguro($nombresTests) . '.</li></ol>'
          . '<p>Puedes hacerlo a tu ritmo; lo que respondas solo lo veo yo.</p>'
          . botonCorreo($lnk, 'Leer mi bienvenida y empezar')
          . '<p style="font-size:13px;color:#6b6480">Este enlace es personal y vence el ' . date('d/m/Y \a \l\a\s H:i', strtotime($expira)) . '.</p>');
        $msg .= $ok ? ' Correo enviado a ' . $mail . '.' : ' No se pudo enviar el correo: envía el enlace por WhatsApp.';
      }
      $_SESSION['flash'] = ['ok', $msg];
      $_SESSION['flash_nuevo'] = ['lnk' => $lnk, 'nombre' => $nom, 'cel' => $cel, 'expira' => $expira, 'tests' => $nombresTests];
    }
  } elseif ($accion === 'enviar') {
    // Envío unificado: el terapeuta elige qué recibe el consultante (evaluación, mesa 3D o ambas) y sale UN solo mensaje.
    $nom = trim($_POST['nombre'] ?? ''); $mail = trim($_POST['correo'] ?? ''); $cel = trim($_POST['celular'] ?? '');
    $vig = $_POST['vigencia'] ?? '+3 days'; if (!isset($VIGENCIAS[$vig])) $vig = '+3 days';
    $usos = (int)($_POST['usos'] ?? 1); if (!isset($USOS[$usos])) $usos = 1;
    $inc = (array)($_POST['incluir'] ?? []); $conEval = in_array('evaluacion', $inc, true); $conMesa = in_array('mesa', $inc, true);
    if (!$conEval && !$conMesa) { $_SESSION['flash'] = ['err', 'Elige qué quieres enviar: evaluación, mesa 3D o ambas.']; }
    elseif ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) { $_SESSION['flash'] = ['err', 'El correo no es válido.']; }
    else {
      $expira = ahoraBogota($vig); $primer = $nom !== '' ? explode(' ', $nom)[0] : '';
      $items = []; $cuerpo = ''; $nombresTests = '';
      if ($conEval) {
        $tok = bin2hex(random_bytes(32));
        $sel = array_values(array_intersect(array_keys(partesEvaluacionCatalogo()), (array)($_POST['tests'] ?? [])));
        if (!$sel) $sel = ['genealogia', 'eneatipo', 'herida'];
        try {
          $pdo->prepare("INSERT INTO enlaces_evaluacion (terapeuta_usuario_id, token, nombre_destino, correo_destino, celular_destino, expira_en, usos_max, tests) VALUES (?,?,?,?,?,?,?,?)")
              ->execute([$tid, $tok, $nom ?: null, $mail ?: null, $cel ?: null, $expira, $usos, implode(',', $sel)]);
        } catch (PDOException $e) {
          $pdo->prepare("INSERT INTO enlaces_evaluacion (terapeuta_usuario_id, token, nombre_destino, correo_destino, celular_destino, expira_en, usos_max) VALUES (?,?,?,?,?,?,?)")
              ->execute([$tid, $tok, $nom ?: null, $mail ?: null, $cel ?: null, $expira, $usos]);
        }
        $nombresTests = implode(', ', array_map(fn($k) => partesEvaluacionCatalogo()[$k], $sel));
        $lnkE = SITIO_URL . '/bienvenida.php?t=' . $tok;
        $items[] = ['Evaluación inicial (' . $nombresTests . ')', $lnkE];
        $cuerpo .= '<h3 style="margin:18px 0 6px">1. Tu evaluación inicial</h3>'
          . '<p>Entra con el botón: ahí te doy la bienvenida y te cuento cómo será el proceso.</p>'
          . '<ol><li><strong>Crea tu cuenta</strong> (nombre completo, correo, celular y contraseña).</li>'
          . '<li><strong>Confirma tu correo</strong> con el mensaje que te llegará.</li>'
          . '<li><strong>Llena tu ficha</strong> y <strong>haz tus tests</strong>: ' . textoSeguro($nombresTests) . '. Lo que respondas solo lo veo yo.</li></ol>'
          . botonCorreo($lnkE, 'Leer mi bienvenida y empezar');
      }
      if ($conMesa) {
        $tok = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO enlaces_mesa (terapeuta_usuario_id, token, nombre_destino, correo_destino, celular_destino, expira_en, usos_max) VALUES (?,?,?,?,?,?,?)")
            ->execute([$tid, $tok, $nom ?: null, $mail ?: null, $cel ?: null, $expira, $usos]);
        $lnkM = SITIO_URL . '/mesa-invitacion.php?t=' . $tok;
        $items[] = ['Mesa sistémica 3D', $lnkM];
        $cuerpo .= '<h3 style="margin:22px 0 6px">' . ($conEval ? '2. ' : '') . 'Tu mesa sistémica 3D</h3>'
          . '<p>Un espacio para mirar tu sistema familiar de forma visual y acompañada.</p>'
          . '<ol><li><strong>Regístrate</strong> con el botón: nombre, edad, sexo, el tema que quieres trabajar, tu correo y una contraseña.</li>'
          . '<li><strong>Confirma tu correo</strong> con el mensaje que te llegará enseguida (si no lo ves, revisa spam o promociones).</li>'
          . '<li><strong>Entra a tu mesa:</strong> esperarás un momento en la sala de espera hasta que yo te admita.</li></ol>'
          . mesaTextoObjetivo()
          . botonCorreo($lnkM, 'Registrarme y entrar a mi mesa');
      }
      $etq = $conEval && $conMesa ? 'evaluación y mesa 3D' : ($conEval ? 'evaluación' : 'mesa 3D');
      $msg = 'Enlaces creados (' . $etq . '): vencen ' . textoVence($expira) . '.';
      if ($mail !== '' && !empty($_POST['enviar_correo'])) {
        $intro = $conEval && $conMesa
          ? '<p>Gracias por pedir tu proceso: dar este paso es un acto de valentía. Te dejo dos accesos; con la misma cuenta entras a ambos y puedes hacerlos a tu ritmo.</p>'
          : '<p>Gracias por dar este paso: es un acto de valentía.</p>';
        $ok = enviarCorreo($mail, $nom ?: $mail, 'Tu ' . $etq . ' — Aprender a Vivir Contigo',
          '<h2 style="margin-top:0;">Hola' . ($primer ? ', ' . textoSeguro($primer) : '') . '</h2>' . $intro . $cuerpo
          . '<p style="font-size:13px;color:#6b6480">Estos enlaces son personales y vencen el ' . date('d/m/Y \a \l\a\s H:i', strtotime($expira)) . '.</p>');
        $msg .= $ok ? ' Correo enviado a ' . $mail . '.' : ' No se pudo enviar el correo: envía los enlaces por WhatsApp.';
      }
      $_SESSION['flash'] = ['ok', $msg];
      $_SESSION['flash_envio'] = ['items' => $items, 'nombre' => $nom, 'cel' => $cel, 'expira' => $expira, 'etq' => $etq];
    }
  } elseif ($accion === 'mesa_crear') {
    $nom = trim($_POST['nombre'] ?? ''); $mail = trim($_POST['correo'] ?? ''); $cel = trim($_POST['celular'] ?? '');
    $vig = $_POST['vigencia'] ?? '+3 days'; if (!isset($VIGENCIAS[$vig])) $vig = '+3 days';
    $usos = (int)($_POST['usos'] ?? 1); if (!isset($USOS[$usos])) $usos = 1;
    if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) { $_SESSION['flash'] = ['err', 'El correo no es válido.']; }
    else {
      $tok = bin2hex(random_bytes(32)); $expira = ahoraBogota($vig);
      $pdo->prepare("INSERT INTO enlaces_mesa (terapeuta_usuario_id, token, nombre_destino, correo_destino, celular_destino, expira_en, usos_max) VALUES (?,?,?,?,?,?,?)")
          ->execute([$tid, $tok, $nom ?: null, $mail ?: null, $cel ?: null, $expira, $usos]);
      $lnk = SITIO_URL . '/mesa-invitacion.php?t=' . $tok; $primer = $nom !== '' ? explode(' ', $nom)[0] : '';
      $msg = 'Invitación a la mesa creada: vence ' . textoVence($expira) . '.';
      if ($mail !== '' && !empty($_POST['enviar_correo'])) {
        $ok = enviarCorreo($mail, $nom ?: $mail, 'Te invito a tu mesa sistémica — Aprender a Vivir Contigo',
          '<h2 style="margin-top:0;">Hola' . ($primer ? ', ' . textoSeguro($primer) : '') . '</h2>'
          . '<p>Te invito a tu <strong>Mesa sistémica 3D</strong>, un espacio para mirar tu sistema familiar de forma visual y acompañada.</p>'
          . '<p><strong>Así empiezas, en 3 pasos:</strong></p>'
          . '<ol><li><strong>Regístrate</strong> con el botón: nombre, edad, sexo, el tema que quieres trabajar, tu correo y una contraseña.</li>'
          . '<li><strong>Confirma tu correo</strong> con el mensaje que te llegará enseguida (si no lo ves, revisa spam o promociones).</li>'
          . '<li><strong>Entra a tu mesa:</strong> esperarás un momento en la sala de espera hasta que yo te admita.</li></ol>'
          . mesaTextoObjetivo()
          . botonCorreo($lnk, 'Registrarme y entrar a mi mesa')
          . '<p style="font-size:13px;color:#6b6480">Este enlace es personal y vence el ' . date('d/m/Y \a \l\a\s H:i', strtotime($expira)) . '.</p>');
        $msg .= $ok ? ' Correo enviado a ' . $mail . '.' : ' No se pudo enviar el correo: envía el enlace por WhatsApp.';
      }
      $_SESSION['flash'] = ['ok', $msg];
      $_SESSION['flash_mesa'] = ['lnk' => $lnk, 'nombre' => $nom, 'cel' => $cel, 'expira' => $expira];
    }
  } elseif ($accion === 'mesa_cerrar') {
    $fid = (int)($_POST['ficha'] ?? 0); $cer = !empty($_POST['cerrar']);
    $q = $pdo->prepare("SELECT mesa_id FROM fichas_mesa WHERE id = ?"); $q->execute([$fid]); $mid = (int)$q->fetchColumn();
    if (!$mid) { $_SESSION['flash'] = ['err', 'No encontré esa mesa.']; }
    else { $pdo->prepare("UPDATE constelaciones SET cerrada_en = " . ($cer ? 'NOW()' : 'NULL') . " WHERE id = ?")->execute([$mid]); $_SESSION['flash'] = ['ok', $cer ? 'Mesa cerrada. Queda guardada para revisarla cuando quieras; puedes reabrirla.' : 'Mesa reabierta.']; }
  } elseif ($accion === 'mesa_nueva') {
    // Mesa nueva para el mismo consultante: la anterior se cierra (queda guardada) para que no quede nada pendiente.
    $fid = (int)($_POST['ficha'] ?? 0);
    $q = $pdo->prepare("SELECT f.id, f.usuario_id, f.nombre, f.sexo, f.mesa_id, u.email FROM fichas_mesa f JOIN usuarios u ON u.id = f.usuario_id WHERE f.id = ?"); $q->execute([$fid]); $fr = $q->fetch(PDO::FETCH_ASSOC);
    // El terapeuta debe confirmar/ingresar todos los datos del consultante antes de crear la mesa nueva
    $dn = trim(preg_replace('/\s+/', ' ', (string)($_POST['nombre'] ?? ''))); $de = (int)($_POST['edad'] ?? 0); $ds = (string)($_POST['sexo'] ?? ''); $dt = trim((string)($_POST['tema'] ?? ''));
    $dm = mb_strtolower(trim((string)($_POST['correo'] ?? ''))); $dc = preg_replace('/[^0-9+]/', '', (string)($_POST['celular'] ?? ''));
    $falta = [];
    if (count(array_filter(explode(' ', $dn))) < 2) $falta[] = 'nombre completo';
    if ($de < 1 || $de > 120) $falta[] = 'edad';
    if (!in_array($ds, ['mujer', 'hombre', 'otro'], true)) $falta[] = 'sexo';
    if (mb_strlen($dt) < 3) $falta[] = 'tema a consultar';
    if (!filter_var($dm, FILTER_VALIDATE_EMAIL)) $falta[] = 'correo electrónico';
    if (strlen(preg_replace('/\D/', '', $dc)) < 10) $falta[] = 'celular';
    if (!$fr) { $_SESSION['flash'] = ['err', 'No encontré a ese consultante.']; }
    elseif ($falta) { $_SESSION['flash'] = ['err', 'Para crear la mesa nueva completa los datos del consultante: ' . implode(', ', $falta) . '.']; }
    elseif (mb_strtolower((string)$fr['email']) !== $dm) { $_SESSION['flash'] = ['err', 'El correo no coincide con la cuenta de este consultante. Es el correo con el que entra; no se cambia desde aquí.']; }
    else {
      $fr['nombre'] = mb_substr($dn, 0, 150); $fr['sexo'] = $ds;
      $pdo->prepare("UPDATE fichas_mesa SET nombre = ?, edad = ?, sexo = ?, tema_consulta = ? WHERE id = ?")->execute([$fr['nombre'], $de, $ds, mb_substr($dt, 0, 600), $fid]);
      $pdo->prepare("UPDATE usuarios SET telefono = ? WHERE id = ?")->execute([mb_substr($dc, 0, 30), (int)$fr['usuario_id']]);
      $prev = null; $salaPrev = null;
      if ($fr['mesa_id']) { $qp = $pdo->prepare("SELECT datos FROM constelaciones WHERE id = ?"); $qp->execute([$fr['mesa_id']]); $prev = json_decode((string)$qp->fetchColumn(), true) ?: []; $salaPrev = array_key_exists('sala', $prev) ? $prev['sala'] : null;
        $pdo->prepare("UPDATE constelaciones SET cerrada_en = COALESCE(cerrada_en, NOW()) WHERE id = ?")->execute([$fr['mesa_id']]); }
      $n = $pdo->prepare("SELECT COUNT(*) FROM constelaciones WHERE usuario_id = ?"); $n->execute([$fr['usuario_id']]); $num = (int)$n->fetchColumn() + 1;
      $pn = explode(' ', trim($fr['nombre']))[0];
      $asp = ['hombre' => 'hombre', 'mujer' => 'mujer'][$fr['sexo']] ?? 'neutro';
      $datos = json_encode(['figuras' => [['id' => 1, 'rol' => 'yo', 'nombre' => $pn, 'aspecto' => $asp, 'x' => 0, 'z' => 3, 'rot' => 3.142, 'tam' => 1, 'acostado' => false]],
                            'consultante' => $fr['nombre'], 'notas' => '', 'meet' => '', 'ciego' => false, 'revelado' => false, 'sala' => $salaPrev, 'notas_ter' => ''], JSON_UNESCAPED_UNICODE);
      $pdo->prepare("INSERT INTO constelaciones (usuario_id, titulo, tema, datos) VALUES (?,?,?,?)")->execute([$fr['usuario_id'], mb_substr('Mesa ' . $num . ' · ' . $pn, 0, 150), 'otro', $datos]);
      $nuevo = (int)$pdo->lastInsertId();
      $pdo->prepare("UPDATE fichas_mesa SET mesa_id = ? WHERE id = ?")->execute([$nuevo, $fid]);
      $_SESSION['flash'] = ['ok', 'Mesa nueva creada para ' . $fr['nombre'] . '. La anterior quedó cerrada y guardada en «Mis mesas».'];
    }
  } elseif ($accion === 'mesa_reenviar') {
    $fid = (int)($_POST['ficha'] ?? 0);
    $q = $pdo->prepare("SELECT f.nombre, f.mesa_id, u.id uid, u.email, u.email_verificado, u.token_verificacion FROM fichas_mesa f JOIN usuarios u ON u.id = f.usuario_id WHERE f.id = ?"); $q->execute([$fid]); $fr = $q->fetch(PDO::FETCH_ASSOC);
    if (!$fr || !$fr['mesa_id']) { $_SESSION['flash'] = ['err', 'No encontré esa mesa.']; }
    else {
      $ver = (int)$fr['email_verificado'] === 1; $tk = (string)$fr['token_verificacion'];
      if (!$ver && $tk === '') { $tk = bin2hex(random_bytes(32)); $pdo->prepare("UPDATE usuarios SET token_verificacion = ? WHERE id = ?")->execute([$tk, $fr['uid']]); }
      $lnk = $ver ? SITIO_URL . '/mesa-sistemica.php?id=' . (int)$fr['mesa_id'] : SITIO_URL . '/confirmar-correo.php?token=' . $tk;
      $pr = textoSeguro(explode(' ', trim($fr['nombre']))[0]);
      $ok = enviarCorreo($fr['email'], $fr['nombre'], 'Tu mesa sistémica 3D está lista — Aprender a Vivir Contigo',
        '<h2 style="margin-top:0;">Hola, ' . $pr . '</h2>'
        . '<p>Tu <strong>Mesa sistémica 3D</strong> ya está lista. ' . ($ver ? 'Entra con el botón; al llegar esperarás un momento en la sala de espera hasta que tu terapeuta te admita.' : 'Primero confirma tu correo con el botón; después verás el enlace para entrar a tu mesa.') . '</p>'
        . botonCorreo($lnk, $ver ? 'Entrar a mi mesa 3D' : 'Confirmar mi correo y entrar')
        . '<p style="font-size:13px;color:#6b6480">Es un ejercicio complementario y no reemplaza un acompañamiento terapéutico.</p>');
      $_SESSION['flash'] = $ok ? ['ok', 'Enlace reenviado por correo a ' . $fr['email'] . '.'] : ['err', 'No se pudo enviar el correo. Usa el botón de WhatsApp.'];
    }
    header('Location: ' . $volver); exit;
  } elseif ($accion === 'reenviar_invitacion') {
    // Reenvía por correo la invitación (evaluación o mesa) a quien aún no se registra
    $tipo = $_POST['tipo'] === 'mesa' ? 'mesa' : 'eval'; $idE = (int)($_POST['id'] ?? 0);
    $q = $pdo->prepare("SELECT * FROM " . ($tipo === 'mesa' ? 'enlaces_mesa' : 'enlaces_evaluacion') . " WHERE id = ? AND activo = 1"); $q->execute([$idE]); $en = $q->fetch(PDO::FETCH_ASSOC);
    $nuevoCorreo = trim($_POST['correo'] ?? '');
    if ($en && $nuevoCorreo !== '') {
      if (!filter_var($nuevoCorreo, FILTER_VALIDATE_EMAIL)) { $en = null; $_SESSION['flash'] = ['err', 'El correo no es válido.']; header('Location: /portal-terapeuta.php'); exit; }
      $pdo->prepare("UPDATE " . ($tipo === 'mesa' ? 'enlaces_mesa' : 'enlaces_evaluacion') . " SET correo_destino = ? WHERE id = ?")->execute([$nuevoCorreo, $idE]);
      $en['correo_destino'] = $nuevoCorreo;
    }
    if (!$en || empty($en['correo_destino'])) { $_SESSION['flash'] = ['err', 'Esa invitación no tiene correo guardado. Escribe un correo para enviarla.']; }
    elseif (estadoEnlace($en) !== 'activo') { $_SESSION['flash'] = ['err', 'La invitación ya venció o se usó: crea una nueva.']; }
    else {
      $nom = (string)$en['nombre_destino']; $primer = $nom !== '' ? explode(' ', $nom)[0] : '';
      $venc = '<p style="font-size:13px;color:#6b6480">Este enlace es personal y vence el ' . date('d/m/Y \a \l\a\s H:i', strtotime($en['expira_en'])) . '.</p>';
      if ($tipo === 'mesa') {
        $lnk = SITIO_URL . '/mesa-invitacion.php?t=' . $en['token']; $asu = 'Te invito a tu mesa sistémica — Aprender a Vivir Contigo';
        $cu = '<p>Te invito a tu <strong>Mesa sistémica 3D</strong>, un espacio para mirar tu sistema familiar de forma visual y acompañada.</p>'
          . '<ol><li><strong>Regístrate</strong> con el botón: nombre, edad, sexo, el tema que quieres trabajar, tu correo y una contraseña.</li>'
          . '<li><strong>Confirma tu correo</strong> con el mensaje que te llegará enseguida (si no lo ves, revisa spam o promociones).</li>'
          . '<li><strong>Entra a tu mesa:</strong> esperarás un momento en la sala de espera hasta que yo te admita.</li></ol>'
          . mesaTextoObjetivo() . botonCorreo($lnk, 'Registrarme y entrar a mi mesa');
      } else {
        $lnk = SITIO_URL . '/bienvenida.php?t=' . $en['token']; $asu = 'Tu evaluación inicial — Aprender a Vivir Contigo';
        $nt = implode(', ', array_map(fn($k) => partesEvaluacionCatalogo()[$k], partesDeEvaluacion($en)));
        $cu = '<p>Entra con el botón: ahí te doy la bienvenida y te cuento cómo será el proceso. Para prepararlo, necesito que completes tu evaluación inicial:</p>'
          . '<ol><li><strong>Crea tu cuenta</strong> (nombre completo, correo, celular y contraseña).</li>'
          . '<li><strong>Confirma tu correo</strong> con el mensaje que te llegará.</li>'
          . '<li><strong>Llena tu ficha</strong> y <strong>haz tus tests</strong>: ' . textoSeguro($nt) . '.</li></ol>'
          . botonCorreo($lnk, 'Leer mi bienvenida y empezar');
      }
      $ok = enviarCorreo($en['correo_destino'], $nom ?: $en['correo_destino'], $asu, '<h2 style="margin-top:0;">Hola' . ($primer ? ', ' . textoSeguro($primer) : '') . '</h2>' . $cu . $venc);
      $_SESSION['flash'] = $ok ? ['ok', 'Correo reenviado a ' . $en['correo_destino'] . '.'] : ['err', 'No se pudo enviar el correo. Usa WhatsApp o copia el enlace.'];
    }
  } elseif ($accion === 'reenviar_confirmacion') {
    // Reenvía el correo de confirmación a alguien que ya se registró pero no confirmó
    $uid = (int)($_POST['uid'] ?? 0);
    $q = $pdo->prepare("SELECT id, nombre, email, email_verificado, token_verificacion FROM usuarios WHERE id = ?"); $q->execute([$uid]); $u = $q->fetch(PDO::FETCH_ASSOC);
    if (!$u) { $_SESSION['flash'] = ['err', 'No encontré a esa persona.']; }
    elseif ((int)$u['email_verificado'] === 1) { $_SESSION['flash'] = ['ok', 'Esa persona ya confirmó su correo.']; }
    else {
      $tk = (string)$u['token_verificacion'];
      if ($tk === '') { $tk = bin2hex(random_bytes(32)); $pdo->prepare("UPDATE usuarios SET token_verificacion = ? WHERE id = ?")->execute([$tk, $u['id']]); }
      $pr = textoSeguro(explode(' ', trim($u['nombre']))[0]);
      $ok = enviarCorreo($u['email'], $u['nombre'], 'Confirma tu correo — Aprender a Vivir Contigo',
        '<h2 style="margin-top:0;">Hola, ' . $pr . '</h2>'
        . '<p>Ya recibimos tu registro. Falta un último paso para activar tu acceso: confirmar que este correo es tuyo. Pulsa el botón.</p>'
        . botonCorreo(SITIO_URL . '/confirmar-correo.php?token=' . $tk, 'Confirmar mi correo')
        . '<p style="font-size:13px;color:#6b6480">Si no lo ves en tu bandeja, revisa spam o promociones.</p>');
      $_SESSION['flash'] = $ok ? ['ok', 'Correo de confirmación reenviado a ' . $u['email'] . '.'] : ['err', 'No se pudo enviar el correo.'];
    }
  } elseif ($accion === 'mesa_revocar') {
    $idRev = (int)($_POST['id'] ?? 0);
    $pdo->prepare("UPDATE enlaces_mesa SET activo = 0 WHERE id = ?")->execute([$idRev]);
    try { $pdo->prepare("DELETE FROM enlaces_mesa WHERE id = ? AND usos = 0")->execute([$idRev]); } catch (Throwable $e) { error_log('borrar enlace mesa: ' . $e->getMessage()); }
    $_SESSION['flash'] = ['ok', 'Invitación desactivada: ya no funciona.'];
  } elseif ($accion === 'revocar') {
    $idRev = (int)($_POST['id'] ?? 0);
    // Se desactiva y desaparece de la lista; si nadie lo usó, se borra del todo.
    $pdo->prepare("UPDATE enlaces_evaluacion SET activo = 0 WHERE id = ?")->execute([$idRev]);
    try { $pdo->prepare("DELETE FROM enlaces_evaluacion WHERE id = ? AND usos = 0")->execute([$idRev]); } catch (Throwable $e) { error_log('borrar enlace: ' . $e->getMessage()); }
    $_SESSION['flash'] = ['ok', 'Enlace desactivado y eliminado de la lista: ya no funciona.'];
  } elseif ($accion === 'extender') {
    $pdo->prepare("UPDATE enlaces_evaluacion SET activo = 1, expira_en = ? WHERE id = ? AND usos < usos_max")
        ->execute([ahoraBogota('+3 days'), (int)($_POST['id'] ?? 0)]);
    $_SESSION['flash'] = ['ok', 'Enlace reactivado por 3 días más.'];
  } elseif ($accion === 'consultante_editar') {
    // Edita los datos de un consultante desde el buscador (el correo no se cambia: es su acceso)
    $uid = (int)($_POST['uid'] ?? 0);
    $dn = trim(preg_replace('/\s+/', ' ', (string)($_POST['nombre'] ?? ''))); $de = (int)($_POST['edad'] ?? 0); $ds = (string)($_POST['sexo'] ?? ''); $dt = trim((string)($_POST['tema'] ?? '')); $dc = preg_replace('/[^0-9+]/', '', (string)($_POST['celular'] ?? ''));
    $falta = [];
    if (count(array_filter(explode(' ', $dn))) < 2) $falta[] = 'nombre completo';
    if ($de && ($de < 1 || $de > 120)) $falta[] = 'edad';
    if ($ds !== '' && !in_array($ds, ['mujer', 'hombre', 'otro'], true)) $falta[] = 'sexo';
    if ($dc !== '' && strlen(preg_replace('/\D/', '', $dc)) < 10) $falta[] = 'celular (10 dígitos)';
    $qu = $pdo->prepare("SELECT id, rol FROM usuarios WHERE id = ?"); $qu->execute([$uid]); $uu = $qu->fetch(PDO::FETCH_ASSOC);
    if (!$uu) { $_SESSION['flash'] = ['err', 'No encontré a ese usuario.']; }
    elseif ($falta) { $_SESSION['flash'] = ['err', 'Revisa: ' . implode(', ', $falta) . '.']; }
    else {
      $pdo->prepare("UPDATE usuarios SET nombre = ?, telefono = ? WHERE id = ?")->execute([mb_substr($dn, 0, 150), mb_substr($dc, 0, 30), $uid]);
      $qf = $pdo->prepare("SELECT id FROM fichas_mesa WHERE usuario_id = ? ORDER BY id DESC LIMIT 1"); $qf->execute([$uid]); $fidf = (int)$qf->fetchColumn();
      if ($fidf) $pdo->prepare("UPDATE fichas_mesa SET nombre = ?, edad = ?, sexo = ?, tema_consulta = ? WHERE id = ?")->execute([mb_substr($dn, 0, 150), $de ?: null, $ds ?: null, mb_substr($dt, 0, 600), $fidf]);
      $_SESSION['flash'] = ['ok', 'Datos actualizados.'];
    }
  }
  header('Location: ' . $volver); exit;
}
$flash = $_SESSION['flash'] ?? null; $nuevo = $_SESSION['flash_nuevo'] ?? null; $nuevoMesa = $_SESSION['flash_mesa'] ?? null; $nuevoEnvio = $_SESSION['flash_envio'] ?? null;
unset($_SESSION['flash'], $_SESSION['flash_nuevo'], $_SESSION['flash_mesa'], $_SESSION['flash_envio']);

// Enlaces recientes
try { $pdo->exec("DELETE FROM enlaces_evaluacion WHERE activo = 0 AND usos = 0"); } catch (Throwable $e) { error_log('limpiar enlaces: ' . $e->getMessage()); } // limpia los desactivados de antes
$q = $pdo->prepare("SELECT * FROM enlaces_evaluacion WHERE activo = 1 ORDER BY id DESC LIMIT 30");
$q->execute(); $enlaces = $q->fetchAll(PDO::FETCH_ASSOC);

// Invitaciones a la mesa y consultantes que ya dejaron su ficha
$enlacesMesa = []; $fichasMesa = [];
try {
  $enlacesMesa = $pdo->query("SELECT * FROM enlaces_mesa WHERE activo = 1 ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
  $fichasMesa = $pdo->query("SELECT f.*, u.email, u.telefono, u.email_verificado, u.token_verificacion, c.cerrada_en, (SELECT COUNT(*) FROM constelaciones x WHERE x.usuario_id = f.usuario_id) AS n_mesas FROM fichas_mesa f JOIN usuarios u ON u.id = f.usuario_id LEFT JOIN constelaciones c ON c.id = f.mesa_id ORDER BY f.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
  // cada invitación usada → su ficha, su mesa y si el consultante está esperando en la sala
  $fichaPorEnlace = []; $salaMesa = []; $ingresoMesa = [];
  foreach ($fichasMesa as $fx) if (!empty($fx['enlace_id']) && empty($fichaPorEnlace[$fx['enlace_id']])) $fichaPorEnlace[$fx['enlace_id']] = $fx;
  try { foreach ($pdo->query("SELECT mesa_id, estado, ultimo_latido, ingreso_en FROM mesa_sala")->fetchAll(PDO::FETCH_ASSOC) as $sx) { if (!empty($sx['ingreso_en']) && $sx['estado'] === 'admitido') $ingresoMesa[(int)$sx['mesa_id']] = strtotime($sx['ingreso_en']); $salaMesa[(int)$sx['mesa_id']] = ($sx['ultimo_latido'] && time() - strtotime($sx['ultimo_latido']) < 15) ? $sx['estado'] : ''; } } catch (Throwable $e) {}
} catch (Throwable $e) { error_log('portal mesa: ' . $e->getMessage()); }

// Evaluaciones
$l = $pdo->prepare("SELECT e.id, e.estado, e.creado_en, e.completada_en, u.id uid, u.nombre, u.email, u.telefono, u.email_verificado, u.fecha_vencimiento
                    FROM evaluaciones e JOIN usuarios u ON u.id = e.usuario_id ORDER BY e.id DESC LIMIT 200");
$l->execute(); $lista = $l->fetchAll(PDO::FETCH_ASSOC);
$tot = count($lista); $comp = 0; $curso = 0; $sinConf = 0;
foreach ($lista as $r) {
  if ($r['estado'] === 'completada') $comp++;
  elseif ((int)$r['email_verificado'] !== 1) $sinConf++;
  else $curso++;
}
$activos = 0; foreach ($enlaces as $e) if (estadoEnlace($e) === 'activo') $activos++;

paginaInicio('Portal del terapeuta');
?>
<style>
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin:0 0 18px}
.stat{border-radius:16px;padding:16px;text-align:center;color:#211A33}
.stat b{display:block;font-family:Poppins,Arial,sans-serif;font-size:2rem;line-height:1.1}
.stat span{font-size:14px}
.tp-hero{background:linear-gradient(135deg,#211A33,#4a2c5a 60%,#C2607D);color:#fff;border-radius:20px;padding:24px;margin:6px 0 18px}
.tp-hero h1{color:#fff;margin:0 0 4px;font-size:1.6rem}.tp-hero p{margin:0;color:rgba(255,255,255,.85)}
.tp-hero a{color:#F5C343}
.est{display:inline-block;border-radius:20px;padding:3px 12px;font-size:13px;font-family:Poppins,Arial,sans-serif;font-weight:600}
.e-activo{background:#dff5e5;color:#17663a}.e-vencido{background:#fde8e8;color:#8a1f1f}.e-usado{background:#fff1cf;color:#8a5a00}.e-revocado{background:#e8e5ef;color:#4a4360}
.tabla td,.tabla th{vertical-align:top}
.tchip{cursor:pointer;display:inline-block}
.tchip input{position:absolute;opacity:0;pointer-events:none}
.tchip span{display:inline-block;border:2px solid #d9cfe6;background:#fff;color:#211A33;border-radius:30px;padding:10px 20px;font-family:Poppins,Arial,sans-serif;font-weight:600;font-size:15px;transition:.15s}
.tchip.on span{background:#211A33;border-color:#211A33;color:#F5C343}
.tchip input:focus-visible + span{outline:3px solid #F5C343}
@media(max-width:700px){.stats{grid-template-columns:repeat(2,1fr)}}
</style>

<div class="tp-hero">
  <h1>Portal del terapeuta</h1>
  <p>Hola, <?= h(primerNombre($terapeuta['nombre'])) ?>. Aquí envías evaluaciones y revisas lo que llega.
     <a href="/cambiar-clave.php">Cambiar contraseña</a> · <a href="/membresia.php">Mi cuenta</a> · <a href="/mesa-sistemica.php">Mesa sistémica 3D</a> · <a href="/consultantes.php">Consultantes</a> · <a href="/usuarios-admin.php">Usuarios registrados</a></p>
</div>

<?php
// Solicitudes: mesas que los consultantes crearon y el terapeuta aún no ha abierto
$mesasNuevas = [];
try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS mesa_vistas (mesa_id INT NOT NULL PRIMARY KEY, visto_en DATETIME NULL) CHARACTER SET utf8mb4");
  $mesasNuevas = $pdo->query("SELECT c.id, c.titulo, c.tema, c.actualizado_en, u.nombre, u.email FROM constelaciones c JOIN usuarios u ON u.id = c.usuario_id
    LEFT JOIN mesa_vistas v ON v.mesa_id = c.id WHERE v.mesa_id IS NULL AND (u.rol IS NULL OR u.rol <> 'terapeuta') ORDER BY c.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $mesasNuevas = []; }
if ($mesasNuevas): ?>
<div style="background:#fff3cf;border:2px solid #F5C343;border-radius:16px;padding:16px 18px;margin:0 0 18px">
  <strong style="font-size:1.05rem">🔔 <?= count($mesasNuevas) ?> mesa<?= count($mesasNuevas) === 1 ? '' : 's' ?> nueva<?= count($mesasNuevas) === 1 ? '' : 's' ?> de consultantes</strong>
  <p class="mut" style="margin:4px 0 8px">Tus consultantes crearon estas mesas y esperan que las abras.</p>
  <?php foreach ($mesasNuevas as $mn): ?>
  <div style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;background:#fff;border-radius:12px;padding:10px 14px;margin-top:8px">
    <span><strong><?= h($mn['nombre']) ?></strong> · <?= h($mn['titulo']) ?><br><span class="mut" style="font-size:13px"><?= h($mn['email']) ?> · <?= h(date('d/m H:i', strtotime($mn['actualizado_en']))) ?></span></span>
    <a class="btn btn-primary" href="/mesa-sistemica.php?id=<?= (int)$mn['id'] ?>">Abrir mesa</a>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php $esperando = consultantesEsperando($pdo); ?>
<div id="banner-ingreso" style="margin-bottom:8px"></div>
<div id="banner-sala" style="margin-bottom:16px<?= $esperando ? '' : ';display:none' ?>">
<?php foreach ($esperando as $w): ?>
  <div class="card" style="border:2px solid #F5C343;background:#fffbea;display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:8px">
    <div><span style="font-size:1.4rem">🚪</span> <strong><?= h($w['nombre']) ?></strong> está en la sala de espera, pidiendo ingresar a su mesa.</div>
    <a class="btn btn-primary" href="/mesa-sistemica.php?id=<?= (int)$w['mesa_id'] ?>">Entrar a su mesa y admitirlo</a>
  </div>
<?php endforeach; ?>
</div>

<div class="stats">
  <div class="stat" style="background:#fff3f6"><b><?= $tot ?></b><span>Evaluaciones</span></div>
  <div class="stat" style="background:#dff5e5"><b><?= $comp ?></b><span>Completadas</span></div>
  <div class="stat" style="background:#fff6d9"><b><?= $curso + $sinConf ?></b><span>En proceso</span></div>
  <div class="stat" style="background:#ece6f7"><b><?= $activos ?></b><span>Enlaces activos</span></div>
</div>

<?php if ($flash) echo aviso($flash[0], h($flash[1])); ?>

<?php if ($nuevoEnvio): $txtE = ($nuevoEnvio['nombre'] ? 'Hola ' . explode(' ', $nuevoEnvio['nombre'])[0] . ', ' : 'Hola, ') . "soy Carlos de Aprender a Vivir Contigo. Para tu proceso, entra a estos enlaces personales (vencen el " . date('d/m/Y H:i', strtotime($nuevoEnvio['expira'])) . "):"; foreach ($nuevoEnvio['items'] as $it) $txtE .= "\n\n" . $it[0] . ":\n" . $it[1]; ?>
<div class="card" style="margin-bottom:16px;border:2px solid #F5C343;background:#fffbea">
  <h2 style="margin-top:0">Listo para enviar: <?= h($nuevoEnvio['etq']) ?></h2>
  <?php foreach ($nuevoEnvio['items'] as $i => $it): ?>
    <label class="etq"><?= h($it[0]) ?></label>
    <div class="fila" style="margin-bottom:8px"><input class="campo" id="env-<?= $i ?>" readonly value="<?= h($it[1]) ?>" onclick="this.select()" style="flex:1;min-width:200px">
    <button class="btn btn-outline-dark" type="button" onclick="navigator.clipboard.writeText(document.getElementById('env-<?= $i ?>').value);this.textContent='¡Copiado!'">Copiar</button></div>
  <?php endforeach; ?>
  <p style="margin-top:10px"><a class="btn btn-primary" target="_blank" rel="noopener" href="<?= h($nuevoEnvio['cel'] ? linkWhatsApp($nuevoEnvio['cel'], $txtE) : 'https://wa.me/?text=' . rawurlencode($txtE)) ?>">Enviar todo por WhatsApp</a></p>
</div>
<?php endif; ?>

<?php if ($nuevo): $txt = ($nuevo['nombre'] ? 'Hola ' . explode(' ', $nuevo['nombre'])[0] . ', ' : 'Hola, ') . "soy Carlos de Aprender a Vivir Contigo. Para tu proceso, entra a este enlace personal, crea tu cuenta y llena tu evaluación inicial (una ficha y estos tests: " . ($nuevo['tests'] ?? '') . "). El enlace vence el " . date('d/m/Y H:i', strtotime($nuevo['expira'])) . ":\n" . $nuevo['lnk']; ?>
<div class="card" style="margin-bottom:16px;border:2px solid #F5C343;background:#fffbea">
  <h2 style="margin-top:0">Tu enlace está listo</h2>
  <input class="campo" id="nuevo-enlace" readonly value="<?= h($nuevo['lnk']) ?>" onclick="this.select()">
  <p class="fila" style="margin-top:10px">
    <button class="btn btn-outline-dark" type="button" onclick="navigator.clipboard.writeText(document.getElementById('nuevo-enlace').value);this.textContent='¡Copiado!'">Copiar enlace</button>
    <a class="btn btn-primary" target="_blank" rel="noopener" href="<?= h($nuevo['cel'] ? linkWhatsApp($nuevo['cel'], $txt) : 'https://wa.me/?text=' . rawurlencode($txt)) ?>">Enviar por WhatsApp</a>
  </p>
</div>
<?php endif; ?>

<?php if ($nuevoMesa): $txtM = ($nuevoMesa['nombre'] ? 'Hola ' . explode(' ', $nuevoMesa['nombre'])[0] . ', ' : 'Hola, ') . "soy Carlos de Aprender a Vivir Contigo. Te invito a tu mesa sistémica 3D. Entra a este enlace personal, deja tus datos y confirma tu correo. El enlace vence el " . date('d/m/Y H:i', strtotime($nuevoMesa['expira'])) . ":\n" . $nuevoMesa['lnk']; ?>
<div class="card" style="margin-bottom:16px;border:2px solid #F5C343;background:#fffbea">
  <h2 style="margin-top:0">Tu invitación a la mesa está lista</h2>
  <input class="campo" id="nuevo-enlace-mesa" readonly value="<?= h($nuevoMesa['lnk']) ?>" onclick="this.select()">
  <p class="fila" style="margin-top:10px">
    <button class="btn btn-outline-dark" type="button" onclick="navigator.clipboard.writeText(document.getElementById('nuevo-enlace-mesa').value);this.textContent='¡Copiado!'">Copiar enlace</button>
    <a class="btn btn-primary" target="_blank" rel="noopener" href="<?= h($nuevoMesa['cel'] ? linkWhatsApp($nuevoMesa['cel'], $txtM) : 'https://wa.me/?text=' . rawurlencode($txtM)) ?>">Enviar por WhatsApp</a>
  </p>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
  <h2 style="margin-top:0">Enviar al consultante</h2>
  <p class="mut">Elige qué recibe la persona. Si marcas las dos, le llega un solo mensaje con ambos accesos. Los enlaces son temporales y puedes desactivarlos cuando quieras.</p>
  <form method="post" id="f-envio">
    <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="enviar">
    <span class="etq">¿Qué quieres enviar?</span>
    <div class="fila" style="gap:10px;margin:6px 0 4px" id="chips-incluir">
      <label class="tchip on"><input type="checkbox" name="incluir[]" value="evaluacion" checked><span>📝 Evaluación (ficha y tests)</span></label>
      <label class="tchip"><input type="checkbox" name="incluir[]" value="mesa"><span>🪐 Mesa sistémica 3D</span></label>
    </div>
    <div class="fila" style="margin-top:8px">
      <div style="flex:1;min-width:180px"><label class="etq" for="n-nom">Nombre (opcional)</label><input class="campo" id="n-nom" name="nombre" maxlength="150"></div>
      <div style="flex:1;min-width:200px"><label class="etq" for="n-mail">Correo (opcional)</label><input class="campo" id="n-mail" name="correo" type="email" maxlength="190"></div>
      <div style="flex:1;min-width:160px"><label class="etq" for="n-cel">Celular (opcional)</label><input class="campo" id="n-cel" name="celular" type="tel" maxlength="30"></div>
    </div>
    <div style="margin-top:12px" id="bloque-tests">
      <span class="etq">Tests que enviarás (toca para elegir)</span>
      <div class="fila" id="chips-tests" style="gap:10px;margin-top:6px">
        <?php foreach (partesEvaluacionCatalogo() as $k => $t): $on = in_array($k, ['genealogia', 'eneatipo', 'herida'], true); ?>
          <label class="tchip<?= $on ? ' on' : '' ?>"><input type="checkbox" name="tests[]" value="<?= h($k) ?>"<?= $on ? ' checked' : '' ?>><span><?= h($t) ?></span></label>
        <?php endforeach; ?>
      </div>
      <p class="mut" style="margin:6px 0 0;font-size:13px">La persona solo verá y hará los tests que elijas aquí. La ficha siempre va incluida.</p>
    </div>
    <div class="fila" style="margin-top:8px">
      <div style="flex:1;min-width:180px"><label class="etq" for="n-vig">Los enlaces vencen en</label>
        <select class="campo" id="n-vig" name="vigencia"><?php foreach ($VIGENCIAS as $v => $t): ?><option value="<?= h($v) ?>"<?= $v === '+3 days' ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></div>
      <div style="flex:1;min-width:180px"><label class="etq" for="n-usos">Lo puede usar</label>
        <select class="campo" id="n-usos" name="usos"><?php foreach ($USOS as $v => $t): ?><option value="<?= $v ?>"><?= h($t) ?></option><?php endforeach; ?></select></div>
    </div>
    <label style="display:flex;gap:10px;margin:12px 0;align-items:center"><input type="checkbox" name="enviar_correo" value="1" checked> <span>Enviar también por correo (si escribí un correo)</span></label>
    <button class="btn btn-primary" type="submit" style="font-size:1.05rem;padding:13px 26px">Crear enlaces y enviar</button>
  </form>
</div>

<div class="card" style="margin-bottom:16px">
  <div style="display:flex;gap:14px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div style="flex:1;min-width:230px"><h2 style="margin:0 0 4px">Mesa sistémica 3D</h2>
      <span class="mut">Coloca figuras, oriéntalas y guarda la constelación. Aquí ves también las mesas de tus consultantes.</span></div>
    <a class="btn btn-primary" href="/mesa-sistemica.php">Entrar a la mesa sistémica</a>
  </div>
  <?php if ($enlacesMesa): ?>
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
        <?php if (!empty($e['correo_destino'])): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="tipo" value="mesa"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-outline-dark" type="submit">Reenviar correo</button></form><?php else: ?><form method="post" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="tipo" value="mesa"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><input class="campo" type="email" name="correo" required placeholder="Correo para enviarla" maxlength="190" style="flex:1;min-width:170px"><button class="btn btn-outline-dark" type="submit">Enviar por correo</button></form><?php endif; ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Esta invitación dejará de funcionar. ¿Desactivarla?')"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="mesa_revocar"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-outline-dark" type="submit">Desactivar</button></form>
        <?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
  <?php if ($fichasMesa): ?>
  <h3 style="margin:22px 0 6px">Consultantes de la mesa <span class="mut" style="font-weight:400;font-size:.85rem">· los 5 más recientes</span></h3>
  <form method="get" action="/consultantes.php" class="no-imprimir" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px"><input class="campo" type="search" name="q" placeholder="Buscar por nombre, correo o celular" style="flex:1;min-width:220px"><button class="btn btn-primary" type="submit">Buscar</button><a class="btn btn-outline-dark" href="/consultantes.php">Ver todos (<?= count($fichasMesa) ?>)</a></form>
  <div style="overflow-x:auto"><table class="tabla" style="min-width:560px">
    <tr><th>Persona</th><th>Edad · sexo</th><th>Tema a consultar</th><th></th></tr>
    <?php foreach (array_slice($fichasMesa, 0, 5) as $f): ?>
    <tr>
      <td><strong><?= h($f['nombre']) ?></strong><br><span class="mut"><?= h($f['email']) ?> · <?= h($f['telefono']) ?></span><br><?php if ((int)$f['email_verificado'] === 1): ?><span class="est e-activo">✔ Registrado · correo confirmado</span><?php else: ?><span class="est" style="background:#fff3cf;color:#8a6200">⏳ Registrado · correo sin confirmar</span><?php endif; ?></td>
      <td class="mut"><?= (int)$f['edad'] ?: '—' ?> · <?= h(['mujer' => 'Mujer', 'hombre' => 'Hombre', 'otro' => 'Otro'][$f['sexo']] ?? '—') ?></td>
      <td style="max-width:320px"><?= nl2br(h($f['tema_consulta'])) ?></td>
      <td><?php if ($f['mesa_id']): $ver = (int)$f['email_verificado'] === 1; $dg = preg_replace('/\D+/', '', (string)$f['telefono']); if (strlen($dg) === 10 && $dg[0] === '3') $dg = '57' . $dg;
        $lkM = $ver ? SITIO_URL . '/mesa-sistemica.php?id=' . (int)$f['mesa_id'] : SITIO_URL . '/confirmar-correo.php?token=' . $f['token_verificacion'];
        $txM = 'Hola ' . explode(' ', trim($f['nombre']))[0] . ', tu mesa sistémica 3D está lista. ' . ($ver ? 'Entra aquí: ' : 'Primero confirma tu correo aquí: ') . $lkM; ?>
        <div style="margin-bottom:6px"><?= !empty($f['cerrada_en']) ? '<span class="est" style="background:#efeaf8;color:#2c2344">🔒 Mesa cerrada</span>' : '<span class="est e-activo">Mesa abierta</span>' ?><?= (int)$f['n_mesas'] > 1 ? ' <a class="mut" href="/mesa-sistemica.php">' . (int)$f['n_mesas'] . ' mesas en total</a>' : '' ?></div>
        <?php $sf = $salaMesa[(int)$f['mesa_id']] ?? ''; if ($sf === 'esperando'): ?><div style="margin-bottom:6px"><span class="est" style="background:#fff3cf;color:#8a6200">🚪 En sala de espera</span></div>
        <a class="btn btn-primary" href="/mesa-sistemica.php?id=<?= (int)$f['mesa_id'] ?>">Entrar a esta mesa y admitir</a>
        <?php else: ?><a class="btn btn-outline-dark" href="/mesa-sistemica.php?id=<?= (int)$f['mesa_id'] ?>">Abrir su mesa</a><?php endif; ?>
        <?php $ing = $ingresoMesa[(int)$f['mesa_id']] ?? 0; if ($ing): ?><span class="est e-activo" title="Confirmación de ingreso">✅ Ingresó a la mesa a las <?= date('H:i', $ing) ?><?= $sf === 'admitido' ? ' · ● ahora en la mesa' : ' · ya salió' ?></span><?php elseif ($sf === 'admitido'): ?><span class="est e-activo">● En la mesa</span><?php endif; ?>
        <?php if ($dg || !$ver): ?><a class="btn btn-outline-dark" target="_blank" rel="noopener" href="https://wa.me/<?= h($dg) ?>?text=<?= rawurlencode($txM) ?>">Reenviar por WhatsApp</a><?php endif; ?>
        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="mesa_cerrar"><input type="hidden" name="ficha" value="<?= (int)$f['id'] ?>"><input type="hidden" name="cerrar" value="<?= empty($f['cerrada_en']) ? 1 : 0 ?>"><button class="btn btn-outline-dark" type="submit"><?= empty($f['cerrada_en']) ? '✔ Cerrar mesa' : 'Reabrir mesa' ?></button></form>
        <details style="display:inline-block;vertical-align:top"><summary class="btn btn-outline-dark" style="cursor:pointer;list-style:none">＋ Nueva mesa</summary>
          <form method="post" style="margin-top:8px;padding:10px;border:1px solid #e0d6bf;border-radius:10px;background:#fffaf0;max-width:360px;text-align:left" onsubmit="return confirm('Se crea una mesa nueva para este consultante y la actual se cierra (queda guardada). ¿Continuar?')">
            <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="mesa_nueva"><input type="hidden" name="ficha" value="<?= (int)$f['id'] ?>">
            <p class="mut" style="margin:0 0 6px"><b>Datos del consultante</b> (todos obligatorios)</p>
            <label class="etq">Nombre completo</label><input class="campo" name="nombre" required maxlength="150" value="<?= h($f['nombre']) ?>">
            <label class="etq">Edad</label><input class="campo" name="edad" type="number" min="1" max="120" required value="<?= h($f['edad'] ?? '') ?>">
            <label class="etq">Sexo</label><select class="campo" name="sexo" required><option value="">Selecciona…</option><?php foreach (['mujer' => 'Mujer', 'hombre' => 'Hombre', 'otro' => 'Otro'] as $k => $v): ?><option value="<?= $k ?>"<?= ($f['sexo'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
            <label class="etq">Tema a consultar (de esta mesa)</label><textarea class="campo" name="tema" rows="2" required maxlength="600"><?= h($f['tema_consulta'] ?? '') ?></textarea>
            <label class="etq">Correo electrónico</label><input class="campo" name="correo" type="email" required maxlength="120" value="<?= h($f['email'] ?? '') ?>">
            <label class="etq">Celular</label><input class="campo" name="celular" type="tel" required maxlength="30" value="<?= h($f['telefono'] ?? '') ?>">
            <button class="btn btn-primary" type="submit" style="margin-top:8px">Crear mesa nueva</button>
          </form></details>
        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="mesa_reenviar"><input type="hidden" name="ficha" value="<?= (int)$f['id'] ?>"><button class="btn btn-outline-dark" type="submit"><?= $ver ? 'Reenviar enlace por correo' : 'Reenviar confirmación de correo' ?></button></form>
      <?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
  <h2 style="margin-top:0">Evaluaciones recibidas</h2>
  <?php if (!$lista): ?><p class="mut">Aún no hay evaluaciones. Cuando alguien se registre con tu enlace, aparecerá aquí.</p><?php else: ?>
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
        <?php if ((int)$r['email_verificado'] !== 1): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_confirmacion"><input type="hidden" name="uid" value="<?= (int)$r['uid'] ?>"><button class="btn btn-outline-dark" type="submit">Reenviar confirmación</button></form><?php endif; ?>
        <?php if ($r['estado'] === 'completada'): ?> <a class="btn btn-outline-dark" href="/informe.php?id=<?= (int)$r['id'] ?>">Informe</a><?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-top:0">Enlaces enviados</h2>
  <?php if (!$enlaces): ?><p class="mut">Aún no has creado enlaces.</p><?php else: ?>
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
          <?php if (!empty($e['correo_destino'])): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="tipo" value="eval"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-outline-dark" type="submit">Reenviar correo</button></form><?php else: ?><form method="post" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="reenviar_invitacion"><input type="hidden" name="tipo" value="eval"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><input class="campo" type="email" name="correo" required placeholder="Correo para enviarla" maxlength="190" style="flex:1;min-width:170px"><button class="btn btn-outline-dark" type="submit">Enviar por correo</button></form><?php endif; ?>
          <form method="post" style="display:inline" onsubmit="return confirm('Este enlace dejará de funcionar. ¿Desactivarlo?')">
            <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="revocar"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
            <button class="btn btn-outline-dark" type="submit">Desactivar</button></form>
        <?php elseif ($st === 'vencido' || $st === 'revocado'): if ((int)$e['usos'] < (int)$e['usos_max']): ?>
          <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>"><input type="hidden" name="accion" value="extender"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
            <button class="btn btn-outline-dark" type="submit">Reactivar 3 días</button></form>
        <?php endif; endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>
<script>
document.querySelectorAll('#chips-tests .tchip, #chips-incluir .tchip').forEach(function (l) {
  var c = l.querySelector('input');
  c.addEventListener('change', function () { l.classList.toggle('on', c.checked); refrescar(); });
});
function refrescar() {
  var ev = document.querySelector('#chips-incluir input[value=evaluacion]').checked;
  document.getElementById('bloque-tests').style.display = ev ? '' : 'none';
}
refrescar();
document.getElementById('f-envio').addEventListener('submit', function (e) {
  var f = this, ev = f.querySelector('#chips-incluir input[value=evaluacion]').checked, me = f.querySelector('#chips-incluir input[value=mesa]').checked;
  if (!ev && !me) { e.preventDefault(); alert('Elige qué enviar: evaluación, mesa 3D o ambas.'); return; }
  if (ev && !f.querySelector('#chips-tests input:checked')) { e.preventDefault(); alert('Elige al menos un test.'); }
});
(function () {
  var prev = -1, ban = document.getElementById('banner-sala');
  function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
  function beep() { try { var a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(), g = a.createGain(); o.connect(g); g.connect(a.destination); o.frequency.value = 660; g.gain.value = 0.08; o.start(); o.stop(a.currentTime + 0.25); } catch (e) {} }
  function pintar(l) {
    ban.style.display = l.length ? '' : 'none';
    ban.innerHTML = l.map(function (w) {
      return '<div class="card" style="border:2px solid #F5C343;background:#fffbea;display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:8px"><div><span style="font-size:1.4rem">🚪</span> <strong>' + esc(w.nombre) + '</strong> está en la sala de espera, pidiendo ingresar a su mesa.</div><a class="btn btn-primary" href="/mesa-sistemica.php?id=' + w.mesa_id + '">Entrar a su mesa y admitirlo</a></div>';
    }).join('');
  }
  function sondear() {
    fetch('/portal-terapeuta.php?esperando=1', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (l) {
      if (prev >= 0 && l.length > prev) beep();
      prev = l.length; pintar(l);
    }).catch(function () {});
  }
  // Confirmación de ingreso: avisa (una vez) cuando un consultante admitido entra a su mesa
  var vistos = null, bi = document.getElementById('banner-ingreso');
  function sondearIngresos() {
    fetch('/portal-terapeuta.php?ingresos=1', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (l) {
      var ids = {}; l.forEach(function (w) { ids[w.mesa_id] = 1; });
      if (vistos !== null) l.forEach(function (w) {
        if (vistos[w.mesa_id]) return; beep();
        var d = document.createElement('div'); d.className = 'card'; d.style.cssText = 'border:2px solid #2a9d5b;background:#eaf8f0;display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:8px';
        d.innerHTML = '<div><span style="font-size:1.4rem">✅</span> <strong>' + esc(w.nombre) + '</strong> ingresó a su mesa a las ' + esc(w.hora) + '.</div><div><a class="btn btn-primary" href="/mesa-sistemica.php?id=' + w.mesa_id + '">Abrir su mesa</a> <button type="button" class="btn btn-outline-dark">Entendido</button></div>';
        d.querySelector('button').addEventListener('click', function () { d.remove(); }); bi.appendChild(d);
      });
      vistos = ids;
    }).catch(function () {});
  }
  sondearIngresos(); setInterval(sondearIngresos, 5000);
  prev = ban.children.length; setInterval(sondear, 5000);
})();
</script>
<?php paginaFin();
