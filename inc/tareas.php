<?php
// tareas del equipo de sistemas: propias (solo las ve quien las crea), asignadas a alguien y grupales.
// Avisos por correo: al crear, al cumplir, al cambiar la fecha de entrega, al vencerse y un resumen cada mañana

// el equipo = todos los usuarios activos de la plataforma
function miembros_tareas() {
    static $m = null;
    if ($m !== null) return $m;
    $m = [];
    foreach (db()->query('SELECT id, nombre, email FROM usuarios WHERE activo = 1 ORDER BY nombre') as $u) $m[(int)$u['id']] = $u;
    return $m;
}

// lo que se pide en cada consulta de tareas: quien, para quien, categoria, persona y equipo relacionados, y cuantas notas tiene
// segundo encargado (con_id): una tarea puede ser de dos personas
function tareas_con_companero() {
    static $ok = null;
    if ($ok === null) { try { db()->query('SELECT con_id FROM tareas LIMIT 1'); $ok = true; } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function sql_tareas() {
    $dos = tareas_con_companero();
    return 'SELECT t.*, c.nombre creador, ' . ($dos ? "CONCAT_WS(' y ', p.nombre, pc.nombre) para, pc.nombre con_nombre" : 'p.nombre para') . ', h.nombre hecha_nombre, tt.categoria, tt.nombre tipo_nombre,
        col.nombre colaborador, i.etiqueta item_etiqueta, i.nombre item_nombre,
        (SELECT COUNT(*) FROM tareas_notas n WHERE n.tarea_id = t.id AND n.tipo <> \'evento\') notas
        FROM tareas t
        LEFT JOIN usuarios c ON c.id = t.creado_por LEFT JOIN usuarios p ON p.id = t.para_id LEFT JOIN usuarios h ON h.id = t.hecha_por'
        . ($dos ? ' LEFT JOIN usuarios pc ON pc.id = t.con_id' : '') . '
        LEFT JOIN tareas_tipos tt ON tt.id = t.tipo_id LEFT JOIN colaboradores col ON col.id = t.colaborador_id LEFT JOIN items i ON i.id = t.item_id';
}

function tarea($id) {
    $st = db()->prepare(sql_tareas() . ' WHERE t.id = ?');
    $st->execute([(int)$id]);
    return $st->fetch() ?: null;
}

// lista para escoger, agrupada por categoria
function tipos_tarea($solo_activos = true) {
    $g = [];
    foreach (db()->query('SELECT * FROM tareas_tipos' . ($solo_activos ? ' WHERE activo = 1' : '') . ' ORDER BY orden, id') as $t) $g[$t['categoria']][] = $t;
    return $g;
}

// notas del caso (bitacora). tipo: nota (la escribe alguien), transferencia, evento (lo pone el sistema)
function nota_tarea($tarea_id, $texto, $tipo = 'evento', $uid = null) {
    db()->prepare('INSERT INTO tareas_notas (tarea_id, usuario_id, tipo, texto) VALUES (?,?,?,?)')
        ->execute([(int)$tarea_id, $uid ?? (usuario()['id'] ?? null), $tipo, mb_substr($texto, 0, 4000)]);
}

function notas_tarea($tarea_id) {
    $st = db()->prepare('SELECT n.*, u.nombre FROM tareas_notas n LEFT JOIN usuarios u ON u.id = n.usuario_id WHERE n.tarea_id = ? ORDER BY n.creado, n.id');
    $st->execute([(int)$tarea_id]);
    return $st->fetchAll();
}

// quien puede trabajarla: marcar hecha, mover la fecha, escribir notas, transferir
function trabaja_tarea($t, $uid) {
    if ($t['privada']) return (int)$t['creado_por'] === (int)$uid;
    return (int)$t['creado_por'] === (int)$uid || (int)$t['para_id'] === (int)$uid || $t['para_id'] === null || (int)($t['con_id'] ?? 0) === (int)$uid;
}

// quien la puede ver
function ve_tarea($t, $uid) {
    return !$t['privada'] || (int)$t['creado_por'] === (int)$uid;
}

// quienes estan metidos en la tarea (a quien se le avisa)
function involucrados_tarea($t) {
    if ($t['privada']) return [(int)$t['creado_por']];
    if ($t['para_id'] === null) return array_keys(miembros_tareas());
    return array_values(array_unique(array_filter([(int)$t['creado_por'], (int)$t['para_id'], (int)($t['con_id'] ?? 0)])));
}

function tipo_tarea($t) {
    if ($t['privada']) return 'propia';
    return $t['para_id'] === null ? 'grupal' : 'asignada';
}

// "Hoy 3:00 pm", "Mañana", "lun 17/11", con la hora solo si se puso
function vence_texto($t) {
    if (!$t['vence']) return '';
    $ts = strtotime($t['vence']);
    $hoy = strtotime('today');
    $dia = strtotime(date('Y-m-d', $ts));
    $dias = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
    $nombre_dia = function ($d) use ($hoy, $dias) {
        if ($d === $hoy) return 'hoy';
        if ($d === $hoy + 86400) return 'mañana';
        if ($d === $hoy - 86400) return 'ayer';
        return $dias[(int)date('w', $d)] . ' ' . date('d/m', $d) . (date('Y', $d) !== date('Y') ? '/' . date('Y', $d) : '');
    };
    $hora = $t['con_hora'] ? ' ' . date('g:i a', $ts) : '';
    // de varios dias: "De hoy a mañana", "De jue 18/12 a lun 22/12 5:00 pm"
    if (!empty($t['inicia']) && $t['inicia'] < date('Y-m-d', $ts)) return 'De ' . $nombre_dia(strtotime($t['inicia'])) . ' a ' . $nombre_dia($dia) . $hora;
    $txt = $nombre_dia($dia);
    return mb_strtoupper(mb_substr($txt, 0, 1)) . mb_substr($txt, 1) . $hora;
}

// vencida: con hora, si ya paso la hora; sin hora, si ya paso el dia
function tarea_vencida($t) {
    if ($t['hecha'] || !$t['vence']) return false;
    $ts = strtotime($t['vence']);
    return $t['con_hora'] ? $ts < time() : date('Y-m-d', $ts) < date('Y-m-d');
}

// cuanto tiempo, en palabras: 45 min, 3 h, 2 días 4 h
function lapso_texto($s) {
    $s = max(0, (int)$s);
    if ($s < 3600) return max(1, (int)round($s / 60)) . ' min';
    if ($s < 86400) return (int)round($s / 3600) . ' h';
    $d = (int)floor($s / 86400);
    $h = (int)round(($s - $d * 86400) / 3600);
    return $d . ($d === 1 ? ' día' : ' días') . ($h && $d < 4 ? ' ' . $h . ' h' : '');
}

function hace_texto($fecha) {
    $s = time() - strtotime($fecha);
    if ($s < 3600) return 'hace ' . max(1, (int)round($s / 60)) . ' min';
    if ($s < 86400) return 'hace ' . (int)round($s / 3600) . ' h';
    $d = (int)floor($s / 86400);
    return $d === 1 ? 'hace 1 día' : 'hace ' . $d . ' días';
}

// los correos salen despues de responderle al usuario, para que la pagina no se demore
function avisar_tarea($tarea_id, $evento, $destinos, $extra = '') {
    $destinos = array_values(array_unique(array_filter(array_map('intval', $destinos))));
    if (!$destinos) return;
    if (!isset($GLOBALS['avisos_tareas'])) {
        $GLOBALS['avisos_tareas'] = [];
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) { @session_write_close(); fastcgi_finish_request(); }
            foreach ($GLOBALS['avisos_tareas'] as $a) {
                try { correo_tarea(...$a); } catch (Throwable $t) { error_log('aviso tarea: ' . $t->getMessage()); }
            }
        });
    }
    $GLOBALS['avisos_tareas'][] = [$tarea_id, $evento, $destinos, $extra, usuario()['nombre'] ?? 'Sistemas'];
}

function correo_tarea($tarea_id, $evento, $destinos, $extra = '', $quien = 'Sistemas') {
    if (!correo_configurado()) return false;
    $t = tarea($tarea_id);
    if (!$t) return false;
    $m = miembros_tareas();
    $para = [];
    foreach ($destinos as $id) if (!empty($m[$id]['email'])) $para[] = $m[$id]['email'];
    if (!$para) return false;
    $eventos = [
        'nueva'      => ['Tarea nueva', '#1565c0', e($quien) . ($t['para_id'] === null ? ' le puso una tarea a <b>todo el grupo</b>' : ' te puso una tarea')],
        'hecha'      => ['Tarea cumplida', '#1b5e20', '<b>' . e($t['hecha_nombre'] ?: $quien) . '</b> marcó como hecha esta tarea'],
        'fecha'      => ['Cambió la fecha de entrega', '#8a6d00', e($quien) . ' cambió la fecha de entrega' . ($extra !== '' ? ' (antes: <b>' . e($extra) . '</b>)' : '')],
        'vencida'    => ['Tarea vencida sin cumplir', '#b71c1c', 'Esta tarea ya pasó su fecha de entrega y no se ha marcado como hecha'],
        'recordar'   => ['Recordatorio', '#8a6d00', e($quien) . ' te recuerda esta tarea pendiente'],
        'reabierta'  => ['Tarea reabierta', '#8a6d00', e($quien) . ' volvió a abrir esta tarea'],
        'transferida'=> ['Tarea transferida', '#6a1b9a', e($quien) . ' transfirió esta tarea a <b>' . e($t['para'] ?? '') . '</b>' . ($extra !== '' ? '. Motivo: <i>' . e($extra) . '</i>' : '')],
        'tomada'     => ['Alguien tomó la tarea', '#1565c0', '<b>' . e($quien) . '</b> tomó esta tarea del grupo y queda a su cargo'],
    ];
    [$tit, $color, $frase] = $eventos[$evento] ?? $eventos['nueva'];
    $filas = [];
    if ($t['categoria'] && stripos((string)($t['tipo_nombre'] ?? ''), 'otra') !== 0) $filas[] = ['Categoría', e($t['categoria'])];
    if ($t['colaborador']) $filas[] = ['Persona', e($t['colaborador'])];
    if ($t['item_etiqueta']) $filas[] = ['Equipo', e($t['item_etiqueta'] . ' · ' . $t['item_nombre'])];
    $filas[] = ['De', e($t['creador'])];
    $filas[] = ['Para', $t['privada'] ? 'Solo para ' . e($t['creador']) : ($t['para_id'] === null ? 'Todo el grupo de sistemas' : e($t['para']))];
    $rango = !empty($t['inicia']) && $t['vence'] && $t['inicia'] < substr($t['vence'], 0, 10);
    if ($t['vence']) $filas[] = [$rango ? 'Plazo' : 'Entrega', '<b' . (tarea_vencida($t) ? ' style="color:#b71c1c"' : '') . '>' . e(vence_texto($t)) . '</b> · '
        . ($rango ? 'del ' . fecha_corta($t['inicia']) . ' al ' : '') . fecha_corta($t['vence'])];
    if ($t['prioridad'] === 'alta') $filas[] = ['Prioridad', '<b style="color:#b71c1c">Alta</b>'];
    if ($t['hecha']) $filas[] = ['Hecha', e($t['hecha_nombre']) . ' · ' . fecha_hora($t['hecha_en'])];
    $td = 'padding:6px 8px;border-bottom:1px solid #eee;font-size:13px;vertical-align:top';
    $tabla = '';
    foreach ($filas as [$k, $v]) $tabla .= '<tr><td style="' . $td . ';color:#777;width:90px">' . $k . '</td><td style="' . $td . '">' . $v . '</td></tr>';
    // las ultimas notas del caso, para que quien la recibe vea hasta donde se llego
    $ultimas = array_slice(array_filter(notas_tarea($t['id']), fn($n) => $n['tipo'] !== 'evento'), -3);
    if ($ultimas && in_array($evento, ['transferida', 'tomada', 'vencida', 'recordar', 'hecha'], true)) {
        $tabla .= '<tr><td colspan="2" style="padding:12px 0 4px;font-weight:bold;font-size:13px">Últimas notas del caso</td></tr>';
        foreach ($ultimas as $n) $tabla .= '<tr><td style="' . $td . ';color:#777;font-size:12px">' . e(explode(' ', (string)$n['nombre'])[0]) . '<br>' . date('d/m g:i a', strtotime($n['creado'])) . '</td><td style="' . $td . '">' . nl2br(e($n['texto'])) . '</td></tr>';
    }
    $html = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;border:1px solid #ddd">'
        . '<div style="background:#000;color:#ffcd11;padding:14px 20px;font-weight:bold;letter-spacing:1px">AGRO-COSTA · TAREAS DE SISTEMAS</div>'
        . '<div style="padding:20px;color:#222">'
        . '<div style="border-left:4px solid ' . $color . ';padding:2px 0 2px 12px;margin-bottom:14px;color:' . $color . ';font-weight:bold">' . $tit . '</div>'
        . '<p style="margin:0 0 10px">' . $frase . ':</p>'
        . '<div style="font-size:17px;font-weight:bold;margin:0 0 6px;' . ($t['hecha'] ? 'text-decoration:line-through;color:#777' : '') . '">' . e($t['titulo']) . '</div>'
        . ($t['detalle'] ? '<div style="color:#444;font-size:14px;margin-bottom:12px">' . nl2br(e($t['detalle'])) . '</div>' : '')
        . '<table style="border-collapse:collapse;width:100%">' . $tabla . '</table>'
        . '<p style="margin-top:18px"><a href="' . e(APP_URL . '/tareas.php#t' . $t['id']) . '" style="background:#ffcd11;color:#000;padding:9px 16px;text-decoration:none;font-weight:bold;display:inline-block">Abrir tareas</a></p>'
        . '</div></div>';
    $prefijo = ['nueva' => '📝', 'hecha' => '✅', 'fecha' => '🕒', 'vencida' => '⚠️', 'recordar' => '🔔', 'reabierta' => '↩️', 'transferida' => '🔁', 'tomada' => '🙋'][$evento] ?? '📝';
    return enviar_correo($para, '', $prefijo . ' ' . $tit . ': ' . mb_substr($t['titulo'], 0, 80), $html);
}

// tareas que le tocan a una persona: las suyas, las asignadas a ella y las del grupo
function pendientes_de($uid) {
    $st = db()->prepare(sql_tareas() . '
        WHERE t.hecha = 0 AND (t.para_id = ? OR t.para_id IS NULL OR (t.privada = 1 AND t.creado_por = ?)' . (tareas_con_companero() ? ' OR t.con_id = ' . (int)$uid : '') . ')
        ORDER BY t.vence IS NULL, t.vence, t.prioridad = \'alta\' DESC, t.id');
    $st->execute([$uid, $uid]);
    return $st->fetchAll();
}

// para el numerito del menu: vencidas + las de hoy
// las que mande a otros (o al grupo) y como van: pendientes y las cumplidas en los ultimos 2 dias
function mandadas_por($uid) {
    $st = db()->prepare(sql_tareas() . ' WHERE t.creado_por = ? AND t.privada = 0 AND (t.para_id IS NULL OR t.para_id <> ?'
        . (tareas_con_companero() ? ' OR t.con_id IS NOT NULL' : '') . ') AND (t.hecha = 0 OR t.hecha_en > NOW() - INTERVAL 2 DAY)
        ORDER BY t.hecha, t.vence IS NULL, t.vence, t.id');
    $st->execute([$uid, $uid]);
    return $st->fetchAll();
}

// como va una tarea, en palabras y con color: [texto, clase]
function estado_tarea($t) {
    if ($t['hecha']) return ['Hecha' . ($t['hecha_nombre'] ? ' por ' . explode(' ', $t['hecha_nombre'])[0] : ''), 'ok'];
    if (tarea_vencida($t)) return ['Vencida', 'error'];
    if ($t['vence'] && date('Y-m-d', strtotime($t['vence'])) === date('Y-m-d')) return ['Para hoy', 'aviso'];
    return ['Pendiente', ''];
}

function tareas_urgentes($uid) {
    try {
        $n = 0;
        foreach (pendientes_de($uid) as $t) {
            if ($t['vence'] && (tarea_vencida($t) || date('Y-m-d', strtotime($t['vence'])) === date('Y-m-d'))) $n++;
        }
        return $n;
    } catch (Throwable $e) { return 0; }
}

// ---------- linea de tiempo ----------
// cada tarea es una barra desde que se creo hasta que se hizo (o hasta ahora si sigue abierta);
// lo que pasa despues de la fecha de entrega se pinta en rojo. El rombo marca la entrega.
function vence_ts($t) {
    if (!$t['vence']) return null;
    $ts = strtotime($t['vence']);
    return $t['con_hora'] ? $ts : strtotime(date('Y-m-d 23:59:59', $ts));
}

function linea_tiempo_html(array $tareas, $desde, $hasta, $compacta = false, $vista_link = 'equipo') {
    static $css = false;
    $ahora = time();
    $span = max(1, $hasta - $desde);
    $pct = fn($ts) => round(max(0, min(100, ($ts - $desde) * 100 / $span)), 3);
    $h = '';
    if (!$css) {
        $css = true;
        $h .= '<style>
.lt{--lt-lab:' . ($compacta ? '38%' : '300px') . ';font-size:13px}
.lt-fila{display:grid;grid-template-columns:var(--lt-lab) 1fr;align-items:center;gap:10px;padding:5px 0;border-bottom:1px dashed var(--borde,#333)}
.lt-fila:last-child{border-bottom:0}
.lt-lab{min-width:0}.lt-lab a{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:inherit;font-weight:500}
.lt-lab small{display:block;color:var(--tenue,#888);font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.lt-pista{position:relative;height:' . ($compacta ? '14px' : '18px') . ';background:repeating-linear-gradient(90deg,transparent 0 calc(var(--dia) - 1px),rgba(128,128,128,.18) calc(var(--dia) - 1px) var(--dia));border-radius:3px}
.lt-b{position:absolute;top:2px;bottom:2px;border-radius:3px;min-width:3px}
.lt-b.espera{background:rgba(128,128,128,.35)}
.lt-b.curso{background:#ffcd11}
.lt-b.curso.abierta{background:repeating-linear-gradient(45deg,#ffcd11 0 6px,#e6b800 6px 12px)}
.lt-b.ok{background:#2fbf71}
.lt-b.tarde{background:#ff5f56}
.lt-b.tarde.abierta{background:repeating-linear-gradient(45deg,#ff5f56 0 6px,#d93a32 6px 12px);animation:lt-pulso 1.6s ease-in-out infinite}
@keyframes lt-pulso{50%{opacity:.55}}
.lt-v{position:absolute;top:50%;width:9px;height:9px;margin:-5px 0 0 -5px;transform:rotate(45deg);background:#fff;border:2px solid #111;z-index:2}
.lt-hoy{position:absolute;top:-4px;bottom:-4px;width:2px;background:#4da3ff;z-index:3}
.lt-cab{display:grid;grid-template-columns:var(--lt-lab) 1fr;gap:10px;font-size:11px;color:var(--tenue,#888);margin-bottom:4px}
.lt-dias{position:relative;height:16px}.lt-dias span{position:absolute;transform:translateX(-50%);white-space:nowrap}
.lt-dias span.hoy{color:#4da3ff;font-weight:bold}
.lt-dur{font-size:11px;color:var(--tenue,#888);white-space:nowrap}
.lt-ley{display:flex;gap:14px;flex-wrap:wrap;font-size:12px;color:var(--tenue,#888);margin-top:8px}
.lt-ley i{display:inline-block;width:14px;height:8px;border-radius:2px;vertical-align:middle;margin-right:4px}
.lt-grupo{margin:14px 0 4px;font-weight:bold;font-size:13px}
@media (max-width:700px){.lt{--lt-lab:42%}}
</style>';
    }
    $dias = max(1, (int)round($span / 86400));
    $h .= '<div class="lt" style="--dia:' . round(100 / $dias, 4) . '%">';
    // cabecera con los dias
    $ds = ['D', 'L', 'M', 'X', 'J', 'V', 'S'];
    $paso = $compacta ? 3 : ($dias > 24 ? 7 : ($dias > 12 ? 2 : 1));
    $h .= '<div class="lt-cab"><span></span><div class="lt-dias">';
    for ($d = strtotime(date('Y-m-d', $desde)), $i = 0; $d <= $hasta; $d = strtotime('+1 day', $d), $i++) {
        $esHoy = date('Y-m-d', $d) === date('Y-m-d');
        // en la corta: solo hoy y cada 3 dias hacia atras desde hoy, para que no se monten
        $deHoy = (int)round((strtotime(date('Y-m-d')) - $d) / 86400);
        if ($compacta ? ($deHoy % $paso || ($deHoy < 0 && $deHoy !== -$paso)) : $i % $paso) continue;
        $h .= '<span class="' . ($esHoy ? 'hoy' : '') . '" style="left:' . $pct($d + 43200) . '%">' . ($esHoy ? 'Hoy' : $ds[(int)date('w', $d)] . ' ' . date('j', $d)) . '</span>';
    }
    $h .= '</div></div>';
    foreach ($tareas as $t) {
        $ini = strtotime($t['creado']);
        $fin = $t['hecha'] ? strtotime($t['hecha_en']) : $ahora;
        $vts = vence_ts($t);
        $arranca = !empty($t['inicia']) ? strtotime($t['inicia']) : null;
        $barras = '';
        $seg = function ($a, $b, $cls) use (&$barras, $desde, $hasta, $pct) {
            if ($b <= $desde || $a >= $hasta || $b <= $a) return;
            $barras .= '<span class="lt-b ' . $cls . '" style="left:' . $pct($a) . '%;width:' . max(0.4, $pct($b) - $pct($a)) . '%"></span>';
        };
        $abierta = $t['hecha'] ? '' : ' abierta';
        $desdeReal = $ini;
        if ($arranca && $arranca > $ini && $arranca < $fin) { $seg($ini, $arranca, 'espera'); $desdeReal = $arranca; }
        if ($vts && $fin > $vts) {
            $seg($desdeReal, max($desdeReal, $vts), $t['hecha'] ? 'ok' : 'curso');
            $seg(max($desdeReal, $vts), $fin, 'tarde' . $abierta);
        } else {
            $seg($desdeReal, $fin, ($t['hecha'] ? 'ok' : 'curso') . $abierta);
        }
        if ($vts && $vts >= $desde && $vts <= $hasta) $barras .= '<span class="lt-v" style="left:' . $pct($vts) . '%" title="Entrega: ' . e(fecha_corta($t['vence'])) . '"></span>';
        $tardo = lapso_texto($fin - $ini);
        $quien = $t['privada'] ? 'Privada' : ($t['para_id'] === null ? 'Del grupo' : explode(' ', (string)$t['para'])[0] . (!empty($t['con_nombre']) ? ' y ' . explode(' ', $t['con_nombre'])[0] : ''));
        if ($t['hecha']) {
            $a_tiempo = !$vts || $fin <= $vts;
            $estado = $a_tiempo ? 'Hecha a tiempo' : 'Hecha ' . lapso_texto($fin - $vts) . ' tarde';
            $dur = 'se tardó ' . $tardo;
        } else {
            $estado = $vts && $ahora > $vts ? 'Vencida hace ' . lapso_texto($ahora - $vts) : ($vts ? 'Entrega ' . vence_texto($t) : 'Sin fecha');
            $dur = 'lleva ' . $tardo;
        }
        $tip = 'Creada ' . date('d/m g:i a', $ini) . ' por ' . $t['creador'] . ($vts ? ' · Entrega ' . date('d/m', $vts) . ($t['con_hora'] ? date(' g:i a', $vts) : '') : '')
            . ($t['hecha'] ? ' · Hecha ' . date('d/m g:i a', $fin) . ($t['hecha_nombre'] ? ' por ' . $t['hecha_nombre'] : '') : '') . ' · ' . $estado . ' · ' . $dur;
        $h .= '<div class="lt-fila" title="' . e($tip) . '"><div class="lt-lab"><a href="tareas.php?vista=' . e($vista_link) . '&amp;ver=' . (int)$t['id'] . '">' . e($t['titulo']) . '</a>'
            . '<small>' . e($quien) . ' · <span style="color:' . (!$t['hecha'] && $vts && $ahora > $vts ? '#ff5f56' : ($t['hecha'] ? '#2fbf71' : 'inherit')) . '">' . e($estado) . '</span> · ' . e($dur) . '</small></div>'
            . '<div class="lt-pista">' . $barras . ($ahora >= $desde && $ahora <= $hasta ? '<span class="lt-hoy" style="left:' . $pct($ahora) . '%" title="Ahora"></span>' : '') . '</div></div>';
    }
    if ($compacta) $h .= linea_tiempo_leyenda();
    return $h . '</div>';
}

function linea_tiempo_leyenda() {
    return '<div class="lt-ley"><span><i style="background:#ffcd11"></i>En curso</span><span><i style="background:#2fbf71"></i>Hecha a tiempo</span><span><i style="background:#ff5f56"></i>Después de la entrega</span>'
            . '<span><i style="background:rgba(128,128,128,.35)"></i>Antes de empezar</span><span><i style="background:#fff;border:2px solid #111;transform:rotate(45deg);width:8px;height:8px"></i>Entrega</span><span><i style="background:#4da3ff;width:3px"></i>Ahora</span></div>';
}
