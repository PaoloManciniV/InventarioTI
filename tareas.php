<?php
// tareas del equipo de sistemas: se escogen de una lista (tipos), con observacion, notas del caso,
// transferencias entre compañeros y un bloc de notas personal que solo ve su dueño
require __DIR__ . '/config.php';
require_once __DIR__ . '/inc/tareas.php';
require_once __DIR__ . '/inc/entregas_equipo.php';
requiere_modulo('tareas');

$yo = (int)usuario()['id'];
$miembros = miembros_tareas();
$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
if (isset($_GET['mis_notas'])) {
    $st = db()->prepare('SELECT id, texto, color, fijada FROM notas_personales WHERE usuario_id = ? ORDER BY fijada DESC, actualizado DESC, id DESC');
    $st->execute([$yo]);
    header('Content-Type: application/json; charset=utf-8'); echo json_encode($st->fetchAll(), JSON_UNESCAPED_UNICODE); exit;
}
if (isset($_GET['sugerencias'])) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(array_values(lista_sugerencias(tipos_tarea())), JSON_UNESCAPED_UNICODE); exit; }

function volver($msg = null, $tipo = 'ok', $extra = '') {
    global $json;
    if ($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => $tipo === 'ok', 'msg' => $msg], JSON_UNESCAPED_UNICODE); exit; }
    if ($msg) flash($msg, $tipo);
    $v = preg_replace('/[^a-z]/', '', $_POST['vista'] ?? $_GET['vista'] ?? '');
    // si la accion se hizo desde la ventana de la tarea, se vuelve a abrir esa ventana
    $ver = ($_POST['desde'] ?? '') === 'ver' && ($_POST['accion'] ?? '') !== 'borrar' ? (int)($_POST['id'] ?? 0) : 0;
    $q = array_filter(['vista' => $v, 'ver' => $ver ?: null]);
    ir('tareas.php' . ($q ? '?' . http_build_query($q) : '') . ($ver ? '' : $extra));
}

// fecha + hora opcional -> [DATETIME o null, con_hora]
function leer_vence() {
    $f = $_POST['fecha'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) return [null, 0];
    $h = $_POST['hora'] ?? '';
    if (preg_match('/^\d{2}:\d{2}$/', $h)) return [$f . ' ' . $h . ':00', 1];
    return [$f . ' 23:59:00', 0];
}

// desde cuando (opcional): la tarea va de un dia a otro, la entrega es el ultimo dia
function tareas_con_inicio() {
    static $ok = null;
    if ($ok === null) { try { db()->query('SELECT inicia FROM tareas LIMIT 1'); $ok = true; } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
function leer_inicio($vence) {
    $d = $_POST['desde'] ?? '';
    if (!tareas_con_inicio() || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
    if (!$vence) volver('Si pones desde cuándo, pon también la fecha de entrega', 'error');
    $v = substr($vence, 0, 10);
    if ($d > $v) volver('El “desde” tiene que ser antes de la entrega', 'error');
    return $d === $v ? null : $d;
}

// "y tambien": segundo encargado (puede ser uno mismo)
function leer_con($miembros, $yo, $para_id, $privada) {
    $c = (int)($_POST['con'] ?? 0);
    if (!tareas_con_companero() || !$c || !isset($miembros[$c])) return [$para_id, $privada, null];
    if ($para_id === null && !$privada) return [null, 0, null];        // del grupo: ya es de todos
    if ($privada) { $para_id = $yo; $privada = 0; }                    // "solo yo" + otro = de los dos
    if ($c === (int)$para_id) return [$para_id, $privada, null];
    return [$para_id, $privada, $c];
}

function leer_para($miembros, $yo) {
    $p = $_POST['para'] ?? 'yo';
    if ($p === 'yo') return [$yo, 1];
    if ($p === 'grupo') return [null, 0];
    $id = (int)$p;
    if (!isset($miembros[$id])) volver('Esa persona no está en el grupo', 'error');
    return [$id, 0];
}

// lo que hay que hacer: se escribe libre (con sugerencias). Si es igual a una de la lista queda con ese tipo; si no, como "Otra" con lo escrito de titulo
function leer_tipo_y_relacion() {
    $que = trim(preg_replace('/\s+/u', ' ', (string)($_POST['que'] ?? '')));
    if ($que === '') volver('Escribe qué hay que hacer', 'error');
    $st = db()->prepare('SELECT * FROM tareas_tipos WHERE activo = 1 AND LOWER(nombre) = LOWER(?) ORDER BY id LIMIT 1');
    $st->execute([$que]);
    $tipo = $st->fetch();
    if (!$tipo) $tipo = db()->query("SELECT * FROM tareas_tipos WHERE nombre LIKE 'Otra%' ORDER BY activo DESC, id LIMIT 1")->fetch() ?: ['id' => null, 'nombre' => $que];
    $titulo = !empty($tipo['id']) && mb_strtolower($tipo['nombre']) === mb_strtolower($que) ? $tipo['nombre'] : mb_substr($que, 0, 200);
    $obs = trim($_POST['detalle'] ?? '');
    $col = (int)($_POST['colaborador_id'] ?? 0) ?: null;
    $item = null;
    $et = trim($_POST['item'] ?? '');
    if ($et !== '') {
        $st = db()->prepare('SELECT id FROM items WHERE etiqueta = ?');
        $st->execute([preg_replace('/\s.*$/', '', $et)]);
        $item = $st->fetchColumn() ?: null;
        if (!$item) volver('No encontré el equipo “' . $et . '”. Escoge uno de la lista', 'error');
    }
    return [$tipo, $titulo, $obs === '' ? null : mb_substr($obs, 0, 4000), $col, $item];
}

// ---------- acciones ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    $acc = $_POST['accion'] ?? '';

    // revisar los avisos por correo ya mismo (para probar sin esperar al cron)
    if ($acc === 'correr_avisos') {
        require_once __DIR__ . '/inc/tareas_avisos.php';
        $_POST['vista'] = 'linea';
        volver('Avisos revisados: ' . implode(' · ', correr_avisos_tareas()));
    }

    // entregas de equipo (checklist por departamento)
    if (str_starts_with($acc, 'ent_') && ent_instalado()) {
        $eid = (int)($_POST['ent'] ?? 0);
        $e = $eid ? ent_get($eid) : null;
        $a_ent = function ($id, $msg = null, $tipo = 'ok') { $_POST['vista'] = 'entregas'; volver($msg, $tipo, $id ? '&ent=' . (int)$id : ''); };
        if ($acc === 'ent_crear') {
            $para = (int)($_POST['para'] ?? 0);
            if ($para && !isset($miembros[$para])) $para = 0;
            [$ok, $r] = ent_crear((int)($_POST['plantilla'] ?? 0), (int)($_POST['colaborador_id'] ?? 0), (int)($_POST['item_id'] ?? 0), $_POST['motivo'] ?? 'nuevo', $para, trim($_POST['nota'] ?? ''), $yo);
            if (!$ok) $a_ent(0, $r, 'error');
            if ($para && $para !== $yo) correo_entrega($r, 'nueva', [$para], usuario()['nombre']);
            $a_ent($r, 'Checklist abierto. Ve marcando cada paso a medida que lo termines.');
        }
        if (!$e) $a_ent(0, 'Esa entrega no existe', 'error');
        if ($acc === 'ent_marcar') {
            $hecho = !empty($_POST['hecho']) ? 1 : 0;
            db()->prepare('UPDATE entregas_equipo_items SET hecho = ?, hecho_por = ?, hecho_en = ? WHERE id = ? AND entrega_id = ?')
                ->execute([$hecho, $hecho ? $yo : null, $hecho ? date('Y-m-d H:i:s') : null, (int)($_POST['paso'] ?? 0), $eid]);
            if (isset($_POST['nota_paso'])) db()->prepare('UPDATE entregas_equipo_items SET nota = ? WHERE id = ? AND entrega_id = ?')->execute([mb_substr(trim($_POST['nota_paso']), 0, 255) ?: null, (int)$_POST['paso'], $eid]);
            $e2 = ent_get($eid);
            // al marcar el ultimo paso se cierra sola y le avisa a quien la abrio
            if ($e2['total'] && (int)$e2['hechos'] === (int)$e2['total'] && !$e2['cerrada_en']) {
                db()->prepare('UPDATE entregas_equipo SET cerrada_en = NOW(), cerrada_por = ? WHERE id = ?')->execute([$yo, $eid]);
                if ((int)$e2['creado_por'] !== $yo) correo_entrega($eid, 'cerrada', [$e2['creado_por']], usuario()['nombre']);
                $a_ent($eid, 'Listo: se completaron todos los pasos y la entrega quedó cerrada.');
            }
            if (!$hecho && $e2['cerrada_en']) db()->prepare('UPDATE entregas_equipo SET cerrada_en = NULL, cerrada_por = NULL WHERE id = ?')->execute([$eid]);
            $a_ent($eid);
        }
        if ($acc === 'ent_paso') {
            $t = trim(preg_replace('/\s+/', ' ', $_POST['texto'] ?? ''));
            if ($t === '') $a_ent($eid);
            $t = mb_substr($t, 0, 400);
            db()->prepare('INSERT INTO entregas_equipo_items (entrega_id, texto, orden) SELECT ?, ?, COALESCE(MAX(orden), 0) + 1 FROM entregas_equipo_items WHERE entrega_id = ?')->execute([$eid, $t, $eid]);
            if ($e['cerrada_en']) db()->prepare('UPDATE entregas_equipo SET cerrada_en = NULL, cerrada_por = NULL WHERE id = ?')->execute([$eid]);
            // tambien a la lista del departamento, para las proximas entregas (si no estaba ya)
            if (!empty($_POST['a_lista']) && $e['plantilla_id']) {
                $st = db()->prepare('SELECT 1 FROM checklist_plantilla_items WHERE plantilla_id = ? AND LOWER(texto) = LOWER(?)');
                $st->execute([$e['plantilla_id'], $t]);
                if (!$st->fetchColumn()) db()->prepare('INSERT INTO checklist_plantilla_items (plantilla_id, texto, orden) SELECT ?, ?, COALESCE(MAX(orden), 0) + 1 FROM checklist_plantilla_items WHERE plantilla_id = ?')->execute([$e['plantilla_id'], $t, $e['plantilla_id']]);
                $a_ent($eid, 'Paso agregado a esta entrega y a la lista de ' . $e['departamento'] . ': ya sale en las próximas');
            }
            $a_ent($eid, 'Paso agregado solo a esta entrega');
        }
        if ($acc === 'ent_borrar' && ((int)$e['creado_por'] === $yo || gestiona_usuarios())) {
            db()->prepare('DELETE FROM entregas_equipo_items WHERE entrega_id = ?')->execute([$eid]);
            db()->prepare('DELETE FROM entregas_equipo WHERE id = ?')->execute([$eid]);
            $a_ent(0, 'Entrega borrada');
        }
        $a_ent($eid);
    }

    // listas de cada departamento: solo quienes gestionan usuarios. Un paso por linea
    if ($acc === 'ent_plantilla' && gestiona_usuarios() && ent_instalado()) {
        $pid = (int)($_POST['plantilla'] ?? 0);
        $nombre = trim($_POST['nombre'] ?? '');
        $pasos = array_values(array_filter(array_map(fn($l) => mb_substr(trim($l), 0, 400), preg_split('/\R/', $_POST['pasos'] ?? '')), 'strlen'));
        if ($nombre === '' || !$pasos) volver('Pon el nombre del departamento y al menos un paso', 'error', '&plantillas=1');
        if ($pid) db()->prepare('UPDATE checklist_plantillas SET nombre = ? WHERE id = ?')->execute([$nombre, $pid]);
        else { db()->prepare('INSERT INTO checklist_plantillas (nombre, orden) SELECT ?, COALESCE(MAX(orden), 0) + 1 FROM checklist_plantillas')->execute([$nombre]); $pid = (int)db()->lastInsertId(); }
        db()->prepare('DELETE FROM checklist_plantilla_items WHERE plantilla_id = ?')->execute([$pid]);
        $ins = db()->prepare('INSERT INTO checklist_plantilla_items (plantilla_id, texto, orden) VALUES (?, ?, ?)');
        foreach ($pasos as $i => $t) $ins->execute([$pid, $t, $i + 1]);
        $_POST['vista'] = 'entregas';
        volver('Lista de ' . $nombre . ' guardada (' . count($pasos) . ' pasos). Las entregas ya abiertas no cambian.', 'ok', '&plantillas=1');
    }

    // bloc de notas personal: todo filtrado por usuario_id, nadie mas lo ve
    if (str_starts_with($acc, 'np_')) {
        $nid = (int)($_POST['id'] ?? 0);
        if ($acc === 'np_nueva') {
            db()->prepare('INSERT INTO notas_personales (usuario_id, texto, color, actualizado) VALUES (?, ?, ?, NOW())')
                ->execute([$yo, trim($_POST['texto'] ?? '') ?: null, 'amarillo']);
            $nid = (int)db()->lastInsertId();
            if ($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => true, 'id' => $nid]); exit; }
            volver(null, 'ok', '#n' . $nid);
        }
        $colores = ['amarillo', 'verde', 'azul', 'rosa', 'gris'];
        if ($acc === 'np_guardar') {
            db()->prepare('UPDATE notas_personales SET texto = ?, actualizado = NOW() WHERE id = ? AND usuario_id = ?')
                ->execute([mb_substr((string)($_POST['texto'] ?? ''), 0, 20000), $nid, $yo]);
            volver('Guardada');
        }
        if ($acc === 'np_color' && in_array($_POST['color'] ?? '', $colores, true)) {
            db()->prepare('UPDATE notas_personales SET color = ? WHERE id = ? AND usuario_id = ?')->execute([$_POST['color'], $nid, $yo]);
        }
        if ($acc === 'np_tamano') {
            // el tamaño que le dio al estirarla (se guarda solo, sin recargar)
            db()->prepare('UPDATE notas_personales SET ancho = ?, alto = ? WHERE id = ? AND usuario_id = ?')
                ->execute([max(180, min(1200, (int)($_POST['ancho'] ?? 250))), max(150, min(1200, (int)($_POST['alto'] ?? 230))), $nid, $yo]);
            volver('Guardada');
        }
        if ($acc === 'np_fijar') {
            db()->prepare('UPDATE notas_personales SET fijada = 1 - fijada WHERE id = ? AND usuario_id = ?')->execute([$nid, $yo]);
        }
        if ($acc === 'np_borrar') {
            db()->prepare('DELETE FROM notas_personales WHERE id = ? AND usuario_id = ?')->execute([$nid, $yo]);
        }
        volver(null, 'ok', $acc === 'np_borrar' ? '' : '#n' . $nid);
    }

    // lista de tipos: solo quienes administran usuarios (Paolo y Carlos)
    if ($acc === 'tipo_guardar' && gestiona_usuarios()) {
        $cat = mb_substr(trim($_POST['categoria'] ?? ''), 0, 80);
        $nom = mb_substr(trim($_POST['nombre'] ?? ''), 0, 150);
        $tid = (int)($_POST['id'] ?? 0);
        if ($cat === '' || $nom === '') volver('Falta la categoría o el nombre', 'error');
        try {
            if ($tid) {
                db()->prepare('UPDATE tareas_tipos SET categoria = ?, nombre = ?, activo = ? WHERE id = ?')->execute([$cat, $nom, empty($_POST['activo']) ? 0 : 1, $tid]);
            } else {
                $orden = (int)db()->query('SELECT COALESCE(MAX(orden), 0) + 10 FROM tareas_tipos')->fetchColumn();
                db()->prepare('INSERT INTO tareas_tipos (categoria, nombre, orden) VALUES (?,?,?)')->execute([$cat, $nom, $orden]);
            }
        } catch (PDOException $e) { volver('Ya existe esa tarea en esa categoría', 'error'); }
        volver('Lista guardada');
    }

    $t = !empty($_POST['id']) ? tarea($_POST['id']) : null;
    if ($acc !== 'crear' && (!$t || !ve_tarea($t, $yo))) volver('Esa tarea no existe', 'error');
    $soy_creador = $t && (int)$t['creado_por'] === $yo;

    if ($acc === 'crear') {
        [$tipo, $titulo_t, $obs, $col, $item] = leer_tipo_y_relacion();
        [$para_id, $privada] = leer_para($miembros, $yo);
        [$para_id, $privada, $con_id] = leer_con($miembros, $yo, $para_id, $privada);
        [$vence, $con_hora] = leer_vence();
        $inicia = leer_inicio($vence);
        db()->prepare('INSERT INTO tareas (tipo_id, titulo, detalle, colaborador_id, item_id, creado_por, para_id, privada, vence, con_hora, prioridad) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$tipo['id'], $titulo_t, $obs, $col, $item, $yo, $para_id, $privada, $vence, $con_hora, ($_POST['prioridad'] ?? '') === 'alta' ? 'alta' : 'normal']);
        $id = (int)db()->lastInsertId();
        if ($inicia) db()->prepare('UPDATE tareas SET inicia = ? WHERE id = ?')->execute([$inicia, $id]);
        if ($con_id) db()->prepare('UPDATE tareas SET con_id = ? WHERE id = ?')->execute([$con_id, $id]);
        nota_tarea($id, 'Creó la tarea' . ($privada ? '' : ($para_id === null ? ' para todo el grupo' : ' para ' . $miembros[$para_id]['nombre'] . ($con_id ? ' y ' . $miembros[$con_id]['nombre'] : ''))));
        if (!$privada) avisar_tarea($id, 'nueva', array_diff(involucrados_tarea(tarea($id)), [$yo]));
        volver(null, 'ok', '#t' . $id);
    }

    if (!trabaja_tarea($t, $yo)) volver('Esa tarea no es tuya', 'error');

    if ($acc === 'hecha') {
        $valor = !empty($_POST['valor']) ? 1 : 0;
        if ((int)$t['hecha'] !== $valor) {
            db()->prepare('UPDATE tareas SET hecha = ?, hecha_por = ?, hecha_en = ?, actualizado = NOW() WHERE id = ?')
                ->execute([$valor, $valor ? $yo : null, $valor ? date('Y-m-d H:i:s') : null, $t['id']]);
            nota_tarea($t['id'], $valor ? 'La marcó como hecha' : 'La volvió a abrir');
            if (!$t['privada']) avisar_tarea($t['id'], $valor ? 'hecha' : 'reabierta', array_diff(involucrados_tarea($t), [$yo]));
        }
        volver($valor ? 'Hecha' : 'Reabierta', 'ok', '#t' . $t['id']);
    }

    if ($acc === 'nota') {
        $txt = trim($_POST['texto'] ?? '');
        if ($txt === '') volver('Escribe la nota', 'error');
        nota_tarea($t['id'], $txt, 'nota');
        db()->prepare('UPDATE tareas SET actualizado = NOW() WHERE id = ?')->execute([$t['id']]);
        volver('Nota agregada', 'ok', '#t' . $t['id']);
    }

    if ($acc === 'tomar') {
        // una tarea del grupo pasa a ser de quien la toma
        if ($t['para_id'] !== null || $t['privada'] || $t['hecha']) volver('Esa tarea ya tiene responsable', 'error');
        db()->prepare('UPDATE tareas SET para_id = ?, actualizado = NOW() WHERE id = ?')->execute([$yo, $t['id']]);
        nota_tarea($t['id'], 'Tomó la tarea del grupo: queda a su cargo');
        avisar_tarea($t['id'], 'tomada', array_diff([(int)$t['creado_por']], [$yo]));
        volver('La tarea quedó a tu cargo', 'ok', '#t' . $t['id']);
    }

    if ($acc === 'transferir') {
        if ($t['privada'] || $t['hecha']) volver('Esa tarea no se puede transferir', 'error');
        $a = $_POST['a'] ?? '';
        $nuevo = $a === 'grupo' ? null : (int)$a;
        if ($nuevo !== null && !isset($miembros[$nuevo])) volver('Escoge a quién se la pasas', 'error');
        if ($nuevo === ($t['para_id'] === null ? null : (int)$t['para_id'])) volver('Ya está a cargo de esa persona', 'error');
        $motivo = trim($_POST['motivo'] ?? '');
        if ($motivo === '') volver('Escribe el motivo y hasta dónde llegaste', 'error');
        $antes = $t['para_id'] === null ? 'todo el grupo' : $t['para'];
        db()->prepare('UPDATE tareas SET para_id = ?, aviso_vencida = NULL, actualizado = NOW() WHERE id = ?')->execute([$nuevo, $t['id']]);
        nota_tarea($t['id'], 'Transfirió la tarea de ' . $antes . ' a ' . ($nuevo === null ? 'todo el grupo' : $miembros[$nuevo]['nombre']) . ".\nMotivo: " . $motivo, 'transferencia');
        $t2 = tarea($t['id']);
        avisar_tarea($t['id'], 'transferida', array_diff(array_merge(involucrados_tarea($t2), [(int)$t['creado_por']]), [$yo]), $motivo);
        volver('Tarea transferida', 'ok', '#t' . $t['id']);
    }

    if ($acc === 'editar') {
        [$vence, $con_hora] = leer_vence();
        $inicia = leer_inicio($vence);
        $antes_vence = $t['vence'] ? vence_texto($t) . ' (' . fecha_corta($t['vence']) . ')' : 'sin fecha';
        $cambio_fecha = $vence !== $t['vence'] || (int)$con_hora !== (int)$t['con_hora'];
        if ($soy_creador) {
            [$tipo, $titulo_t, $obs, $col, $item] = leer_tipo_y_relacion();
            [$para_id, $privada] = leer_para($miembros, $yo);
            [$para_id, $privada, $con_id] = leer_con($miembros, $yo, $para_id, $privada);
            $nuevo = ['tipo_id' => $tipo['id'], 'titulo' => $titulo_t, 'detalle' => $obs, 'colaborador_id' => $col, 'item_id' => $item,
                'para_id' => $para_id, 'privada' => $privada, 'vence' => $vence, 'con_hora' => $con_hora, 'prioridad' => ($_POST['prioridad'] ?? '') === 'alta' ? 'alta' : 'normal'];
            if (tareas_con_companero()) $nuevo['con_id'] = $con_id;
        } else {
            // a quien se la pusieron (o el grupo) solo mueve la fecha de entrega
            $nuevo = ['vence' => $vence, 'con_hora' => $con_hora];
        }
        if (tareas_con_inicio()) $nuevo['inicia'] = $inicia;
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($nuevo)));
        db()->prepare("UPDATE tareas SET $sets" . ($cambio_fecha ? ', aviso_vencida = NULL' : '') . ', actualizado = NOW() WHERE id = ?')
            ->execute([...array_values($nuevo), $t['id']]);
        $t2 = tarea($t['id']);
        if ($cambio_fecha) nota_tarea($t['id'], 'Cambió la entrega de ' . $antes_vence . ' a ' . ($t2['vence'] ? vence_texto($t2) . ' (' . fecha_corta($t2['vence']) . ')' : 'sin fecha'));
        if (!$t2['privada'] && !$t2['hecha']) {
            $nuevos = array_diff(involucrados_tarea($t2), $t['privada'] ? [] : involucrados_tarea($t), [$yo]);
            if ($nuevos) avisar_tarea($t2['id'], 'nueva', $nuevos);
            if ($cambio_fecha) avisar_tarea($t2['id'], 'fecha', array_diff(involucrados_tarea($t2), $nuevos, [$yo]), $antes_vence);
        }
        volver('Tarea guardada', 'ok', '#t' . $t['id']);
    }

    if ($acc === 'recordar') {
        if ($t['privada'] || $t['hecha']) volver('No hay a quién recordarle', 'error');
        if ($t['ultimo_recordatorio'] && strtotime($t['ultimo_recordatorio']) > time() - 3600) volver('Ya se le recordó hace menos de una hora', 'error', '#t' . $t['id']);
        $a = array_diff($t['para_id'] === null ? involucrados_tarea($t) : array_filter([(int)$t['para_id'], (int)($t['con_id'] ?? 0)]), [$yo]);
        if (!$a) volver('La tarea es tuya: no hay a quién recordarle', 'error', '#t' . $t['id']);
        db()->prepare('UPDATE tareas SET ultimo_recordatorio = NOW() WHERE id = ?')->execute([$t['id']]);
        nota_tarea($t['id'], 'Mandó un recordatorio por correo');
        avisar_tarea($t['id'], 'recordar', $a);
        volver('Recordatorio enviado por correo', 'ok', '#t' . $t['id']);
    }

    if ($acc === 'borrar') {
        if (!$soy_creador) volver('Solo quien la creó la puede borrar', 'error');
        db()->prepare('DELETE FROM tareas_notas WHERE tarea_id = ?')->execute([$t['id']]);
        db()->prepare('DELETE FROM tareas WHERE id = ?')->execute([$t['id']]);
        volver('Tarea borrada');
    }
    volver();
}

// ---------- vista ----------
// lo primero que se ve al entrar: la linea de tiempo
$vistas = ['linea' => 'Línea de tiempo', 'mias' => 'Para mí', 'mande' => 'Las que mandé', 'equipo' => 'Todo el equipo', 'hechas' => 'Hechas', 'historial' => 'Historial', 'entregas' => 'Entregas de equipo', 'notas' => 'Mis notas'];
if (gestiona_usuarios()) $vistas['tipos'] = 'Lista de tareas';
$vista = isset($vistas[$_GET['vista'] ?? '']) ? $_GET['vista'] : 'linea';
$sql = sql_tareas();
$tareas = [];
if ($vista === 'mias') {
    $tareas = pendientes_de($yo);
} elseif ($vista === 'mande') {
    $st = db()->prepare("$sql WHERE t.creado_por = ? AND t.privada = 0 AND (t.para_id IS NULL OR t.para_id <> ?) AND (t.hecha = 0 OR t.hecha_en > NOW() - INTERVAL 7 DAY) ORDER BY t.hecha, t.vence IS NULL, t.vence, t.id");
    $st->execute([$yo, $yo]);
    $tareas = $st->fetchAll();
} elseif ($vista === 'equipo') {
    $tareas = db()->query("$sql WHERE t.privada = 0 AND t.hecha = 0 ORDER BY t.vence IS NULL, t.vence, t.id")->fetchAll();
} elseif ($vista === 'hechas') {
    $st = db()->prepare("$sql WHERE t.hecha = 1 AND t.hecha_en > NOW() - INTERVAL 30 DAY AND (t.privada = 0 OR t.creado_por = ?) ORDER BY t.hecha_en DESC");
    $st->execute([$yo]);
    $tareas = $st->fetchAll();
} elseif ($vista === 'historial') {
    // todas las tareas del equipo (hechas o no) por mes; las privadas solo las ve quien las creó
    $h_mes = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : date('Y-m');
    $h_quien = (int)($_GET['quien'] ?? 0);
    $h_estado = in_array($_GET['estado'] ?? '', ['pendientes', 'hechas'], true) ? $_GET['estado'] : '';
    $h_q = trim($_GET['q'] ?? '');
    $w = ["(t.privada = 0 OR t.creado_por = ?)", "t.creado >= ? AND t.creado < ? + INTERVAL 1 MONTH"];
    $p = [$yo, $h_mes . '-01', $h_mes . '-01'];
    if ($h_quien) { $w[] = '(t.creado_por = ? OR t.para_id = ? OR t.hecha_por = ?)'; array_push($p, $h_quien, $h_quien, $h_quien); }
    if ($h_estado === 'pendientes') $w[] = 't.hecha = 0';
    if ($h_estado === 'hechas') $w[] = 't.hecha = 1';
    if ($h_q !== '') { $w[] = '(t.titulo LIKE ? OR t.detalle LIKE ?)'; array_push($p, "%$h_q%", "%$h_q%"); }
    $st = db()->prepare("$sql WHERE " . implode(' AND ', $w) . " ORDER BY t.creado DESC, t.id DESC");
    $st->execute($p);
    $tareas = $st->fetchAll();
}

// linea de tiempo: abiertas + las cumplidas en el rango, de todo el equipo (las privadas solo las ve quien las creo)
if ($vista === 'linea') {
    $lt_dias = in_array((int)($_GET['dias'] ?? 14), [7, 14, 30, 60], true) ? (int)($_GET["dias"] ?? 14) : 14;
    $lt_quien = (int)($_GET['quien'] ?? 0);
    $lt_desde = strtotime(date('Y-m-d', strtotime('-' . ($lt_dias - 1) . ' days')));
    $lt_hasta = strtotime(date('Y-m-d', strtotime('+' . max(3, (int)round($lt_dias / 4)) . ' days')) . ' 23:59:59');
    $w = ['(t.privada = 0 OR t.creado_por = ?)', '(t.hecha = 0 OR t.hecha_en >= ?)'];
    $p = [$yo, date('Y-m-d H:i:s', $lt_desde)];
    if ($lt_quien) { $w[] = '(t.para_id = ?' . (tareas_con_companero() ? ' OR t.con_id = ?' : '') . ' OR t.hecha_por = ? OR (t.para_id IS NULL AND t.hecha = 0))'; $p[] = $lt_quien; if (tareas_con_companero()) $p[] = $lt_quien; $p[] = $lt_quien; }
    $st = db()->prepare("$sql WHERE " . implode(' AND ', $w) . ' ORDER BY t.creado');
    $st->execute($p);
    $lt_tareas = $st->fetchAll();
    // numeros: cuanto se tardan y cuantas a tiempo (de las cumplidas en el rango)
    $lt_stats = ['hechas' => 0, 'a_tiempo' => 0, 'con_fecha' => 0, 'seg' => 0, 'abiertas' => 0, 'vencidas' => 0];
    $lt_pers = [];
    foreach ($lt_tareas as $t) {
        $k = $t['hecha'] ? ($t['hecha_nombre'] ?: 'Sin nombre') : ($t['para_id'] === null ? 'Del grupo' : $t['para']);
        $lt_pers[$k] ??= ['hechas' => 0, 'a_tiempo' => 0, 'con_fecha' => 0, 'seg' => 0, 'abiertas' => 0, 'vencidas' => 0];
        foreach ([&$lt_stats, &$lt_pers[$k]] as &$s) {
            if ($t['hecha']) {
                $s['hechas']++;
                $s['seg'] += strtotime($t['hecha_en']) - strtotime($t['creado']);
                if ($t['vence']) { $s['con_fecha']++; if (strtotime($t['hecha_en']) <= vence_ts($t)) $s['a_tiempo']++; }
            } else {
                $s['abiertas']++;
                if (tarea_vencida($t)) $s['vencidas']++;
            }
        }
        unset($s);
    }
    ksort($lt_pers);
    // por persona: primero las abiertas (vencidas arriba), luego las cumplidas
    $lt_grupos = [];
    foreach ($lt_tareas as $t) $lt_grupos[$t['para_id'] === null ? ($t['hecha'] ? ($t['hecha_nombre'] ?: 'Del grupo') : 'Del grupo (sin tomar)') : $t['para']][] = $t;
    foreach ($lt_grupos as &$l) usort($l, fn($a, $b) => [$a['hecha'], !tarea_vencida($a), $a['creado']] <=> [$b['hecha'], !tarea_vencida($b), $b['creado']]);
    unset($l);
    ksort($lt_grupos);
}

$grupos = [];
foreach ($tareas as $t) {
    if ($vista === 'equipo') $g = $t['para_id'] === null ? 'Del grupo (sin tomar)' : $t['para'];
    elseif ($vista === 'hechas') $g = 'Hechas en los últimos 30 días';
    elseif ($vista === 'historial') {
        $dsem = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $dc = strtotime(date('Y-m-d', strtotime($t['creado'])));
        $g = ($dc === strtotime(date('Y-m-d')) ? 'Hoy · ' : ($dc === strtotime(date('Y-m-d', strtotime('-1 day'))) ? 'Ayer · ' : '')) . $dsem[(int)date('w', $dc)] . ' ' . date('d/m/Y', $dc);
    }
    elseif ($vista === 'mande' && $t['hecha']) $g = 'Cumplidas esta semana';
    elseif (!$t['vence']) $g = 'Sin fecha';
    elseif (tarea_vencida($t)) $g = 'Vencidas';
    elseif (date('Y-m-d', strtotime($t['vence'])) === date('Y-m-d')) $g = 'Hoy';
    elseif (date('Y-m-d', strtotime($t['vence'])) === date('Y-m-d', strtotime('+1 day'))) $g = 'Mañana';
    else $g = 'Próximas';
    $grupos[$g][] = $t;
}
if ($vista !== 'equipo' && $vista !== 'historial') {
    $prio = ['Vencidas' => 0, 'Hoy' => 1, 'Mañana' => 2, 'Próximas' => 3, 'Sin fecha' => 4];
    uksort($grupos, fn($a, $b) => ($prio[$a] ?? 9) <=> ($prio[$b] ?? 9));
}
$conteo = ['mias' => count($vista === 'mias' ? $tareas : pendientes_de($yo))];
$st = db()->prepare('SELECT COUNT(*) FROM tareas WHERE creado_por = ? AND privada = 0 AND hecha = 0 AND (para_id IS NULL OR para_id <> ?)');
$st->execute([$yo, $yo]);
$conteo['mande'] = (int)$st->fetchColumn();
$conteo['equipo'] = (int)db()->query('SELECT COUNT(*) FROM tareas WHERE privada = 0 AND hecha = 0')->fetchColumn();
$conteo['entregas'] = ent_abiertas_count();

$tipos = tipos_tarea();
$colabs = db()->query('SELECT id, nombre FROM colaboradores WHERE activo = 1 ORDER BY nombre')->fetchAll();
$equipos = db()->query("SELECT etiqueta, nombre, marca, modelo FROM items WHERE etiqueta IS NOT NULL AND etiqueta <> '' ORDER BY etiqueta LIMIT 3000")->fetchAll();

$abrir = function ($k) use ($yo) {
    if (empty($_GET[$k])) return null;
    $t = tarea($_GET[$k]);
    return $t && ve_tarea($t, $yo) && trabaja_tarea($t, $yo) ? $t : ($t && ve_tarea($t, $yo) && $k === 'ver' ? $t : null);
};
$editar = $abrir('editar');
$verla = $abrir('ver');

function opciones_con($sel, $miembros) {
    $h = '<option value="">y también… (opcional)</option>';
    foreach ($miembros as $id => $m) $h .= '<option value="' . $id . '"' . ((int)$sel === (int)$id ? ' selected' : '') . '>y ' . e($m['nombre']) . '</option>';
    return $h;
}
function opciones_para($sel_val, $miembros, $yo, $con_yo = true) {
    $h = ($con_yo ? '<option value="yo"' . ($sel_val === 'yo' ? ' selected' : '') . '>Solo yo (privada)</option>' : '')
        . '<option value="grupo"' . ($sel_val === 'grupo' ? ' selected' : '') . '>Todo el grupo</option><optgroup label="Asignar a">';
    foreach ($miembros as $id => $m) {
        if ($id === $yo) continue;
        $h .= '<option value="' . $id . '"' . ((string)$sel_val === (string)$id ? ' selected' : '') . '>' . e($m['nombre']) . '</option>';
    }
    return $h . '</optgroup>';
}
// sugerencias para escribir la tarea: primero lo que mas hacemos (ultimos 6 meses), despues la lista de tareas
function sugerencias_tareas($tipos) {
    $h = '<datalist id="lista-que">';
    foreach (lista_sugerencias($tipos) as $t) $h .= '<option value="' . e($t) . '">';
    return $h . '</datalist>';
}
function lista_sugerencias($tipos) {
    $v = [];
    $q = db()->query("SELECT CASE WHEN titulo LIKE 'Otra%' THEN SUBSTRING_INDEX(TRIM(detalle), '\n', 1) ELSE titulo END que, COUNT(*) n, MAX(creado) u
        FROM tareas WHERE creado >= NOW() - INTERVAL 180 DAY GROUP BY que ORDER BY n DESC, u DESC LIMIT 300");
    foreach ($q as $r) { $t = trim((string)$r['que']); if ($t !== '' && mb_strlen($t) <= 150) $v[mb_strtolower($t)] = $t; }
    foreach ($tipos as $lista) foreach ($lista as $tt) if (stripos($tt['nombre'], 'otra') !== 0) $v[mb_strtolower($tt['nombre'])] ??= $tt['nombre'];
    return $v;
}
function opciones_tipo($tipos, $sel) {
    $h = '<option value="">Escoge la tarea…</option>';
    foreach ($tipos as $cat => $lista) {
        $h .= '<optgroup label="' . e($cat) . '">';
        foreach ($lista as $tt) $h .= '<option value="' . $tt['id'] . '"' . ((int)$sel === (int)$tt['id'] ? ' selected' : '') . '>' . e($tt['nombre']) . '</option>';
        $h .= '</optgroup>';
    }
    return $h;
}
function campos_relacion($colabs, $col_sel = null, $item_val = '') {
    $h = '<div class="campo"><label>Persona (opcional)</label><select name="colaborador_id"><option value="">—</option>';
    foreach ($colabs as $c) $h .= '<option value="' . $c['id'] . '"' . ((int)$col_sel === (int)$c['id'] ? ' selected' : '') . '>' . e($c['nombre']) . '</option>';
    $h .= '</select></div><div class="campo"><label>Equipo (opcional)</label><input name="item" list="lista-equipos" value="' . e($item_val) . '" placeholder="Etiqueta, ej. AGR-0004"></div>';
    return $h;
}

$titulo = 'Tareas';
$menu = 'tareas';
require __DIR__ . '/inc/header.php';
?>
<?= sugerencias_tareas($tipos) ?>
<datalist id="lista-equipos"><?php foreach ($equipos as $q): ?><option value="<?= e($q['etiqueta']) ?>"><?= e(trim($q['nombre'] . ' ' . $q['marca'] . ' ' . $q['modelo'])) ?></option><?php endforeach; ?></datalist>

<div class="cabecera">
  <div><h1>Tareas del equipo</h1><small>Grupo de sistemas: <?= e(implode(', ', array_map(fn($m) => explode(' ', $m['nombre'])[0], $miembros))) ?></small></div>
</div>

<?php if ($vista !== 'notas' && $vista !== 'tipos' && $vista !== 'entregas' && $vista !== 'linea'): ?>
<form method="post" class="tarjeta tarea-nueva" autocomplete="off"><?= csrf_campo() ?><input type="hidden" name="accion" value="crear"><input type="hidden" name="vista" value="<?= e($vista) ?>">
  <div class="tn-fila">
    <input name="que" class="tn-tipo" list="lista-que" required maxlength="200" placeholder="¿Qué hay que hacer? Escribe y escoge una sugerencia, o deja lo que escribiste">
    <select name="para" title="Para quién"><?= opciones_para('yo', $miembros, $yo) ?></select>
    <?php if (tareas_con_companero()): ?><select name="con" title="Si es de dos personas: el segundo encargado (puedes ser tú)" style="flex:0 1 190px"><?= opciones_con(0, $miembros) ?></select><?php endif; ?>
    <label class="tn-alta" title="Prioridad alta"><input type="checkbox" name="prioridad" value="alta"> Alta</label>
    <button class="btn btn-primario">Agregar</button>
  </div>
  <div class="tn-fila" style="margin-top:8px;align-items:center">
    <?php if (tareas_con_inicio()): ?><label class="tn-alta" style="cursor:default">Desde <small>(opcional)</small> <input type="date" name="desde" title="Si es de varios días: día en que empieza" style="width:auto"></label><?php endif; ?>
    <label class="tn-alta" style="cursor:default">Entrega <input type="date" name="fecha" title="Fecha de entrega" value="<?= date('Y-m-d') ?>" style="width:auto"></label>
    <label class="tn-alta" style="cursor:default">Hora de entrega <small>(opcional)</small> <input type="time" name="hora" style="width:auto"></label>
  </div>
  <div class="tn-fila" style="margin-top:8px">
    <input name="detalle" class="tn-obs" maxlength="4000" placeholder="Observación (opcional): qué pasa, a quién, dónde…">
    <select name="colaborador_id" title="Persona relacionada (opcional)"><option value="">Persona (opcional)</option><?php foreach ($colabs as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['nombre']) ?></option><?php endforeach; ?></select>
    <input name="item" list="lista-equipos" placeholder="Equipo (opcional)" title="Equipo relacionado (opcional)" style="flex:0 1 170px">
  </div>
</form>
<?php endif; ?>

<div class="pestanas-herr" style="margin:16px 0 12px">
  <?php foreach ($vistas as $k => $n): ?><a href="?vista=<?= $k ?>" class="<?= $vista === $k ? 'activa' : '' ?>"><?= $n ?><?= !empty($conteo[$k]) ? '<small>' . $conteo[$k] . '</small>' : '' ?></a><?php endforeach; ?>
</div>

<?php if ($vista === 'notas'):
  $st = db()->prepare('SELECT * FROM notas_personales WHERE usuario_id = ? ORDER BY fijada DESC, actualizado DESC, id DESC');
  $st->execute([$yo]);
  $notas = $st->fetchAll(); ?>
  <p class="tenue" style="margin-top:-4px">🔒 Tu bloc de notas. Solo lo ves tú: nadie más, ni los administradores, lo ve desde la plataforma. Se guarda solo mientras escribes.</p>
  <div class="stickies">
    <form method="post" class="sticky sticky-nueva"><?= csrf_campo() ?><input type="hidden" name="accion" value="np_nueva"><input type="hidden" name="vista" value="notas">
      <button>+ Nota nueva</button></form>
    <?php foreach ($notas as $n): ?>
    <div class="sticky sticky-<?= e($n['color']) ?><?= $n['fijada'] ? ' fijada' : '' ?>" id="n<?= $n['id'] ?>" data-nota="<?= $n['id'] ?>"<?= !empty($n['ancho']) ? ' style="width:' . (int)$n['ancho'] . 'px;height:' . (int)$n['alto'] . 'px"' : '' ?>>
      <form method="post" class="sticky-texto" data-autoguardar><?= csrf_campo() ?><input type="hidden" name="accion" value="np_guardar"><input type="hidden" name="id" value="<?= $n['id'] ?>"><input type="hidden" name="vista" value="notas">
        <textarea name="texto" placeholder="Escribe aquí…" maxlength="20000"><?= e($n['texto']) ?></textarea>
        <noscript><button class="btn btn-sm">Guardar</button></noscript></form>
      <div class="sticky-pie">
        <span class="sticky-estado"><?= $n['actualizado'] ? hace_texto($n['actualizado']) : '' ?></span>
        <?php foreach (['amarillo', 'verde', 'azul', 'rosa', 'gris'] as $c): ?>
          <form method="post"><?= csrf_campo() ?><input type="hidden" name="accion" value="np_color"><input type="hidden" name="id" value="<?= $n['id'] ?>"><input type="hidden" name="vista" value="notas"><input type="hidden" name="color" value="<?= $c ?>"><button class="punto punto-<?= $c ?>" title="<?= ucfirst($c) ?>"></button></form>
        <?php endforeach; ?>
        <form method="post"><?= csrf_campo() ?><input type="hidden" name="accion" value="np_fijar"><input type="hidden" name="id" value="<?= $n['id'] ?>"><input type="hidden" name="vista" value="notas"><button class="sticky-btn" title="<?= $n['fijada'] ? 'Desfijar' : 'Fijar arriba' ?>"><?= $n['fijada'] ? '📌' : '📍' ?></button></form>
        <form method="post" onsubmit="return confirm('¿Borrar esta nota?')"><?= csrf_campo() ?><input type="hidden" name="accion" value="np_borrar"><input type="hidden" name="id" value="<?= $n['id'] ?>"><input type="hidden" name="vista" value="notas"><button class="sticky-btn" title="Borrar">🗑</button></form>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

<?php elseif ($vista === 'entregas'): require __DIR__ . '/inc/tareas_entregas_vista.php'; ?>

<?php elseif ($vista === 'linea'): $prom = fn($s) => $s["hechas"] ? lapso_texto($s['seg'] / $s['hechas']) : '—'; $pa = fn($s) => $s['con_fecha'] ? round($s['a_tiempo'] * 100 / $s['con_fecha']) . '%' : '—'; ?>
  <form method="get" class="filtros" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
    <input type="hidden" name="vista" value="linea">
    <select name="dias" onchange="this.form.submit()"><?php foreach ([7 => 'Última semana', 14 => 'Últimas 2 semanas', 30 => 'Último mes', 60 => 'Últimos 2 meses'] as $k => $n): ?><option value="<?= $k ?>" <?= $lt_dias === $k ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select>
    <select name="quien" onchange="this.form.submit()"><option value="0">Todo el equipo</option><?php foreach ($miembros as $mid => $mm): ?><option value="<?= (int)$mid ?>" <?= $lt_quien === (int)$mid ? 'selected' : '' ?>><?= e($mm['nombre']) ?></option><?php endforeach; ?></select>
    <button type="button" class="btn btn-primario" data-tarea-rapida style="margin-left:auto">+ Nueva tarea</button>
  </form>
  <?php try { require_once __DIR__ . '/inc/tareas_avisos.php'; $av_log = ajuste_tareas('tareas_cron_log'); } catch (Throwable $e) { $av_log = null; } ?>
  <form method="post" class="tenue" style="display:flex;gap:10px;align-items:center;font-size:12px;margin:-4px 0 12px"><?= csrf_campo() ?><input type="hidden" name="accion" value="correr_avisos">
    <span>📧 Avisos por correo: <?= $av_log ? 'última revisión ' . e($av_log) : 'todavía no se han revisado' ?></span>
    <button class="btn btn-sm btn-borde">Revisar ahora</button>
  </form>
  <div class="tarjeta">
    <h2>Cómo van las tareas</h2>
    <?php if (!$lt_tareas): ?><div class="vacio">No hay tareas en este rango.</div><?php endif; ?>
    <?php $primera = true; foreach ($lt_grupos as $g => $lista): ?>
      <div class="lt-grupo"><?= e($g) ?> <span class="tenue">· <?= count($lista) ?></span></div>
      <?= linea_tiempo_html($lista, $lt_desde, $lt_hasta, false, 'linea') ?>
    <?php endforeach; ?>
    <?= $lt_tareas ? linea_tiempo_leyenda() : '' ?>
    <p class="tenue" style="font-size:12px;margin:10px 0 0">Pasa el mouse por una barra para ver cuándo se creó, cuándo era la entrega y cuándo se hizo. Clic en el nombre para abrir la tarea.</p>
  </div>

  <div class="kpis" style="margin-bottom:14px">
    <div class="kpi"><small>Abiertas</small><b><?= $lt_stats['abiertas'] ?></b></div>
    <div class="kpi" <?= $lt_stats['vencidas'] ? 'style="border-color:#ff5f56"' : '' ?>><small>Vencidas sin hacer</small><b <?= $lt_stats['vencidas'] ? 'style="color:#ff5f56"' : '' ?>><?= $lt_stats['vencidas'] ?></b></div>
    <div class="kpi"><small>Cumplidas en el rango</small><b><?= $lt_stats['hechas'] ?></b></div>
    <div class="kpi"><small>Cumplidas a tiempo</small><b><?= $pa($lt_stats) ?></b></div>
    <div class="kpi"><small>Se tardan en promedio</small><b style="font-size:22px"><?= $prom($lt_stats) ?></b></div>
  </div>
  <?php if (count($lt_pers) > 1): ?>
  <div class="tarjeta"><h2>Por persona</h2>
    <table class="tabla"><thead><tr><th>Quién</th><th>Abiertas</th><th>Vencidas</th><th>Cumplidas</th><th>A tiempo</th><th>Promedio</th></tr></thead><tbody>
    <?php foreach ($lt_pers as $n => $s): ?><tr><td><?= e($n) ?></td><td><?= $s['abiertas'] ?></td><td <?= $s['vencidas'] ? 'style="color:#ff5f56;font-weight:bold"' : '' ?>><?= $s['vencidas'] ?></td><td><?= $s['hechas'] ?></td><td><?= $pa($s) ?></td><td><?= $prom($s) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>

<?php elseif ($vista === 'tipos'): $todos = tipos_tarea(false); ?>
  <p class="tenue" style="margin-top:-4px">La lista que aparece al crear una tarea. Solo la pueden cambiar quienes administran usuarios. Si desactivas una, deja de salir en la lista, pero las tareas que ya la usan no cambian.</p>
  <form method="post" class="tarjeta" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><?= csrf_campo() ?><input type="hidden" name="accion" value="tipo_guardar"><input type="hidden" name="vista" value="tipos">
    <input name="categoria" list="lista-cats" placeholder="Categoría (escoge o escribe una nueva)" required style="flex:1 1 220px">
    <datalist id="lista-cats"><?php foreach (array_keys($todos) as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
    <input name="nombre" placeholder="Nombre de la tarea" required maxlength="150" style="flex:2 1 280px">
    <button class="btn btn-primario">+ Agregar a la lista</button>
  </form>
  <?php foreach ($todos as $cat => $lista): ?>
  <div class="tareas-grupo"><h2><?= e($cat) ?> <span class="tenue">· <?= count($lista) ?></span></h2>
    <div class="tarjeta tareas-lista">
    <?php foreach ($lista as $tt): ?>
      <form method="post" class="tarea tipo-fila<?= $tt['activo'] ? '' : ' inactivo' ?>"><?= csrf_campo() ?><input type="hidden" name="accion" value="tipo_guardar"><input type="hidden" name="vista" value="tipos"><input type="hidden" name="id" value="<?= $tt['id'] ?>">
        <input name="nombre" value="<?= e($tt['nombre']) ?>" required maxlength="150" style="flex:2">
        <input name="categoria" value="<?= e($tt['categoria']) ?>" list="lista-cats" required style="flex:1">
        <label class="tn-alta"><input type="checkbox" name="activo" value="1"<?= $tt['activo'] ? ' checked' : '' ?>> Activa</label>
        <button class="btn btn-borde btn-sm">Guardar</button>
      </form>
    <?php endforeach; ?>
    </div></div>
  <?php endforeach; ?>

<?php else: ?>
  <?php if ($vista === 'historial'):
    $meses_h = [];
    for ($d = new DateTime(date('Y-m-01')), $i = 0; $i < 18; $i++, $d->modify('-1 month')) $meses_h[] = $d->format('Y-m');
    $nm = ['01' => 'enero', '02' => 'febrero', '03' => 'marzo', '04' => 'abril', '05' => 'mayo', '06' => 'junio', '07' => 'julio', '08' => 'agosto', '09' => 'septiembre', '10' => 'octubre', '11' => 'noviembre', '12' => 'diciembre'];
    $hechas_n = count(array_filter($tareas, fn($x) => $x['hecha'])); ?>
  <form method="get" class="filtros" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
    <input type="hidden" name="vista" value="historial">
    <select name="mes" onchange="this.form.submit()"><?php foreach ($meses_h as $m): ?><option value="<?= $m ?>" <?= $m === $h_mes ? 'selected' : '' ?>><?= ucfirst($nm[substr($m, 5, 2)]) . ' ' . substr($m, 0, 4) ?></option><?php endforeach; ?></select>
    <select name="quien" onchange="this.form.submit()"><option value="0">Todos</option><?php foreach ($miembros as $mid => $mm): ?><option value="<?= (int)$mid ?>" <?= $h_quien === (int)$mid ? 'selected' : '' ?>><?= e($mm['nombre']) ?></option><?php endforeach; ?></select>
    <select name="estado" onchange="this.form.submit()"><option value="">Hechas y pendientes</option><option value="pendientes" <?= $h_estado === 'pendientes' ? 'selected' : '' ?>>Solo pendientes</option><option value="hechas" <?= $h_estado === 'hechas' ? 'selected' : '' ?>>Solo hechas</option></select>
    <input name="q" value="<?= e($h_q) ?>" placeholder="Buscar en la tarea o la observación" style="flex:1;min-width:200px">
    <button class="btn btn-borde">Buscar</button>
  </form>
  <p class="tenue" style="margin:0 0 10px;font-size:13px"><?= count($tareas) ?> tarea<?= count($tareas) === 1 ? '' : 's' ?> creadas en <?= $nm[substr($h_mes, 5, 2)] ?> · <?= $hechas_n ?> hecha<?= $hechas_n === 1 ? '' : 's' ?> · <?= count($tareas) - $hechas_n ?> pendiente<?= count($tareas) - $hechas_n === 1 ? '' : 's' ?></p>
  <?php endif; ?>
  <?php if (!$tareas): ?><div class="tarjeta vacio" style="text-align:center;padding:30px"><?= $vista === 'mias' ? 'No tienes nada pendiente. 🎉' : 'No hay tareas aquí.' ?></div><?php endif; ?>
  <?php foreach ($grupos as $g => $lista): ?>
  <div class="tareas-grupo">
    <h2 class="<?= $g === 'Vencidas' ? 'rojo' : '' ?>"><?= e($g) ?> <span class="tenue">· <?= count($lista) ?></span></h2>
    <div class="tarjeta tareas-lista">
    <?php foreach ($lista as $t):
      $tipo = tipo_tarea($t);
      $venc = tarea_vencida($t);
      $trabaja = trabaja_tarea($t, $yo); ?>
      <div class="tarea<?= $t['hecha'] ? ' hecha' : '' ?><?= $venc ? ' vencida' : '' ?>" id="t<?= $t['id'] ?>">
        <form method="post" class="tarea-check"><?= csrf_campo() ?><input type="hidden" name="accion" value="hecha"><input type="hidden" name="id" value="<?= $t['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>">
          <input type="hidden" name="valor" value="<?= $t['hecha'] ? 0 : 1 ?>">
          <button class="check" <?= $trabaja ? '' : 'disabled' ?> title="<?= $t['hecha'] ? 'Reabrir' : 'Marcar como hecha' ?>" aria-label="<?= $t['hecha'] ? 'Reabrir' : 'Marcar como hecha' ?>"></button>
        </form>
        <a class="tarea-cuerpo" href="?vista=<?= $vista ?>&amp;ver=<?= $t['id'] ?>">
          <div class="tarea-titulo"><?= e($t['titulo']) ?><?= $t['prioridad'] === 'alta' ? ' <span class="chip chip-danado">Alta</span>' : '' ?></div>
          <?php if ($t['detalle']): ?><div class="tarea-detalle"><?= nl2br(e(mb_strimwidth($t['detalle'], 0, 220, '…'))) ?></div><?php endif; ?>
          <div class="tarea-meta">
            <?php if ($t['categoria'] && stripos((string)$t['tipo_nombre'], 'otra') !== 0): ?><span class="tm"><?= e($t['categoria']) ?></span><?php endif; ?>
            <?php if ($tipo === 'propia'): ?><span class="tm">Solo yo</span>
            <?php elseif ($tipo === 'grupal'): ?><span class="tm tm-grupo">Del grupo · sin tomar</span>
            <?php elseif (!empty($t['con_id'])): ?><span class="tm tm-para">Para <?= e($t['para']) ?></span>
            <?php elseif ((int)$t['creado_por'] === $yo && (int)$t['para_id'] !== $yo): ?><span class="tm tm-para">Para <?= e($t['para']) ?></span>
            <?php elseif ((int)$t['para_id'] === $yo && (int)$t['creado_por'] !== $yo): ?><span class="tm tm-de">De <?= e($t['creador']) ?></span>
            <?php elseif ((int)$t['para_id'] === $yo): ?><span class="tm tm-de">A mi cargo</span>
            <?php else: ?><span class="tm"><?= e(explode(' ', $t['creador'])[0]) ?> → <?= e($t['para']) ?></span><?php endif; ?>
            <?php if ($t['colaborador']): ?><span class="tm">👤 <?= e($t['colaborador']) ?></span><?php endif; ?>
            <?php if ($t['item_etiqueta']): ?><span class="tm mono">🖥 <?= e($t['item_etiqueta']) ?></span><?php endif; ?>
            <?php if ($t['vence']): ?><span class="tm <?= $venc ? 'tm-vencida' : '' ?>">🕒 <?= e(vence_texto($t)) ?><?= $venc ? ' · vencida' : '' ?></span><?php endif; ?>
            <?php if ($t['notas']): ?><span class="tm">💬 <?= $t['notas'] ?> nota<?= $t['notas'] > 1 ? 's' : '' ?></span><?php endif; ?>
            <?php if ($t['hecha']): ?><span class="tm tm-hecha">✔ <?= e(explode(' ', (string)$t['hecha_nombre'])[0]) ?> · <?= hace_texto($t['hecha_en']) ?></span><?php endif; ?>
          </div>
        </a>
        <div class="tarea-acc">
          <?php if (!$t['hecha'] && $tipo === 'grupal'): ?>
            <form method="post"><?= csrf_campo() ?><input type="hidden" name="accion" value="tomar"><input type="hidden" name="id" value="<?= $t['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><button class="btn btn-borde btn-sm" title="Queda a tu cargo">🙋 La tomo</button></form>
          <?php endif; ?>
          <?php if (!$t['hecha'] && $tipo === 'asignada' && (int)$t['creado_por'] === $yo && (int)$t['para_id'] !== $yo): ?>
            <form method="post"><?= csrf_campo() ?><input type="hidden" name="accion" value="recordar"><input type="hidden" name="id" value="<?= $t['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><button class="btn btn-borde btn-sm" title="Mandarle un correo recordándole">🔔 Recordar</button></form>
          <?php endif; ?>
          <a class="btn btn-borde btn-sm" href="?vista=<?= $vista ?>&amp;ver=<?= $t['id'] ?>">Abrir</a>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <p class="tenue" style="font-size:12px;margin-top:22px">Llegan correos cuando te ponen o te transfieren una tarea, cuando alguien toma una del grupo, cuando se cumple, cuando cambian la fecha de entrega y cuando se vence sin cumplirse. Además: resumen a las 9 am, alerta a las 2 pm y, mientras haya vencidas, un aviso urgente cada hora de 9 am a 5 pm hasta que se cumplan. Siempre con copia al equipo de sistemas. Las de “Solo yo” solo mandan el resumen y el aviso de vencida.</p>
<?php endif; ?>

<?php if ($verla): $trabaja = trabaja_tarea($verla, $yo); $notas_c = notas_tarea($verla['id']); $venc = tarea_vencida($verla); ?>
<div class="modal-fondo" data-cerrar="tareas.php?vista=<?= e($vista) ?>#t<?= $verla['id'] ?>">
<div class="tarjeta modal-caja caso" role="dialog" aria-modal="true">
  <a class="modal-x" href="tareas.php?vista=<?= e($vista) ?>#t<?= $verla['id'] ?>" aria-label="Cerrar">×</a>
  <div class="tenue mono" style="font-size:12px"><?= e($verla['categoria'] ?? 'Tarea') ?> · #<?= $verla['id'] ?></div>
  <h2 style="text-transform:none;font-size:18px;margin:2px 0 6px;<?= $verla['hecha'] ? 'text-decoration:line-through;color:var(--tenue)' : '' ?>"><?= e($verla['titulo']) ?><?= $verla['prioridad'] === 'alta' ? ' <span class="chip chip-danado">Alta</span>' : '' ?></h2>
  <div class="tarea-meta" style="margin-bottom:10px">
    <span class="tm">De <?= e($verla['creador']) ?></span>
    <span class="tm <?= $verla['para_id'] === null ? 'tm-grupo' : 'tm-para' ?>"><?= $verla['privada'] ? 'Solo para ' . e($verla['creador']) : ($verla['para_id'] === null ? 'Del grupo · sin tomar' : 'A cargo de ' . e($verla['para'])) ?></span>
    <?php if ($verla['vence']): ?><span class="tm <?= $venc ? 'tm-vencida' : '' ?>">🕒 <?= e(vence_texto($verla)) ?> · <?= fecha_corta($verla['vence']) ?><?= $venc ? ' · vencida' : '' ?></span><?php endif; ?>
    <?php if ($verla['colaborador']): ?><span class="tm">👤 <?= e($verla['colaborador']) ?></span><?php endif; ?>
    <?php if ($verla['item_etiqueta']): ?><a class="tm mono" href="item.php?id=<?= (int)$verla['item_id'] ?>">🖥 <?= e($verla['item_etiqueta'] . ' · ' . $verla['item_nombre']) ?></a><?php endif; ?>
    <?php if ($verla['hecha']): ?><span class="tm tm-hecha">✔ Hecha por <?= e($verla['hecha_nombre']) ?> · <?= fecha_hora($verla['hecha_en']) ?></span><?php endif; ?>
  </div>
  <?php if ($verla['detalle']): ?><div class="caso-obs"><b>Observación:</b> <?= nl2br(e($verla['detalle'])) ?></div><?php endif; ?>

  <h3 class="caso-sub">Notas del caso</h3>
  <div class="caso-notas">
    <?php foreach ($notas_c as $n): ?>
      <div class="caso-nota caso-<?= e($n['tipo']) ?>">
        <div class="caso-quien"><b><?= e($n['nombre'] ?? 'Sistema') ?></b> <span class="tenue"><?= fecha_hora($n['creado']) ?></span></div>
        <div><?= nl2br(e($n['texto'])) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if ($trabaja): ?>
  <form method="post" class="caso-form"><?= csrf_campo() ?><input type="hidden" name="accion" value="nota"><input type="hidden" name="id" value="<?= $verla['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><input type="hidden" name="desde" value="ver">
    <textarea name="texto" rows="2" required placeholder="¿Qué hiciste? ¿Hasta dónde llegaste? ¿Qué falta? Así quien la tome sabe por dónde seguir…"></textarea>
    <button class="btn btn-primario btn-sm">Agregar nota</button>
  </form>

  <?php if (!$verla['hecha'] && !$verla['privada']): ?>
  <details class="caso-transferir"<?= !empty($_GET['transferir']) ? ' open' : '' ?>>
    <summary>🔁 Transferir a otro compañero</summary>
    <form method="post"><?= csrf_campo() ?><input type="hidden" name="accion" value="transferir"><input type="hidden" name="id" value="<?= $verla['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><input type="hidden" name="desde" value="ver">
      <div class="rejilla">
        <div class="campo"><label>Pasársela a</label><select name="a" required><option value="">Escoge…</option><?= opciones_para('', $miembros, $verla['para_id'] === null ? 0 : (int)$verla['para_id'], false) ?></select></div>
        <div class="campo" style="grid-column:1/-1"><label>Motivo y hasta dónde llegaste</label><textarea name="motivo" rows="2" required placeholder="Ej.: me salió una urgencia en bodega; ya formateé el PC, falta instalar Traverse y la impresora"></textarea></div>
      </div>
      <button class="btn btn-primario btn-sm">Transferir y avisar por correo</button>
    </form>
  </details>
  <?php endif; ?>
  <?php endif; ?>

  <div style="margin:16px 0 0;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <?php if ($trabaja): ?>
      <form method="post" style="margin:0"><?= csrf_campo() ?><input type="hidden" name="accion" value="hecha"><input type="hidden" name="id" value="<?= $verla['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><input type="hidden" name="desde" value="ver"><input type="hidden" name="valor" value="<?= $verla['hecha'] ? 0 : 1 ?>">
        <button class="btn <?= $verla['hecha'] ? 'btn-borde' : 'btn-primario' ?>"><?= $verla['hecha'] ? '↩ Reabrir' : '✔ Marcar como hecha' ?></button></form>
      <?php if (!$verla['hecha'] && $verla['para_id'] === null && !$verla['privada']): ?>
        <form method="post" style="margin:0"><?= csrf_campo() ?><input type="hidden" name="accion" value="tomar"><input type="hidden" name="id" value="<?= $verla['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><input type="hidden" name="desde" value="ver"><button class="btn btn-borde">🙋 La tomo yo</button></form>
      <?php endif; ?>
      <a class="btn btn-borde" href="?vista=<?= e($vista) ?>&amp;editar=<?= $verla['id'] ?>"><?= (int)$verla['creado_por'] === $yo ? 'Editar' : 'Cambiar fecha' ?></a>
    <?php endif; ?>
  </div>
</div>
</div>
<?php endif; ?>

<?php if ($editar): $es_mia = (int)$editar['creado_por'] === $yo; $pv = $editar['privada'] ? 'yo' : ($editar['para_id'] === null ? 'grupo' : (string)$editar['para_id']); ?>
<div class="modal-fondo" data-cerrar="tareas.php?vista=<?= e($vista) ?>&amp;ver=<?= $editar['id'] ?>">
<form method="post" class="tarjeta modal-caja" role="dialog" aria-modal="true"><?= csrf_campo() ?><input type="hidden" name="accion" value="editar"><input type="hidden" name="id" value="<?= $editar['id'] ?>"><input type="hidden" name="vista" value="<?= e($vista) ?>"><input type="hidden" name="desde" value="ver">
  <a class="modal-x" href="tareas.php?vista=<?= e($vista) ?>&amp;ver=<?= $editar['id'] ?>" aria-label="Cerrar">×</a>
  <h2><?= $es_mia ? 'Editar tarea' : 'Cambiar fecha de entrega' ?></h2>
  <?php if (!$es_mia): ?><p style="margin-top:-6px"><b><?= e($editar['titulo']) ?></b><br><span class="tenue">La puso <?= e($editar['creador']) ?>. Si cambias la fecha, le llega un correo.</span></p><?php endif; ?>
  <div class="rejilla">
    <?php if ($es_mia): ?>
    <div class="campo" style="grid-column:1/-1"><label>Tarea</label><input name="que" list="lista-que" required maxlength="200" value="<?= e($editar['titulo']) ?>"></div>
    <div class="campo" style="grid-column:1/-1"><label>Observación</label><textarea name="detalle" rows="3"><?= e($editar['detalle']) ?></textarea></div>
    <?= campos_relacion($colabs, $editar['colaborador_id'], $editar['item_etiqueta'] ?? '') ?>
    <div class="campo"><label>Para</label><select name="para"><?= opciones_para($pv, $miembros, $yo) ?></select></div>
    <?php if (tareas_con_companero()): ?><div class="campo"><label>Y también (opcional)</label><select name="con"><?= opciones_con($editar['con_id'] ?? 0, $miembros) ?></select></div><?php endif; ?>
    <div class="campo"><label>Prioridad</label><select name="prioridad"><option value="normal">Normal</option><option value="alta"<?= $editar['prioridad'] === 'alta' ? ' selected' : '' ?>>Alta</option></select></div>
    <?php endif; ?>
    <?php if (tareas_con_inicio()): ?><div class="campo"><label>Desde (opcional, si es de varios días)</label><input type="date" name="desde" value="<?= e($editar['inicia'] ?? '') ?>"></div><?php endif; ?>
    <div class="campo"><label>Fecha de entrega</label><input type="date" name="fecha" value="<?= $editar['vence'] ? date('Y-m-d', strtotime($editar['vence'])) : '' ?>"></div>
    <div class="campo"><label>Hora de entrega (opcional)</label><input type="time" name="hora" value="<?= $editar['vence'] && $editar['con_hora'] ? date('H:i', strtotime($editar['vence'])) : '' ?>"></div>
  </div>
  <p style="margin-bottom:0;display:flex;gap:8px;flex-wrap:wrap"><button class="btn btn-primario">Guardar</button> <a class="btn btn-borde" href="tareas.php?vista=<?= e($vista) ?>&amp;ver=<?= $editar['id'] ?>">Cancelar</a>
  <?php if ($es_mia): ?><button class="btn btn-borde" style="margin-left:auto;color:var(--rojo)" name="accion" value="borrar" formnovalidate onclick="return confirm('¿Borrar esta tarea y sus notas?')">Borrar</button><?php endif; ?></p>
</form>
</div>
<?php endif; ?>
<?php require __DIR__ . '/inc/footer.php';
