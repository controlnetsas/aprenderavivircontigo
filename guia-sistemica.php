<?php
// guia-sistemica.php — Motor de lectura sistémica de la Mesa 3D.
// Criterios tomados de María Colodrón, "Muñecos, metáforas y soluciones" (Desclée, 2009) y de los Órdenes del Amor de Bert Hellinger:
//  · metáforas espaciales (cerca/lejos, de frente/de espaldas, delante/detrás),
//  · órdenes del amor (pertenencia, jerarquía, dar y tomar),
//  · movimiento de la conciencia vs. movimiento del alma, amor ciego, movimiento interrumpido,
//  · frases sanadoras, visualizaciones y órdenes de la ayuda (no interpretar, proponer «me parece que…», retirarse).
// Son pistas para conversar, no diagnósticos: solo el consultante sabe qué significa su imagen.
// Uso: guiaSistemica($figuras, $temaDelConsultante, ['consultante' => true|false, 'sel' => idFiguraSeleccionada]).

function guiaNorm($t) {
  return strtr(mb_strtolower((string)$t, 'UTF-8'), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
}

function guiaRolesSimbolo() { return ['salud','enfermedad','dinero','conflicto','lealtad','ancestro']; }

function guiaLimpiar($figs) {
  $r = [];
  foreach ((array)$figs as $f) {
    if (!is_array($f) || empty($f['rol'])) continue;
    $r[] = ['id' => (int)($f['id'] ?? 0), 'rol' => (string)$f['rol'], 'nombre' => trim((string)($f['nombre'] ?? '')),
      'x' => (float)($f['x'] ?? 0), 'z' => (float)($f['z'] ?? 0), 'rot' => (float)($f['rot'] ?? 0), 'desc' => trim((string)($f['desc'] ?? ''))];
  }
  return $r;
}

function guiaSistemica(array $figsEntrada, $tema = '', array $op = []) {
  $paraConsultante = !empty($op['consultante']);
  $sel = isset($op['sel']) ? (int)$op['sel'] : 0;
  $figs = guiaLimpiar($figsEntrada);
  if ($paraConsultante) $figs = array_values(array_filter($figs, fn($f) => !in_array($f['rol'], guiaRolesSimbolo(), true))); // los símbolos son solo del terapeuta

  $ET = ['yo'=>'Yo','padre'=>'Padre','madre'=>'Madre','hermano'=>'Hermano','hermana'=>'Hermana','pareja'=>'Pareja','hijo'=>'Hijo','hija'=>'Hija','abuelo'=>'Abuelo','abuela'=>'Abuela',
    'tio'=>'Tío','tia'=>'Tía','adulto'=>'Adulto','nino'=>'Niño/a','excluido'=>'Excluido/ausente','aborto'=>'Aborto / no nacido','culpa'=>'Culpa','sintoma'=>'Tema o síntoma','otro'=>'Otro',
    'fallecido'=>'Fallecido/a','salud'=>'Salud','enfermedad'=>'Enfermedad','dinero'=>'Dinero','conflicto'=>'Conflicto de pareja','lealtad'=>'Lealtad familiar','ancestro'=>'Ancestro excluido'];
  $CON = ['yo'=>'tú','padre'=>'tu padre','madre'=>'tu madre','hermano'=>'tu hermano','hermana'=>'tu hermana','pareja'=>'tu pareja','hijo'=>'tu hijo','hija'=>'tu hija','abuelo'=>'tu abuelo','abuela'=>'tu abuela',
    'tio'=>'tu tío','tia'=>'tu tía','adulto'=>'la figura del adulto','nino'=>'la figura del niño/a','excluido'=>'la persona excluida o ausente','aborto'=>'el hijo o hermano no nacido','culpa'=>'la culpa',
    'sintoma'=>'el tema o síntoma','otro'=>'la figura «otro»','fallecido'=>'la persona fallecida'];
  $VOC = ['padre'=>'Querido papá','madre'=>'Querida mamá','abuelo'=>'Querido abuelo','abuela'=>'Querida abuela','hermano'=>'Querido hermano','hermana'=>'Querida hermana','hijo'=>'Querido hijo','hija'=>'Querida hija',
    'tio'=>'Querido tío','tia'=>'Querida tía'];
  $ORIG = ['padre','madre','abuelo','abuela','tio','tia'];
  $PARENT = ['padre','madre'];
  $EXCL = ['excluido','aborto','fallecido','ancestro'];
  $ACTUAL = ['pareja','hijo','hija'];
  $SIMB = guiaRolesSimbolo();

  $n  = function($f) use ($ET) { $r = $ET[$f['rol']] ?? 'Otro'; return $f['nombre'] !== '' ? $f['nombre'] . ' (' . $r . ')' : $r; };
  $nc = function($f) use ($CON) { $b = $CON[$f['rol']] ?? 'esa figura'; return ($f['nombre'] !== '' && $f['rol'] !== 'yo') ? $b . ' (' . $f['nombre'] . ')' : $b; };
  $voc = function($f) use ($VOC) { if (isset($VOC[$f['rol']])) return $VOC[$f['rol']]; return $f['nombre'] !== '' ? 'Querido/a ' . $f['nombre'] : 'Querido/a'; };
  $dist = fn($a, $b) => hypot($a['x'] - $b['x'], $a['z'] - $b['z']);
  // ángulo entre hacia dónde mira $a y la dirección hacia $b (0 = de frente, 180 = de espaldas)
  $ang = function($a, $b) { $dx = $b['x'] - $a['x']; $dz = $b['z'] - $a['z']; $d = hypot($dx, $dz); if ($d < 0.01) return 0;
    return rad2deg(acos(max(-1, min(1, ($dx * sin($a['rot']) + $dz * cos($a['rot'])) / $d)))); };

  // Frases sanadoras por destinatario (de «Yo» hacia la figura). Basadas en los ejemplos de Colodrón/Hellinger.
  $FR = [
    'padre' => ['Querido papá, te veo. Tú eres el grande y yo soy el pequeño.', 'Gracias por darme la vida; la tomo al precio que te costó y que a mí me cuesta.', 'Tomo lo que me diste con amor y renuncio a lo que no pudiste darme. Ya soy mayor y me hago cargo.'],
    'madre' => ['Querida mamá, te veo. Tú eres la grande y yo soy el pequeño.', 'Gracias por darme la vida; la tomo al precio que te costó y que a mí me cuesta.', 'Tomo lo que me diste con amor y renuncio a lo que no pudiste darme. Ya soy mayor y me hago cargo.'],
    'abuelo' => ['Querido abuelo, te veo y te honro. Tú eres el grande y yo soy el pequeño.', 'Lo que cargaste es tuyo; lo dejo contigo con amor. Mírame con buenos ojos si vivo mi vida.'],
    'abuela' => ['Querida abuela, te veo y te honro. Tú eres la grande y yo soy el pequeño.', 'Lo que cargaste es tuyo; lo dejo contigo con amor. Mírame con buenos ojos si vivo mi vida.'],
    'tio' => ['Querido tío, ahora veo tu destino y lo respeto. Te doy un lugar en mi corazón.'],
    'tia' => ['Querida tía, ahora veo tu destino y lo respeto. Te doy un lugar en mi corazón.'],
    'hermano' => ['Querido hermano, tú tienes tu lugar y yo el mío. No tenemos que competir.', 'Respeto tu camino; yo sigo el mío.'],
    'hermana' => ['Querida hermana, tú tienes tu lugar y yo el mío. No tenemos que competir.', 'Respeto tu camino; yo sigo el mío.'],
    'pareja' => ['No soy mejor ni peor que tú; te doy el lugar de respeto que mereces.', 'Amo lo que traes de tu familia y tomo lo bueno que hubo entre nosotros.', 'Lo tuyo lo dejo contigo; lo mío lo tomo yo.'],
    'hijo' => ['Querido hijo, te quiero entero, la mitad que viene de mí y la mitad que viene de tu otro progenitor.', 'Yo soy el grande y tú el pequeño: me hago cargo de lo mío; tú solo tomas.'],
    'hija' => ['Querida hija, te quiero entera, la mitad que viene de mí y la mitad que viene de tu otro progenitor.', 'Yo soy el grande y tú la pequeña: me hago cargo de lo mío; tú solo tomas.'],
    'excluido' => ['Ahora te veo. Tienes un lugar en mi corazón y en esta familia.', 'Te honro. Yo sigo mi camino y tú tienes tu destino; mírame con buenos ojos.'],
    'ancestro' => ['Ahora te veo. Tienes un lugar en mi corazón y en esta familia.', 'Te honro. Yo sigo mi camino y tú tienes tu destino; mírame con buenos ojos.'],
    'aborto' => ['Tú eres parte de esta familia y tienes un lugar en mi corazón.', 'Yo me quedo en la vida y tú me miras con buenos ojos.'],
    'fallecido' => ['Ahora veo el dolor que provocó tu muerte. Respeto tu destino y te dejo descansar en paz.', 'Por favor, mírame con buenos ojos si me quedo en la vida un poco más y la disfruto también en tu nombre.'],
    'culpa' => ['Asumo lo que me corresponde y dejo con cada uno lo que es suyo. Sigo perteneciendo.'],
    'sintoma' => ['Te veo y te doy un lugar. Miro lo que hay detrás de ti y lo respeto.', 'Puedes quedarte o puedes irte, como sea bueno para todos.'],
    'enfermedad' => ['Te veo y te doy un lugar. Miro lo que hay detrás de ti y lo respeto.', 'Puedes quedarte o puedes irte, como sea bueno para todos.'],
    'salud' => ['Me permito la salud. Tomo la vida con todo lo que vino con ella.'],
    'dinero' => ['Tomo lo que me dan con amor; me permito tener, recibir y disfrutar también en nombre de ustedes.'],
    'lealtad' => ['Yo por ti no; yo contigo. Lo hice por amor y ahora te devuelvo lo que es tuyo.', 'Por favor mírame con buenos ojos si vivo y soy feliz a mi manera.'],
    'conflicto' => ['No soy mejor ni peor que tú; te doy el lugar de respeto que mereces.', 'Lo tuyo lo dejo contigo; lo mío lo tomo yo.'],
  ];
  $frasesDe = function($f, $k = 2) use ($FR) { $l = $FR[$f['rol']] ?? ['Te veo. Tienes tu lugar y yo el mío.']; return array_slice($l, 0, $k); };
  $ORDEN = ['pertenencia' => 'Orden de pertenencia: todos tienen derecho a un lugar.', 'jerarquia' => 'Orden de jerarquía: quien llegó antes es el grande.', 'equilibrio' => 'Dar y tomar: de los mayores se toma; a los menores se da.'];

  $H = []; // hallazgos
  $add = function($id, array $ids, $prio, $ter, $preg, $orden, $con, array $frases, $mirada, $paso, $pos = false) use (&$H, $ORDEN) {
    $H[] = ['id' => $id, 'figs' => $ids, 'prio' => $prio, 'ter' => $ter, 'preg' => $preg, 'orden' => $orden ? ($ORDEN[$orden] ?? '') : '', 'con' => $con, 'frases' => $frases, 'mirada' => $mirada, 'paso' => $paso, 'pos' => $pos];
  };
  $fr = function($f, $k = 2) use ($frasesDe, $n) { $r = []; foreach ($frasesDe($f, $k) as $t) $r[] = [$n($f), $t]; return $r; };

  $yo = null; foreach ($figs as $f) if ($f['rol'] === 'yo') { $yo = $f; break; }
  $porRol = function($roles) use ($figs) { return array_values(array_filter($figs, fn($f) => in_array($f['rol'], (array)$roles, true))); };
  $personas = array_values(array_filter($figs, fn($f) => !in_array($f['rol'], array_merge($SIMB, ['culpa','sintoma']), true)));

  // ── 1. «Yo» frente a cada figura ──
  if ($yo) foreach ($figs as $f) {
    if ($f['id'] === $yo['id'] && $f['rol'] === 'yo') continue;
    if ($f['rol'] === 'yo') continue;
    $d = $dist($yo, $f); $aYo = $ang($yo, $f); $aF = $ang($f, $yo); $nf = $n($f); $es = in_array($f['rol'], $ORIG, true); $esPar = in_array($f['rol'], $PARENT, true);
    $simb = in_array($f['rol'], array_merge($SIMB, ['culpa','sintoma']), true);
    if ($simb) continue; // los símbolos se leen más abajo
    if ($aYo > 120 && $d > 0.2) {
      $add('yo_espalda_' . $f['id'], [$f['id']], $es || in_array($f['rol'], $EXCL, true) ? 3 : 2,
        '«Yo» da la espalda a ' . $nf . '.', '¿Qué no puede o no quiere mirar de ' . $nf . '? ¿A quién mira en su lugar?', $es ? 'pertenencia' : '',
        'En tu mesa le diste la espalda a ' . $nc($f) . '. Suele hablar de algo sin resolver o de un dolor que cuesta mirar.',
        $fr($f), 'Pasar de «no quiero mirar» a «puedo ver lo que fue, sin juicio».',
        'Durante unos días, visualiza a ' . $nc($f) . ' frente a ti, míralo/a a los ojos y repite las frases en voz alta.');
    } elseif ($aYo < 35 && $aF < 35 && $d > 0.2) {
      $add('miran_' . $f['id'], [$f['id']], 1, '«Yo» y ' . $nf . ' se miran de frente.', '¿Cómo se sienten al mirarse? ¿Hay algo que necesitan decirse?', '',
        'Tú y ' . $nc($f) . ' se miraron de frente: es una base de encuentro desde la que se puede trabajar.', $fr($f, 1), 'Mirar de frente es el primer paso para reconciliarse con lo que fue.', '', true);
    }
    if ($aF > 120 && $d > 0.2) {
      $add('f_espalda_' . $f['id'], [$f['id']], $esPar ? 3 : 2,
        $nf . ' da la espalda a «Yo».', '¿Hacia quién o qué mira ' . $nf . '? ¿Qué siente «Yo» al no ser mirado/a?', $es ? 'pertenencia' : '',
        'En tu mesa ' . $nc($f) . ' quedó de espaldas a ti: puede reflejar la sensación de no haber sido visto/a o una distancia afectiva.',
        [[$nf, $voc($f) . ', te busco con respeto. Si no puedes mirarme, lo respeto y sigo mi camino; te tomo tal como eres.']],
        'Dejar de esperar la mirada del otro y darse a uno mismo lo que se esperaba recibir.', 'Escribe una carta (que no tienes que enviar) a ' . $nc($f) . ' con lo que habrías querido recibir y con lo que sí recibiste.');
    }
    if ($d >= 5.5) {
      $add('lejos_' . $f['id'], [$f['id']], $esPar ? 2 : 1, $nf . ' está lejos de «Yo» (' . round($d, 1) . ').', '¿Qué los separa? ¿Hace falta acercarse o respetar la distancia?', '',
        'En tu mesa ' . $nc($f) . ' quedó lejos de ti: puede haber una distancia emocional o física que conviene mirar.', $fr($f, 1),
        'La distancia también protege: pregúntate si es hora de acercarte o de respetarla.', 'Observa esta semana cómo es tu contacto real con ' . $nc($f) . ' y da un pequeño paso si sientes que hace bien.');
    } elseif ($d <= 1.6 && $d > 0) {
      $add('cerca_' . $f['id'], [$f['id']], 1, $nf . ' está muy cerca de «Yo» (' . round($d, 1) . ').', '¿Cuánto espacio necesita cada uno? ¿Hay fusión, cuidado excesivo o apoyo?', $es ? 'jerarquia' : '',
        'En tu mesa ' . $nc($f) . ' quedó muy cerca de ti: puede ser apoyo, pero también fusión o una carga compartida.', [], 'Cerca no siempre es unión: a veces conviene dar un paso atrás para que cada uno sea adulto de su vida.', '');
    }
  }

  // ── 2. «Yo» mira al sistema de origen y da la espalda al actual ──
  if ($yo) {
    $mO = array_values(array_filter($porRol($ORIG), fn($f) => $ang($yo, $f) < 45 && $dist($yo, $f) > 0.2));
    $dA = array_values(array_filter($porRol($ACTUAL), fn($f) => $ang($yo, $f) > 110 && $dist($yo, $f) > 0.2));
    if ($mO && $dA) {
      $add('origen_actual', [$yo['id']], 3, '«Yo» mira a su familia de origen y da la espalda a su familia actual.', '¿Qué sigue cargando de su familia de origen? ¿Qué le impide mirar su vida presente?', 'jerarquia',
        'En tu mesa miras hacia atrás, a tu familia de origen, y das la espalda a tu familia actual. Cuando la mirada va hacia atrás, se sigue el destino de otro en vez del propio.',
        [['Tus mayores y tu familia actual', 'Honro a mis padres y a mis mayores, y ahora miro hacia mi vida, hacia ustedes. Por favor, mírenme con buenos ojos.']],
        'Mirar hacia delante: el sistema actual tiene prioridad, y se toma la vida de los mayores para vivirla.', 'Agradece a tus mayores en voz alta y, a continuación, haz algo concreto por tu pareja o hijos que hoy quede pendiente.');
    }
    $det = array_values(array_filter(array_merge($porRol($ORIG), $porRol(['excluido','ancestro','fallecido'])), function($f) use ($yo) {
      $dx = $f['x'] - $yo['x']; $dz = $f['z'] - $yo['z']; $s = $dx * sin($yo['rot']) + $dz * cos($yo['rot']); return $s < -1.0; }));
    if (count($det) >= 2) $add('mayores_detras', array_column($det, 'id'), 1, 'Los mayores están detrás de «Yo»: imagen de respaldo.', '¿Qué siente «Yo» al sentirlos detrás? ¿Puede apoyarse en ellos?', '',
      'Tus mayores quedaron detrás de ti, como respaldo: es una imagen de orden y de apoyo.', [], 'Tomar fuerza de quienes llegaron antes y caminar hacia delante.', 'Cada día, un minuto: imagina a tus padres y abuelos detrás de ti, apoyándote, y mira hacia delante.', true);
  }

  // ── 3. Los padres entre sí ──
  foreach ($porRol('padre') as $pa) foreach ($porRol('madre') as $ma) {
    $d = $dist($pa, $ma); $a1 = $ang($pa, $ma); $a2 = $ang($ma, $pa);
    if (($a1 > 110 && $a2 > 110) || $d >= 5) {
      $add('padres_dist', [$pa['id'], $ma['id']], 3, 'Padre y madre ' . ($a1 > 110 && $a2 > 110 ? 'se dan la espalda' : 'están lejos entre sí') . '.', '¿Qué vivió «Yo» entre ellos? ¿Toma partido por alguno?', 'pertenencia',
        'En tu mesa tus padres quedaron distanciados: puede que hayas sentido que debías elegir entre ellos.',
        [['Padre y madre', 'Papá, mamá: son mis padres, los dos. Lo que hay entre ustedes es suyo; a los dos los tomo.']],
        'Dejar de ser juez o puente entre los padres: los dos son igual de importantes.', 'Repite la frase a tus padres y reconoce qué parte de ti viene de cada uno.');
    }
    if ($yo) {
      $dp = $dist($yo, $pa); $dm = $dist($yo, $ma);
      if (abs($dp - $dm) > 3) {
        $cer = $dp < $dm ? $pa : $ma; $lej = $dp < $dm ? $ma : $pa;
        $add('alianza', [$cer['id'], $lej['id']], 2, '«Yo» está más cerca de ' . $n($cer) . ' que de ' . $n($lej) . '.', '¿Hay una alianza con uno de los padres? ¿Qué pasaría si se acerca al otro?', 'pertenencia',
          'En tu mesa estás mucho más cerca de ' . $nc($cer) . ' que de ' . $nc($lej) . ': puede indicar una alianza o una lealtad hacia uno de ellos.',
          [[$n($lej), $voc($lej) . ', te tomo también a ti: soy tu hijo/a, igual que de ' . ($cer['rol'] === 'madre' ? 'mamá' : 'papá') . '.']],
          'La fuerza viene de tomar a ambos padres: de la madre lo femenino, del padre lo masculino.', 'Piensa en tres cosas que recibiste de ' . $nc($lej) . ' y agradécelas en voz alta.');
      }
    }
  }

  // ── 4. Excluidos y ausentes ──
  foreach ($figs as $f) {
    if (!in_array($f['rol'], $EXCL, true)) continue;
    $nf = $n($f); $miran = array_filter($figs, fn($g) => $g['id'] !== $f['id'] && $dist($g, $f) > 0.2 && $ang($g, $f) < 50);
    if (!$miran) {
      $add('excl_' . $f['id'], [$f['id']], 3, 'Nadie mira a ' . $nf . '.', '¿Quién de la familia carga su destino (tristeza, enfermedad, repetición)? ¿Qué pasó con esta persona?', 'pertenencia',
        'En tu mesa nadie miraba a ' . $nc($f) . '. Todo miembro tiene derecho a un lugar; cuando alguien es olvidado, otro de la familia puede cargar su destino sin saberlo.',
        $fr($f), 'Incluir en lugar de olvidar: darle un lugar a quien fue excluido libera a quien lo cargaba.', 'Nómbralo/a en voz alta, enciende una vela o escribe su nombre: dale un lugar visible en tu historia.');
    } else {
      $add('excl_ok_' . $f['id'], [$f['id']], 1, $nf . ' es mirado/a por ' . implode(', ', array_map(fn($g) => $n($g), array_slice(array_values($miran), 0, 2))) . '.', '¿Qué cambia en la imagen cuando lo/la miran?', 'pertenencia',
        'En tu mesa ' . $nc($f) . ' tiene una mirada que lo/la incluye: es un paso hacia darle su lugar.', [], 'Mirar lo excluido es empezar a reconciliar.', '', true);
    }
  }

  // ── 5. Símbolos (solo terapeuta) ──
  if (!$paraConsultante) foreach ($figs as $f) {
    $dy = $yo ? $dist($yo, $f) : null; $nf = $n($f);
    $pos = $dy !== null ? ' a ' . round($dy, 1) . ' de «Yo»' : '';
    $ay = $yo ? $ang($yo, $f) : 0;
    if (in_array($f['rol'], ['enfermedad','sintoma'], true)) {
      $add('sint_' . $f['id'], [$f['id']], 3, 'Figura «' . $ET[$f['rol']] . '»' . $pos . '.', '¿A quién o qué del sistema se parece? ¿Qué pérdida o despedida temprana hay? ¿Qué siente el síntoma hacia «Yo» y «Yo» hacia él?', 'pertenencia', '',
        $fr($f), 'El síntoma no es un enemigo: puede ser un mensaje del sistema (no sustituye la atención médica).', '');
    } elseif ($f['rol'] === 'salud') {
      $add('salud_' . $f['id'], [$f['id']], 2, 'Figura «Salud»' . $pos . ($yo && $ay > 120 ? ' (de espaldas a «Yo»)' : '') . '.', '¿Qué cree que pierde si se permite estar bien? ¿A quién sigue en su malestar?', 'pertenencia', '', $fr($f, 1), '', '');
    } elseif ($f['rol'] === 'dinero') {
      $add('dinero_' . $f['id'], [$f['id']], 2, 'Figura «Dinero»' . $pos . ($yo && $ay > 120 ? ' (de espaldas a «Yo»)' : '') . '.',
        '¿Cómo era la relación de la madre (y del padre) con recibir, con el dinero, con el éxito? Dinero y cuerpo suelen proyectar el vínculo con la madre; títulos y carrera, con el padre.', 'equilibrio', '', $fr($f, 1), '', '');
    } elseif ($f['rol'] === 'conflicto') {
      $add('conf_' . $f['id'], [$f['id']], 2, 'Figura «Conflicto de pareja»' . $pos . '.', '¿Cada uno mira a su familia de origen? ¿Qué carga trae cada quien? ¿Hay hijos en medio?', 'equilibrio', '', $fr($f, 2), '', '');
    } elseif ($f['rol'] === 'lealtad') {
      $add('leal_' . $f['id'], [$f['id']], 3, 'Figura «Lealtad familiar»' . $pos . '.', '¿A quién sigue por amor ciego? ¿Destino de quién está cargando?', 'jerarquia', '', $fr($f, 2), '', '');
    } elseif ($f['rol'] === 'culpa') {
      $add('culpa_' . $f['id'], [$f['id']], 2, 'Figura «Culpa»' . $pos . '.', '¿Ante quién siente que falla? La culpa suele ser miedo a dejar de ser amado/a.', 'pertenencia', '', $fr($f, 1), '', '');
    }
  }

  // ── 6. Lo que se describió de cada figura (emociones, sentimientos, actitudes, acciones) ──
  $REG = [
    [['triste','llor','duelo','pena','dolor','luto','nostalg','despid'], 'duelo', 3, 'Tristeza o duelo: posible despedida pendiente.', '¿A quién o qué echa de menos? ¿Hay un adiós pendiente?', 'pertenencia',
      'hay tristeza o duelo', 'veo tu dolor y lo respeto; tienes un lugar en mi corazón.', 'Me permito sentir mi tristeza; es parte de mi amor y no me aleja de mi familia.', 'Del dolor que se evita al dolor que se honra: llorar también es amar.', 'Haz un pequeño ritual de despedida (una carta, una vela, un momento de silencio) por quien o lo que falta.', false],
    [['rabi','enoj','enfad','ira','furia','acus','reclam','resent','rencor'], 'rabia', 3, 'Rabia o reclamo: suele cubrir dolor o un amor que no llegó.', '¿A quién le dirige realmente esa rabia? ¿Qué le faltó recibir?', 'equilibrio',
      'hay rabia o reclamo', 'tomo lo que sí me diste y renuncio a lo que no pudiste darme. Ya soy mayor y me hago cargo.', 'Suelto el reclamo y tomo la responsabilidad de mi propio bienestar.', 'De «me deben» a «tomo lo que hay y hago con ello lo mejor que puedo».', 'Escribe lo que reclamas y luego lo que sí recibiste; léelo en voz alta y agradece lo segundo.', false],
    [['culp','remordim','arrepent'], 'culpa', 3, 'Culpa: suele indicar miedo a dejar de pertenecer o de ser amado/a.', '¿Ante quién siente que falla? ¿Qué cree que pasa si es feliz?', 'pertenencia',
      'aparece culpa', 'asumo lo que me toca y dejo contigo lo que es tuyo; sigo perteneciendo.', 'Puedo vivir mi vida y seguir perteneciendo a mi familia.', 'La culpa no siempre es falta: a veces es amor ciego que pide hacerse adulto.', 'Distingue qué es tu responsabilidad y qué heredaste; devuelve con amor lo que no es tuyo.', false],
    [['mied','temor','ansied','angust','panico','pavor'], 'miedo', 2, 'Miedo: posible temor a perder amor o pertenencia si se mueve o mira.', '¿Qué teme que pase? ¿A quién teme decepcionar?', 'pertenencia',
      'hay miedo', 'tengo miedo y aun así tomo mi lugar; sigo siendo parte de esta familia.', 'Tengo miedo y aun así doy el paso.', 'El miedo protege; pregúntate de qué te cuida y si hoy sigue siendo necesario.', 'Nombra el miedo en voz alta y da hoy un paso pequeño en la dirección que temes.', false],
    [['verguenz','humill','esconder'], 'verguenza', 2, 'Vergüenza: quiere esconderse del sistema.', '¿De qué o de quién siente vergüenza? ¿Quién lo/la juzgó?', 'pertenencia',
      'hay vergüenza', 'me miro con respeto y tú también puedes mirarme; pertenezco tal como soy.', 'Pertenezco tal como soy.', 'Pertenecer no depende de ser perfecto/a.', 'Cuenta a alguien de confianza lo que te da vergüenza; lo que se dice, pesa menos.', false],
    [['sole','abandon','aislad','vacio','desprotej'], 'soledad', 3, 'Soledad o abandono: posible movimiento interrumpido hacia la madre o el padre.', '¿Quién debería estar a su lado? ¿Qué vínculo se cortó temprano?', 'pertenencia',
      'hay soledad o sensación de abandono', 'aquí estoy; te tomo ahora, aunque sea tarde.', 'Ahora me tomo de la mano: ya soy mayor y puedo acompañarme.', 'Lo que no recibí entonces, hoy puedo dármelo siendo adulto/a.', 'Visualiza a tu niño/a interior y abrázalo: dile «ahora estoy contigo».', false],
    [['espald','ignor','indiferen','otro lado','evit','esquiv','ajen','ausent'], 'evita', 2, 'Evitación o indiferencia: hay algo que no quiere o no puede mirar.', '¿Qué no quiere mirar? ¿Hacia quién o qué se dirige su atención?', 'pertenencia',
      'hay evitación o distancia', 'puedes mirar hacia otro lado; yo sigo aquí y te respeto.', 'Me atrevo a mirar lo que he evitado, a mi ritmo.', 'Evitar protege por un tiempo; mirar libera.', 'Elige un asunto que evitas y dedícale cinco minutos hoy, sin juzgarlo.', false],
    [['proteg','carg','sacrific','responsab','salvar','ayudar','sostener','cuida','asum'], 'carga', 3, 'Cuida o carga algo que quizá no le corresponde (amor ciego: «yo por ti»).', '¿Por quién lo hace? ¿Qué pasaría si lo devolviera?', 'jerarquia',
      'hay una actitud de cuidar o cargar', 'tú eres grande y yo pequeño; te devuelvo lo que es tuyo. Lo hice por amor y ahora lo dejo contigo.', 'Dejo de cargar lo que no me toca y lo dejo con amor donde pertenece.', 'Del «yo por ti» al «yo contigo»: se honra a los mayores viviendo, no sacrificándose.', 'Haz una lista de lo que cargas por otros y marca lo que puedes devolver con amor.', false],
    [['irse','irme','morir','desaparec','huir','escap','seguirte','quiere ir'], 'irse', 3, 'Impulso de irse: posible lealtad a alguien que se fue o fue excluido.', '¿Con quién quiere irse? ¿Quién falta en la imagen?', 'pertenencia',
      'hay un impulso de irse', 'me quedo en la vida un poco más y la disfruto también en tu nombre; mírame con buenos ojos.', 'Me quedo en la vida y la tomo con todo su peso y su belleza.', 'Honrar a quien se fue es vivir, no seguirlo.', 'Si el pensamiento de irte es fuerte o frecuente, cuéntaselo hoy a alguien de confianza o a un profesional.', false],
    [['acerc','abraz','busca','quiere llegar'], 'acercar', 2, 'Impulso de acercarse: movimiento hacia un vínculo que quizá quedó interrumpido.', '¿Qué le impide llegar? ¿Necesita ir más despacio o con apoyo?', 'pertenencia',
      'hay un impulso de acercarse', 'ahora sí te tomo, con todo lo que eres y con lo que me diste.', 'Me permito acercarme a lo que amo, a mi ritmo.', 'Acercarse también es un acto de valentía.', 'Da un gesto sencillo de acercamiento esta semana (una llamada, un mensaje, un abrazo).', false],
    [['celos','envid','compet','rival','favorit','desplaz'], 'rivalidad', 2, 'Rivalidad o celos: conviene revisar el orden de llegada y quién recibe la atención.', '¿Quién llegó antes? ¿Quién siente que recibe menos?', 'equilibrio',
      'hay rivalidad o celos', 'tú tienes tu lugar y yo el mío; no tenemos que competir.', 'Tengo mi lugar y me basta.', 'Entre hermanos, el orden de llegada da a cada uno su lugar.', 'Reconoce una cualidad de quien sientes como rival y díselo.', false],
    [['exig','control','domin','juzg','critic','mand'], 'exige', 2, 'Exigencia o control: quizá pone en el otro lo que necesita darse a sí mismo.', '¿Qué espera del otro que nunca recibió? ¿Qué puede darse él/ella?', 'equilibrio',
      'hay exigencia o control', 'lo que esperaba de ti me lo doy yo ahora; te dejo ser como eres.', 'Lo que espero de otros empiezo a dármelo yo.', 'Quien exige suele estar pidiendo algo que necesita darse a sí mismo.', 'Anota qué esperas de los demás y cuál de esas cosas puedes darte tú hoy.', false],
    [['amor','carin','ternur','gratitud','agradec','querid'], 'amor', 1, 'Hay amor o gratitud: recurso para la solución.', '¿Puede dejar que ese amor llegue a «Yo»? ¿Qué cambia si lo recibe?', '',
      'hay amor o gratitud', 'gracias; lo tomo con amor.', 'Me permito recibir el amor que hay.', 'El amor ya está: la tarea es dejarlo llegar.', '', true],
    [['aliv','paz','tranquil','calm','seren','descans'], 'alivio', 1, 'Hay alivio o calma: señal de que la imagen se acerca a una solución.', '¿Qué cambió para sentir alivio? Conviene anotarlo.', '',
      'hay alivio o calma', 'gracias; esto me hace bien.', 'Me permito descansar en esta imagen.', 'El alivio indica el camino: vuelve a él cuando lo necesites.', 'Recuerda la imagen de calma y vuelve a ella cuando sientas tensión.', true],
  ];
  foreach ($figs as $f) {
    if ($f['desc'] === '') continue; $dn = guiaNorm($f['desc']); $nf = $n($f); $ya = [];
    foreach ($REG as [$kws, $k, $prio, $lect, $preg, $ord, $conTxt, $fa, $fy, $mir, $paso, $pos]) {
      $ok = false; foreach ($kws as $kw) if (strpos($dn, $kw) !== false) { $ok = true; break; }
      if (!$ok || isset($ya[$k])) continue; $ya[$k] = 1;
      $esYo = $f['rol'] === 'yo';
      $lleva = $esYo || in_array($f['rol'], array_merge($ORIG, ['hermano','hermana','hijo','hija'], $EXCL), true);
      $frase = $esYo ? [['«Yo»', $fy]] : [[$nf, ($lleva ? $voc($f) . ', ' : '') . $fa]];
      $add('desc_' . $k . '_' . $f['id'], [$f['id']], $prio, $nf . ': «' . $f['desc'] . '». ' . $lect, $preg, $ord,
        'Describiste ' . ($esYo ? 'tu propia figura' : 'a ' . $nc($f)) . ' como «' . $f['desc'] . '». ' . $lect, $frase, $mir, $paso, $pos);
    }
  }

  // ── 7. Generales: lo que falta, lo aislado, lo no mirado ──
  if ($figs && !$yo) $add('sin_yo', [], 3, 'Falta la figura «Yo» (el consultante).', 'Invita al consultante a colocarse en la imagen.', '', 'La mesa no incluye tu figura «Yo»; sin ella es difícil ver tu lugar en la familia.', [], '', '');
  if ($yo && !$porRol($PARENT)) $add('sin_padres', [], 2, 'No hay padre ni madre en la imagen.', '¿Quiénes son sus padres y cómo es el vínculo? Son la base: de ellos se toma la vida.', 'pertenencia',
    'Tu mesa aún no incluye a tus padres. Ellos son la base: de ellos se toma la vida.', [], 'Tomar la vida de los padres, tal como vino, es el primer paso para ser adulto/a.', '');
  if ($yo) foreach ($personas as $f) {
    if ($f['rol'] === 'yo' || in_array($f['rol'], $EXCL, true)) continue;
    $otros = array_filter($personas, fn($g) => $g['id'] !== $f['id']); if (count($otros) < 2) continue;
    $min = min(array_map(fn($g) => $dist($f, $g), $otros));
    if ($min > 6) $add('aislado_' . $f['id'], [$f['id']], 2, $n($f) . ' está aislado/a del resto (' . round($min, 1) . ').', '¿Qué lo/la separa del sistema? ¿Fue excluido/a, se excluyó o se fue?', 'pertenencia',
      'En tu mesa ' . $nc($f) . ' quedó aislado/a del resto de la familia.', $fr($f, 1), 'Quien está aislado suele pedir un lugar: ¿cuál sería el suyo?', '');
  }
  if ($yo) {
    $miranYo = array_filter($figs, fn($g) => $g['rol'] !== 'yo' && !in_array($g['rol'], array_merge($SIMB, ['culpa','sintoma']), true) && $dist($g, $yo) > 0.2 && $ang($g, $yo) < 50);
    if (count($personas) >= 3 && !$miranYo) $add('nadie_mira_yo', [$yo['id']], 2, 'Nadie mira a «Yo».', '¿Quién debería verle? ¿Desde dónde le gustaría ser mirado/a?', 'pertenencia',
      'En tu mesa nadie te miraba: puede hablar de una necesidad de ser visto/a y reconocido/a.', [['Quien te falta', 'Aquí estoy. Mírame con buenos ojos; tengo un lugar en esta familia.']], 'Ser visto empieza por verse: mírate con el respeto que esperas de otros.', 'Escribe tres cosas que has hecho bien y léelas en voz alta frente al espejo.');
  }

  // ── Temas del consultante → sugerencias de qué incluir ──
  $tn = guiaNorm($tema); $temas = []; $faltan = [];
  $T = ['pareja' => ['pareja', 'Pareja'], 'madre' => ['madre', 'Madre'], 'padre' => ['padre', 'Padre'], 'hermano' => ['hermanos', 'Hermano/a'], 'hijo' => ['hijos', 'Hijo/a'],
        'lealtad' => ['lealtad', 'Lealtad familiar'], 'ancestro' => ['ancestro', 'Ancestro excluido'], 'duelo' => ['duelo', 'Fallecido/a'], 'salud' => ['salud', 'Salud'], 'dinero' => ['dinero', 'Dinero'], 'aborto' => ['aborto', 'Aborto / no nacido']];
  foreach ($T as $k => [$kw, $rolTxt]) if ($tn !== '' && strpos($tn, $kw) !== false) {
    $temas[] = $rolTxt; $rolBuscado = $k === 'duelo' ? 'fallecido' : ($k === 'hermano' ? 'hermano' : $k);
    $hay = array_filter($figs, fn($f) => $f['rol'] === $rolBuscado || ($k === 'hermano' && in_array($f['rol'], ['hermano','hermana'], true)) || ($k === 'hijo' && in_array($f['rol'], ['hijo','hija'], true)) || ($k === 'salud' && in_array($f['rol'], ['salud','enfermedad','sintoma'], true)));
    if (!$hay) $faltan[] = $rolTxt;
  }

  // ── Fase del trabajo ──
  $hayDesc = count(array_filter($figs, fn($f) => $f['desc'] !== '')) > 0;
  $fases = [
    1 => ['Configurar la imagen', 'Deja que el consultante coloque a «Yo» y a las personas clave. No interpretes todavía: observa.'],
    2 => ['Explorar sensaciones', 'Pregunta cómo se siente cada figura («me parece que…») y anótalo en «Descripción». Si no resuena, suéltalo.'],
    3 => ['Ver la dinámica', 'Distingue: ¿el movimiento repite el problema (conciencia) o va hacia la solución (alma)? ¿Quién falta o está de espaldas?'],
    4 => ['Buscar la imagen de solución', 'Mayores detrás, descendientes delante; cada uno en su lugar; incluye a los excluidos; prueba frases y pregunta «¿es cierta para ti?».'],
    5 => ['Cerrar y retirarse', 'Recapitula sin diluir la imagen, advierte posibles efectos (ánimo, cuerpo o ninguno) y no exijas resultados. Confía en el sistema.'],
  ];
  $fn = count($personas) < 2 ? 1 : ($hayDesc ? 3 : 2);
  $fase = ['n' => $fn, 'titulo' => $fases[$fn][0], 'tip' => $fases[$fn][1], 'todas' => array_map(fn($k) => ['n' => $k, 'titulo' => $fases[$k][0], 'tip' => $fases[$k][1]], array_keys($fases))];

  // ── Orden y síntesis ──
  usort($H, function($a, $b) use ($sel) {
    $pa = $a['prio'] + ($sel && in_array($sel, $a['figs'], true) ? 5 : 0); $pb = $b['prio'] + ($sel && in_array($sel, $b['figs'], true) ? 5 : 0);
    return $pb <=> $pa;
  });
  $mirada = []; $pasos = []; $frases = []; $evid = [];
  foreach ($H as $h) {
    if ($h['con'] !== '') $evid[] = ['t' => $h['con'], 'pos' => $h['pos']];
    if ($h['mirada'] !== '' && !in_array($h['mirada'], $mirada, true)) $mirada[] = $h['mirada'];
    if ($h['paso'] !== '' && !in_array($h['paso'], $pasos, true)) $pasos[] = $h['paso'];
    foreach ($h['frases'] as $p) { $k = $p[0] . '|' . $p[1]; if (!isset($frases[$k])) $frases[$k] = $p; }
  }
  return ['fase' => $fase, 'temas' => $temas, 'faltan' => $faltan, 'hallazgos' => $H, 'evidencias' => $evid, 'frases' => array_values($frases), 'mirada' => $mirada, 'pasos' => $pasos, 'figuras' => count($figs)];
}

// HTML del bloque para el consultante (informe descargable). Lenguaje cálido, sin diagnósticos.
function guiaInformeConsultante(array $g) {
  $h = function($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); };
  $o = '';
  $ev = array_slice($g['evidencias'], 0, 8);
  $o .= '<h3>Lo que se evidenció en tu mesa</h3>';
  if ($ev) { $o .= '<p class="mut">Son lecturas orientativas a partir de cómo ubicaste las figuras. Solo tú sabes lo que significan para ti: toma lo que te resuene y deja el resto.</p><ul>';
    foreach ($ev as $e) $o .= '<li>' . $h($e['t']) . '</li>'; $o .= '</ul>'; }
  else $o .= '<p class="mut">Tu imagen aún tiene pocas figuras para una lectura. Puedes completar tu mesa con las personas importantes de tu familia y volver a descargar este informe.</p>';
  if ($g['faltan']) $o .= '<p class="mut">Tus temas de consulta incluyen: ' . $h(implode(', ', $g['temas'])) . '. Podría ayudar sumar a tu mesa: ' . $h(implode(', ', $g['faltan'])) . '.</p>';

  $cnt = []; $fr = [];
  foreach ($g['frases'] as $p) { $cnt[$p[0]] = ($cnt[$p[0]] ?? 0) + 1; if ($cnt[$p[0]] <= 2 && count($fr) < 8) $fr[] = $p; }
  $o .= '<h3>Frases sanadoras para repetir</h3>';
  if ($fr) {
    $o .= '<p>Dilas despacio, en voz alta o en silencio, imaginando a la persona frente a ti. Después de cada una, nota qué sientes en el cuerpo. Repite durante unos días las que más te muevan o más te cuesten: son las que más tienen para ti.</p><ul>';
    foreach ($fr as $f) $o .= '<li><strong>' . ($f[0] === '«Yo»' ? 'Para ti' : $h($f[0])) . ':</strong> «' . $h($f[1]) . '»</li>';
    $o .= '</ul>';
  } else $o .= '<p class="mut">Cuando tu mesa tenga más figuras, aquí aparecerán frases para cada persona.</p>';

  $mir = array_slice($g['mirada'], 0, 5);
  $base = ['Pasar del juicio a la reconciliación: cada uno hizo lo que pudo con lo que tenía.', 'Tomar la vida «al precio que costó» y hacer con ella lo mejor posible: así se honra a quienes la dieron.', 'Mirar hacia delante con los mayores detrás, como respaldo; cada quien en su lugar: los mayores dan, los menores toman.'];
  foreach ($base as $b) if (count($mir) < 7 && !in_array($b, $mir, true)) $mir[] = $b;
  $o .= '<h3>Para cambiar la mirada sistémica</h3><ul>';
  foreach ($mir as $m) $o .= '<li>' . $h($m) . '</li>'; $o .= '</ul>';

  $pa = array_slice($g['pasos'], 0, 5);
  $gen = ['Durante unas tres semanas, repite cada día tus frases y dedica cinco minutos a la visualización de tus mayores detrás de ti, apoyándote.', 'Dale tiempo a tu proceso: pueden aparecer cambios de ánimo, síntomas pasajeros (cansancio, dolor de cabeza) o ninguna sensación. Todo es normal. Suele recomendarse esperar varias semanas antes de volver a trabajar el mismo tema.', 'Cuida tu cuerpo y tus vínculos actuales: descansar, comer bien y hablar con alguien de confianza forman parte de sanar.'];
  foreach ($gen as $b) $pa[] = $b;
  $o .= '<h3>Pasos para sanar o resolver</h3><ol>';
  foreach ($pa as $p) $o .= '<li>' . $h($p) . '</li>'; $o .= '</ol>';
  $o .= '<p class="mut" style="font-size:.85rem">Este informe es una guía de reflexión basada en los Órdenes del Amor y en el trabajo con figuras (M. Colodrón, B. Hellinger). No reemplaza la atención médica ni psicológica. Los resultados son individuales y dependen del trabajo consciente y de la disciplina para aplicarlo.</p>';
  return $o;
}
