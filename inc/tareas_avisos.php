<?php
// avisos de tareas por correo. Los corre el cron de Hestia (tareas_cron.php) y, por si el cron no esta
// configurado o falla, tambien se disparan solos al usar el sistema (inc/footer.php, maximo cada 10 min).
//  1) vencidas: apenas se vence una tarea, correo urgente a los encargados y a quien la mando
//  2) resumen de la mañana (lun-sab, desde TAREAS_HORA_RESUMEN, 9 am): lo pendiente de cada uno y como van las que mando
//  3) alerta de la tarde (lun-sab, desde TAREAS_HORA_TARDE, 2 pm): a quien todavia tiene tareas de hoy o vencidas
//  4) cada hora en horario laboral (lun-sab, de TAREAS_HORA_INICIO a TAREAS_HORA_FIN, 9 am a 5 pm): mientras haya vencidas sin cumplir,
//     un correo urgente a cada encargado y a quien las mando, hasta que se marquen como hechas
require_once __DIR__ . '/tareas.php';

function ajuste_tareas($clave, $valor = null) {
    if ($valor === null) {
        $st = db()->prepare('SELECT valor FROM ajustes WHERE clave = ?');
        $st->execute([$clave]);
        return $st->fetchColumn();
    }
    db()->prepare('INSERT INTO ajustes (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$clave, $valor]);
    return $valor;
}

// lo que cada uno tiene pendiente, partido en vencidas / hoy / mañana / sin fecha
function grupos_pendientes($uid) {
    $hoy = date('Y-m-d');
    $manana = date('Y-m-d', strtotime('+1 day'));
    $g = ['Vencidas' => [], 'Hoy' => [], 'Mañana' => [], 'Sin fecha' => []];
    foreach (pendientes_de($uid) as $t) {
        if (!$t['vence']) $g['Sin fecha'][] = $t;
        elseif (tarea_vencida($t)) $g['Vencidas'][] = $t;
        elseif (substr($t['vence'], 0, 10) === $hoy) $g['Hoy'][] = $t;
        elseif (substr($t['vence'], 0, 10) === $manana) $g['Mañana'][] = $t;
    }
    return $g;
}

function fila_correo_tarea($t, $uid, $mandada = false) {
    $col = ['error' => '#b71c1c', 'ok' => '#2e7d32', 'aviso' => '#1565c0', '' => '#777'];
    [$et, $ec] = estado_tarea($t);
    if ($mandada) $quien = $t['para_id'] === null ? 'Del grupo' : 'Para ' . $t['para'];
    else $quien = $t['privada'] ? 'Tuya' : ($t['para_id'] === null ? 'Del grupo' : ((int)$t['creado_por'] === $uid ? 'Tuya' : 'De ' . $t['creador']));
    $venc = $ec === 'error';
    $lleva = $t['hecha'] ? 'se tardó ' . lapso_texto(strtotime($t['hecha_en']) - strtotime($t['creado'])) : 'abierta ' . hace_texto($t['creado']);
    return '<div style="padding:8px 10px;border-bottom:1px solid #eee;font-size:14px' . ($venc ? ';background:#fdecea;border-left:4px solid #b71c1c' : '') . '">'
        . ($t['hecha'] ? '☑ ' : '☐ ') . e($t['titulo'])
        . ' <b style="color:' . $col[$ec] . ';font-size:12px">· ' . e($venc && !$mandada ? 'VENCIDA' : $et) . '</b>'
        . ($t['prioridad'] === 'alta' ? ' <b style="color:#b71c1c;font-size:12px">· Alta</b>' : '')
        . '<div style="color:#777;font-size:12px">' . e($quien) . ($t['vence'] && !$t['hecha'] ? ' · ' . e(vence_texto($t)) : '') . ' · ' . e($lleva) . '</div></div>';
}

function marco_correo_tareas($saludo, $cuerpo, $urgente_txt = '') {
    return '<div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;border:1px solid #ddd">'
        . '<div style="background:#000;color:#ffcd11;padding:14px 20px;font-weight:bold;letter-spacing:1px">AGRO-COSTA · TAREAS DE SISTEMAS</div>'
        . ($urgente_txt !== '' ? '<div style="background:#b71c1c;color:#fff;padding:12px 20px;font-weight:bold;font-size:15px">⚠️ ' . $urgente_txt . '</div>' : '')
        . '<div style="padding:20px;color:#222"><p style="margin-top:0">' . $saludo . '</p>' . $cuerpo
        . '<p style="margin-top:18px"><a href="' . e(APP_URL . '/tareas.php') . '" style="background:#ffcd11;color:#000;padding:9px 16px;text-decoration:none;font-weight:bold;display:inline-block">Abrir tareas</a>'
        . ' <a href="' . e(APP_URL . '/tareas.php?vista=linea') . '" style="color:#555;padding:9px 6px;font-size:13px">Ver línea de tiempo</a></p></div></div>';
}

function correr_avisos_tareas() {
    $log = [];
    if (!correo_configurado()) return ['Correo no configurado'];
    ajuste_tareas('tareas_cron_ultimo', date('Y-m-d H:i:s'));
    $hoy = date('Y-m-d');
    $habil = date('w') !== '0';
    // horario laboral: de 9 am a 5 pm (ultimo recordatorio a las 5). Fuera de ahi no sale ningun aviso automatico
    $ini = (int)env('TAREAS_HORA_INICIO', 9);
    $fin = (int)env('TAREAS_HORA_FIN', 17);
    $g = (int)date('G');
    $laboral = $habil && $g >= $ini && $g <= $fin;

    // 1) recien vencidas: una vez, urgente, a los encargados y a quien la mando
    $n = 0;
    if ($laboral) foreach (db()->query('SELECT id FROM tareas WHERE hecha = 0 AND vence IS NOT NULL AND aviso_vencida IS NULL AND vence < NOW() + INTERVAL 1 DAY')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $t = tarea($id);
        if (!$t || !tarea_vencida($t)) continue;
        db()->prepare('UPDATE tareas SET aviso_vencida = NOW() WHERE id = ?')->execute([$id]);
        $GLOBALS['correo_urgente'] = true;
        if (correo_tarea($id, 'vencida', array_merge(involucrados_tarea($t), [(int)$t['creado_por']]))) $n++;
        $GLOBALS['correo_urgente'] = false;
    }
    $log[] = "Vencidas avisadas: $n";

    // 2) resumen de la mañana
    $hora = (int)env('TAREAS_HORA_RESUMEN', 9);
    if ($habil && (int)date('G') >= $hora && ajuste_tareas('tareas_resumen') !== $hoy) {
        ajuste_tareas('tareas_resumen', $hoy);
        $enviados = 0;
        foreach (miembros_tareas() as $uid => $m) {
            if (empty($m['email'])) continue;
            $g = grupos_pendientes($uid);
            $mande = mandadas_por($uid);
            $mande_venc = array_values(array_filter($mande, fn($t) => !$t['hecha'] && tarea_vencida($t)));
            if (!array_filter($g) && !$mande) continue;
            $colores = ['Vencidas' => '#b71c1c', 'Hoy' => '#1565c0', 'Mañana' => '#555', 'Sin fecha' => '#777'];
            $cuerpo = '';
            foreach ($g as $nom => $lista) {
                if (!$lista) continue;
                $cuerpo .= '<div style="margin:16px 0 6px;font-weight:bold;color:' . $colores[$nom] . '">' . ($nom === 'Vencidas' ? '🔴 ' : '') . $nom . ' (' . count($lista) . ')</div>';
                foreach ($lista as $t) $cuerpo .= fila_correo_tarea($t, $uid);
            }
            if ($mande) {
                $cuerpo .= '<div style="margin:22px 0 6px;font-weight:bold;color:#222;border-top:2px solid #ffcd11;padding-top:12px">Las que mandaste (' . count($mande) . ')'
                    . ($mande_venc ? ' <span style="color:#b71c1c">· ' . count($mande_venc) . ' vencida' . (count($mande_venc) === 1 ? '' : 's') . '</span>' : '') . '</div>';
                foreach ($mande as $t) $cuerpo .= fila_correo_tarea($t, $uid, true);
            }
            $nv = count($g['Vencidas']);
            $nh = count($g['Hoy']);
            $urg = [];
            if ($nv) $urg[] = 'Tienes ' . $nv . ' tarea' . ($nv === 1 ? ' vencida' : 's vencidas') . ' sin cumplir';
            if ($mande_venc) $urg[] = count($mande_venc) . ' de las que mandaste ' . (count($mande_venc) === 1 ? 'está vencida' : 'están vencidas');
            $asunto = $nv || $mande_venc
                ? '🔴 URGENTE · ' . ($nv ? $nv . ' vencida' . ($nv === 1 ? '' : 's') : count($mande_venc) . ' mandada' . (count($mande_venc) === 1 ? '' : 's') . ' vencida' . (count($mande_venc) === 1 ? '' : 's')) . ($nh ? ' y ' . $nh . ' para hoy' : '')
                : '☀️ Tus tareas de hoy' . ($nh ? ' · ' . $nh . ' para hoy' : '');
            $html = marco_correo_tareas('Buenos días, <b>' . e(explode(' ', $m['nombre'])[0]) . '</b>. Así van tus tareas:', $cuerpo, implode(' · ', $urg));
            $GLOBALS['correo_urgente'] = (bool)$urg;
            if (enviar_correo([$m['email']], $m['nombre'], $asunto, $html)) $enviados++;
            $GLOBALS['correo_urgente'] = false;
        }
        $log[] = "Resumenes enviados: $enviados";
    }

    // 3) alerta de la tarde: lo de hoy que sigue sin hacerse y lo vencido
    $tarde = (int)env('TAREAS_HORA_TARDE', 14);
    if ($habil && (int)date('G') >= $tarde && ajuste_tareas('tareas_tarde') !== $hoy) {
        ajuste_tareas('tareas_tarde', $hoy);
        $enviados = 0;
        foreach (miembros_tareas() as $uid => $m) {
            if (empty($m['email'])) continue;
            $g = grupos_pendientes($uid);
            if (!$g['Vencidas'] && !$g['Hoy']) continue;
            $cuerpo = '';
            foreach (['Vencidas' => '#b71c1c', 'Hoy' => '#1565c0'] as $nom => $c) {
                if (!$g[$nom]) continue;
                $cuerpo .= '<div style="margin:16px 0 6px;font-weight:bold;color:' . $c . '">' . ($nom === 'Vencidas' ? '🔴 Vencidas' : 'Para hoy') . ' (' . count($g[$nom]) . ')</div>';
                foreach ($g[$nom] as $t) $cuerpo .= fila_correo_tarea($t, $uid);
            }
            $nv = count($g['Vencidas']);
            $nh = count($g['Hoy']);
            $asunto = '⏰ ' . ($nv ? 'URGENTE · ' : '') . 'Te ' . ($nv + $nh === 1 ? 'queda 1 tarea' : 'quedan ' . ($nv + $nh) . ' tareas') . ' sin cumplir' . ($nv ? ' (' . $nv . ' vencida' . ($nv === 1 ? '' : 's') . ')' : ' para hoy');
            $html = marco_correo_tareas('<b>' . e(explode(' ', $m['nombre'])[0]) . '</b>, ya va la tarde y esto sigue pendiente:', $cuerpo, $nv ? 'Hay tareas vencidas: hay que cumplirlas o cambiarles la fecha' : '');
            $GLOBALS['correo_urgente'] = $nv > 0;
            if (enviar_correo([$m['email']], $m['nombre'], $asunto, $html)) $enviados++;
            $GLOBALS['correo_urgente'] = false;
        }
        $log[] = "Alertas de la tarde: $enviados";
    }

    // 4) cada hora: recordatorio urgente de lo vencido, hasta que se cumpla (no en la hora en que ya salio el resumen o la alerta)
    $hora_act = date('Y-m-d H');
    $ya_hoy = array_filter($log, fn($l) => strpos($l, 'Resumenes') === 0 || strpos($l, 'Alertas de la tarde') === 0);
    if ($habil && $g >= $ini && $g <= $fin && ajuste_tareas('tareas_hora') !== $hora_act) {
        ajuste_tareas('tareas_hora', $hora_act);
        $enviados = 0;
        if (!$ya_hoy) foreach (miembros_tareas() as $uid => $m) {
            if (empty($m['email'])) continue;
            $mias = grupos_pendientes($uid)['Vencidas'];
            $mande = array_values(array_filter(mandadas_por($uid), fn($t) => !$t['hecha'] && tarea_vencida($t)));
            // las que son mias y tambien las mande yo, solo una vez
            $ids = array_column($mias, 'id');
            $mande = array_values(array_filter($mande, fn($t) => !in_array($t['id'], $ids)));
            if (!$mias && !$mande) continue;
            $cuerpo = '';
            if ($mias) {
                $cuerpo .= '<div style="margin:12px 0 6px;font-weight:bold;color:#b71c1c">🔴 Tuyas vencidas (' . count($mias) . ')</div>';
                foreach ($mias as $t) $cuerpo .= fila_correo_tarea($t, $uid);
            }
            if ($mande) {
                $cuerpo .= '<div style="margin:18px 0 6px;font-weight:bold;color:#b71c1c">🔴 Que mandaste y siguen vencidas (' . count($mande) . ')</div>';
                foreach ($mande as $t) $cuerpo .= fila_correo_tarea($t, $uid, true);
            }
            $n = count($mias) + count($mande);
            $asunto = '🔴 URGENTE · ' . ($n === 1 ? '1 tarea vencida' : $n . ' tareas vencidas') . ' sin cumplir · ' . date('g a');
            $html = marco_correo_tareas('<b>' . e(explode(' ', $m['nombre'])[0]) . '</b>, esto sigue vencido. Este aviso llega cada hora hasta que se marque como hecho o se le cambie la fecha:', $cuerpo,
                $mias ? 'Tienes tareas vencidas sin cumplir' : 'Tareas que mandaste siguen vencidas');
            $GLOBALS['correo_urgente'] = true;
            if (enviar_correo([$m['email']], $m['nombre'], $asunto, $html)) $enviados++;
            $GLOBALS['correo_urgente'] = false;
        }
        $log[] = "Recordatorios de vencidas (cada hora): $enviados";
        ajuste_tareas('tareas_hora_res', date('g a') . ": $enviados correo" . ($enviados === 1 ? '' : 's') . ($ya_hoy ? ' (iba con el resumen)' : ''));
    } elseif ($habil && $g >= $ini && $g <= $fin) {
        $log[] = 'Recordatorio de esta hora ya enviado (' . (ajuste_tareas('tareas_hora_res') ?: date('g a')) . ')';
    } else {
        $log[] = 'Fuera del horario laboral (lun-sáb ' . date('g a', mktime($ini, 0)) . ' a ' . date('g a', mktime($fin, 0)) . ')';
    }

    ajuste_tareas('tareas_cron_log', date('d/m g:i a') . ' · ' . implode(' · ', $log));

    // los lunes: solicitudes a administracion que llevan muchos dias sin recibirse
    if (date('N') === '1' && ajuste_tareas('solicitudes_lunes') !== $hoy && is_file(__DIR__ . '/solicitudes.php')) {
        ajuste_tareas('solicitudes_lunes', $hoy);
        require_once __DIR__ . '/solicitudes.php';
        try { $log[] = 'Solicitudes atrasadas avisadas: ' . aviso_solicitudes_atrasadas(); } catch (Throwable $e) { $log[] = 'Solicitudes: ' . $e->getMessage(); }
    }
    return $log;
}

// se llama al final de cada pagina: si hace mas de 20 min no se revisan los avisos, se revisan despues de responder
function avisos_tareas_al_usar() {
    try {
        $u = ajuste_tareas('tareas_cron_ultimo');
        if ($u && strtotime($u) > time() - 600) return;
    } catch (Throwable $e) { return; }
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) { @session_write_close(); @fastcgi_finish_request(); }
        ignore_user_abort(true);
        @set_time_limit(120);
        try {
            if ((int)db()->query("SELECT GET_LOCK('avisos_tareas', 0)")->fetchColumn() !== 1) return;
            $u = ajuste_tareas('tareas_cron_ultimo');
            if (!$u || strtotime($u) <= time() - 600) correr_avisos_tareas();
            db()->query("SELECT RELEASE_LOCK('avisos_tareas')");
        } catch (Throwable $e) { error_log('avisos tareas: ' . $e->getMessage()); }
    });
}
