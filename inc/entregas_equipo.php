<?php
// entregas de equipo: cuando se entrega un equipo nuevo o se reasigna, se abre un checklist segun el departamento
// (Office, Traverse, impresoras, firma de correo...). Las listas de cada departamento estan en checklist_plantillas

function ent_instalado() {
    static $ok = null;
    if ($ok === null) { try { db()->query('SELECT 1 FROM entregas_equipo_items LIMIT 1'); $ok = true; } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function ent_plantillas() {
    return db()->query('SELECT p.*, (SELECT COUNT(*) FROM checklist_plantilla_items i WHERE i.plantilla_id = p.id) pasos FROM checklist_plantillas p WHERE p.activo = 1 ORDER BY p.orden, p.nombre')->fetchAll();
}

function ent_sql() {
    return 'SELECT e.*, c.nombre colaborador, i.etiqueta item_etiqueta, i.nombre item_nombre, cr.nombre creador, pa.nombre para, ce.nombre cerro,
        (SELECT COUNT(*) FROM entregas_equipo_items x WHERE x.entrega_id = e.id) total,
        (SELECT COUNT(*) FROM entregas_equipo_items x WHERE x.entrega_id = e.id AND x.hecho = 1) hechos
        FROM entregas_equipo e
        LEFT JOIN colaboradores c ON c.id = e.colaborador_id
        LEFT JOIN items i ON i.id = e.item_id
        LEFT JOIN usuarios cr ON cr.id = e.creado_por
        LEFT JOIN usuarios pa ON pa.id = e.para_id
        LEFT JOIN usuarios ce ON ce.id = e.cerrada_por';
}

function ent_get($id) {
    $st = db()->prepare(ent_sql() . ' WHERE e.id = ?');
    $st->execute([(int)$id]);
    return $st->fetch() ?: null;
}

function ent_items($id) {
    $st = db()->prepare('SELECT x.*, u.nombre hecho_nombre FROM entregas_equipo_items x LEFT JOIN usuarios u ON u.id = x.hecho_por WHERE x.entrega_id = ? ORDER BY x.orden, x.id');
    $st->execute([(int)$id]);
    return $st->fetchAll();
}

function ent_abiertas_count() {
    try { return (int)db()->query('SELECT COUNT(*) FROM entregas_equipo WHERE cerrada_en IS NULL')->fetchColumn(); } catch (Throwable $e) { return 0; }
}

// crea la entrega copiando los pasos del departamento (asi, si despues cambia la lista, las viejas no cambian)
function ent_crear($plantilla_id, $colaborador_id, $item_id, $motivo, $para_id, $nota, $yo) {
    $st = db()->prepare('SELECT * FROM checklist_plantillas WHERE id = ? AND activo = 1');
    $st->execute([(int)$plantilla_id]);
    $p = $st->fetch();
    if (!$p) return [false, 'Escoge el departamento'];
    if (!$colaborador_id) return [false, 'Escoge a quién se le entrega el equipo'];
    db()->prepare('INSERT INTO entregas_equipo (plantilla_id, departamento, motivo, colaborador_id, item_id, para_id, creado_por, nota) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$p['id'], $p['nombre'], $motivo === 'reasignado' ? 'reasignado' : 'nuevo', $colaborador_id, $item_id ?: null, $para_id ?: null, $yo, $nota !== '' ? $nota : null]);
    $id = (int)db()->lastInsertId();
    db()->prepare('INSERT INTO entregas_equipo_items (entrega_id, texto, orden) SELECT ?, texto, orden FROM checklist_plantilla_items WHERE plantilla_id = ? ORDER BY orden, id')
        ->execute([$id, $p['id']]);
    return [true, $id];
}

function correo_entrega($id, $evento, $destino_ids, $quien) {
    if (!correo_configurado()) return;
    $e = ent_get($id);
    if (!$e) return;
    $m = miembros_tareas();
    $para = [];
    foreach (array_unique(array_filter(array_map('intval', $destino_ids))) as $u) if (!empty($m[$u]['email'])) $para[] = $m[$u]['email'];
    if (!$para) return;
    $titulo = $evento === 'nueva' ? 'Entrega de equipo para alistar' : 'Entrega de equipo terminada';
    $txt = $evento === 'nueva'
        ? e($quien) . ' abrió el checklist de entrega' . ($e['para_id'] ? ' y te lo asignó' : '') . '.'
        : '<b>' . e($quien) . '</b> terminó los ' . (int)$e['total'] . ' pasos del checklist.';
    $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;border:1px solid #ddd">'
        . '<div style="background:#000;color:#ffcd11;padding:14px 20px;font-weight:bold;letter-spacing:1px">AGRO-COSTA · TAREAS DE SISTEMAS</div>'
        . '<div style="padding:20px;color:#222"><p style="margin-top:0">' . $txt . '</p>'
        . '<table style="border-collapse:collapse;width:100%;font-size:14px">'
        . '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;color:#666">Para</td><td style="padding:6px 10px;border-bottom:1px solid #eee"><b>' . e($e['colaborador'] ?? '') . '</b></td></tr>'
        . '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;color:#666">Departamento</td><td style="padding:6px 10px;border-bottom:1px solid #eee">' . e($e['departamento']) . '</td></tr>'
        . ($e['item_etiqueta'] ? '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;color:#666">Equipo</td><td style="padding:6px 10px;border-bottom:1px solid #eee">' . e($e['item_etiqueta'] . ' · ' . $e['item_nombre']) . '</td></tr>' : '')
        . '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;color:#666">Motivo</td><td style="padding:6px 10px;border-bottom:1px solid #eee">' . ($e['motivo'] === 'reasignado' ? 'Equipo reasignado' : 'Equipo nuevo') . '</td></tr>'
        . '<tr><td style="padding:6px 10px;color:#666">Avance</td><td style="padding:6px 10px">' . (int)$e['hechos'] . ' de ' . (int)$e['total'] . ' pasos</td></tr></table>'
        . '<p style="margin-top:16px"><a href="' . e(rtrim(env('APP_URL', ''), '/')) . '/tareas.php?vista=entregas&amp;ent=' . (int)$id . '" style="background:#ffcd11;color:#000;padding:9px 16px;text-decoration:none;font-weight:bold;display:inline-block">Abrir checklist</a></p></div></div>';
    $asunto = ($evento === 'nueva' ? '🧰 ' : '✅ ') . $titulo . ': ' . ($e['colaborador'] ?? '') . ' · ' . $e['departamento'];
    if (!isset($GLOBALS['avisos_entregas'])) {
        $GLOBALS['avisos_entregas'] = [];
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) { @session_write_close(); fastcgi_finish_request(); }
            foreach ($GLOBALS['avisos_entregas'] as $a) { try { enviar_correo(...$a); } catch (Throwable $t) { error_log('aviso entrega: ' . $t->getMessage()); } }
        });
    }
    $GLOBALS['avisos_entregas'][] = [$para, '', $asunto, $html];
}
