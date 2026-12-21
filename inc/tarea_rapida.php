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
