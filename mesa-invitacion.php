<?php
// mesa-invitacion.php — el consultante entra con el enlace temporal que le envió el terapeuta, se registra con su correo
// y deja sus datos básicos (nombre, edad, sexo, tema a consultar). Al terminar tiene su mesa lista.
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/camino-nucleo.php';
require_once __DIR__ . '/mesa-enlaces.php';
require_once __DIR__ . '/sincronizacion.php';
require_once __DIR__ . '/correos.php';

$pdo = conexionDB();
prepararBaseMesaEnlaces($pdo);
$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$enlace = enlaceMesaVigente($pdo, $token);
$yo = !empty($_SESSION['usuario_id']) ? usuarioActual() : null;
$esTer = $yo && ($yo['rol'] ?? '') === 'terapeuta';
$err = '';
$CONFLICTOS = ['pareja' => 'Conflicto de pareja', 'madre' => 'Relación con mi madre', 'padre' => 'Relación con mi padre', 'hermanos' => 'Hermanos', 'hijos' => 'Hijos',
  'lealtad' => 'Lealtad familiar', 'ancestro' => 'Ancestro o persona excluida de la familia', 'duelo' => 'Duelo o pérdida', 'salud' => 'Salud o enfermedad', 'dinero' => 'Dinero, trabajo o abundancia',
  'abortos' => 'Abortos o hijos no nacidos', 'otro' => 'Otro'];
$SEXOS = ['mujer' => 'Mujer', 'hombre' => 'Hombre', 'otro' => 'Otro / prefiero no decir'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $enlace) {
  $nombre = trim($_POST['nombre'] ?? ''); $edad = (int)($_POST['edad'] ?? 0); $sexo = $_POST['sexo'] ?? '';
  $confSel = array_values(array_filter((array)($_POST['conflictos'] ?? []), fn($c) => is_string($c) && isset($CONFLICTOS[$c])));
  $temaLibre = mb_substr(trim($_POST['tema'] ?? ''), 0, 800);
  $tema = ($confSel ? 'Conflictos a trabajar: ' . implode(', ', array_map(fn($c) => $CONFLICTOS[$c], $confSel)) . ($temaLibre !== '' ? "\n" : '') : '') . $temaLibre;
  if (!empty($_POST['cp_extra'])) { header('Location: /'); exit; }
  if ($yo && !$esTer) { $nombre = $yo['nombre']; }
  if (mb_strlen($nombre) < 5 || mb_strpos($nombre, ' ') === false || $edad < 5 || $edad > 110 || !isset($SEXOS[$sexo]) || (mb_strlen($temaLibre) < 5 && !$confSel) || empty($_POST['consentimiento'])) $err = 'datos';
  elseif ($yo && !$esTer) {
    // Ya tiene cuenta y está con sesión: solo guarda su ficha y recibe su mesa.
    try {
      $pdo->beginTransaction();
      if (!consumirEnlaceMesa($pdo, (int)$enlace['id'])) throw new RuntimeException('enlace');
      $mesaId = crearFichaYMesa($pdo, (int)$yo['id'], $enlace, $nombre, $edad, $sexo, $tema);
      otorgarAccesoConsultante($pdo, (int)$yo['id']);
      $pdo->commit();
      header('Location: /membresia.php?mesa=' . $mesaId); exit;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('mesa-invitacion: ' . $e->getMessage()); $err = $e->getMessage() === 'enlace' ? 'enlace' : 'general'; }
  } else {
    $email = trim($_POST['correo'] ?? ''); $cel = trim($_POST['whatsapp'] ?? ''); $p1 = $_POST['password'] ?? ''; $p2 = $_POST['password2'] ?? '';
    $dig = preg_replace('/\D+/', '', $cel);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($dig) < 10 || strlen($dig) > 15) $err = 'datos';
    elseif ($p1 !== $p2) $err = 'clave';
    elseif (strlen($p1) < 8) $err = 'clave8';
    else {
      $ex = $pdo->prepare("SELECT id FROM usuarios WHERE email = ?"); $ex->execute([$email]);
      if ($ex->fetch()) $err = 'existe';
      else {
        $hash = password_hash($p1, PASSWORD_DEFAULT); $tv = bin2hex(random_bytes(32));
        try {
          $pdo->beginTransaction();
          $pdo->prepare("INSERT INTO usuarios (nombre, email, telefono, password_hash, estado_membresia, email_verificado, token_verificacion) VALUES (?,?,?,?, 'pendiente', 0, ?)")
              ->execute([$nombre, $email, $cel, $hash, $tv]);
          $uid = (int)$pdo->lastInsertId();
          if (!consumirEnlaceMesa($pdo, (int)$enlace['id'])) throw new RuntimeException('enlace');
          crearFichaYMesa($pdo, $uid, $enlace, $nombre, $edad, $sexo, $tema);
          otorgarAccesoConsultante($pdo, $uid);
          $pdo->commit();
          try { sincronizarContactoHubSpot($nombre, $email); sincronizarContactoBrevo($nombre, $email, $cel, 'Mesa sistémica'); } catch (Throwable $e) { error_log('sync: ' . $e->getMessage()); }
          $primer = textoSeguro(primerNombre($nombre));
          try { enviarCorreo($email, $nombre, 'Confirma tu correo y entra a tu mesa — Aprender a Vivir Contigo',
            '<h2 style="margin-top:0;">Hola, ' . $primer . '</h2>'
            . '<p>Tu terapeuta te invitó a la <strong>Mesa sistémica 3D</strong>: un espacio para mirar tu sistema familiar de forma visual, con calma y a tu ritmo.</p>'
            . '<p><strong>Ya recibimos tus datos.</strong> Falta un último paso para activar tu acceso: confirmar que este correo es tuyo. Pulsa el botón; después verás el enlace para entrar a tu mesa.</p>'
            . botonCorreo(SITIO_URL . '/confirmar-correo.php?token=' . $tv, 'Confirmar mi correo')
            . mesaTextoObjetivo()
            . '<p style="font-size:13px;color:#6b6478">Es un ejercicio complementario y no reemplaza un acompañamiento terapéutico.</p>'); }
          catch (Throwable $e) { error_log('correo mesa: ' . $e->getMessage()); }
          header('Location: /revisa-tu-correo.html?correo=' . urlencode($email)); exit;
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('mesa-invitacion: ' . $e->getMessage()); $err = $e->getMessage() === 'enlace' ? 'enlace' : 'general'; }
      }
    }
  }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$enlace) $err = 'enlace';
$vivo = $enlace !== null && $err !== 'enlace';
$v = fn($k) => h($_POST[$k] ?? '');

paginaInicio('Invitación a tu mesa sistémica');
?>
<style>
.mi-conf{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:6px 12px;margin:6px 0 14px}.mi-conf label{display:flex;gap:8px;align-items:flex-start;font-size:14px;cursor:pointer;background:#fdf9f2;border:1px solid #eadfc8;border-radius:10px;padding:8px 10px}.mi-conf input{margin-top:3px}
.mi-hero{background:linear-gradient(135deg,#211A33,#4a2c5a 60%,#C2607D);color:#fff;border-radius:20px;padding:34px 22px;text-align:center;margin:6px 0 16px}
.mi-hero h1{color:#fff;font-size:1.9rem;margin:.1em 0 .3em}.mi-hero p{color:rgba(255,255,255,.92);max-width:46ch;margin:.4em auto;font-size:17px}
.mi-form{background:#fff;border-radius:18px;padding:22px;max-width:620px;margin:0 auto 18px;box-shadow:0 6px 24px rgba(33,26,51,.1)}
.mi-form .etq{display:block;font-size:13px;font-weight:600;margin:12px 0 3px;color:#211A33}
.mi-form .g2{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}
.mi-form textarea{min-height:90px}
.mi-err{background:#fde8e8;color:#8a1f1f;border-radius:14px;padding:14px 18px;max-width:620px;margin:0 auto 14px;font-size:16px}
.mi-pasos{max-width:620px;margin:0 auto 16px;display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.mi-pasos div{background:#FDF9F2;border-radius:14px;padding:12px;font-size:14.5px}.mi-pasos b{display:block;font-family:Poppins,Arial,sans-serif}
@media(max-width:600px){.mi-form .g2,.mi-pasos{grid-template-columns:1fr}.mi-hero h1{font-size:1.55rem}}
</style>
<div class="mi-hero">
  <p style="font-family:Poppins,Arial,sans-serif;font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#F5C343;font-weight:600">Reconoce tu esencia</p>
  <h1>Te invitaron a tu mesa sistémica</h1>
  <p>Un espacio para mirar tu familia de forma visual y acompañada. Cuéntanos algunos datos para empezar: solo los ve tu terapeuta.</p>
</div>
<div style="max-width:620px;margin:0 auto 14px"><?= mesaTextoObjetivo() ?></div>

<?php if ($err === 'enlace' || !$enlace): ?>
  <div class="mi-err" style="text-align:center">Este enlace <strong>ya no es válido</strong> (venció, se usó o fue desactivado). Pídele uno nuevo a tu terapeuta.</div>
<?php elseif ($esTer): ?>
  <div class="mi-err" style="background:#fff6d9;color:#5b4300">Estás con la cuenta de terapeuta. Esta página es para el consultante: copia el enlace y envíaselo.</div>
<?php else: ?>
  <div class="mi-pasos"><div><b>1 · Tus datos</b>Nombre, edad, sexo y el tema que quieres trabajar.</div><div><b>2 · Tu correo</b>Te llega un mensaje para confirmarlo.</div><div><b>3 · Tu mesa</b>Entras y colocas tu familia en 3D.</div></div>
  <?php if ($err): ?><div class="mi-err"><?php
    echo $err === 'datos' ? 'Revisa tus datos: nombre y apellido, edad, sexo, el tema a consultar, un celular de al menos 10 dígitos y acepta el uso de tus datos.'
       : ($err === 'clave' ? 'Las contraseñas no coinciden.' : ($err === 'clave8' ? 'La contraseña debe tener al menos 8 caracteres.'
       : ($err === 'existe' ? 'Ese correo <strong>ya tiene una cuenta</strong>. <a href="/login.html?next=' . h(urlencode('/mesa-invitacion.php?t=' . $token)) . '" style="color:#8a1f1f;font-weight:700;text-decoration:underline">Inicia sesión aquí</a> y volverás directo a esta invitación para recibir tu mesa 3D.'
       : 'No pudimos guardar tus datos. Inténtalo de nuevo.'))); ?></div><?php endif; ?>
  <form class="mi-form" method="post" autocomplete="off">
    <input type="hidden" name="t" value="<?= h($token) ?>">
    <div style="position:absolute;left:-9999px" aria-hidden="true"><input name="cp_extra" tabindex="-1" autocomplete="off"></div>
    <?php if ($yo): ?>
      <p style="margin-top:0">Hola, <strong><?= h(primerNombre($yo['nombre'])) ?></strong>. Ya tienes cuenta: solo completa estos datos y entras a tu mesa.</p>
    <?php else: ?>
      <label class="etq" for="m-nombre">Nombre completo*</label><input class="campo" id="m-nombre" name="nombre" required maxlength="150" value="<?= $v('nombre') ?: h($enlace['nombre_destino'] ?? '') ?>">
    <?php endif; ?>
    <div class="g2">
      <div><label class="etq" for="m-edad">Edad*</label><input class="campo" id="m-edad" name="edad" type="number" min="5" max="110" required value="<?= $v('edad') ?>"></div>
      <div><label class="etq" for="m-sexo">Sexo*</label><select class="campo" id="m-sexo" name="sexo" required><option value="">Elige…</option><?php foreach ($SEXOS as $k => $t): ?><option value="<?= h($k) ?>"<?= ($_POST['sexo'] ?? '') === $k ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></div>
    </div>
    <label class="etq">Conflictos que quieres trabajar en la mesa <span class="mut" style="font-weight:400">(puedes elegir varios)</span></label>
    <div class="mi-conf"><?php $marc = (array)($_POST['conflictos'] ?? []); foreach ($CONFLICTOS as $k => $t): ?><label><input type="checkbox" name="conflictos[]" value="<?= h($k) ?>"<?= in_array($k, $marc, true) ? ' checked' : '' ?>> <?= h($t) ?></label><?php endforeach; ?></div>
    <label class="etq" for="m-tema">Cuéntanos con tus palabras*<span class="mut" style="font-weight:400"> (obligatorio si no eliges ninguno)</span></label>
    <textarea class="campo" id="m-tema" name="tema" maxlength="800" placeholder="¿Qué te gustaría mirar o trabajar? Una o dos frases bastan."><?= $v('tema') ?></textarea>
    <?php if (!$yo): ?>
    <div class="g2">
      <div><label class="etq" for="m-correo">Correo electrónico*</label><input class="campo" id="m-correo" name="correo" type="email" required maxlength="190" value="<?= $v('correo') ?: h($enlace['correo_destino'] ?? '') ?>"></div>
      <div><label class="etq" for="m-cel">Celular*</label><input class="campo" id="m-cel" name="whatsapp" type="tel" required maxlength="30" placeholder="3001234567" value="<?= $v('whatsapp') ?: h($enlace['celular_destino'] ?? '') ?>"></div>
      <div><label class="etq" for="m-p1">Contraseña* (mín. 8)</label><input class="campo" id="m-p1" name="password" type="password" minlength="8" required autocomplete="new-password"></div>
      <div><label class="etq" for="m-p2">Confirma tu contraseña*</label><input class="campo" id="m-p2" name="password2" type="password" minlength="8" required autocomplete="new-password"></div>
    </div>
    <?php endif; ?>
    <label style="display:flex;gap:10px;margin:16px 0;align-items:flex-start"><input type="checkbox" name="consentimiento" value="1" required style="margin-top:4px"><span class="mut"><?= h(TEXTO_CONSENTIMIENTO_EVAL) ?></span></label>
    <button class="btn btn-primary" type="submit" style="width:100%;font-size:18px;padding:15px;justify-content:center;border-radius:28px">Registrarme y entrar a mi mesa</button>
    <p class="mut" style="text-align:center;margin:12px 0 0">Al registrarte tienes <strong>3 meses de acceso</strong> al Club de Membresía. Ejercicio complementario: no reemplaza un acompañamiento terapéutico.</p>
  </form>
<?php endif; ?>
<script src="/assets/js/password.js"></script>
<?php paginaFin();
