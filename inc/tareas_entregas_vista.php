<?php
// Tareas > Entregas de equipo: checklist de lo que hay que dejar listo segun el departamento
// (se incluye desde tareas.php; usa $yo, $miembros)
if (!ent_instalado()): ?>
  <div class="aviso aviso-error">Falta correr <b>78_entregas_equipo.sql</b> en phpMyAdmin.</div>
<?php return; endif;

$ent_id = (int)($_GET['ent'] ?? 0);
$gestiona = gestiona_usuarios();

// ---------------------------------------------------------------- manual: todas las listas, para leer o imprimir (siempre al dia)
if (!empty($_GET['manual'])):
  $pls = db()->query('SELECT * FROM checklist_plantillas WHERE activo = 1 ORDER BY orden, nombre')->fetchAll(); ?>
  <p class="no-imprimir"><a href="?vista=entregas">← Volver a las entregas</a> · <a href="#" onclick="window.print();return false">Imprimir o guardar en PDF</a></p>
  <div class="tarjeta manual-entregas">
    <h2 style="margin-top:0">Manual de entrega de equipos</h2>
    <p class="tenue">Qué se instala y se configura según el departamento. Es la misma lista que sale al abrir una entrega; si se cambia aquí, cambia el manual.</p>
    <h3>Cómo se hace</h3>
    <ol>
      <li>En <b>Tareas → Entregas de equipo</b> escoge el departamento, la persona, el equipo, si es nuevo o reasignado y quién lo alista.</li>
      <li>Dale <b>Abrir checklist</b> y marca cada paso a medida que lo terminas.</li>
      <li>Si falta algo, agrégalo con <b>Agregar paso</b>; si lo dejas marcado, queda en la lista del departamento para las próximas.</li>
      <li>Al marcar el último paso la entrega se cierra sola y le llega un correo a quien la abrió.</li>
      <li>La entrega del equipo a la persona se hace con su acta y firma en <b>Entregas (actas)</b>.</li>
    </ol>
    <?php foreach ($pls as $pl):
      $st = db()->prepare('SELECT texto FROM checklist_plantilla_items WHERE plantilla_id = ? ORDER BY orden, id'); $st->execute([$pl['id']]); ?>
      <h3><?= e($pl['nombre']) ?></h3>
      <ul class="manual-check"><?php foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t): ?><li><?= e($t) ?></li><?php endforeach; ?></ul>
    <?php endforeach; ?>
  </div>
<?php return; endif;

// ---------------------------------------------------------------- listas por departamento (editar)
if (!empty($_GET['plantillas']) && $gestiona):
  $pls = db()->query('SELECT * FROM checklist_plantillas WHERE activo = 1 ORDER BY orden, nombre')->fetchAll(); ?>
  <p><a href="?vista=entregas">← Volver a las entregas</a></p>
  <p class="tenue" style="font-size:13px">Un paso por línea. Si cambias una lista, solo aplica a las entregas que se abran desde ahora.</p>
  <div class="ent-plantillas">
  <?php foreach (array_merge($pls, [['id' => 0, 'nombre' => '']]) as $pl):
    $pasos = [];
    if ($pl['id']) { $st = db()->prepare('SELECT texto FROM checklist_plantilla_items WHERE plantilla_id = ? ORDER BY orden, id'); $st->execute([$pl['id']]); $pasos = $st->fetchAll(PDO::FETCH_COLUMN); } ?>
    <form method="post" class="tarjeta"><?= csrf_campo() ?><input type="hidden" name="accion" value="ent_plantilla"><input type="hidden" name="vista" value="entregas"><input type="hidden" name="plantilla" value="<?= (int)$pl['id'] ?>">
      <div class="campo"><label><?= $pl['id'] ? 'Departamento' : 'Nuevo departamento' ?></label><input name="nombre" value="<?= e($pl['nombre']) ?>" placeholder="Ej. Talento humano" <?= $pl['id'] ? 'required' : '' ?>></div>
      <div class="campo"><label>Pasos <?= $pasos ? '(' . count($pasos) . ')' : '' ?></label><textarea name="pasos" rows="<?= max(4, min(14, count($pasos) + 1)) ?>" placeholder="Office 365&#10;Clave de Windows&#10;Firma de correo"><?= e(implode("\n", $pasos)) ?></textarea></div>
      <button class="btn btn-borde btn-sm"><?= $pl['id'] ? 'Guardar' : 'Crear' ?></button>
    </form>
  <?php endforeach; ?>
  </div>
<?php return; endif;

// ---------------------------------------------------------------- una entrega: el checklist
if ($ent_id && ($e = ent_get($ent_id))):
  $pasos = ent_items($ent_id);
  $pct = $e['total'] ? (int)round($e['hechos'] * 100 / $e['total']) : 0; ?>
  <p><a href="?vista=entregas">← Todas las entregas</a></p>
  <div class="tarjeta">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start">
      <div>
        <h2 style="margin:0 0 4px"><?= e($e['colaborador'] ?? '—') ?> <small class="tenue">· <?= e($e['departamento']) ?></small></h2>
        <div class="tenue" style="font-size:13px">
          <?= $e['motivo'] === 'reasignado' ? 'Equipo reasignado' : 'Equipo nuevo' ?>
          <?php if ($e['item_etiqueta']): ?> · <a href="item.php?id=<?= (int)$e['item_id'] ?>"><?= e($e['item_etiqueta']) ?></a> <?= e($e['item_nombre']) ?><?php endif; ?>
          · abrió <?= e($e['creador']) ?> el <?= fecha_hora($e['creado']) ?><?= $e['para'] ? ' · lo alista <b>' . e($e['para']) . '</b>' : '' ?>
        </div>
        <?php if ($e['nota']): ?><p style="margin:8px 0 0"><?= nl2br(e($e['nota'])) ?></p><?php endif; ?>
      </div>
      <div style="text-align:right;min-width:170px">
        <?php if ($e['cerrada_en']): ?><span class="chip chip-disponible">Terminada</span><small class="tenue" style="display:block;margin-top:4px"><?= fecha_hora($e['cerrada_en']) ?> · <?= e($e['cerro'] ?? '') ?></small>
        <?php else: ?><b class="mono" style="font-size:22px"><?= (int)$e['hechos'] ?>/<?= (int)$e['total'] ?></b><small class="tenue" style="display:block">pasos hechos</small><?php endif; ?>
      </div>
    </div>
    <div class="ent-barra"><span style="width:<?= $pct ?>%"></span></div>

    <div class="ent-pasos">
    <?php foreach ($pasos as $p): ?>
      <form method="post" class="ent-paso<?= $p['hecho'] ? ' hecho' : '' ?>"><?= csrf_campo() ?><input type="hidden" name="accion" value="ent_marcar"><input type="hidden" name="vista" value="entregas"><input type="hidden" name="ent" value="<?= $ent_id ?>"><input type="hidden" name="paso" value="<?= (int)$p['id'] ?>">
        <label><input type="checkbox" name="hecho" value="1" <?= $p['hecho'] ? 'checked' : '' ?> onchange="this.form.submit()"> <span><?= e($p['texto']) ?></span></label>
        <?php if ($p['hecho']): ?><small class="tenue"><?= e(explode(' ', (string)$p['hecho_nombre'])[0]) ?> · <?= fecha_hora($p['hecho_en']) ?></small><?php endif; ?>
        <?php if ($p['nota']): ?><small class="ent-nota"><?= e($p['nota']) ?></small><?php endif; ?>
      </form>
    <?php endforeach; ?>
    </div>

    <form method="post" style="display:flex;gap:8px 12px;margin-top:14px;flex-wrap:wrap;align-items:center"><?= csrf_campo() ?><input type="hidden" name="accion" value="ent_paso"><input type="hidden" name="vista" value="entregas"><input type="hidden" name="ent" value="<?= $ent_id ?>">
      <input name="texto" placeholder="¿Falta algo? Escribe el paso" style="flex:1;min-width:240px" required>
      <?php if ($e['plantilla_id']): ?><label class="ent-alista"><input type="checkbox" name="a_lista" value="1" checked> Agregarlo también a la lista de <?= e($e['departamento']) ?> para las próximas entregas</label><?php endif; ?>
      <button class="btn btn-borde btn-sm">Agregar paso</button>
    </form>
    <?php if ((int)$e['creado_por'] === $yo || $gestiona): ?>
    <form method="post" style="margin-top:14px;text-align:right" onsubmit="return confirm('¿Borrar esta entrega y su checklist?')"><?= csrf_campo() ?><input type="hidden" name="accion" value="ent_borrar"><input type="hidden" name="vista" value="entregas"><input type="hidden" name="ent" value="<?= $ent_id ?>">
      <button class="btn btn-borde btn-sm">Borrar entrega</button>
    </form>
    <?php endif; ?>
  </div>
<?php return; endif;

// ---------------------------------------------------------------- lista + nueva entrega
$plantillas = ent_plantillas();
$abiertas = db()->query(ent_sql() . ' WHERE e.cerrada_en IS NULL ORDER BY e.creado DESC')->fetchAll();
$cerradas = db()->query(ent_sql() . ' WHERE e.cerrada_en > NOW() - INTERVAL 60 DAY ORDER BY e.cerrada_en DESC')->fetchAll();
$personas = db()->query('SELECT id, nombre, area FROM colaboradores WHERE activo = 1 ORDER BY nombre')->fetchAll();
$equipos = db()->query("SELECT i.id, i.etiqueta, i.nombre FROM items i LEFT JOIN categorias c ON c.id = i.categoria_id
    WHERE i.estado NOT IN ('baja', 'cedido', 'extraviado') AND COALESCE(c.nombre, '') IN ('Computador', 'Portatil', 'Tablet', 'Celular', 'Servidor')
    ORDER BY i.etiqueta")->fetchAll();
$pre_col = (int)($_GET['colaborador'] ?? 0);
$pre_item = (int)($_GET['item'] ?? 0);
$tarjeta_entrega = function ($x) { ?>
  <a class="ent-fila" href="?vista=entregas&amp;ent=<?= (int)$x['id'] ?>">
    <span><b><?= e($x['colaborador'] ?? '—') ?></b> <small class="tenue">· <?= e($x['departamento']) ?></small>
      <small class="tenue" style="display:block"><?= $x['motivo'] === 'reasignado' ? 'Reasignado' : 'Nuevo' ?><?= $x['item_etiqueta'] ? ' · ' . e($x['item_etiqueta']) : '' ?> · <?= fecha_hora($x['creado']) ?><?= $x['para'] ? ' · lo alista ' . e(explode(' ', $x['para'])[0]) : '' ?></small></span>
    <span class="ent-mini"><span class="ent-barra"><span style="width:<?= $x['total'] ? (int)round($x['hechos'] * 100 / $x['total']) : 0 ?>%"></span></span><small class="mono"><?= (int)$x['hechos'] ?>/<?= (int)$x['total'] ?></small></span>
  </a>
<?php }; ?>

<form method="post" class="tarjeta" autocomplete="off"><?= csrf_campo() ?><input type="hidden" name="accion" value="ent_crear"><input type="hidden" name="vista" value="entregas">
  <h2 style="margin-top:0">Nueva entrega de equipo</h2>
  <div class="rejilla">
    <div class="campo"><label>Departamento</label><select name="plantilla" required><option value="">Escoge…</option>
      <?php foreach ($plantillas as $pl): ?><option value="<?= (int)$pl['id'] ?>"><?= e($pl['nombre']) ?> (<?= (int)$pl['pasos'] ?> pasos)</option><?php endforeach; ?></select></div>
    <div class="campo"><label>¿A quién?</label><select name="colaborador_id" data-buscar data-placeholder="Escribe el nombre…" required><option value="">Escoge…</option>
      <?php foreach ($personas as $pe): ?><option value="<?= (int)$pe['id'] ?>" <?= $pre_col === (int)$pe['id'] ? 'selected' : '' ?>><?= e($pe['nombre']) ?><?= $pe['area'] ? ' · ' . e($pe['area']) : '' ?></option><?php endforeach; ?></select></div>
    <div class="campo"><label>Equipo (opcional)</label><select name="item_id" data-buscar data-placeholder="Etiqueta o nombre…"><option value="">Ninguno</option>
      <?php foreach ($equipos as $eq): ?><option value="<?= (int)$eq['id'] ?>" <?= $pre_item === (int)$eq['id'] ? 'selected' : '' ?>><?= e($eq['etiqueta'] . ' · ' . $eq['nombre']) ?></option><?php endforeach; ?></select></div>
    <div class="campo"><label>Motivo</label><select name="motivo"><option value="nuevo">Equipo nuevo</option><option value="reasignado">Equipo reasignado</option></select></div>
    <div class="campo"><label>¿Quién lo alista?</label><select name="para">
      <?php foreach ($miembros as $mid => $mm): ?><option value="<?= (int)$mid ?>" <?= (int)$mid === $yo ? 'selected' : '' ?>><?= e($mm['nombre']) ?></option><?php endforeach; ?></select></div>
    <div class="campo"><label>Nota (opcional)</label><input name="nota" placeholder="Ej. viene de Compras, conservar sus archivos"></div>
  </div>
  <p style="margin-bottom:0"><button class="btn btn-primario">Abrir checklist</button>
    <a class="btn btn-borde" href="?vista=entregas&amp;manual=1">Ver manual</a>
    <?php if ($gestiona): ?><a class="btn btn-borde" href="?vista=entregas&amp;plantillas=1">Editar listas por departamento</a><?php endif; ?></p>
</form>

<div class="tareas-grupo"><h2>Abiertas <span class="tenue">· <?= count($abiertas) ?></span></h2>
  <div class="tarjeta" style="padding:0"><?php if (!$abiertas): ?><p class="tenue" style="padding:16px;margin:0">No hay entregas pendientes.</p><?php endif; foreach ($abiertas as $x) $tarjeta_entrega($x); ?></div></div>
<?php if ($cerradas): ?>
<div class="tareas-grupo"><h2>Terminadas en los últimos 60 días <span class="tenue">· <?= count($cerradas) ?></span></h2>
  <div class="tarjeta" style="padding:0"><?php foreach ($cerradas as $x) $tarjeta_entrega($x); ?></div></div>
<?php endif; ?>
