<?php
require __DIR__ . '/config.php';
requiere_modulo('items');

$id = (int)($_GET['id'] ?? 0);
$item = null;
if ($id) {
    $st = db()->prepare('SELECT i.*, cat.nombre categoria, cat.mant_meses cat_mant_meses, s.nombre sede, c.nombre responsable, c.id resp_id, pr.nombre prestado_nombre
        FROM items i LEFT JOIN categorias cat ON cat.id = i.categoria_id
        LEFT JOIN sedes s ON s.id = i.sede_id LEFT JOIN colaboradores c ON c.id = i.colaborador_id LEFT JOIN colaboradores pr ON pr.id = i.prestado_a WHERE i.id = ?');
    $st->execute([$id]);
    $item = $st->fetch();
    if (!$item) { http_response_code(404); exit('No existe'); }
}
$editar = !$item || isset($_GET['editar']);
// a donde volver despues de guardar (solo paginas propias)
$volver = $_REQUEST['volver'] ?? '';
if (!preg_match('#^[a-z_]+\.php(\?[A-Za-z0-9_=&%.+\-]*)?$#', $volver)) $volver = '';
if ($editar && !es_admin()) $editar = false;
if (!$item && !es_admin()) { http_response_code(403); exit; }

$error = '';
// cambia el responsable sin acta; devuelve [ok, mensaje]
// datos de red que son de la persona (IP, extension, nombre en red): si cambia de PC se los traemos del anterior
function red_anterior($item) {
    if (empty($item['colaborador_id']) || !in_array(mb_strtolower((string)$item['categoria']), ['computador', 'portatil'], true)) return null;
    $st = db()->prepare("SELECT i.id, i.etiqueta, i.ip, i.extension, i.hostname, i.estado FROM items i JOIN categorias c ON c.id = i.categoria_id
        WHERE i.id <> ? AND LOWER(c.nombre) IN ('computador', 'portatil') AND (i.colaborador_id = ? OR i.ultimo_dueno = ?)
        ORDER BY i.colaborador_id = ? DESC, i.actualizado DESC LIMIT 5");
    $st->execute([$item['id'], $item['colaborador_id'], (string)$item['responsable'], $item['colaborador_id']]);
    $ult_ip = db()->prepare("SELECT antes FROM cambios WHERE tabla = 'items' AND ref_id = ? AND campo = 'ip' AND COALESCE(antes, '') <> '' ORDER BY id DESC LIMIT 1");
    foreach ($st as $o) {
        if (trim((string)$o['ip']) === '') { $ult_ip->execute([$o['id']]); $o['ip'] = (string)$ult_ip->fetchColumn(); $o['ip_vieja'] = true; }
        $campos = [];
        foreach (['ip' => 'IP', 'extension' => 'Extensión', 'hostname' => 'Nombre en red'] as $k => $t)
            if (trim((string)$o[$k]) !== '' && trim((string)$item[$k]) === '') $campos[$k] = [$t, trim((string)$o[$k])];
        if ($campos) return ['de' => $o, 'campos' => $campos];
    }
    return null;
}

function cambiar_responsable($item, $nuevo, $motivo, $fecha) {
    $id = (int)$item['id'];
    $antes_id = (int)($item['colaborador_id'] ?? 0);
    $nombre = function ($cid) { if (!$cid) return 'Sistemas'; $s = db()->prepare('SELECT nombre FROM colaboradores WHERE id = ?'); $s->execute([$cid]); return $s->fetchColumn() ?: null; };
    if (!in_array($item['estado'], ['asignado', 'instalado', 'disponible', 'mantenimiento', 'danado', 'extraviado'], true)) return [false, 'Con el equipo ' . estados_item()[$item['estado']] . ' no se cambia el responsable aquí'];
    if ($motivo === '') return [false, 'Escribe el motivo del cambio'];
    if ($nuevo === $antes_id) return [false, 'Ese ya es el responsable'];
    if ($nuevo && !$nombre($nuevo)) return [false, 'Colaborador no válido'];
    $de = $nombre($antes_id) ?: '¿?';
    $a = $nombre($nuevo);
    if ($antes_id) guardar_ultimo_dueno($id);
    // si estaba por ubicar (extraviado) y aparecio, queda asignado a quien lo tiene o disponible en sistemas
    $estado = $nuevo ? (in_array($item['estado'], ['disponible', 'instalado', 'extraviado'], true) ? 'asignado' : $item['estado']) : (in_array($item['estado'], ['asignado', 'instalado', 'extraviado'], true) ? 'disponible' : $item['estado']);
    db()->prepare("UPDATE items SET colaborador_id = ?, estado = ?, ubicacion = IF(? = 'disponible', 'Sistemas', ubicacion), prestado_a = NULL, actualizado = NOW() WHERE id = ?")->execute([$nuevo ?: null, $estado, $estado, $id]);
    if (!$nuevo) quitar_ip_si_libre($id);
    if (col_conectado()) db()->prepare("UPDATE items SET colaborador_id = ?, estado = ? WHERE conectado_a = ? AND estado IN ('asignado', 'instalado')")->execute([$nuevo ?: null, $nuevo ? 'asignado' : 'instalado', $id]);
    db()->prepare('INSERT INTO movimientos (item_id, tipo, colaborador_id, usuario_id, detalle, fecha) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, 'cambio_dueno', $nuevo ?: null, usuario()['id'], 'Cambio de responsable: de ' . $de . ' a ' . $a . ' — ' . $motivo, $fecha . ' ' . date('H:i:s')]);
    auditar('items', $id, ['responsable' => $de, 'estado' => $item['estado']], ['responsable' => $a, 'estado' => $estado], $motivo);
    return [true, 'Responsable cambiado: ahora lo tiene ' . $a];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && es_admin()) {
    verificar_csrf();
    $accion = $_POST['accion'] ?? 'guardar';

    if ($accion === 'estado' && $item) {
        // mantenimiento baja o volver a disponible sin acta
        $nuevo = $_POST['estado'] ?? '';
        // asignado a mano solo cuando no tiene persona: queda asignado a su ubicacion; a una persona va por acta
        $ok_asig = $nuevo === 'asignado' && empty($item['colaborador_id']);
        if (isset(estados_item()[$nuevo]) && $nuevo !== 'prestado' && ($nuevo !== 'asignado' || $ok_asig)) {
            $nota = trim($_POST['nota'] ?? '');
            if (in_array($nuevo, ['disponible', 'danado', 'baja', 'extraviado'], true)) guardar_ultimo_dueno($id);
            db()->prepare('UPDATE items SET estado = ?, colaborador_id = IF(? IN (\'baja\', \'extraviado\', \'cedido\', \'disponible\'), NULL, colaborador_id),
                ubicacion = IF(? = \'disponible\', \'Sistemas\', ubicacion), prestado_a = NULL, actualizado = NOW() WHERE id = ?')
                ->execute([$nuevo, $nuevo, $nuevo, $id]);
            auditar('items', $id, ['estado' => $item['estado']], ['estado' => $nuevo], $nota ?: null);
            quitar_ip_si_libre($id);
            registrar_movimiento($id, $nuevo, 'Cambio a ' . estados_item()[$nuevo] . ($nota ? ': ' . $nota : ''));
            flash('Estado actualizado');
        }
        ir('item.php?id=' . $id);
    }

    // cambiar el responsable a mano (sin acta): queda en la hoja de vida, en quien lo ha tenido y en ver cambios
    if ($accion === 'propietario' && $item) {
        $fecha = preg_match('#^\d{4}-\d{2}-\d{2}$#', $_POST['fecha'] ?? '') && $_POST['fecha'] <= date('Y-m-d') ? $_POST['fecha'] : date('Y-m-d');
        [$ok, $msg] = cambiar_responsable($item, (int)($_POST['colaborador_id'] ?? 0), trim($_POST['motivo'] ?? ''), $fecha);
        flash($msg, $ok ? 'ok' : 'error');
        ir('item.php?id=' . $id);
    }

    // separar un combo (teclado + mouse...) en items sueltos, para entregar o prestar solo una parte
    if ($accion === 'separar' && $item) {
        $partes = array_values(array_filter(array_map('trim', preg_split('#\r?\n#', (string)($_POST['partes'] ?? ''))), fn($x) => $x !== ''));
        if (count($partes) < 2 || count($partes) > 6) { flash('Escribe entre 2 y 6 partes, una por línea', 'error'); ir('item.php?id=' . $id); }
        if ($item['estado'] !== 'disponible') { flash('Solo se separa lo que está disponible en sistemas', 'error'); ir('item.php?id=' . $id); }
        $pdo = db();
        $pdo->beginTransaction();
        $chk = $pdo->prepare('SELECT 1 FROM items WHERE etiqueta = ?');
        $ins = $pdo->prepare("INSERT INTO items (etiqueta, nombre, categoria_id, marca, modelo, cantidad, estado, sede_id, ubicacion, condicion, notas, creado)
            VALUES (?, ?, ?, ?, NULL, 1, 'disponible', ?, ?, ?, ?, NOW())");
        $nuevas = [];
        foreach ($partes as $k => $parte) {
            $suf = strtoupper(mb_substr(preg_replace('#[^A-Za-z]#', '', iconv('UTF-8', 'ASCII//TRANSLIT', $parte)) ?: 'P', 0, 1));
            $et = $item['etiqueta'] . '-' . $suf;
            $n = 2;
            while (in_array($et, $nuevas, true) || ($chk->execute([$et]) && $chk->fetchColumn())) $et = $item['etiqueta'] . '-' . $suf . $n++;
            $ins->execute([$et, mb_substr($parte, 0, 150), $item['categoria_id'], $item['marca'], $item['sede_id'], $item['ubicacion'], $item['condicion'] ?? null,
                'Parte del combo ' . $item['etiqueta'] . ' (' . $item['nombre'] . ')']);
            $nid = (int)$pdo->lastInsertId();
            registrar_movimiento($nid, 'creado', 'Separado del combo ' . $item['etiqueta']);
            aviso_inventario($nid, null, 'Separado del combo ' . $item['etiqueta']);
            $nuevas[] = $et;
        }
        // el combo deja de existir: si ya tiene historia (actas) queda de baja como registro, si no se borra
        $st = $pdo->prepare('SELECT COUNT(*) FROM acta_items WHERE item_id = ?');
        $st->execute([$id]);
        if ($st->fetchColumn()) {
            $pdo->prepare("UPDATE items SET estado = 'baja', notas = CONCAT(COALESCE(notas, ''), '\nSeparado en ', ?), actualizado = NOW() WHERE id = ?")->execute([implode(', ', $nuevas), $id]);
            registrar_movimiento($id, 'baja', 'Separado en ' . implode(', ', $nuevas));
        } else {
            $pdo->prepare('DELETE FROM movimientos WHERE item_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM items WHERE id = ?')->execute([$id]);
        }
        auditar('items', $id, ['nombre' => $item['nombre']], ['nombre' => null], 'Combo ' . $item['etiqueta'] . ' separado en ' . implode(', ', $nuevas));
        $pdo->commit();
        flash('Separado en ' . implode(', ', $nuevas) . '. Cada parte se entrega o presta por aparte.');
        ir('items.php?q=' . urlencode($item['etiqueta']));
    }

    if ($accion === 'accesorio' && $item && col_conectado()) {
        [$ok, $msg] = conectar_accesorio($item, $_POST['acc_id'] ?? '', $_POST['acc_nuevo'] ?? '', $_POST['acc_categoria'] ?? 0);
        flash($msg, $ok ? 'ok' : 'error');
        ir('item.php?id=' . $id);
    }

    if ($accion === 'accesorio_quitar' && $item && col_conectado()) {
        $st = db()->prepare('SELECT * FROM items WHERE id = ? AND conectado_a = ?');
        $st->execute([(int)($_POST['acc'] ?? 0), $id]);
        if ($a = $st->fetch()) {
            db()->prepare("UPDATE items SET conectado_a = NULL, colaborador_id = NULL, estado = 'disponible', ubicacion = 'Sistemas', actualizado = NOW() WHERE id = ?")->execute([$a['id']]);
            $motivo = trim($_POST['motivo'] ?? '');
            registrar_movimiento($a['id'], 'desconectado', 'Se quitó de ' . $item['etiqueta'] . ', vuelve a sistemas' . ($motivo ? ': ' . $motivo : ''));
            registrar_movimiento($id, 'accesorio', 'Se le quitó ' . $a['etiqueta'] . ' · ' . $a['nombre'] . ($motivo ? ': ' . $motivo : ''));
            auditar('items', (int)$a['id'], ['conectado a' => $item['etiqueta']], ['conectado a' => null], $motivo ?: 'Accesorio quitado');
            flash($a['etiqueta'] . ' se quitó y quedó disponible en sistemas');
        }
        ir('item.php?id=' . $id);
    }

    if ($accion === 'traer_red' && $item) {
        $r = red_anterior($item);
        if (!$r || (int)$r['de']['id'] !== (int)($_POST['desde'] ?? 0)) { flash('No hay datos de red para traer', 'error'); ir('item.php?id=' . $id); }
        $poner = array_intersect_key(array_map(fn($c) => $c[1], $r['campos']), array_flip((array)($_POST['campos'] ?? [])));
        if (!$poner) { flash('Marca qué datos traer', 'error'); ir('item.php?id=' . $id); }
        $o = $r['de'];
        $antes_o = array_intersect_key($o, $poner);
        $set = implode(', ', array_map(fn($k) => "$k = NULL", array_keys($poner)));
        db()->prepare("UPDATE items SET $set WHERE id = ?")->execute([$o['id']]);                  // el viejo los suelta
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($poner)));
        db()->prepare("UPDATE items SET $set, actualizado = NOW() WHERE id = ?")->execute([...array_values($poner), $id]);
        auditar('items', (int)$o['id'], $antes_o, array_fill_keys(array_keys($poner), null), 'Se pasaron a ' . $item['etiqueta'] . ' (mismo usuario)');
        auditar('items', $id, array_intersect_key($item, $poner), $poner, 'Traídos de ' . $o['etiqueta'] . ' (equipo anterior de ' . $item['responsable'] . ')');
        flash('Listo: ' . implode(', ', array_map(fn($k) => $r['campos'][$k][0], array_keys($poner))) . ' pasados de ' . $o['etiqueta']);
        ir('item.php?id=' . $id);
    }

    if ($accion === 'nota' && $item) {
        $nota = trim($_POST['nota'] ?? '');
        if ($nota !== '') registrar_movimiento($id, 'nota', $nota);
        ir('item.php?id=' . $id);
    }

    $d = [];
    foreach (['nombre', 'marca', 'modelo', 'serial', 'especificaciones', 'notas', 'condicion', 'fecha_compra', 'valor', 'categoria_id', 'sede_id',
        'ubicacion', 'ip', 'mac', 'hostname', 'extension', 'consumible', 'mant_meses', 'formato', 'proximo_mant', 'orden'] as $k) {
        $v = trim($_POST[$k] ?? '');
        $d[$k] = $v === '' ? null : $v;
    }
    // procesador, ram y disco (solo PC) quedan como lineas al inicio de las especificaciones
    if (isset($_POST['sp_proc'])) {
        $lin = [];
        foreach (['sp_proc' => 'Procesador', 'sp_ram' => 'RAM', 'sp_disco' => 'Disco'] as $k => $t) { $v = trim($_POST[$k] ?? ''); if ($v !== '') $lin[] = "$t: $v"; }
        if ($d['especificaciones'] !== null) $lin[] = $d['especificaciones'];
        $d['especificaciones'] = $lin ? implode("\n", $lin) : null;
    }
    $d['cantidad'] = max(1, (int)($_POST['cantidad'] ?? 1));
    // de quien era antes (opcional): lo que llega de un gerente, de otra sede o de un equipo desarmado
    if (isset($_POST['ultimo_dueno'])) { $v = trim(preg_replace('/\s+/', ' ', $_POST['ultimo_dueno'])); $d['ultimo_dueno'] = $v === '' ? null : mb_substr($v, 0, 150); }
    // "hace de servidor" (si ya se corrio 72_hace_de_servidor.sql)
    if (isset($_POST['es_servidor_form']) && col_es_servidor()) $d['es_servidor'] = empty($_POST['es_servidor']) ? 0 : 1;
    $etiqueta = strtoupper(trim($_POST['etiqueta'] ?? ''));
    if ($d['ip'] !== null && !filter_var($d['ip'], FILTER_VALIDATE_IP)) $error = 'La IP no es valida';
    // libre = apagado en sistemas, sin ip
    // estado escogido en el formulario (nuevo o editar). Asignado sin persona = asignado a su ubicacion (instalado)
    $est_editables = ['disponible', 'asignado', 'mantenimiento', 'danado', 'extraviado'];
    $est_antes = $item['estado'] ?? 'disponible';
    $est_form = $_POST['estado_form'] ?? '';
    if (in_array($est_form, $est_editables, true) && (!$item || in_array($est_antes, array_merge($est_editables, ['instalado']), true))) {
        $con_persona = !empty($item['colaborador_id']) || (ctype_digit((string)($_POST['colaborador_id'] ?? '')) && (int)$_POST['colaborador_id'] > 0) || ($_POST['colaborador_id'] ?? '') === 'nuevo';
        if ($est_form === 'asignado' && !$con_persona) $est_form = 'instalado';
        if ($est_form !== $est_antes && !($est_form === 'asignado' && $est_antes === 'instalado')) $d['estado'] = $est_form;
    }
    $est_final = $d['estado'] ?? $est_antes;
    if ($d['ip'] !== null && $est_final === 'disponible') $error = 'Un equipo Disponible (libre, apagado) no puede tener IP. Cambia el estado a "Asignado" o quita la IP.';
    if ($d['mac'] !== null) $d['mac'] = strtoupper(str_replace('-', ':', $d['mac']));
    // el pin solo se cambia si escriben uno nuevo
    $pin_nuevo = trim($_POST['pin'] ?? '');
    if ($pin_nuevo !== '') {
        try { $d['clave_cifrada'] = cifrar($pin_nuevo); } catch (Throwable $ex) { $error = 'No se pudo guardar el PIN: falta APP_KEY en el .env'; }
    }
    if (!empty($_POST['pin_borrar'])) $d['clave_cifrada'] = null;
    if ($d['valor'] !== null) $d['valor'] = str_replace(['.', ','], ['', '.'], $d['valor']);

    if (!$d['nombre'] && !$error) $error = 'El nombre es obligatorio';
    if (!$error && $etiqueta === '') $etiqueta = siguiente_etiqueta($d['categoria_id']);
    if (!$error) {
        $st = db()->prepare('SELECT id FROM items WHERE etiqueta = ? AND id <> ?');
        $st->execute([$etiqueta, $id]);
        if ($st->fetch()) $error = 'La etiqueta ' . $etiqueta . ' ya existe';
    }
    if (!$error && $d['ip']) {
        $st = db()->prepare("SELECT etiqueta FROM items WHERE ip = ? AND id <> ? AND estado <> 'baja'");
        $st->execute([$d['ip'], $id]);
        if ($otro = $st->fetchColumn()) flash('Ojo la IP ' . $d['ip'] . ' tambien la tiene ' . $otro, 'info');
    }
    if (!$error && $d['serial']) {
        $st = db()->prepare('SELECT etiqueta FROM items WHERE serial = ? AND id <> ?');
        $st->execute([$d['serial'], $id]);
        if ($otro = $st->fetchColumn()) flash('Ojo el serial tambien esta en ' . $otro, 'info');
    }
    if (!$error) {
        $cols = array_keys($d);
        if ($item) {
            $set = implode(', ', array_map(fn($c) => "$c = ?", $cols));
            db()->prepare("UPDATE items SET etiqueta = ?, $set, actualizado = NOW() WHERE id = ?")
                ->execute(array_merge([$etiqueta], array_values($d), [$id]));
            auditar('items', $id, $item, array_merge(['etiqueta' => $etiqueta], $d));
            if (isset($d['estado'])) {
                if (in_array($d['estado'], ['disponible', 'danado', 'extraviado'], true)) guardar_ultimo_dueno($id);
                if ($d['estado'] === 'extraviado') db()->prepare('UPDATE items SET colaborador_id = NULL WHERE id = ?')->execute([$id]);
                if ($d['estado'] === 'disponible') { db()->prepare("UPDATE items SET colaborador_id = NULL, prestado_a = NULL, ubicacion = 'Sistemas' WHERE id = ?")->execute([$id]); quitar_ip_si_libre($id); }
                registrar_movimiento($id, $d['estado'] === 'instalado' ? 'asignado' : $d['estado'], 'Cambio a ' . ($d['estado'] === 'instalado' ? 'Asignado (a su ubicación)' : estados_item()[$d['estado']]) . ' al editar');
                $item['estado'] = $d['estado'];
            }
            // responsable cambiado desde la edicion
            $conectar_despues = col_conectado() && ($_POST['acc_id'] ?? '') !== '';
            // colaborador nuevo escrito en el campo: se crea (o se reactiva si ya existia con ese nombre)
            if (($_POST['colaborador_id'] ?? '') === 'nuevo' && ($nn = trim(preg_replace('/\s+/', ' ', $_POST['nuevo_colaborador'] ?? ''))) !== '' && mb_strlen($nn) <= 120) {
                $st = db()->prepare('SELECT id, activo FROM colaboradores WHERE LOWER(nombre) = LOWER(?) ORDER BY activo DESC LIMIT 1');
                $st->execute([$nn]);
                if ($ya = $st->fetch()) {
                    if (!(int)$ya['activo']) { db()->prepare('UPDATE colaboradores SET activo = 1 WHERE id = ?')->execute([$ya['id']]); auditar('colaboradores', (int)$ya['id'], null, null, 'Reactivado al asignarle ' . $etiqueta); }
                    $_POST['colaborador_id'] = (string)$ya['id'];
                } else {
                    db()->prepare('INSERT INTO colaboradores (nombre, activo) VALUES (?, 1)')->execute([$nn]);
                    $_POST['colaborador_id'] = (string)db()->lastInsertId();
                    auditar('colaboradores', (int)$_POST['colaborador_id'], null, null, 'Creado al asignarle ' . $etiqueta);
                }
            }
            if (isset($_POST['colaborador_id']) && ctype_digit((string)$_POST['colaborador_id']) && (int)$_POST['colaborador_id'] !== (int)($item['colaborador_id'] ?? 0)) {
                [$ok, $msg] = cambiar_responsable($item, (int)$_POST['colaborador_id'], trim($_POST['motivo_resp'] ?? '') ?: 'Cambiado al editar el equipo', date('Y-m-d'));
                flash($ok ? 'Guardado. ' . $msg : 'Guardado, pero el responsable no cambió: ' . $msg, $ok ? 'ok' : 'error');
            }
            if ($conectar_despues) {
                $st = db()->prepare('SELECT * FROM items WHERE id = ?');
                $st->execute([$id]);
                [$ok, $msg] = conectar_accesorio($st->fetch(), $_POST['acc_id'], $_POST['acc_nuevo'] ?? '', $_POST['acc_categoria'] ?? 0);
                flash(($ok ? 'Guardado. ' : 'Guardado, pero el accesorio no: ') . $msg, $ok ? 'ok' : 'error');
            }
        } else {
            $ph = implode(',', array_fill(0, count($cols) + 1, '?'));
            db()->prepare('INSERT INTO items (etiqueta, ' . implode(',', $cols) . ") VALUES ($ph)")
                ->execute(array_merge([$etiqueta], array_values($d)));
            $id = (int)db()->lastInsertId();
            registrar_movimiento($id, 'alta', 'Item creado' . (!empty($d['ultimo_dueno']) ? ' · antes era de ' . $d['ultimo_dueno'] : ''));
            auditar('items', $id, null, null, 'Equipo creado');
            if (col_conectado() && ($_POST['acc_id'] ?? '') !== '') {
                $st = db()->prepare('SELECT * FROM items WHERE id = ?');
                $st->execute([$id]);
                [$ok, $msg] = conectar_accesorio($st->fetch(), $_POST['acc_id'], $_POST['acc_nuevo'] ?? '', $_POST['acc_categoria'] ?? 0);
                flash($ok ? 'Guardado. ' . $msg : 'Guardado, pero el accesorio no: ' . $msg, $ok ? 'ok' : 'error');
            }
        }
        if (!flash_pendiente()) flash('Guardado');
        ir($volver ?: 'item.php?id=' . $id);
    }
    $item = array_merge($item ?? [], $d, ['etiqueta' => $etiqueta]);
}

function col_conectado() {
    static $hay = null;
    if ($hay === null) { try { db()->query('SELECT conectado_a FROM items LIMIT 1'); $hay = true; } catch (Throwable $e) { $hay = false; } }
    return $hay;
}

// conecta un accesorio (uno que ya esta en el inventario, o uno nuevo que se crea aqui) a su equipo
function conectar_accesorio(array $padre, $acc, $nombre_nuevo, $cat_nueva) {
    $pid = (int)$padre['id'];
    if ($acc === 'nuevo') {
        $nombre_nuevo = trim(preg_replace('/\s+/', ' ', (string)$nombre_nuevo));
        if ($nombre_nuevo === '' || mb_strlen($nombre_nuevo) > 150) return [false, 'Escribe el nombre del accesorio'];
        $cat = (int)$cat_nueva ?: null;
        $etq = siguiente_etiqueta($cat);
        db()->prepare("INSERT INTO items (etiqueta, nombre, categoria_id, cantidad, estado, creado) VALUES (?, ?, ?, 1, 'disponible', NOW())")->execute([$etq, $nombre_nuevo, $cat]);
        $acc = (int)db()->lastInsertId();
        registrar_movimiento($acc, 'alta', 'Item creado como accesorio de ' . $padre['etiqueta']);
        auditar('items', $acc, null, null, 'Creado como accesorio de ' . $padre['etiqueta']);
    }
    $acc = (int)$acc;
    $st = db()->prepare('SELECT * FROM items WHERE id = ?');
    $st->execute([$acc]);
    $a = $st->fetch();
    if (!$a || $acc === $pid) return [false, 'Accesorio no válido'];
    if (!in_array($a['estado'], ['disponible', 'asignado', 'instalado'], true)) return [false, $a['etiqueta'] . ' está ' . (estados_item()[$a['estado']] ?? $a['estado']) . ': no se puede conectar'];
    if (!empty($a['conectado_a']) && (int)$a['conectado_a'] !== $pid) return [false, $a['etiqueta'] . ' ya está conectado a otro equipo: primero quítalo de allá'];
    $quedan = null;
    if ((int)$a['cantidad'] > 1) {
        // hay varios iguales en un solo item: se descuenta 1 y la unidad que sale queda como item propio
        db()->prepare('UPDATE items SET cantidad = cantidad - 1, actualizado = NOW() WHERE id = ?')->execute([$acc]);
        $quedan = (int)$a['cantidad'] - 1;
        registrar_movimiento($acc, 'salida', 'Salió 1 para ' . $padre['etiqueta'] . ' · quedan ' . $quedan);
        auditar('items', $acc, ['cantidad' => $a['cantidad']], ['cantidad' => $quedan], 'Salió 1 como accesorio de ' . $padre['etiqueta']);
        $etq = siguiente_etiqueta($a['categoria_id']);
        db()->prepare("INSERT INTO items (etiqueta, nombre, marca, modelo, categoria_id, cantidad, estado, sede_id, condicion, especificaciones, creado) VALUES (?, ?, ?, ?, ?, 1, 'disponible', ?, ?, ?, NOW())")
            ->execute([$etq, $a['nombre'], $a['marca'], $a['modelo'], $a['categoria_id'], $a['sede_id'], $a['condicion'], $a['especificaciones']]);
        $acc = (int)db()->lastInsertId();
        registrar_movimiento($acc, 'alta', 'Sale de ' . $a['etiqueta'] . ' (había ' . (int)$a['cantidad'] . ')');
        $st->execute([$acc]);
        $a = $st->fetch();
    }
    // el accesorio va con su equipo: misma persona, mismo sitio
    $estado = !empty($padre['colaborador_id']) ? 'asignado' : 'instalado';
    db()->prepare('UPDATE items SET conectado_a = ?, colaborador_id = ?, estado = ?, ubicacion = ?, prestado_a = NULL, actualizado = NOW() WHERE id = ?')
        ->execute([$pid, $padre['colaborador_id'] ?: null, $estado, 'Conectado a ' . $padre['etiqueta'], $acc]);
    registrar_movimiento($acc, 'conectado', 'Conectado a ' . $padre['etiqueta'] . ' · ' . $padre['nombre']);
    registrar_movimiento($pid, 'accesorio', 'Se le conectó ' . $a['etiqueta'] . ' · ' . $a['nombre']);
    auditar('items', $acc, ['conectado a' => null], ['conectado a' => $padre['etiqueta']], 'Accesorio');
    return [true, $a['etiqueta'] . ' (' . $a['nombre'] . ') quedó conectado a ' . $padre['etiqueta'] . ($quedan !== null ? '. En el inventario quedan ' . $quedan : '')];
}

// campo para escoger el accesorio: uno disponible del inventario, o escribir uno nuevo y darle "+ Agregar"
function campo_accesorio($excluir) {
    $st = db()->prepare("SELECT i.id, i.etiqueta, i.nombre, i.cantidad, cat.nombre categoria FROM items i LEFT JOIN categorias cat ON cat.id = i.categoria_id
        WHERE i.estado = 'disponible' AND i.conectado_a IS NULL AND i.id <> ? AND COALESCE(cat.nombre, '') NOT IN ('Computador', 'Portatil', 'Servidor', 'Servidor virtual', 'Impresora', 'Access point')
        ORDER BY i.nombre LIMIT 500");
    $st->execute([(int)$excluir]);
    $h = '<div class="campo"><label>Accesorio conectado' . ($excluir ? '' : ' (opcional)') . '</label><select name="acc_id" data-buscar data-crear="acc_nuevo" data-placeholder="Escribe: adaptador, multipuerto, cargador...">'
        . '<option value="">Escoge uno disponible o escribe uno nuevo…</option>';
    foreach ($st as $a) $h .= '<option value="' . (int)$a['id'] . '">' . e($a['nombre']) . ' · ' . e($a['etiqueta']) . ($a['categoria'] ? ' (' . e($a['categoria']) . ')' : '') . ((int)$a['cantidad'] > 1 ? ' · hay ' . (int)$a['cantidad'] : '') . '</option>';
    $h .= '</select><small>Adaptador de red, multipuerto, cargador… Si no está en el inventario, escribe el nombre y dale "+ Agregar": se crea y queda conectado</small></div>';
    $cats = db()->query('SELECT id, nombre FROM categorias ORDER BY nombre')->fetchAll();
    $per = 0;
    foreach ($cats as $c) if (in_array(mb_strtolower($c['nombre']), ['periferico', 'periférico'], true)) $per = (int)$c['id'];
    $h .= '<div class="campo"><label>Categoría (si es nuevo)</label><select name="acc_categoria">';
    foreach ($cats as $c) $h .= '<option value="' . (int)$c['id'] . '"' . ((int)$c['id'] === $per ? ' selected' : '') . '>' . e($c['nombre']) . '</option>';
    return $h . '</select></div>';
}

function col_es_servidor() {
    static $hay = null;
    if ($hay === null) { try { db()->query('SELECT es_servidor FROM items LIMIT 1'); $hay = true; } catch (Throwable $e) { $hay = false; } }
    return $hay;
}

function flash_pendiente() { return !empty($_SESSION['flash']); }

// volver a la lista de donde venia (por ejemplo solo los de Red); si no hay, a los de su categoria
$lista = $_SESSION['lista_items'] ?? '';
if (!preg_match('#^items\.php(\?[A-Za-z0-9_=&%.+\-]*)?$#', $lista)) $lista = '';
$cat_lista = $lista && preg_match('#[?&]cat=(\d+)#', $lista, $m) ? (int)$m[1] : 0;
$cat_item = (int)($item['categoria_id'] ?? ($_GET['cat'] ?? 0));
if ($lista === 'items.php?') $lista = 'items.php';
if (!$lista || ($cat_lista && $cat_item && $cat_lista !== $cat_item && !preg_match('#[?&]q=#', $lista))) {
    $lista = $cat_item ? 'items.php?cat=' . $cat_item : 'items.php';
    $cat_lista = $cat_item;
}
$texto_lista = 'Inventario';
if ($cat_lista) {
    foreach (categorias(false) as $c) {
        if ((int)$c['id'] === $cat_lista) $texto_lista = 'Inventario · ' . $c['nombre'];
    }
} elseif (preg_match('#[?&](q|estado|sede|colab)=#', $lista)) {
    $texto_lista = 'Volver a la lista';
}

$titulo = $item ? ($item['etiqueta'] ?? 'Item') : 'Nuevo item';
$menu = 'items';
require __DIR__ . '/inc/header.php';
?>
<div class="cabecera">
  <div><a href="<?= e($lista) ?>" class="tenue">&larr; <?= e($texto_lista) ?></a>
    <h1><?= $item && !empty($item['id']) ? e($item['etiqueta']) . ' · ' . e($item['nombre']) : 'Nuevo item' ?></h1></div>
  <?php if (!$editar && es_admin()): ?>
  <div class="acciones">
    <?= boton_cambios([$id => cambios_de('items', $id)], [$id => $item['etiqueta']]) ?>
    <?php if ($item['estado'] === 'asignado' && $item['resp_id']): ?>
      <a class="btn btn-borde" href="acta_nueva.php?tipo=devolucion&colab=<?= $item['resp_id'] ?>&items=<?= $id ?>">Recibir devolucion</a>
    <?php elseif ($item['estado'] === 'disponible'): ?>
      <a class="btn btn-primario" href="acta_nueva.php?tipo=entrega&items=<?= $id ?>">Entregar</a>
    <?php endif; ?>
    <a class="btn btn-borde" href="item.php?id=<?= $id ?>&editar=1">Editar datos</a>
  </div>
  <?php endif; ?>
</div>
<?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($editar): ?>
<form method="post" class="tarjeta">
  <?= csrf_campo() ?><?php if ($volver): ?><input type="hidden" name="volver" value="<?= e($volver) ?>"><?php endif; ?>
  <?php $ver_red = trim(($item['ip'] ?? '') . ($item['mac'] ?? '') . ($item['hostname'] ?? '') . ($item['extension'] ?? '') . ($_POST['ip'] ?? '')) !== '' || !empty($item['es_servidor']); ?>
  <h3 class="paso"><span>1</span> Qué es</h3>
  <div class="rejilla">
    <div class="campo"><label>Categoria</label><select name="categoria_id"><?= opciones(categorias(), $item['categoria_id'] ?? (int)($_GET['cat'] ?? 0) ?: '', 'nombre', 'Sin categoria') ?></select></div>
    <div class="campo"><label>Nombre *</label><input name="nombre" required value="<?= e($item['nombre'] ?? ($_GET['nombre'] ?? '')) ?>" placeholder="Portatil contabilidad"></div>
    <div class="campo"><label>Marca</label><input name="marca" value="<?= e($item['marca'] ?? '') ?>"></div>
    <div class="campo"><label>Modelo</label><input name="modelo" value="<?= e($item['modelo'] ?? '') ?>"></div>
    <div class="campo"><label>Serial</label><input name="serial" value="<?= e($item['serial'] ?? '') ?>"></div>
    <div class="campo" data-solo-pc><label>Tipo de PC</label><select name="formato">
      <?php // un equipo de la categoria Portatil sale como Portátil aunque no se haya escogido
        $fmt = $item['formato'] ?? '';
        if ($fmt === '' && !empty($item['categoria_id'])) { $cn = db()->prepare('SELECT nombre FROM categorias WHERE id = ?'); $cn->execute([$item['categoria_id']]); if (mb_strtolower((string)$cn->fetchColumn()) === 'portatil') $fmt = 'portatil'; }
        foreach (formatos_pc() as $k => $v): ?><option value="<?= $k ?>" <?= $fmt === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
    <?php // separa "Procesador: / RAM: / Disco:" del resto del texto
      $sp = ['Procesador' => '', 'RAM' => '', 'Disco' => '']; $sp_resto = [];
      foreach (preg_split('/\r?\n/', (string)($item['especificaciones'] ?? '')) as $l) {
          if (preg_match('/^\s*(Procesador|RAM|Disco)\s*:\s*(.*)$/iu', $l, $m)) { foreach ($sp as $k => $_) if (strcasecmp($k, $m[1]) === 0) $sp[$k] = trim($m[2]); }
          elseif (trim($l) !== '') $sp_resto[] = $l;
      } ?>
    <div class="campo" data-solo-pc><label>Procesador</label><input name="sp_proc" value="<?= e($sp['Procesador']) ?>" placeholder="Ej. Core i5 12va"></div>
    <div class="campo" data-solo-pc><label>RAM</label><input name="sp_ram" list="sp_rams" value="<?= e($sp['RAM']) ?>" placeholder="Ej. 16 GB"><datalist id="sp_rams"><option value="8 GB"><option value="16 GB"><option value="32 GB"></datalist></div>
    <div class="campo" data-solo-pc><label>Disco</label><input name="sp_disco" list="sp_discos" value="<?= e($sp['Disco']) ?>" placeholder="Ej. SSD 512 GB"><datalist id="sp_discos"><option value="SSD 256 GB"><option value="SSD 512 GB"><option value="SSD 1 TB"></datalist></div>
    <div class="campo"><label>Condición física (opcional)</label><input name="condicion" list="condiciones" maxlength="120" value="<?= e($item['condicion'] ?? '') ?>" placeholder="Ej. Mal estado · sin disco"><datalist id="condiciones"><option value="Nuevo"><option value="Usado"><option value="Mal estado"><option value="Regular"><option value="Mal estado · sin disco"><option value="Pantalla rota"><option value="Batería dañada"></datalist></div>
    <div class="campo ancho"><label>Otras especificaciones (opcional)</label><textarea name="especificaciones" rows="2" placeholder="Pantalla, IMEI, talla, lo que sirva para reconocerlo…"><?= e(implode("\n", $sp_resto)) ?></textarea></div>
  </div>
  <h3 class="paso"><span>2</span> Dónde está y quién lo tiene</h3>
  <div class="rejilla">
    <?php $est_ahora = $item['estado'] ?? 'disponible';
    if (!$id || in_array($est_ahora, ['asignado', 'instalado', 'disponible', 'mantenimiento', 'danado', 'extraviado'], true)): ?>
    <div class="campo"><label>Estado</label><select name="estado_form">
      <?php foreach (['disponible' => 'Disponible (libre, en sistemas)', 'asignado' => 'Asignado (en uso)', 'mantenimiento' => 'Mantenimiento', 'danado' => 'Dañado', 'extraviado' => 'Extraviado'] as $k => $v): ?>
        <option value="<?= $k ?>" <?= ($est_ahora === $k || ($k === 'asignado' && $est_ahora === 'instalado')) ? 'selected' : '' ?>><?= $v ?></option>
      <?php endforeach; ?></select><small>Asignado = alguien o un área lo está usando</small></div>
    <?php endif; ?>
    <?php if ($id && in_array($item['estado'] ?? '', ['asignado', 'instalado', 'disponible', 'mantenimiento', 'danado', 'extraviado'], true)):
      $gente_r = db()->query('SELECT id, nombre, area FROM colaboradores WHERE activo = 1 ORDER BY nombre')->fetchAll(); ?>
    <div class="campo"><label>Responsable (quién lo tiene)</label><select name="colaborador_id" data-buscar data-crear="nuevo_colaborador" data-resp="<?= (int)($item['colaborador_id'] ?? 0) ?>">
      <option value="0" <?= empty($item['colaborador_id']) ? 'selected' : '' ?>>Sistemas (sin responsable)</option>
      <?php foreach ($gente_r as $g): ?><option value="<?= $g['id'] ?>" <?= (int)$g['id'] === (int)($item['colaborador_id'] ?? 0) ? 'selected' : '' ?>><?= e($g['nombre']) ?><?= $g['area'] ? ' · ' . e($g['area']) : '' ?></option><?php endforeach; ?>
    </select><small>Si no está, escribe el nombre y dale "+ Agregar". Queda en la hoja de vida y en Ver cambios</small></div>
    <div class="campo" data-motivo-resp hidden><label>Motivo del cambio de responsable</label><input name="motivo_resp" placeholder="Ej. el equipo es de él, estaba mal"></div>
    <script>document.querySelector('[data-resp]').addEventListener('change', function () { document.querySelector('[data-motivo-resp]').hidden = this.value === this.dataset.resp; });</script>
    <?php endif; ?>
    <div class="campo"><label>Ubicacion fisica</label><input name="ubicacion" value="<?= e($item['ubicacion'] ?? '') ?>" placeholder="1er piso · Recepción"></div>
    <div class="campo"><label>¿De quién era antes? (opcional)</label><input name="ultimo_dueno" list="lista-antes" maxlength="150" value="<?= e($item['ultimo_dueno'] ?? '') ?>" placeholder="Ej. Leonardo Miranda · del equipo VERIFICAR-BODEGA">
      <datalist id="lista-antes"><?php foreach (db()->query('SELECT nombre FROM colaboradores ORDER BY activo DESC, nombre')->fetchAll(PDO::FETCH_COLUMN) as $nc): ?><option value="<?= e($nc) ?>"><?php endforeach; ?></datalist>
      <small>Si llegó de otra persona, de un gerente o de un equipo que se desarmó</small></div>
    <div class="campo"><label>Bodega</label><select name="sede_id"><?= opciones(sedes(), $item['sede_id'] ?? '', 'nombre', 'Sin bodega') ?></select></div>
    <div class="campo ancho"><label>Notas</label><textarea name="notas"><?= e($item['notas'] ?? '') ?></textarea></div>
  </div>
  <details class="mas-opciones"<?= $ver_red ? ' open' : '' ?>>
    <summary><?= icono('red', 16) ?> Red <small>IP, MAC, extensión · solo si el equipo se conecta a la red</small></summary>
    <div class="rejilla">
    <div class="campo"><label>IP</label><input name="ip" value="<?= e($item['ip'] ?? '') ?>" placeholder="192.168.0.10" inputmode="decimal"></div>
    <div class="campo"><label>MAC</label><input name="mac" value="<?= e($item['mac'] ?? '') ?>"></div>
    <div class="campo"><label>Nombre en red (hostname)</label><input name="hostname" value="<?= e($item['hostname'] ?? '') ?>"></div>
    <div class="campo"><label>Extension</label><input name="extension" value="<?= e($item['extension'] ?? '') ?>" inputmode="numeric"></div>
    <?php if (col_es_servidor()): ?>
    <div class="campo"><label>Servidor</label><input type="hidden" name="es_servidor_form" value="1">
      <div style="display:flex;gap:8px;align-items:center;padding:10px 0"><input type="checkbox" id="es_servidor" name="es_servidor" value="1" style="width:auto;margin:0" <?= !empty($item['es_servidor']) ? 'checked' : '' ?>><span onclick="document.getElementById('es_servidor').click()" style="cursor:pointer">Hace de servidor</span></div>
      <small>Para un PC o portátil que corre un sistema (como el SIS): sale resaltado como servidor en Red</small></div>
    <?php endif; ?>
    </div>
  </details>
  <details class="mas-opciones">
    <summary><?= icono('config', 16) ?> Más detalles <small>etiqueta, cantidad, compra, mantenimiento, PIN</small></summary>
    <div class="rejilla">
    <div class="campo"><label>Etiqueta (vacio = automatica)</label><input name="etiqueta" value="<?= e($item['etiqueta'] ?? '') ?>" placeholder="PC-0001"></div>
    <div class="campo"><label>Cantidad</label><input type="number" min="1" name="cantidad" value="<?= e($item['cantidad'] ?? 1) ?>"></div>
    <div class="campo"><label>Fecha de compra</label><input type="date" name="fecha_compra" value="<?= e($item['fecha_compra'] ?? '') ?>"></div>
    <div class="campo"><label>Valor</label><input name="valor" inputmode="decimal" value="<?= e($item['valor'] ?? '') ?>"></div>
    <div class="campo"><label>Mantenimiento cada (meses)</label><input type="number" min="0" name="mant_meses" value="<?= e($item['mant_meses'] ?? '') ?>" placeholder="El de la categoria"></div>
    <div class="campo"><label>Próximo mantenimiento (fecha fija, opcional)</label><input type="date" name="proximo_mant" value="<?= e($item['proximo_mant'] ?? '') ?>"></div>
    <div class="campo"><label>Toner / consumible</label><input name="consumible" value="<?= e($item['consumible'] ?? '') ?>" placeholder="TK 3182"></div>
    <div class="campo"><label>Orden en la lista (opcional)</label><input type="number" min="0" name="orden" value="<?= e($item['orden'] ?? '') ?>" placeholder="1 = primero"><small>Para impresoras y access points: de 1er piso hacia arriba</small></div>
    <div class="campo"><label>PIN o clave del equipo<?= !empty($item['clave_cifrada']) ? ' (vacio = no cambia)' : '' ?></label><input type="password" name="pin" autocomplete="new-password">
      <?php if (!empty($item['clave_cifrada'])): ?><label style="display:flex;gap:6px;align-items:center;margin-top:4px"><input type="checkbox" name="pin_borrar" value="1"> Quitar el PIN guardado</label><?php endif; ?></div>
    </div>
  </details>
  <?php if (col_conectado() && (!$id || in_array($item['estado'] ?? '', ['asignado', 'instalado', 'disponible', 'mantenimiento'], true)) && empty($item['conectado_a'])):
    $ya = [];
    if ($id) { $st = db()->prepare('SELECT etiqueta, nombre FROM items WHERE conectado_a = ? ORDER BY etiqueta'); $st->execute([$id]); $ya = $st->fetchAll(); } ?>
  <details class="mas-opciones">
    <summary><?= icono('accesorios', 16) ?> Accesorios <small>adaptador de red, multipuerto, cargador… (se descuentan del inventario)</small></summary>
    <?php if ($ya): ?><p style="margin:6px 0">Ya tiene: <?= implode(', ', array_map(fn($a) => '<span class="mono">' . e($a['etiqueta']) . '</span> ' . e($a['nombre']), $ya)) ?>. Para quitar uno, hazlo desde la ficha.</p><?php endif; ?>
    <div class="rejilla" style="margin-top:6px"><?= campo_accesorio($id) ?></div>
  </details>
  <?php endif; ?>
  <p style="margin-top:18px"><button class="btn btn-primario">Guardar</button>
    <a class="btn btn-borde" href="<?= e($volver ?: ($id ? 'item.php?id=' . $id : $lista)) ?>">Cancelar</a></p>
</form>
<script>
// "Tipo de PC" solo aparece si es un computador o portatil
(function () {
  var cat = document.querySelector('select[name="categoria_id"]'), pc = document.querySelectorAll('[data-solo-pc]');
  if (!cat || !pc.length) return;
  function ver() { var t = (cat.options[cat.selectedIndex] || {}).text || '', si = /computador|port[aá]til/i.test(t); pc.forEach(function (x) { x.hidden = !si; }); }
  cat.addEventListener('change', ver); ver();
})();
</script>
<?php else: ?>
<div class="dos-col">
  <div>
    <div class="tarjeta">
      <div class="ficha">
        <div><small>Estado</small><span><?= chip_estado($item['estado']) ?><?= chip_condicion($item['condicion'] ?? null, $id) ?></span></div>
        <div><small>Responsable</small><span><?php if (in_array($item['estado'], ['disponible', 'danado'], true) && !empty($item['ultimo_dueno'])): ?>Sistemas<small class="tenue">antes: <?= e($item['ultimo_dueno']) ?></small><?php else: ?><?= $item['estado'] === 'cedido' ? 'Cedido a ' . e($item['ubicacion'] ?: 'otra empresa') : (in_array($item['estado'], ['asignado', 'instalado'], true) && !$item['colaborador_id'] ? e($item['ubicacion'] ?: 'Su ubicación') : ($item['estado'] === 'prestado' ? '<b>Sistemas</b> · prestado a ' . ($item['prestado_a'] ? '<a href="colaborador.php?id=' . (int)$item['prestado_a'] . '">' . e($item['prestado_nombre']) . '</a>' : '—') : ($item['responsable'] ? '<a href="colaborador.php?id=' . $item['resp_id'] . '">' . e($item['responsable']) . '</a>' : '—'))) ?><?php endif; ?></span></div>
        <div><small>Categoria</small><span><?= e(($item['categoria'] === 'Computador' ? tipo_pc($item) : $item['categoria']) ?: '—') ?></span></div>
        <div><small>Bodega</small><span><?= e($item['sede'] ?: '—') ?></span></div>
        <div><small>Marca</small><span><?= e($item['marca'] ?: '—') ?></span></div>
        <div><small>Modelo</small><span><?= e($item['modelo'] ?: '—') ?></span></div>
        <div><small>Serial</small><span class="mono"><?= e($item['serial'] ?: '—') ?></span></div>
        <div><small>Cantidad</small><span><?= (int)$item['cantidad'] ?></span></div>
        <div><small>Fecha de compra</small><span><?= fecha_corta($item['fecha_compra']) ?: '—' ?></span></div>
        <div><small>Valor</small><span><?= $item['valor'] !== null ? '$' . number_format($item['valor'], 0, ',', '.') : '—' ?></span></div>
        <?php foreach (['ubicacion' => 'Ubicacion', 'ip' => 'IP', 'mac' => 'MAC', 'hostname' => 'Hostname', 'extension' => 'Extension', 'consumible' => 'Toner / consumible'] as $k => $lbl): if (!$item[$k]) continue; ?>
          <div><small><?= $lbl ?></small><span class="<?= in_array($k, ['ip', 'mac'], true) ? 'mono' : '' ?>"><?= e($item[$k]) ?></span></div>
        <?php endforeach; ?>
        <?php if ($item['clave_cifrada'] && es_admin()): ?><div><small>PIN / clave</small><?= campo_secreto('item', $id, true) ?></div><?php endif; ?>
        <?php if ($freq = frecuencia_item($item)): $prox = proximo_mant($item); ?>
          <div><small>Mantenimiento</small><span>Cada <?= $freq ?> meses</span></div>
          <div><small>Ultimo / proximo</small><span><?= fecha_corta($item['ultimo_mant']) ?: 'Nunca' ?> · <?= $prox <= date('Y-m-d') ? '<span class="chip chip-vencido">Vencido</span>' : fecha_corta($prox) ?></span></div>
        <?php endif; ?>
      </div>
      <?php if ($item['especificaciones']): ?><p style="white-space:pre-line"><small class="tenue">Especificaciones</small><br><?= e($item['especificaciones']) ?></p><?php endif; ?>
      <?php if ($item['notas']): ?><p style="white-space:pre-line"><small class="tenue">Notas</small><br><?= e($item['notas']) ?></p><?php endif; ?>
    </div>
    <?php if (col_conectado()):
      $st = db()->prepare('SELECT i.id, i.etiqueta, i.nombre, i.marca, i.modelo, cat.nombre categoria FROM items i LEFT JOIN categorias cat ON cat.id = i.categoria_id WHERE i.conectado_a = ? ORDER BY i.etiqueta');
      $st->execute([$id]);
      $accs = $st->fetchAll();
      $padre = null;
      if (!empty($item['conectado_a'])) { $st = db()->prepare('SELECT id, etiqueta, nombre FROM items WHERE id = ?'); $st->execute([$item['conectado_a']]); $padre = $st->fetch(); } ?>
    <?php if ($padre): ?><div class="aviso" style="margin:0 0 12px">Este accesorio está conectado a <a href="item.php?id=<?= (int)$padre['id'] ?>"><b><?= e($padre['etiqueta']) ?></b> · <?= e($padre['nombre']) ?></a>. Para quitarlo, hazlo desde la ficha de ese equipo.</div><?php endif; ?>
    <?php if ($accs || (es_admin() && !$padre && in_array($item['estado'], ['asignado', 'instalado', 'disponible', 'mantenimiento'], true))): ?>
    <div class="tarjeta">
      <h2>Accesorios conectados <small class="tenue"><?= count($accs) ?: '' ?></small></h2>
      <?php if (!$accs): ?><p class="tenue" style="margin:0 0 8px">Sin accesorios. Adaptador de red, multipuerto, cargador, docking…</p><?php endif; ?>
      <?php foreach ($accs as $a): ?>
        <div style="display:flex;gap:8px;align-items:center;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--borde)">
          <span><a class="mono" href="item.php?id=<?= (int)$a['id'] ?>"><?= e($a['etiqueta']) ?></a> <?= e($a['nombre']) ?> <small class="tenue">· <?= e(trim(($a['categoria'] ?? '') . ' · ' . trim(($a['marca'] ?? '') . ' ' . ($a['modelo'] ?? '')), ' ·')) ?></small></span>
          <?php if (es_admin()): ?><form method="post" onsubmit="return confirm('¿Quitar <?= e(addslashes($a['etiqueta'])) ?> de este equipo? Vuelve a estar disponible en sistemas.')"><?= csrf_campo() ?><input type="hidden" name="accion" value="accesorio_quitar"><input type="hidden" name="acc" value="<?= (int)$a['id'] ?>"><button class="btn btn-borde btn-sm">Quitar</button></form><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (es_admin() && !$padre): ?>
      <form method="post" style="margin-top:10px"><?= csrf_campo() ?><input type="hidden" name="accion" value="accesorio">
        <div class="rejilla"><?= campo_accesorio($id) ?></div>
        <button class="btn btn-borde btn-sm" style="margin-top:8px">Conectar</button>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <div class="tarjeta">
      <h2>Quién lo ha tenido y cuánto duró</h2>
      <?= pintar_tenencias(tenencias_item($item)) ?>
      <p class="tenue" style="margin:8px 0 0;font-size:12px">Cada entrega dura hasta el siguiente movimiento del equipo (otra entrega, préstamo o devolución).</p>
    </div>
    <div class="tarjeta">
      <div class="cabecera" style="margin-bottom:6px"><h2 style="margin:0">Hoja de vida</h2>
        <?php if (es_admin()): ?><div class="acciones">
          <a class="btn btn-borde btn-sm" href="mantenimiento.php?item=<?= $id ?>">+ Mantenimiento / reparación</a>
          <?php if ($item['consumible']): ?><a class="btn btn-borde btn-sm" href="impresoras.php?toner=<?= $id ?>&volver=item">+ Cambio de tóner</a><?php endif; ?>
        </div><?php endif; ?></div>
      <p class="tenue" style="margin:0 0 8px;font-size:12.5px">Asignaciones, préstamos, devoluciones, reparaciones, mantenimientos y cambios, del más reciente al más antiguo.</p>
      <?php if (es_admin()): ?>
      <form method="post" style="display:flex;gap:6px;margin-bottom:6px"><?= csrf_campo() ?><input type="hidden" name="accion" value="nota">
        <input name="nota" placeholder="Agregar una nota a la hoja de vida" style="flex:1"><button class="btn btn-borde btn-sm">Agregar</button></form>
      <?php endif; ?>
      <?= pintar_linea_tiempo(linea_tiempo_item($id)) ?>
    </div>
  </div>
  <div>
    <?php if (es_admin()): ?>
    <div class="tarjeta">
      <?php if ($item['estado'] === 'disponible'): ?>
      <h2>Está libre</h2>
      <a class="btn btn-primario" style="width:100%;justify-content:center" href="acta_nueva.php?tipo=entrega&amp;items=<?= $id ?>"><?= icono('entregar', 16) ?> Entregar a una persona</a>
      <p class="tenue" style="margin-bottom:0">Escoges o creas a la persona, le llega el acta para firmar y el equipo queda a su nombre.</p>
      <?php elseif ($item['colaborador_id']): ?>
      <h2>Lo tiene <?= e($item['responsable'] ?? 'alguien') ?></h2>
      <a class="btn btn-primario" style="width:100%;justify-content:center" href="acta_nueva.php?tipo=devolucion&amp;colab=<?= (int)$item['colaborador_id'] ?>&amp;items=<?= $id ?>"><?= icono('recibir', 16) ?> Recibir (devolución con acta)</a>
      <p class="tenue" style="margin-bottom:0">Cuando lo devuelva queda libre y se puede entregar a otra persona.</p>
      <?php if ($red_ant = red_anterior($item)): ?>
      <form method="post" style="margin-top:14px;padding-top:12px;border-top:1px solid var(--borde)"><?= csrf_campo() ?><input type="hidden" name="accion" value="traer_red"><input type="hidden" name="desde" value="<?= (int)$red_ant['de']['id'] ?>">
        <b>¿Le pasamos sus datos de red?</b>
        <p class="tenue" style="margin:4px 0 8px">En su equipo anterior, <a href="item.php?id=<?= (int)$red_ant['de']['id'] ?>"><?= e($red_ant['de']['etiqueta']) ?></a>, tenía:</p>
        <?php foreach ($red_ant['campos'] as $k => [$t, $v]): ?>
        <label style="display:flex;gap:8px;align-items:center;margin:4px 0;text-transform:none;font-family:inherit;font-size:14px;letter-spacing:0;color:var(--texto)"><input type="checkbox" name="campos[]" value="<?= $k ?>" checked style="width:auto;flex:none;margin:0"> <?= e($t) ?>: <b class="mono"><?= e($v) ?></b></label>
        <?php endforeach; ?>
        <button class="btn btn-borde btn-sm" style="margin-top:6px">Pasar a este equipo</button>
        <p class="tenue" style="margin:6px 0 0;font-size:12px">Se quitan de <?= e($red_ant['de']['etiqueta']) ?> para que no queden repetidos.</p>
      </form>
      <?php endif; ?>
      <?php else: ?>
      <h2><?= e(estados_item()[$item['estado']] ?? $item['estado']) ?></h2>
      <p class="tenue" style="margin:0">Usa "Otras opciones" si necesitas cambiarlo.</p>
      <?php endif; ?>
    </div>
    <details class="tarjeta mas-opciones" style="padding:0 18px">
    <summary>Otras opciones <small>corregir sin acta: responsable, estado, separar</small></summary>
    <?php if (in_array($item['estado'], ['asignado', 'instalado', 'disponible', 'mantenimiento', 'danado', 'extraviado'], true)):
      $gente = db()->query('SELECT id, nombre, area FROM colaboradores WHERE activo = 1 ORDER BY nombre')->fetchAll(); ?>
    <form method="post" class="tarjeta">
      <?= csrf_campo() ?><input type="hidden" name="accion" value="propietario">
      <h2>Cambiar responsable</h2>
      <div class="campo"><label>Ahora lo tiene</label><select name="colaborador_id" data-buscar required>
        <option value="">Escribe el nombre…</option>
        <option value="0" <?= empty($item['colaborador_id']) ? 'disabled' : '' ?>>Sistemas (sin responsable, vuelve a estar libre)</option>
        <?php foreach ($gente as $g): if ((int)$g['id'] === (int)$item['colaborador_id']) continue; ?><option value="<?= $g['id'] ?>"><?= e($g['nombre']) ?><?= $g['area'] ? ' · ' . e($g['area']) : '' ?></option><?php endforeach; ?>
      </select></div>
      <div class="rejilla" style="margin-top:8px">
        <div class="campo"><label>Desde</label><input type="date" name="fecha" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></div>
        <div class="campo"><label>Motivo</label><input name="motivo" required placeholder="Ej. se lo pasaron en el área"></div>
      </div>
      <button class="btn btn-borde btn-sm" style="margin-top:8px">Cambiar</button>
      <p class="tenue" style="margin-bottom:0">Queda en la hoja de vida, en "quién lo ha tenido" y en Ver cambios. Si necesitas la firma de quien lo recibe, usa Entregar.</p>
    </form>
    <?php endif; ?>
    <form method="post" class="tarjeta">
      <?= csrf_campo() ?><input type="hidden" name="accion" value="estado">
      <h2>Cambiar estado</h2>
      <div class="campo"><select name="estado">
        <?php if (empty($item['colaborador_id'])): ?><option value="asignado">Asignado (a su ubicación)</option><?php endif; ?>
        <option value="disponible">Disponible (vuelve a Sistemas, sin responsable)</option><option value="mantenimiento">Mantenimiento</option><option value="danado">Dañado</option><option value="extraviado">Extraviado</option><option value="cedido">Cedido a otra empresa</option><option value="baja">Dar de baja</option>
      </select></div>
      <div class="campo" style="margin:8px 0"><input name="nota" placeholder="Motivo o detalle" style="width:100%"></div>
      <button class="btn btn-borde btn-sm">Aplicar</button>
      <p class="tenue" style="margin-bottom:0">Para asignar o recibir usa un acta, así queda la firma.</p>
    </form>
    <?php if ($item['estado'] === 'disponible'):
      // sugerencia de partes: "Combo teclado + mouse Logitech" -> Teclado Logitech / Mouse Logitech
      $base = preg_replace('#^\s*(combo|kit|juego)\s+(de\s+)?#iu', '', $item['nombre']);
      $marca = $item['marca'] && stripos($base, $item['marca']) !== false ? $item['marca'] : '';
      if ($marca) $base = trim(str_ireplace($marca, '', $base));
      $sug = strpos($base, '+') !== false ? implode("\n", array_map(fn($x) => trim(mb_strtoupper(mb_substr(trim($x), 0, 1)) . mb_substr(trim($x), 1) . ' ' . $marca), explode('+', $base))) : ''; ?>
    <details class="tarjeta" <?= $sug ? 'open' : '' ?>>
      <summary style="cursor:pointer"><b>Separar en partes</b> <small class="tenue">(combo teclado + mouse, kit…)</small></summary>
      <form method="post" style="margin-top:10px" onsubmit="return confirm('¿Separar <?= e(addslashes($item['etiqueta'])) ?> en items sueltos?')"><?= csrf_campo() ?><input type="hidden" name="accion" value="separar">
        <div class="campo"><label>Una parte por línea</label><textarea name="partes" rows="3" placeholder="Teclado Logitech&#10;Mouse Logitech"><?= e($sug) ?></textarea>
          <small>Cada parte queda como item disponible (<?= e($item['etiqueta']) ?>-T, <?= e($item['etiqueta']) ?>-M…) y se entrega o presta sola; las que no salgan siguen disponibles.</small></div>
        <button class="btn btn-borde btn-sm">Separar</button>
      </form>
    </details>
    <?php endif; ?>
    </details>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/inc/footer.php';
