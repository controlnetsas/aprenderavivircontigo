<?php
// reenviar-confirmacion.php — reenvía SOLO el correo de confirmación (sin tocar la contraseña).
// Llega desde el login cuando la cuenta aún no está confirmada; el correo ya viene escrito.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/sincronizacion.php';

$pend = (string)($_SESSION['pend_confirmar'] ?? '');   // correo con el que acaba de intentar entrar (contraseña correcta)
$estado = ''; $error = ''; $destino = '';
$wa = 'https://wa.me/573176435131?text=' . rawurlencode('Hola Carlos, me registré pero no me llega el correo de confirmación.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verificaCsrf();
  $email = trim($_POST['correo'] ?? '');
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $error = 'Escribe un correo válido.'; }
  elseif (!empty($_SESSION['confirmar_ultimo']) && time() - (int)$_SESSION['confirmar_ultimo'] < 60) {
    $error = 'Ya te lo enviamos hace un momento. Espera un minuto antes de pedirlo otra vez y revisa spam o promociones.';
  } else {
    $_SESSION['confirmar_ultimo'] = time();
    $pdo = conexionDB();
    $s = $pdo->prepare("SELECT id, nombre, email_verificado FROM usuarios WHERE email = ?"); $s->execute([$email]); $u = $s->fetch(PDO::FETCH_ASSOC);
    $propio = $pend !== '' && strcasecmp($pend, $email) === 0; // solo quien probó su contraseña ve errores reales
    if ($u && (int)$u['email_verificado'] === 1) {
      $estado = 'ya';
    } elseif ($u) {
      $tv = bin2hex(random_bytes(32));
      $pdo->prepare("UPDATE usuarios SET token_verificacion = ? WHERE id = ?")->execute([$tv, $u['id']]);
      $pr = textoSeguro(explode(' ', trim($u['nombre']))[0]);
      $ok = enviarCorreo($email, $u['nombre'], 'Confirma tu correo — Aprender a Vivir Contigo',
        '<h2 style="margin-top:0;">Hola, ' . $pr . '</h2>'
        . '<p>Ya recibimos tu registro. Falta un último paso para activar tu acceso: confirmar que este correo es tuyo. Pulsa el botón.</p>'
        . botonCorreo(SITIO_URL . '/confirmar-correo.php?token=' . $tv, 'Confirmar mi correo')
        . '<p style="font-size:13px;color:#6b6480">Si no lo ves en tu bandeja, revisa spam o promociones.</p>');
      if (!$ok && $propio) { $error = 'No pudimos enviar el correo en este momento. Inténtalo de nuevo en unos minutos o escríbele a Carlos por WhatsApp.'; $_SESSION['confirmar_ultimo'] = 0; }
      else $estado = 'enviado';
    } else { $estado = 'enviado'; } // no revela si la cuenta existe
    $destino = $email;
  }
}

paginaInicio('Confirma tu correo');
echo '<div class="card"><h1>Confirma tu correo</h1>';
if ($estado === 'enviado') {
  $ocul = preg_replace('/^(.).*(@.*)$/', '$1•••$2', $destino);
  echo aviso('ok', 'Si ese correo tiene una cuenta sin confirmar, te enviamos el mensaje a <strong>' . h($ocul) . '</strong>. Puede tardar unos minutos; revisa también spam o promociones.');
  echo '<p>Cuando llegue, pulsa el botón <strong>«Confirmar mi correo»</strong>: te llevará directo a tu cuenta.</p>'
     . '<p class="mut">¿Pasaron 10 minutos y no llega? <a href="' . h($wa) . '" target="_blank" rel="noopener">Escríbele a Carlos por WhatsApp</a>.</p>'
     . '<p><a href="/login.html">Volver a iniciar sesión</a></p></div>';
  paginaFin(); exit;
}
if ($estado === 'ya') {
  echo aviso('ok', 'Ese correo ya está confirmado. Inicia sesión normalmente.') . '<p><a class="btn btn-primary" href="/login.html">Iniciar sesión</a></p></div>';
  paginaFin(); exit;
}
if ($error) echo aviso('err', h($error));
?>
  <p>Tu cuenta existe, pero falta confirmar el correo. Te enviamos de nuevo el mensaje de confirmación; no cambia tu contraseña.</p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(tokenCsrf()) ?>">
    <label class="etq" for="correo">Correo electrónico</label>
    <input class="campo" id="correo" name="correo" type="email" required maxlength="190" value="<?= h($pend) ?>">
    <p><button class="btn btn-primary" type="submit">Reenviar correo de confirmación</button></p>
  </form>
  <p class="mut">¿No te llega? <a href="<?= h($wa) ?>" target="_blank" rel="noopener">Escríbele a Carlos por WhatsApp</a> y te ayuda a activar tu cuenta.</p>
  <p class="mut"><a href="/login.html">Volver a iniciar sesión</a></p>
</div>
<?php paginaFin();
