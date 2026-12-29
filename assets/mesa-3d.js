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
