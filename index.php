<?php
require __DIR__ . '/config.php';
requiere_login();
if (!puede('inicio')) ir(primer_modulo() ?? 'logout.php');

$pdo = db();
$por_estado = $pdo->query('SELECT estado, COUNT(*) n FROM items GROUP BY estado')->fetchAll(PDO::FETCH_KEY_PAIR);
$total = array_sum($por_estado);
$por_cat = $pdo->query("SELECT MAX(c.id) cat_id, COALESCE(c.nombre,'Sin categoria') nombre, COUNT(*) n,
    SUM(i.estado IN ('asignado', 'instalado', 'prestado')) asignados FROM items i LEFT JOIN categorias c ON c.id = i.categoria_id
    WHERE i.estado NOT IN ('baja', 'cedido') GROUP BY nombre ORDER BY " . orden_categorias("MAX(c.nombre)"))->fetchAll();
$pendientes = $pdo->query("SELECT a.id, a.consecutivo, a.tipo, a.fecha, c.nombre FROM actas a
    LEFT JOIN colaboradores c ON c.id = a.colaborador_id WHERE a.estado = 'pendiente' ORDER BY a.id DESC LIMIT 10")->fetchAll();
$movs = $pdo->query('SELECT m.*, i.etiqueta, i.nombre item, u.nombre usuario FROM movimientos m
    LEFT JOIN items i ON i.id = m.item_id LEFT JOIN usuarios u ON u.id = m.usuario_id
    ORDER BY m.id DESC LIMIT 12')->fetchAll();
$colabs = (int)$pdo->query('SELECT COUNT(*) FROM colaboradores WHERE activo = 1')->fetchColumn();

// botones grandes de "¿Qué quieres hacer?": solo los que la persona puede usar
$admin = es_admin();
$atajos = [];
if ($admin && puede('actas')) {
    $atajos[] = ['acta_nueva.php?tipo=entrega', 'entregar', 'Entregar equipo', 'Con acta y firma', 0];
    $atajos[] = ['acta_nueva.php?tipo=devolucion', 'recibir', 'Recibir equipo', 'Devolución con acta', 0];
    $atajos[] = ['firma.php', 'firma', 'Firmar pendientes', 'Actas sin firma', count($pendientes)];
}
if ($admin && puede('items')) $atajos[] = ['item.php', 'agregar', 'Nuevo equipo', 'Registrar en el inventario', 0];
if (puede('tareas')) { require_once __DIR__ . '/inc/tareas.php'; $atajos[] = ['tareas.php?vista=mias', 'tareas', 'Mis tareas', 'Pendientes de hoy', tareas_urgentes((int)usuario()['id'])]; }
if (puede('mant')) $atajos[] = ['mantenimientos.php', 'mant', 'Mantenimientos', 'Vencidos y próximos', mant_vencidos_total()];
if (puede('solicitudes')) { $ns = 0; try { $ns = (int)$pdo->query("SELECT COUNT(*) FROM solicitudes WHERE estado IN ('por_aprobar','aprobada','pendiente','en_compra')")->fetchColumn(); } catch (Throwable $e) { } $atajos[] = ['solicitudes.php', 'solicitudes', 'Solicitudes', 'Pedidos a administración', $ns]; }
if (puede('red')) $atajos[] = ['red.php', 'red', 'Buscar IP o extensión', 'Mapa de red y directorio', 0];
if (puede('impresoras')) $atajos[] = ['impresoras.php', 'impresoras', 'Impresoras', 'Tóner y reparaciones', 0];
if (puede('copias')) $atajos[] = ['copias.php', 'copias', 'Copia de seguridad', 'Estado de la copia diaria', 0];

// tareas: las mias de hoy/vencidas y como van las que mande
$t_mias = $t_mande = $t_linea = [];
if (puede('tareas')) {
    try {
        $uid = (int)usuario()['id'];
        foreach (pendientes_de($uid) as $t) if ($t['vence'] && (tarea_vencida($t) || substr($t['vence'], 0, 10) === date('Y-m-d'))) $t_mias[] = $t;
        $t_mande = mandadas_por($uid);
        // linea de tiempo corta: mis abiertas y las que mande, las vencidas primero
        $t_linea = [];
        foreach (array_merge(pendientes_de($uid), $t_mande) as $t) $t_linea[$t['id']] = $t;
        $t_linea = array_values($t_linea);
        usort($t_linea, fn($a, $b) => [$a['hecha'], !tarea_vencida($a), $a['vence'] === null, $a['vence']] <=> [$b['hecha'], !tarea_vencida($b), $b['vence'] === null, $b['vence']]);
        $t_linea = array_slice($t_linea, 0, 8);
    } catch (Throwable $e) { }
}
$t_mande_venc = count(array_filter($t_mande, fn($t) => !$t['hecha'] && tarea_vencida($t)));

$titulo = 'Vista general';
$menu = 'inicio';
require __DIR__ . '/inc/header.php';
?>
<div class="cabecera"><div><h1>Inicio</h1><small><?= $total ?> items registrados</small></div></div>


<?php if (puede('items')): ?>
<form class="buscar-grande" action="items.php" role="search">
  <?= icono('buscar', 20) ?><input name="q" aria-label="Buscar equipo o persona" placeholder="Buscar equipo o persona: nombre, etiqueta, serial, IP…" autocomplete="off">
  <button class="btn btn-primario">Buscar</button>
</form>
<?php endif; ?>

<div class="atajos">
  <?php foreach ($atajos as [$href, $ico, $txt, $sub, $n]): ?>
    <a class="atajo" href="<?= $href ?>"><span class="atajo-ico"><?= icono($ico, 22) ?></span><span class="atajo-txt"><b><?= e($txt) ?></b><small><?= e($sub) ?></small></span><?php if ($n): ?><span class="badge"><?= (int)$n ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</div>

<h2 class="resumen-titulo">Resumen</h2>

<div class="kpis">
  <a class="kpi" href="items.php"><small>Total activos</small><b><?= $total - ($por_estado['baja'] ?? 0) - ($por_estado['cedido'] ?? 0) ?></b></a>
  <a class="kpi" href="items.php?estado=asignado"><small>Asignados</small><b><?= ($por_estado['asignado'] ?? 0) + ($por_estado['instalado'] ?? 0) ?></b></a>
  <a class="kpi" href="items.php?estado=disponible"><small>Disponibles (libres)</small><b><?= $por_estado['disponible'] ?? 0 ?></b></a>
  <a class="kpi" href="items.php?estado=mantenimiento"><small>En mantenimiento</small><b><?= $por_estado['mantenimiento'] ?? 0 ?></b></a>
  <a class="kpi" href="actas.php?estado=pendiente"><small>Actas sin firmar</small><b><?= count($pendientes) ?></b></a>
  <a class="kpi" href="colaboradores.php"><small>Colaboradores activos</small><b><?= $colabs ?></b></a>
</div>

<div class="dos-col">
  <div>
    <div class="tarjeta">
      <h2>Por categoria</h2>
      <?php if (!$por_cat): ?><div class="vacio">Aun no hay items. <a href="importar.php">Importa el Excel</a> o crea uno nuevo.</div><?php else: ?>
      <table class="tabla"><thead><tr><th>Categoria</th><th>Total</th><th>Asignados</th><th></th></tr></thead><tbody>
      <?php foreach ($por_cat as $c): $pct = $c['n'] ? round($c['asignados'] * 100 / $c['n']) : 0; ?>
        <tr class="fila-link" onclick="location='items.php?cat=<?= (int)$c['cat_id'] ?>'"><td><a href="items.php?cat=<?= (int)$c['cat_id'] ?>"><?= e($c['nombre']) ?></a></td><td><?= $c['n'] ?></td><td><?= $c['asignados'] ?></td>
          <td style="width:40%"><div style="background:#222;border-radius:2px;height:6px"><div style="width:<?= $pct ?>%;background:var(--cat);height:6px;border-radius:2px"></div></div></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </div>
    <div class="tarjeta">
      <h2>Ultimos movimientos</h2>
      <?php if (!$movs): ?><div class="vacio">Sin movimientos todavia</div><?php else: ?>
      <ul class="historial">
      <?php foreach ($movs as $m):
        // a donde lleva: el acta si salio de una, el mapa de ips si fue una ip, si no la hoja de vida del equipo
        if ($m['acta_id']) $ir = 'acta.php?id=' . (int)$m['acta_id'];
        elseif ($m['tipo'] === 'ip' && preg_match('#192\.168\.0\.(\d+)#', (string)$m['detalle'], $ipm)) $ir = 'red.php#ip-' . $ipm[1];
        else $ir = 'item.php?id=' . (int)$m['item_id']; ?>
        <li class="mov-link"><a href="<?= e($ir) ?>"><time><?= fecha_hora($m['fecha']) ?></time><div><span class="mono"><?= e($m['etiqueta']) ?></span> <?= e($m['detalle']) ?>
          <small><?= e($m['usuario']) ?></small></div></a></li>
      <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
  </div>
  <div>
  <?php if (puede('tareas')): ?>
  <div class="tarjeta">
    <h2 style="display:flex;justify-content:space-between;align-items:center">Tareas <button type="button" class="btn btn-primario btn-sm" data-tarea-rapida>+ Tarea</button></h2>
    <?php if ($t_linea): ?>
    <div class="nav-titulo" style="margin:0 0 8px;display:flex;justify-content:space-between">Línea de tiempo · última semana <a href="tareas.php?vista=linea" style="text-transform:none;letter-spacing:0">Ver completa →</a></div>
    <?= linea_tiempo_html($t_linea, strtotime(date('Y-m-d', strtotime('-6 days'))), strtotime(date('Y-m-d 23:59:59', strtotime('+3 days'))), true, 'linea') ?>
    <?php endif; ?>
    <div class="nav-titulo" style="margin:<?= $t_linea ? '18px' : '0' ?> 0 6px">Mías · hoy y vencidas</div>
    <?php if (!$t_mias): ?><div class="tenue" style="font-size:13px;margin-bottom:10px">Nada para hoy.</div><?php endif; ?>
    <ul class="historial">
    <?php foreach (array_slice($t_mias, 0, 6) as $t): [$et, $ec] = estado_tarea($t); ?>
      <li><div><a href="tareas.php?ver=<?= (int)$t['id'] ?>"><?= e($t['titulo']) ?></a>
        <small><span class="tm <?= $ec === 'error' ? 'tm-vencida' : '' ?>"><?= e($et) ?></span> <?= e(vence_texto($t)) ?></small></div></li>
    <?php endforeach; ?>
    </ul>
    <div class="nav-titulo" style="margin:12px 0 6px">Las que mandé · cómo van</div>
    <?php if (!$t_mande): ?><div class="tenue" style="font-size:13px">No tienes tareas mandadas pendientes.</div><?php endif; ?>
    <ul class="historial">
    <?php foreach (array_slice($t_mande, 0, 8) as $t): [$et, $ec] = estado_tarea($t); ?>
      <li><div><a href="tareas.php?vista=mande&amp;ver=<?= (int)$t['id'] ?>"><?= e($t['titulo']) ?></a>
        <small><span class="tm <?= ['error' => 'tm-vencida', 'ok' => 'tm-hecha', 'aviso' => 'tm-para'][$ec] ?? '' ?>"><?= e($et) ?></span>
        <?= e($t['para_id'] === null ? 'Del grupo' : explode(' ', (string)$t['para'])[0] . (!empty($t['con_nombre']) ? ' y ' . explode(' ', $t['con_nombre'])[0] : '')) ?><?= $t['vence'] && !$t['hecha'] ? ' · ' . e(vence_texto($t)) : '' ?></small></div></li>
    <?php endforeach; ?>
    </ul>
    <?php if (count($t_mande) > 8): ?><a href="tareas.php?vista=mande" style="font-size:13px">Ver las <?= count($t_mande) ?></a><?php endif; ?>
  </div>
  <?php endif; ?>
  <div class="tarjeta">
    <h2>Pendientes de firma</h2>
    <?php if (!$pendientes): ?><div class="vacio">Todo firmado</div><?php endif; ?>
    <ul class="historial">
    <?php foreach ($pendientes as $p): ?>
      <li><div><a href="acta.php?id=<?= $p['id'] ?>"><b><?= e($p['consecutivo']) ?></b></a> · <?= $p['tipo'] === 'entrega' ? 'Entrega' : 'Devolucion' ?>
        <small><?= e($p['nombre']) ?> · <?= fecha_corta($p['fecha']) ?></small></div></li>
    <?php endforeach; ?>
    </ul>
  </div>
  </div>
</div>
<?php require __DIR__ . '/inc/footer.php';
