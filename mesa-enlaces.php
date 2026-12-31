<?php
// mesa-enlaces.php — invitaciones temporales a la Mesa sistémica 3D (código/enlace que el terapeuta envía por correo o WhatsApp).
// Reutiliza las reglas de enlaces-evaluacion.php: vigencia, usos y 3 meses de acceso para quien se registra.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/enlaces-evaluacion.php';

/** Crea solo las tablas necesarias (sin phpMyAdmin). Seguro de repetir. */
function prepararBaseMesaEnlaces(PDO $pdo): void {
  try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS enlaces_mesa (
      id INT AUTO_INCREMENT PRIMARY KEY,
      terapeuta_usuario_id INT NOT NULL,
      token CHAR(64) NOT NULL,
      nombre_destino VARCHAR(150) NULL,
      correo_destino VARCHAR(190) NULL,
      celular_destino VARCHAR(30) NULL,
      expira_en DATETIME NULL,
      usos_max INT NOT NULL DEFAULT 1,
      usos INT NOT NULL DEFAULT 0,
      activo TINYINT NOT NULL DEFAULT 1,
      creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY uq_token (token)
    ) CHARACTER SET utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fichas_mesa (
      id INT AUTO_INCREMENT PRIMARY KEY,
      usuario_id INT NOT NULL,
      enlace_id INT NULL,
      terapeuta_usuario_id INT NULL,
      nombre VARCHAR(150) NOT NULL,
      edad INT NULL,
      sexo VARCHAR(20) NULL,
      tema_consulta TEXT NULL,
      mesa_id INT NULL,
      creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_usuario (usuario_id)
    ) CHARACTER SET utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS constelaciones (
      id INT AUTO_INCREMENT PRIMARY KEY,
      usuario_id INT NOT NULL,
      titulo VARCHAR(150) NOT NULL,
      tema VARCHAR(60) NOT NULL DEFAULT 'familia',
      datos LONGTEXT NOT NULL,
      miniatura MEDIUMTEXT NULL,
      creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_usuario (usuario_id)
    ) CHARACTER SET utf8mb4");
  } catch (Throwable $e) { error_log('prepararBaseMesaEnlaces: ' . $e->getMessage()); }
}

function estadoEnlaceMesa(array $e): string { return estadoEnlace($e); }

function enlaceMesaVigente(PDO $pdo, $token) {
  if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
  try { $s = $pdo->prepare("SELECT * FROM enlaces_mesa WHERE token = ? AND activo = 1"); $s->execute([$token]); $e = $s->fetch(PDO::FETCH_ASSOC); }
  catch (Throwable $ex) { return null; }
  return ($e && estadoEnlace($e) === 'activo') ? $e : null;
}

function consumirEnlaceMesa(PDO $pdo, int $id): bool {
  $s = $pdo->prepare("UPDATE enlaces_mesa SET usos = usos + 1 WHERE id = ? AND activo = 1 AND usos < usos_max AND (expira_en IS NULL OR expira_en > ?)");
  $s->execute([$id, ahoraBogota()]);
  return $s->rowCount() === 1;
}

/** Guarda la ficha básica y deja lista la primera mesa de la persona (con su figura «Yo»). Devuelve el id de la mesa. */
function crearFichaYMesa(PDO $pdo, int $usuarioId, array $enlace, string $nombre, int $edad, string $sexo, string $tema): int {
  $aspYo = ['hombre' => 'hombre', 'mujer' => 'mujer'][$sexo] ?? 'neutro'; // la figura del consultante respeta el sexo del registro
  $datos = json_encode(['figuras' => [['id' => 1, 'rol' => 'yo', 'nombre' => explode(' ', $nombre)[0], 'aspecto' => $aspYo, 'x' => 0, 'z' => 3, 'rot' => 3.142, 'tam' => 1, 'acostado' => false]],
                        'consultante' => $nombre, 'notas' => '', 'meet' => '', 'ciego' => false, 'revelado' => false], JSON_UNESCAPED_UNICODE);
  $pdo->prepare("INSERT INTO constelaciones (usuario_id, titulo, tema, datos) VALUES (?,?,?,?)")
      ->execute([$usuarioId, mb_substr('Mi mesa · ' . explode(' ', $nombre)[0], 0, 150), 'otro', $datos]);
  $mesaId = (int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO fichas_mesa (usuario_id, enlace_id, terapeuta_usuario_id, nombre, edad, sexo, tema_consulta, mesa_id) VALUES (?,?,?,?,?,?,?,?)")
      ->execute([$usuarioId, $enlace['id'], $enlace['terapeuta_usuario_id'], $nombre, $edad ?: null, $sexo, $tema, $mesaId]);
  return $mesaId;
}


// Texto corto sobre el objetivo y la filosofía del ejercicio (correos y página de invitación)
function mesaTextoObjetivo(): string {
  return '<div style="background:#f6f1fb;border-radius:12px;padding:14px 16px;margin:16px 0;color:#3b3350;font-size:14.5px;line-height:1.55">'
    . '<strong>¿Para qué es este ejercicio?</strong><br>'
    . 'La mesa sistémica te permite mirar tu familia desde afuera: ubicar a cada persona, notar distancias, miradas y lugares, y descubrir qué pide ser visto. '
    . 'Se inspira en las <em>constelaciones familiares</em> de Bert Hellinger —en todo sistema hay pertenencia, orden y equilibrio— y en la <em>Aceptología</em> de Gerardo Schmedling: la transformación empieza por aceptar lo que es, tal como es.'
    . '<br><br><strong>Ten presente:</strong> este es solo el comienzo de un proceso. Los resultados son individuales y dependen de tu trabajo consciente y de la disciplina para aplicar lo que descubras en tu vida diaria.'
    . '</div>';
}
