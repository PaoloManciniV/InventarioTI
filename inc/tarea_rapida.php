<?php
// "+ Tarea" desde cualquier pagina: una ventanita que guarda la tarea sin salir de donde estas
require_once __DIR__ . '/tareas.php';
$tr_yo = (int)usuario()['id'];
$tr_m = miembros_tareas();
?>
<dialog id="tarea-rapida" class="modal-dialogo" closedby="any" aria-labelledby="tr-titulo">
  <form class="modal-caja tarjeta" style="margin:0" method="post" action="tareas.php">
    <?= csrf_campo() ?><input type="hidden" name="accion" value="crear">
    <h2 id="tr-titulo" style="display:flex;justify-content:space-between;align-items:center">Nueva tarea <button type="button" class="btn btn-borde btn-sm" data-tr-cerrar aria-label="Cerrar">×</button></h2>
    <div class="rejilla">
      <div class="campo ancho"><label for="tr-que">¿Qué hay que hacer?</label><input id="tr-que" name="que" list="tr-lista" required maxlength="200" autocomplete="off" placeholder="Escribe; te salen sugerencias de lo que más hacemos"><datalist id="tr-lista"></datalist></div>
      <div class="campo"><label>Para</label><select name="para">
        <option value="yo">Solo yo (privada)</option><option value="grupo">Todo el grupo</option>
        <?php foreach ($tr_m as $id => $m) if ($id !== $tr_yo) echo '<option value="' . $id . '">' . e($m['nombre']) . '</option>'; ?></select></div>
      <?php if (tareas_con_companero()): ?><div class="campo"><label>Y también (opcional)</label><select name="con"><option value="">—</option>
        <?php foreach ($tr_m as $id => $m) echo '<option value="' . $id . '">' . e($m['nombre']) . '</option>'; ?></select></div><?php endif; ?>
      <div class="campo"><label>Entrega</label><input type="date" name="fecha" value="<?= date('Y-m-d') ?>"></div>
      <div class="campo"><label>Hora de entrega (opcional)</label><input type="time" name="hora"></div>
      <div class="campo ancho"><label>Observación (opcional)</label><input name="detalle" placeholder="Qué pasa, a quién, dónde…"></div>
    </div>
    <p class="tr-error aviso aviso-error" hidden></p>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <button class="btn btn-primario">Agregar tarea</button>
      <label style="display:flex;gap:6px;align-items:center;margin:0;text-transform:none;font-family:inherit;font-size:14px;letter-spacing:0"><input type="checkbox" name="prioridad" value="alta" style="width:auto;margin:0"> Prioridad alta</label>
      <a href="tareas.php" class="tenue" style="margin-left:auto;font-size:13px">Ver todas las tareas</a>
    </div>
  </form>
</dialog>
<div id="tr-toast" role="status" style="position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#111;color:#ffcd11;padding:10px 18px;border-radius:6px;font-weight:600;z-index:9999;display:none"></div>
<script>
(function () {
  var d = document.getElementById('tarea-rapida'); if (!d || !d.showModal) return;
  var f = d.querySelector('form'), err = d.querySelector('.tr-error'), lista = d.querySelector('#tr-lista'), cargada = false;
  function abrir() {
    err.hidden = true; d.showModal(); f.que.focus();
    if (!cargada) { cargada = true; fetch('tareas.php?sugerencias=1', {headers: {Accept: 'application/json'}}).then(function (r) { return r.json(); })
      .then(function (l) { l.forEach(function (t) { var o = document.createElement('option'); o.value = t; lista.appendChild(o); }); }).catch(function () {}); }
  }
  document.addEventListener('click', function (e) { if (e.target.closest('[data-tarea-rapida]')) { e.preventDefault(); abrir(); } if (e.target.closest('[data-tr-cerrar]')) d.close(); });
  // atajo: Alt + T
  document.addEventListener('keydown', function (e) { if (e.altKey && (e.key === 't' || e.key === 'T')) { e.preventDefault(); abrir(); } });
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var b = f.querySelector('.btn-primario'); b.disabled = true;
    fetch(f.action, {method: 'POST', body: new FormData(f), headers: {Accept: 'application/json'}, credentials: 'same-origin'})
      .then(function (r) { return r.json(); })
      .then(function (r) {
        b.disabled = false;
        if (!r.ok) { err.textContent = r.msg || 'No se pudo guardar'; err.hidden = false; return; }
        var para = f.para.options[f.para.selectedIndex].text;
        f.reset(); f.fecha.value = '<?= date('Y-m-d') ?>'; d.close();
        var t = document.getElementById('tr-toast'); t.textContent = '✓ Tarea agregada · ' + para; t.style.display = 'block';
        clearTimeout(t._h); t._h = setTimeout(function () { t.style.display = 'none'; }, 3500);
      })
      .catch(function () { b.disabled = false; err.textContent = 'No se pudo guardar. Revisa la conexión.'; err.hidden = false; });
  });
})();
</script>

<!-- notas pegadas (las mismas de "Mis notas"): un panel a la derecha que se abre en cualquier pagina y no tapa lo que estas haciendo -->
<dialog id="np-panel" aria-label="Mis notas" style="position:fixed;inset:70px 16px auto auto;margin:0;width:min(340px,calc(100% - 32px));max-height:calc(100dvh - 90px);overflow:auto;padding:12px;border:2px solid var(--cat,#ffcd11);border-radius:8px;background:var(--tarjeta,#151515);color:inherit;box-shadow:0 20px 60px rgba(0,0,0,.45);z-index:900">
  <div data-np-mover title="Arrastra para moverla" style="display:flex;align-items:center;gap:8px;margin:-12px -12px 10px;padding:12px 12px 8px;cursor:move;user-select:none;touch-action:none">
    <b style="flex:1">⠿ 📝 Mis notas <small class="tenue" style="font-weight:normal">· solo las ves tú</small></b>
    <button type="button" class="btn btn-primario btn-sm" data-np-nueva>+ Nota</button>
    <button type="button" class="btn btn-borde btn-sm" data-np-cerrar aria-label="Cerrar">×</button>
  </div>
  <div id="np-lista" style="display:flex;flex-direction:column;gap:10px"></div>
  <a href="tareas.php?vista=notas" class="tenue" style="display:block;margin-top:10px;font-size:12px">Ver en grande</a>
</dialog>
<script>
(function () {
  var p = document.getElementById('np-panel'); if (!p || !p.show) return;
  var lista = document.getElementById('np-lista'), csrf = '<?= csrf() ?>';
  var fondos = {amarillo: '#fff4a8', verde: '#c8f2c2', azul: '#c4e1ff', rosa: '#ffd0e0', gris: '#e3e3e3'};
  function post(datos) {
    var f = new FormData(); f.append('csrf', csrf); for (var k in datos) f.append(k, datos[k]);
    return fetch('tareas.php', {method: 'POST', body: f, headers: {Accept: 'application/json'}, credentials: 'same-origin'}).then(function (r) { return r.json(); });
  }
  function pintar(n, alInicio) {
    var c = document.createElement('div');
    c.style.cssText = 'background:' + (fondos[n.color] || fondos.amarillo) + ';color:#1d1d1d;border-radius:4px;padding:8px;box-shadow:0 4px 10px rgba(0,0,0,.3)';
    var t = document.createElement('textarea');
    t.value = n.texto || ''; t.placeholder = 'Escribe aquí…'; t.rows = 4;
    t.style.cssText = 'width:100%;border:0;background:transparent;color:inherit;resize:vertical;font:inherit;outline:none;padding:0';
    var pie = document.createElement('div'); pie.style.cssText = 'display:flex;justify-content:space-between;font-size:11px;opacity:.7;margin-top:4px';
    var est = document.createElement('span'); var b = document.createElement('button');
    b.type = 'button'; b.textContent = '🗑'; b.title = 'Borrar'; b.style.cssText = 'border:0;background:none;cursor:pointer';
    pie.appendChild(est); pie.appendChild(b); c.appendChild(t); c.appendChild(pie);
    var h;
    t.addEventListener('input', function () { est.textContent = 'Escribiendo…'; clearTimeout(h);
      h = setTimeout(function () { post({accion: 'np_guardar', id: n.id, texto: t.value}).then(function () { est.textContent = 'Guardada'; }).catch(function () { est.textContent = 'No se guardó'; }); }, 700); });
    b.addEventListener('click', function () { if (!confirm('¿Borrar esta nota?')) return; post({accion: 'np_borrar', id: n.id}).then(function () { c.remove(); }); });
    alInicio ? lista.prepend(c) : lista.appendChild(c);
    return t;
  }
  // queda abierto al pasar de un modulo a otro, hasta que lo cierres
  function recordar(si) { try { si ? localStorage.setItem('np_abierto', '1') : localStorage.removeItem('np_abierto'); } catch (e) {} }
  p.addEventListener('close', function () { recordar(false); });
  function abrir() {
    if (p.open) { p.close(); return; }
    p.show(); recordar(true); p.dispatchEvent(new Event('np-abierto')); lista.textContent = 'Cargando…';
    fetch('tareas.php?mis_notas=1', {headers: {Accept: 'application/json'}}).then(function (r) { return r.json(); }).then(function (l) {
      lista.textContent = ''; if (!l.length) nueva(); else l.forEach(function (n) { pintar(n); });
    });
  }
  function nueva() { post({accion: 'np_nueva', texto: ''}).then(function (r) { if (r.id) pintar({id: r.id, texto: '', color: 'amarillo'}, true).focus(); }); }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-notas-panel]')) { e.preventDefault(); abrir(); }
    if (e.target.closest('[data-np-nueva]')) nueva();
    if (e.target.closest('[data-np-cerrar]')) p.close();
  });
  // moverla arrastrando la barra de arriba; se recuerda donde la dejaste
  function ubicar(x, y) {
    x = Math.max(0, Math.min(x, innerWidth - p.offsetWidth)); y = Math.max(0, Math.min(y, innerHeight - 60));
    y = Math.min(y, innerHeight - 200);
    p.style.left = x + 'px'; p.style.top = y + 'px'; p.style.right = 'auto'; p.style.maxHeight = (innerHeight - y - 16) + 'px';
    return [x, y];
  }
  try { var pos = JSON.parse(localStorage.getItem('np_pos') || 'null'); if (pos) p.addEventListener('np-abierto', function () { ubicar(pos[0], pos[1]); }); } catch (e) {}
  var barra = p.querySelector('[data-np-mover]');
  barra.addEventListener('pointerdown', function (e) {
    if (e.target.closest('button')) return;
    var r = p.getBoundingClientRect(), dx = e.clientX - r.left, dy = e.clientY - r.top;
    barra.setPointerCapture(e.pointerId);
    function mover(ev) { ubicar(ev.clientX - dx, ev.clientY - dy); }
    function soltar(ev) {
      barra.removeEventListener('pointermove', mover); barra.removeEventListener('pointerup', soltar);
      var q = p.getBoundingClientRect(); try { localStorage.setItem('np_pos', JSON.stringify([q.left, q.top])); } catch (er) {}
    }
    barra.addEventListener('pointermove', mover); barra.addEventListener('pointerup', soltar);
    e.preventDefault();
  });
  addEventListener('resize', function () { if (p.open && p.style.left) { var q = p.getBoundingClientRect(); ubicar(q.left, q.top); } });
  try { if (localStorage.getItem('np_abierto')) abrir(); } catch (e) {}
  document.addEventListener('keydown', function (e) { if (e.altKey && (e.key === 'n' || e.key === 'N')) { e.preventDefault(); abrir(); } if (e.key === 'Escape' && p.open) p.close(); });
})();
</script>
