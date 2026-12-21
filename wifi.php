<?php
// redes wifi con claves cifradas solo para administradores
require __DIR__ . '/config.php';
requiere_admin();
requiere_modulo('wifi');

// maqueta de la sede: los planos y la ubicacion por defecto de los AP viven en uploads/planos (no van al repo)
$dir_planos = __DIR__ . '/uploads/planos';
if (isset($_GET['plano'])) {
    $f = $dir_planos . '/piso' . ((int)$_GET['plano'] === 2 ? 2 : 1) . '.png';
    if (!is_file($f)) { http_response_code(404); exit; }
    header('Content-Type: image/png'); header('Cache-Control: private, max-age=86400'); readfile($f); exit;
}
function aps_mapa_ok() {
    static $ok = null;
    if ($ok === null) { try { db()->query('SELECT 1 FROM wifi_aps_mapa LIMIT 1'); $ok = true; } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
// "1er piso: Zone_A, Zone_B 2do piso: Zone_C" -> [['Zone_A', 1], ['Zone_B', 1], ['Zone_C', 2]]
function aps_de_red($txt) {
    $r = [];
    $piso = 1;
    foreach (preg_split('/(\d)\s*(?:er|do|ro|to)?\s*piso\s*:/iu', (string)$txt, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $parte) {
        if ($i % 2 === 1) { $piso = (int)$parte === 2 ? 2 : 1; continue; }
        foreach (preg_split('/[,;\n]+/', $parte) as $a) { $a = trim($a); if ($a !== '') $r[] = [$a, $piso]; }
    }
    return $r;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    $id = (int)($_POST['id'] ?? 0);
    if (($_POST['accion'] ?? '') === 'mapa') {
        // se movio un AP en la maqueta: se guarda donde quedo (en % del plano de su piso)
        header('Content-Type: application/json; charset=utf-8');
        if (!aps_mapa_ok()) { echo json_encode(['ok' => false, 'msg' => 'Falta correr el SQL 84']); exit; }
        $nom = mb_substr(trim($_POST['nombre'] ?? ''), 0, 80);
        $x = max(0, min(100, (float)($_POST['x'] ?? 0))); $y = max(0, min(100, (float)($_POST['y'] ?? 0)));
        $piso = (int)($_POST['piso'] ?? 1) === 2 ? 2 : 1;
        if ($nom === '') { echo json_encode(['ok' => false]); exit; }
        db()->prepare('INSERT INTO wifi_aps_mapa (nombre, piso, x, y) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE piso = VALUES(piso), x = VALUES(x), y = VALUES(y)')->execute([$nom, $piso, $x, $y]);
        echo json_encode(['ok' => true]); exit;
    }
    if (($_POST['accion'] ?? '') === 'activo') {
        $st = db()->prepare('SELECT activo FROM wifi_redes WHERE id = ?');
        $st->execute([$id]);
        $act = (int)$st->fetchColumn();
        db()->prepare('UPDATE wifi_redes SET activo = 1 - activo WHERE id = ?')->execute([$id]);
        auditar('wifi_redes', $id, ['activo' => $act], ['activo' => 1 - $act], $act ? 'Red ocultada' : 'Red visible');
        ir('wifi.php');
    }
    $d = [];
    foreach (['ssid', 'banda', 'seguridad', 'aps', 'notas'] as $k) $d[$k] = trim($_POST[$k] ?? '') ?: null;
    $clave = $_POST['clave'] ?? '';
    if (!$d['ssid']) $error = 'El nombre de la red es obligatorio';
    if (!$error && $clave !== '') {
        try { $d['clave_cifrada'] = cifrar($clave); } catch (Throwable $ex) { $error = 'Falta APP_KEY en el .env, no se puede guardar la clave'; }
    }
    if (!$error) {
        $cols = array_keys($d);
        if ($id) {
            $st = db()->prepare('SELECT * FROM wifi_redes WHERE id = ?');
            $st->execute([$id]);
            $antes = $st->fetch();
            db()->prepare('UPDATE wifi_redes SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ?')->execute(array_merge(array_values($d), [$id]));
            // la clave cifrada cambia aunque sea igual, se marca solo si escribieron una
            if ($antes) auditar('wifi_redes', $id, $antes, $clave !== '' ? $d : array_diff_key($d, ['clave_cifrada' => 1]));
        } else {
            db()->prepare('INSERT INTO wifi_redes (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($d));
            auditar('wifi_redes', (int)db()->lastInsertId(), null, null, 'Red creada');
        }
        flash('Red guardada');
        ir('wifi.php');
    }
}

$redes = db()->query('SELECT * FROM wifi_redes ORDER BY activo DESC, ssid')->fetchAll();
$hist = cambios_de_varios('wifi_redes', array_column($redes, 'id'), 15);
$ed = (int)($_GET['ed'] ?? 0);
$edit = $ed ? current(array_filter($redes, fn($r) => (int)$r['id'] === $ed)) : null;
$aps = db()->query("SELECT i.*, (SELECT nombre FROM categorias WHERE id = i.categoria_id) categoria FROM items i
    JOIN categorias c ON c.id = i.categoria_id WHERE c.nombre = 'Access point' AND i.estado <> 'baja' ORDER BY i.etiqueta")->fetchAll();
// los AP de la maqueta: salen de "APs que la emiten" de cada red activa
$cfg = is_file($dir_planos . '/maqueta.json') ? (json_decode((string)file_get_contents($dir_planos . '/maqueta.json'), true) ?: []) : [];
$hay_planos = is_file($dir_planos . '/piso1.png');
$guardados = aps_mapa_ok() ? db()->query('SELECT nombre, piso, x, y FROM wifi_aps_mapa')->fetchAll(PDO::FETCH_UNIQUE) : [];
$mapa = [];
foreach ($redes as $r) {
    if (!$r['activo']) continue;
    foreach (aps_de_red($r['aps']) as [$nom, $piso]) {
        $mapa[$nom] ??= ['nombre' => $nom, 'piso' => $piso, 'redes' => []];
        $mapa[$nom]['redes'][] = $r['ssid'];
    }
}
$i = 0;
foreach ($mapa as $nom => &$m) {
    $pos = $guardados[$nom] ?? ($cfg['aps'][$nom] ?? null);
    if ($pos) { $m['piso'] = (int)$pos['piso']; $m['x'] = (float)$pos['x']; $m['y'] = (float)$pos['y']; }
    else { $m['x'] = 10 + ($i % 6) * 15; $m['y'] = 85; $m['sin_ubicar'] = true; }   // sin ubicar: en fila abajo, para arrastrarlos
    $i++;
    // si es un equipo del inventario, se muestra su IP
    foreach ($aps as $a) if (strcasecmp((string)$a['nombre'], $nom) === 0 || strcasecmp((string)$a['ubicacion'], $nom) === 0 || strcasecmp((string)$a['hostname'], $nom) === 0) { $m['ip'] = $a['ip']; $m['item'] = (int)$a['id']; $m['estado'] = $a['estado']; }
}
unset($m);
$sobre = $cfg['piso2_sobre'] ?? [21.5, 0.5, 37, 32];
// nombre del puesto -> ficha de la persona (se busca por nombre y apellido, sin tildes)
function sin_tildes($t) { return mb_strtolower(strtr((string)$t, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','ñ'=>'n','Ñ'=>'n','ü'=>'u'])); }
$gente_mapa = [];
// impresoras del mapa -> su ficha en el inventario (por nombre o ubicacion), si no, a Impresoras
$impresoras_mapa = [];
foreach (($cfg['impresoras'] ?? []) as $im) {
    $st = db()->prepare("SELECT i.id FROM items i JOIN categorias c ON c.id = i.categoria_id WHERE c.nombre LIKE 'Impresora%' AND i.estado <> 'baja' AND (i.nombre LIKE ? OR i.ubicacion LIKE ?) LIMIT 1");
    $st->execute(['%' . $im['nombre'] . '%', '%' . $im['nombre'] . '%']);
    if ($iid = $st->fetchColumn()) $impresoras_mapa[$im['nombre']] = (int)$iid;
}
if (!empty($cfg['puestos'])) {
    $gente = db()->query("SELECT c.id, c.nombre, c.cargo, c.area, (SELECT COUNT(*) FROM items i WHERE i.colaborador_id = c.id AND i.estado NOT IN ('baja','cedido')) equipos
        FROM colaboradores c WHERE c.activo = 1")->fetchAll();
    foreach ($cfg['puestos'] as $pu) {
        $pal = array_filter(preg_split('/\s+/', sin_tildes(preg_replace('/^(sra|sr|don|dona)\.?\s+/i', '', $pu['nombre']))), fn($w) => strlen($w) > 2 && $w[0] !== '(');
        if (!$pal) continue;
        foreach ($gente as $g) {
            $n = sin_tildes($g['nombre']);
            if (count(array_filter($pal, fn($w) => str_contains($n, $w))) === count($pal)) { $gente_mapa[$pu['nombre']] = $g; break; }
        }
    }
}
$log = db()->query('SELECT l.*, u.nombre FROM claves_log l LEFT JOIN usuarios u ON u.id = l.usuario_id ORDER BY l.id DESC LIMIT 15')->fetchAll();

$titulo = 'Redes WiFi';
$menu = 'wifi';
require __DIR__ . '/inc/header.php';
?>
<div class="cabecera"><div><h1>Redes WiFi</h1><small>Solo administradores · las claves se guardan cifradas y cada vez que alguien las ve queda registrado</small></div>
  <div class="acciones"><?= boton_cambios($hist, array_column($redes, 'ssid', 'id'), 'wifi.php?ed=') ?></div></div>
<?php if (!llave_app()): ?><div class="aviso aviso-error">Falta APP_KEY en el .env. Sin eso no se pueden guardar ni leer claves.</div><?php endif; ?>
<?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($mapa): ?>
<style>
.maq-caja { padding: 14px 16px 6px; }
.chip-piso { display: inline-block; margin-right: 6px; padding: 2px 9px; border-radius: 4px; font: 700 11px var(--mono); letter-spacing: .5px; text-transform: uppercase; }
.chip-piso-1 { background: #2f7cf6; color: #fff; }
.chip-piso-2 { background: #ffcd11; color: #000; }
.maq-ctrl { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
.maq-ctrl .sep { width: 1px; height: 22px; background: var(--borde); margin: 0 4px; }
.maq-btn { font: inherit; font-size: 13px; padding: 5px 11px; border-radius: 999px; border: 1px solid var(--borde); background: var(--tarjeta-2); color: var(--texto); cursor: pointer; }
.maq-btn[aria-pressed="true"] { background: var(--cat); color: #000; border-color: var(--cat); font-weight: 600; }
.maq-escena { perspective: 1800px; perspective-origin: 50% 0%; overflow: hidden; padding: 40px 0 30px; }
.maq { --rx: 56deg; --rz: -32deg; --sc: .78; position: relative; width: min(100%, 980px); margin: 0 auto; aspect-ratio: 1151 / 756; transform-style: preserve-3d; transition: transform .7s cubic-bezier(.2,.7,.2,1); transform: translate(var(--tx, 0px), var(--ty, 0px)) rotateX(var(--rx)) rotateZ(var(--rz)) scale(var(--sc)); transform-origin: 50% 45%; }
.maq.girando, .maq.girando .ap .pin { transition: none; }
.maq-escena { cursor: grab; touch-action: none; user-select: none; }
.maq-escena:active { cursor: grabbing; }
.maq-giro { display: flex; gap: 6px; justify-content: flex-end; position: relative; z-index: 5; }
.maq-giro button { width: 32px; height: 32px; border-radius: 50%; border: 1px solid var(--borde); background: var(--tarjeta-2); color: var(--texto); cursor: pointer; font-size: 15px; }
/* la bodega por fuera, como en las fotos: lote con parqueadero, muro de bloque gris abajo y lamina blanca arriba,
   techo a dos aguas con tragaluces, un porton tipo garaje y la entrada de vidrio de la sala de ventas.
   "Por dentro": solo queda el muro bajo (para ver los AP); "Por fuera": muros completos y techo */
.muro { position: absolute; transform-style: preserve-3d; pointer-events: none; background-color: #f1f2f0;
  background-image: repeating-linear-gradient(to right, rgba(0,0,0,.07) 0 1px, transparent 1px 11px), linear-gradient(to bottom, rgba(0,0,0,.06), transparent 30%, rgba(0,0,0,.04));
  box-shadow: inset 0 0 0 1px rgba(0,0,0,.18); }
.muro::before { content: ''; position: absolute; left: 0; top: 0; width: 100%; height: var(--bloque, 30%); background-color: #8f9395;
  background-image: repeating-linear-gradient(to bottom, transparent 0 6px, rgba(0,0,0,.22) 6px 7px), repeating-linear-gradient(to right, transparent 0 14px, rgba(0,0,0,.16) 14px 15px);
  border-bottom: 2px solid #777b7e; }
.muro.m-n, .muro.m-s { left: 0; width: 100%; height: var(--alto); transform-origin: 50% 0; transform: rotateX(90deg); }
.muro.m-n { top: 0; } .muro.m-s { top: 100%; }
.muro.m-o, .muro.m-e { top: 0; height: 100%; width: var(--alto); transform-origin: 0 50%; transform: rotateY(-90deg);
  background-image: repeating-linear-gradient(to bottom, rgba(0,0,0,.07) 0 1px, transparent 1px 11px); }
.muro.m-o::before, .muro.m-e::before { width: var(--bloque, 30%); height: 100%; border-bottom: 0; border-right: 2px solid #777b7e;
  background-image: repeating-linear-gradient(to right, transparent 0 6px, rgba(0,0,0,.22) 6px 7px), repeating-linear-gradient(to bottom, transparent 0 14px, rgba(0,0,0,.16) 14px 15px); }
.muro.m-o { left: 0; } .muro.m-e { left: 100%; }
.muro .porton { position: absolute; top: 0; width: 8%; height: 58%; z-index: 1; background: repeating-linear-gradient(to bottom, #a3a7aa 0 5px, #8b8f92 5px 6px); box-shadow: -4px 0 0 #f2c400, 4px 0 0 #f2c400, inset 0 0 0 1px rgba(0,0,0,.3); }
.muro .puerta { position: absolute; top: 0; width: 1.4%; height: 30%; z-index: 1; background: #5d6164; }
.muro .vidrio { position: absolute; top: 0; width: 5%; height: 38%; z-index: 1; background: linear-gradient(100deg, #6f93a8, #c9dce6 40%, #7fa1b4 60%, #5f8296); box-shadow: inset 0 0 0 3px #2f3336; }
.muro .vidrio::after { content: ''; position: absolute; left: calc(50% - 1px); top: 0; bottom: 0; width: 2px; background: #2f3336; }
/* techo */
.techo { position: absolute; left: -1%; top: -1%; width: 102%; height: 102%; pointer-events: none; transform: translateZ(var(--alto)); background-color: #d9dcdb;
  background-image: linear-gradient(to bottom, rgba(255,255,255,.35) 0 49.6%, rgba(0,0,0,.25) 49.6% 50.4%, rgba(0,0,0,.08) 50.4%),
    linear-gradient(to right, transparent 18%, rgba(255,255,255,.8) 18% 21%, transparent 21% 48%, rgba(255,255,255,.8) 48% 51%, transparent 51% 78%, rgba(255,255,255,.8) 78% 81%, transparent 81%),
    repeating-linear-gradient(to right, rgba(0,0,0,.09) 0 2px, transparent 2px 9px);
  box-shadow: inset 0 0 0 2px rgba(0,0,0,.25), 0 0 0 2px #bfc3c2; }
/* lote: parqueadero adelante (lado de la fachada), con carros, reja y garita */
.lote { position: absolute; left: -5%; width: 110%; top: -30%; height: 136%; transform: translateZ(-2px); pointer-events: none; border-radius: 4px;
  background-color: #5a5e61; background-image: linear-gradient(#6b6f72, #5a5e61); box-shadow: 0 0 0 3px #3f4345, 0 30px 60px rgba(0,0,0,.4); }
.lote .rayas { position: absolute; left: 4%; right: 30%; top: 6%; height: 12%; background: repeating-linear-gradient(to right, rgba(255,255,255,.75) 0 2px, transparent 2px 38px); }
.lote .carro { position: absolute; width: 2.4%; height: 7%; border-radius: 30% / 18%; transform: translateZ(6px); box-shadow: 0 2px 0 rgba(0,0,0,.35), inset 0 -8px 0 rgba(0,0,0,.18), inset 0 8px 0 rgba(255,255,255,.18); }
.lote .reja { position: absolute; left: 0; top: 0; width: 100%; height: 22px; transform-origin: 50% 0; transform: rotateX(90deg);
  background: repeating-linear-gradient(to right, #cfd3d4 0 2px, transparent 2px 7px); border-bottom: 2px solid #cfd3d4; }
.lote .garita { position: absolute; width: 3.5%; height: 6%; transform: translateZ(26px); background: #1b1d1f; box-shadow: 0 0 0 2px #2b2e30; }
.lote .garita::after { content: 'AGRO-COSTA'; position: absolute; left: 6%; right: 6%; top: 34%; font: 800 6px var(--mono); color: #ffcd11; text-align: center; transform: rotate(180deg); }
.maq:not(.exterior) .muro { --alto: 26px !important; --bloque: 100%; opacity: .9; }
.maq:not(.exterior) .muro .porton, .maq:not(.exterior) .muro .vidrio, .maq:not(.exterior) .muro .puerta, .maq:not(.exterior) .techo, .maq:not(.exterior) .lote { display: none; }
.maq.exterior .ap, .maq.exterior .p2, .maq.exterior .piso-nombre { visibility: hidden; }
.maq.plana .muro, .maq.plana .techo, .maq.plana .lote { display: none; }
/* puestos: nombre de quien se sienta ahi (crece y se achica con el plano) */
.maq .piso { container-type: inline-size; }
.mesa-nombre { position: absolute; display: block; width: auto; transform: translate(-50%, -50%); font: 700 .48cqw/1.05 system-ui, sans-serif; color: #111; background: rgba(255,205,17,.92); padding: .12cqw .3cqw; border-radius: .25cqw; text-align: center; white-space: nowrap; pointer-events: none; box-shadow: 0 0 0 .06cqw rgba(0,0,0,.4); }
.maq.exterior .mesa-nombre, .maq.sin-nombres .mesa-nombre { display: none; }
a.mesa-nombre { pointer-events: auto; cursor: pointer; text-decoration: none; color: #111 !important; }
a.mesa-nombre:hover { background: #fff; box-shadow: 0 0 0 .12cqw #ffcd11, 0 .3cqw .8cqw rgba(0,0,0,.4); z-index: 3; }
a.mesa-nombre i { position: absolute; top: -.35cqw; right: -.35cqw; min-width: .7cqw; padding: 0 .12cqw; font: 700 .32cqw/.7cqw system-ui, sans-serif; background: #111; color: #ffcd11; border-radius: .35cqw; font-style: normal; }
span.mesa-nombre { opacity: .85; }
.mesa-imp { position: absolute; transform: translate(-50%, -50%); display: flex; align-items: center; gap: .15cqw; padding: .1cqw .3cqw .1cqw .15cqw; border-radius: .3cqw; background: #1c5fd6; color: #fff !important; font: 700 .38cqw/1 system-ui, sans-serif; white-space: nowrap; text-decoration: none; box-shadow: 0 0 0 .06cqw rgba(0,0,0,.5); }
.mesa-imp svg { width: .75cqw; height: .75cqw; flex: none; }
.mesa-imp:hover { background: #fff; color: #1c5fd6 !important; z-index: 3; }
.maq.exterior .mesa-imp, .maq.sin-impresoras .mesa-imp, .maq.sin-aps .ap { display: none; }
.maq.moviendo .mesa-imp { cursor: grab; outline: 1px dashed #fff; }
/* un piso de frente: se acerca con + / - y se mueve arrastrando */
.maq-escena.plana { overflow: auto; max-height: 78vh; }
.maq.plana { width: calc(min(100%, 980px) * var(--zp, 1)); margin: 0 auto; }
.maq .piso { position: absolute; transform-style: preserve-3d; border-radius: 6px; transition: transform .7s cubic-bezier(.2,.7,.2,1), opacity .4s, left .5s, top .5s, width .5s, height .5s; }
.maq .p1 { inset: 0; background: var(--tarjeta); box-shadow: 0 0 0 2px var(--borde), 18px 22px 40px rgba(0,0,0,.45); }
.maq .p2 { left: <?= (float)$sobre[0] ?>%; top: <?= (float)$sobre[1] ?>%; width: <?= (float)$sobre[2] ?>%; height: <?= (float)$sobre[3] ?>%; transform: translateZ(120px); background: var(--tarjeta); box-shadow: 0 0 0 2px var(--cat), 0 30px 50px rgba(0,0,0,.5); }
/* el 2do piso es medio transparente: se ven los AP del 1er piso que quedan debajo */
.maq:not(.plana) .p2 { background: rgba(20,20,20,.45); }
.maq:not(.plana) .p2 > img { opacity: .6; }
:root[data-tema="claro"] .maq:not(.plana) .p2 { background: rgba(255,255,255,.5); }
.maq:not(.plana) .p2:hover { background: transparent; box-shadow: 0 0 0 2px var(--cat); }
.maq:not(.plana) .p2:hover > img { opacity: .12; }
.maq .p2::after { content: ''; position: absolute; inset: 0; transform: translateZ(-120px); background: rgba(255,205,17,.06); border: 1px dashed var(--cat-linea); border-radius: 6px; pointer-events: none; }
.maq .piso > img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: fill; border-radius: 6px; filter: invert(.9) hue-rotate(180deg) contrast(.9); opacity: .85; pointer-events: none; user-select: none; }
:root[data-tema="claro"] .maq .piso > img { filter: none; opacity: .9; }
.maq .p1 > .piso-nombre { color: #2f7cf6; }
.maq .piso-nombre { position: absolute; left: 10px; top: -26px; font: 700 12px var(--mono); color: var(--cat); letter-spacing: 1px; text-transform: uppercase; white-space: nowrap; }
.ap { position: absolute; width: 0; height: 0; transform-style: preserve-3d; }
.ap .pin { position: absolute; left: -9px; bottom: 0; width: 18px; transform-origin: 50% 100%; transform: rotateZ(calc(var(--rz) * -1)) rotateX(-90deg); transform-style: preserve-3d; transition: transform .7s; }
.ap .punto { display: block; width: 18px; height: 18px; border-radius: 50%; background: var(--cat); border: 3px solid #000; box-shadow: 0 0 0 0 rgba(255,205,17,.6); animation: ap-onda 2.4s infinite; cursor: pointer; }
.ap .palo { display: block; width: 2px; height: 26px; margin: 0 auto; background: linear-gradient(var(--cat), transparent); }
.ap .nombre-ap { position: absolute; left: 50%; bottom: 46px; transform: translateX(-50%); white-space: nowrap; font: 600 11px var(--mono); background: rgba(0,0,0,.78); color: #fff; padding: 2px 6px; border-radius: 4px; pointer-events: none; }
.ap.apagado .punto { background: #555; animation: none; } .ap.apagado .nombre-ap, .ap.apagado .palo { opacity: .35; }
.ap.sin-ubicar .punto { background: #ff5f56; }
.ap .tip { display: none; position: absolute; left: 50%; bottom: 66px; transform: translateX(-50%); min-width: 190px; background: var(--tarjeta); color: var(--texto); border: 1px solid var(--cat); border-radius: 6px; padding: 8px 10px; font-size: 12px; z-index: 5; box-shadow: 0 10px 24px rgba(0,0,0,.4); }
.ap:hover .tip, .ap:focus-within .tip { display: block; }
@keyframes ap-onda { 0% { box-shadow: 0 0 0 0 rgba(255,205,17,.55); } 100% { box-shadow: 0 0 0 16px rgba(255,205,17,0); } }
/* un solo piso: plano, de frente y grande */
.maq.plana { transform: none; aspect-ratio: auto; }
.maq.plana .piso { position: relative; inset: auto; left: 0; top: 0; width: 100%; transform: none; aspect-ratio: 1151 / 756; box-shadow: 0 0 0 2px var(--borde); }
.maq.plana .p2 { aspect-ratio: 1320 / 742; }
.maq.plana .p2::after { display: none; }
.maq.plana .piso[hidden] { display: none; }
.maq.plana .ap .pin { transform: none; }
.maq.plana .piso-nombre { top: 8px; left: 10px; background: rgba(0,0,0,.7); padding: 2px 8px; border-radius: 4px; }
.maq.moviendo .mesa-nombre { pointer-events: auto; cursor: grab; outline: 1px dashed #000; }
.maq.moviendo .ap .punto { cursor: grab; animation: none; outline: 2px dashed var(--cat); outline-offset: 2px; }
@media (prefers-reduced-motion: reduce) { .maq, .maq .piso, .ap .pin { transition: none; } .ap .punto { animation: none; } }
@media (max-width: 700px) { .maq { --sc: .95; } .ap .nombre-ap { display: none; } }
</style>
<div class="tarjeta maq-caja">
  <h2 style="margin-bottom:8px">Mapa de la sede <small class="tenue" style="font-weight:normal;text-transform:none;letter-spacing:0">· dónde está cada AP</small></h2>
  <div class="maq-ctrl" role="toolbar" aria-label="Vista del mapa">
    <button type="button" class="maq-btn" data-vista="3d" aria-pressed="true">Maqueta 3D</button>
    <button type="button" class="maq-btn" data-vista="1" aria-pressed="false">1er piso</button>
    <button type="button" class="maq-btn" data-vista="2" aria-pressed="false">2do piso</button>
    <span class="sep"></span>
    <span class="tenue" style="font-size:12px">Red:</span>
    <button type="button" class="maq-btn" data-red="" aria-pressed="true">Todas</button>
    <?php foreach ($redes as $r) if ($r['activo'] && aps_de_red($r['aps'])): ?><button type="button" class="maq-btn" data-red="<?= e($r['ssid']) ?>" aria-pressed="false"><?= e($r['ssid']) ?></button><?php endif; ?>
    <span class="sep"></span>
    <span class="tenue" style="font-size:12px">Mostrar:</span>
    <button type="button" class="maq-btn" data-capa="aps" aria-pressed="true">APs</button>
    <button type="button" class="maq-btn" data-capa="nombres" aria-pressed="true">Personas</button>
    <button type="button" class="maq-btn" data-capa="impresoras" aria-pressed="true">Impresoras</button>
    <span class="sep"></span>
    <button type="button" class="maq-btn" data-fachada aria-pressed="false" title="Ver la bodega por fuera: muros, techo y parqueadero">Ver por fuera</button>
    <button type="button" class="maq-btn" data-mover aria-pressed="false" title="Arrastra cada AP a su sitio: queda guardado">Mover APs</button>
  </div>
  <?php if (!$hay_planos): ?><div class="aviso">Falta subir los planos a <b>uploads/planos/</b> (piso1.png, piso2.png y maqueta.json). Mientras tanto se ve sin el dibujo.</div><?php endif; ?>
  <?php if (!aps_mapa_ok()): ?><div class="tenue" style="font-size:12px">Para poder mover los AP y que quede guardado, corre el SQL 84.</div><?php endif; ?>
  <div class="maq-escena"><div class="maq" id="maq">
    <?php foreach ([1, 2] as $pi): ?>
    <div class="piso p<?= $pi ?>" data-piso="<?= $pi ?>">
      <?php if ($hay_planos): ?><img src="wifi.php?plano=<?= $pi ?>" alt="" draggable="false"><?php endif; ?>
      <span class="piso-nombre"><?= $pi === 1 ? '1er piso' : '2do piso' ?></span>
      <?php if ($pi === 1): $fz = $cfg['fachada'] ?? []; ?>
      <?php $alto = (int)($fz['alto'] ?? 150); $porton = (float)($fz['porton'] ?? 12); ?>
      <div class="lote">
        <div class="reja"></div><div class="rayas"></div>
        <?php foreach ([[8, '#e8e8e8'], [11, '#c62828'], [14, '#ececec'], [17, '#2b2b2b'], [20, '#bdbdbd'], [23, '#f4f4f4'], [29, '#3a3a3a'], [32, '#d9d9d9'], [38, '#9e9e9e'], [44, '#ffffff'], [50, '#263238'], [56, '#e0e0e0']] as [$cx, $cc]): ?><div class="carro" style="left:<?= $cx ?>%;top:8%;background:<?= $cc ?>"></div><?php endforeach; ?>
        <div class="garita" style="left:<?= $porton + 9 ?>%;top:5%"></div>
      </div>
      <div class="muro m-n" style="--alto:<?= $alto ?>px">
        <div class="porton" style="left:<?= $porton ?>%" title="Portón"></div><div class="puerta" style="left:<?= $porton + 10 ?>%"></div>
        <div class="vidrio" style="left:<?= (float)($fz['vidrio'] ?? 33) ?>%" title="Entrada de vidrio · sala de ventas"></div>
      </div>
      <div class="muro m-s" style="--alto:<?= $alto ?>px"></div>
      <div class="muro m-o" style="--alto:<?= $alto ?>px"></div>
      <div class="muro m-e" style="--alto:<?= $alto ?>px"></div>
      <div class="techo" style="--alto:<?= $alto ?>px"></div>
      <?php endif; ?>
      <?php foreach (($cfg['puestos'] ?? []) as $pu): $pg = $guardados['puesto:' . $pu['nombre'] . '@' . $pu['x']] ?? null; if ((int)($pg['piso'] ?? $pu['piso']) !== $pi) continue; $pn = explode(' ', (string)$pu['nombre'], 2); ?>
      <?php $gm = $gente_mapa[$pu['nombre']] ?? null; ?>
      <<?= $gm ? 'a href="colaborador.php?id=' . (int)$gm['id'] . '" title="' . e($gm['nombre'] . ($gm['cargo'] || $gm['area'] ? ' · ' . trim($gm['cargo'] . ' ' . $gm['area']) : '') . ' · ' . $gm['equipos'] . ' equipo' . ($gm['equipos'] == 1 ? '' : 's') . ' a su nombre') . '"' : 'span' ?> class="mesa-nombre<?= $gm ? ' con-ficha' : '' ?>" data-clave="<?= e('puesto:' . $pu['nombre'] . '@' . $pu['x']) ?>" style="left:<?= (float)($pg['x'] ?? $pu['x']) ?>%;top:<?= (float)($pg['y'] ?? $pu['y']) ?>%<?= isset($pu['tam']) ? ';font-size:' . (0.48 * (float)$pu['tam']) . 'cqw' : '' ?>"><?= e($pn[0]) ?><?= isset($pn[1]) ? '<br>' . e($pn[1]) : '' ?><?= $gm ? '<i>' . (int)$gm['equipos'] . '</i>' : '' ?></<?= $gm ? 'a' : 'span' ?>>
      <?php endforeach; ?>
      <?php foreach (($cfg['impresoras'] ?? []) as $im): $ig = $guardados['impresora:' . $im['nombre']] ?? null; if ((int)($ig['piso'] ?? $im['piso']) !== $pi) continue; $ii = $impresoras_mapa[$im['nombre']] ?? null; ?>
      <a class="mesa-imp" data-clave="<?= e('impresora:' . $im['nombre']) ?>" href="<?= $ii ? 'item.php?id=' . (int)$ii : 'impresoras.php' ?>" title="<?= e('Impresora ' . $im['nombre'] . (!empty($im['nota']) ? ' · ' . $im['nota'] : '')) ?>" style="left:<?= (float)($ig['x'] ?? $im['x']) ?>%;top:<?= (float)($ig['y'] ?? $im['y']) ?>%"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v7H6z"/></svg><span><?= e($im['nombre']) ?></span></a>
      <?php endforeach; ?>
      <?php foreach ($mapa as $m) if ($m['piso'] === $pi): $off = isset($m['estado']) && !in_array($m['estado'], ['asignado', 'instalado', 'disponible'], true); ?>
      <div class="ap<?= !empty($m['sin_ubicar']) ? ' sin-ubicar' : '' ?>" style="left:<?= $m['x'] ?>%;top:<?= $m['y'] ?>%" data-nombre="<?= e($m['nombre']) ?>" data-redes="<?= e(implode('|', $m['redes'])) ?>">
        <div class="pin"><span class="nombre-ap"><?= e(preg_replace('/^Zone_/i', '', $m['nombre'])) ?></span><span class="punto" tabindex="0" role="button" aria-label="<?= e($m['nombre']) ?>"></span><span class="palo"></span>
          <div class="tip"><b><?= e($m['nombre']) ?></b><br><?= $pi === 1 ? '1er piso' : '2do piso' ?><?= !empty($m['ip']) ? ' · <span class="mono">' . e($m['ip']) . '</span>' : '' ?><br>Emite: <?= e(implode(', ', $m['redes'])) ?><?= !empty($m['sin_ubicar']) ? '<br><b style="color:var(--rojo)">Sin ubicar: usa "Mover APs"</b>' : '' ?><?= !empty($m['item']) ? '<br><a href="item.php?id=' . $m['item'] . '">Ver ficha</a>' : '' ?></div></div>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div></div>
  <div class="maq-giro" aria-label="Girar la maqueta">
    <button type="button" data-giro="fachada" title="Ver la bodega por fuera, desde el parqueadero" style="width:auto;border-radius:999px;padding:0 12px;font-size:13px">Ver fachada</button>
    <button type="button" data-giro="izq" title="Girar a la izquierda">⟲</button><button type="button" data-giro="der" title="Girar a la derecha">⟳</button>
    <button type="button" data-giro="mas" title="Acercar">+</button><button type="button" data-giro="menos" title="Alejar">−</button>
    <button type="button" data-giro="centro" title="Volver a la vista inicial">⌂</button>
  </div>
  <p class="tenue" style="font-size:12px;margin:4px 0 0">Arrastra para girarla · rueda del mouse para acercar · clic derecho o Shift + arrastrar para moverla de lado.</p>
</div>
<script>
(function () {
  var maq = document.getElementById('maq'); if (!maq) return;
  var botonesV = document.querySelectorAll('[data-vista]'), botonesR = document.querySelectorAll('[data-red]'), mover = document.querySelector('[data-mover]');
  function vista(v) {
    botonesV.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.vista === v); });
    maq.classList.toggle('plana', v !== '3d'); maq.parentNode.classList.toggle('plana', v !== '3d');
    maq.querySelectorAll('.piso').forEach(function (p) { p.hidden = v !== '3d' && p.dataset.piso !== v; });
    try { localStorage.setItem('maq_vista', v); } catch (e) {}
  }
  botonesV.forEach(function (b) { b.addEventListener('click', function () { if (b.dataset.vista === '3d' && mover.getAttribute('aria-pressed') === 'true') modoMover(false); vista(b.dataset.vista); }); });
  botonesR.forEach(function (b) { b.addEventListener('click', function () {
    botonesR.forEach(function (x) { x.setAttribute('aria-pressed', x === b); });
    maq.querySelectorAll('.ap').forEach(function (a) { a.classList.toggle('apagado', !!b.dataset.red && a.dataset.redes.split('|').indexOf(b.dataset.red) < 0); });
  }); });
  // mover: solo en un piso de frente; arrastras el punto y se guarda al soltar
  function modoMover(si) {
    mover.setAttribute('aria-pressed', si); maq.classList.toggle('moviendo', si);
    if (si && !maq.classList.contains('plana')) vista('1');
  }
  mover.addEventListener('click', function () { modoMover(mover.getAttribute('aria-pressed') !== 'true'); });
  maq.addEventListener('click', function (e) { if (maq.classList.contains('moviendo') && e.target.closest('a.mesa-nombre, a.mesa-imp')) e.preventDefault(); });
  maq.addEventListener('pointerdown', function (e) {
    var pt = e.target.closest('.punto, .mesa-nombre, .mesa-imp'); if (!pt || !maq.classList.contains('moviendo')) return;
    var ap = pt.classList.contains('punto') ? pt.closest('.ap') : pt, piso = ap.closest('.piso'); e.preventDefault(); pt.setPointerCapture(e.pointerId);
    function mov(ev) { var r = piso.getBoundingClientRect();
      ap.style.left = Math.max(0, Math.min(100, (ev.clientX - r.left) / r.width * 100)).toFixed(2) + '%';
      ap.style.top = Math.max(0, Math.min(100, (ev.clientY - r.top) / r.height * 100)).toFixed(2) + '%'; }
    function fin() { pt.removeEventListener('pointermove', mov); pt.removeEventListener('pointerup', fin); ap.classList.remove('sin-ubicar');
      var f = new FormData(); f.append('csrf', '<?= csrf() ?>'); f.append('accion', 'mapa'); f.append('nombre', ap.dataset.nombre || ap.dataset.clave);
      f.append('piso', piso.dataset.piso); f.append('x', parseFloat(ap.style.left)); f.append('y', parseFloat(ap.style.top));
      fetch('wifi.php', {method: 'POST', body: f, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (r) { if (!r.ok && r.msg) alert(r.msg); }); }
    pt.addEventListener('pointermove', mov); pt.addEventListener('pointerup', fin);
  });
  // girar la maqueta: arrastrar con el mouse o el dedo (solo en la vista 3D), y botones para girar y acercar
  var escena = maq.parentNode, est = {rx: 56, rz: -32, sc: .78};
  try { var g = JSON.parse(localStorage.getItem('maq_giro') || 'null'); if (g) est = g; } catch (e) {}
  function aplicar() {
    est.rx = Math.max(15, Math.min(85, est.rx)); est.sc = Math.max(.35, Math.min(3, est.sc));
    maq.style.setProperty('--rx', est.rx + 'deg'); maq.style.setProperty('--rz', est.rz + 'deg'); maq.style.setProperty('--sc', est.sc);
    maq.style.setProperty('--tx', (est.tx || 0) + 'px'); maq.style.setProperty('--ty', (est.ty || 0) + 'px');
    try { localStorage.setItem('maq_giro', JSON.stringify(est)); } catch (e) {}
  }
  aplicar();
  escena.addEventListener('pointerdown', function (e) {
    if (maq.classList.contains('plana') && !maq.classList.contains('moviendo') && !e.target.closest('.punto, .tip, a, button')) {
      var sx = escena.scrollLeft, sy = escena.scrollTop, px = e.clientX, py = e.clientY;
      escena.setPointerCapture(e.pointerId);
      function pan(ev) { escena.scrollLeft = sx - (ev.clientX - px); escena.scrollTop = sy - (ev.clientY - py); }
      function suelta() { escena.removeEventListener('pointermove', pan); escena.removeEventListener('pointerup', suelta); }
      escena.addEventListener('pointermove', pan); escena.addEventListener('pointerup', suelta); return;
    }
    if (maq.classList.contains('plana') || e.target.closest('.punto, .tip, a, button')) return;
    // arrastrar = girar; con clic derecho o Shift = mover la maqueta de lado
    var x0 = e.clientX, y0 = e.clientY, rz0 = est.rz, rx0 = est.rx, tx0 = est.tx || 0, ty0 = est.ty || 0, mueve = e.button === 2 || e.shiftKey;
    escena.setPointerCapture(e.pointerId); maq.classList.add('girando');
    function mov(ev) {
      if (mueve) { est.tx = tx0 + (ev.clientX - x0); est.ty = ty0 + (ev.clientY - y0); }
      else { est.rz = rz0 + (ev.clientX - x0) * .35; est.rx = rx0 - (ev.clientY - y0) * .25; }
      aplicar();
    }
    function fin() { escena.removeEventListener('pointermove', mov); escena.removeEventListener('pointerup', fin); escena.removeEventListener('pointercancel', fin); maq.classList.remove('girando'); }
    escena.addEventListener('pointermove', mov); escena.addEventListener('pointerup', fin); escena.addEventListener('pointercancel', fin);
  });
  var bf = document.querySelector('[data-fachada]'), zp = 1;
  escena.addEventListener('contextmenu', function (e) { if (!maq.classList.contains('plana')) e.preventDefault(); });
  // rueda del mouse: acercar / alejar (en 3D y de frente)
  escena.addEventListener('wheel', function (e) {
    e.preventDefault();
    var f = e.deltaY < 0 ? 1 : -1;
    if (maq.classList.contains('plana')) {
      var r = escena.getBoundingClientRect(), px = e.clientX - r.left + escena.scrollLeft, py = e.clientY - r.top + escena.scrollTop, antes = zp;
      zp = Math.max(1, Math.min(5, zp * (f > 0 ? 1.2 : 1 / 1.2))); maq.style.setProperty('--zp', zp);
      var k = zp / antes; escena.scrollLeft = px * k - (e.clientX - r.left); escena.scrollTop = py * k - (e.clientY - r.top);
    } else { est.sc = est.sc * (f > 0 ? 1.1 : 1 / 1.1); aplicar(); }
  }, {passive: false});
  document.querySelectorAll('[data-giro]').forEach(function (b) { b.addEventListener('click', function () {
    var a = b.dataset.giro;
    if (maq.classList.contains('plana') && (a === 'mas' || a === 'menos')) {   // de frente: acercar el plano
      zp = Math.max(1, Math.min(4, zp + (a === 'mas' ? .5 : -.5))); maq.style.setProperty('--zp', zp); return;
    }
    if (a === 'izq') est.rz -= 45; if (a === 'der') est.rz += 45; if (a === 'mas') est.sc += .12; if (a === 'menos') est.sc -= .12;
    if (a === 'centro') { est = {rx: 56, rz: -32, sc: .78, tx: 0, ty: 0}; zp = 1; maq.style.setProperty('--zp', 1); }
    if (a === 'fachada') { est = {rx: 66, rz: 160, sc: .66, tx: 0, ty: 0}; fachada(true); }
    if (a === 'centro') fachada(false);
    if (maq.classList.contains('plana')) vista('3d');
    aplicar();
  }); });
  // por fuera: muros completos, techo y parqueadero (los AP se esconden); por dentro: muro bajo y se ven los AP
  function fachada(si) { bf.setAttribute('aria-pressed', si); bf.textContent = si ? 'Ver por dentro' : 'Ver por fuera'; maq.classList.toggle('exterior', si); }
  bf.addEventListener('click', function () { fachada(bf.getAttribute('aria-pressed') !== 'true'); });
  // capas: APs, personas e impresoras se prenden y apagan por separado (y se recuerda)
  document.querySelectorAll('[data-capa]').forEach(function (b) {
    function poner(si) { b.setAttribute('aria-pressed', si); maq.classList.toggle('sin-' + b.dataset.capa, !si); try { localStorage.setItem('maq_capa_' + b.dataset.capa, si ? '1' : '0'); } catch (e) {} }
    b.addEventListener('click', function () { poner(b.getAttribute('aria-pressed') !== 'true'); });
    try { if (localStorage.getItem('maq_capa_' + b.dataset.capa) === '0') poner(false); } catch (e) {}
  });
  try { var v = localStorage.getItem('maq_vista'); if (v) vista(v); } catch (e) {}
})();
</script>
<?php endif; ?>

<div class="tabla-envoltura" style="margin-bottom:16px"><table class="tabla">
  <thead><tr><th>Red (SSID)</th><th>Clave</th><th>Banda</th><th>Seguridad</th><th>APs que la emiten</th><th></th></tr></thead><tbody>
  <?php if (!$redes): ?><tr><td colspan="6" class="vacio">No hay redes registradas</td></tr><?php endif; ?>
  <?php foreach ($redes as $r): ?>
    <tr style="<?= $r['activo'] ? '' : 'opacity:.5' ?>"><td><b><?= e($r['ssid']) ?></b><?php if ($r['notas']): ?><small><?= e($r['notas']) ?></small><?php endif; ?></td>
      <td><?= campo_secreto('wifi', $r['id'], (bool)$r['clave_cifrada']) ?></td>
      <td><?= e($r['banda'] ?: '—') ?></td><td><?= e($r['seguridad'] ?: '—') ?></td><td><?php $porp = []; foreach (aps_de_red($r['aps']) as [$a, $pp]) $porp[$pp][] = $a;
        if (!$porp) echo '—';
        foreach ($porp as $pp => $l): ?><div style="margin:2px 0"><span class="chip-piso chip-piso-<?= $pp ?>"><?= $pp === 2 ? '2do piso' : '1er piso' ?></span><?php foreach ($l as $a): ?><span class="tm" style="margin:2px 2px 0 0;display:inline-block"><?= e(preg_replace('/^Zone_/i', '', $a)) ?></span><?php endforeach; ?></div><?php endforeach; ?></td>
      <td style="text-align:right;white-space:nowrap"><a class="btn btn-borde btn-sm" href="?ed=<?= $r['id'] ?>">Editar</a>
        <form method="post" style="display:inline"><?= csrf_campo() ?><input type="hidden" name="accion" value="activo"><input type="hidden" name="id" value="<?= $r['id'] ?>">
          <button class="btn btn-borde btn-sm"><?= $r['activo'] ? 'Ocultar' : 'Mostrar' ?></button></form></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>

<?php if ($edit): ?><div class="modal-fondo" data-cerrar="wifi.php"><?php endif; ?>
<form method="post" class="tarjeta<?= $edit ? ' modal-caja' : '' ?>" id="form"<?= $edit ? ' role="dialog" aria-modal="true"' : '' ?>><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $edit['id'] ?? 0 ?>">
  <?php if ($edit): ?><a class="modal-x" href="wifi.php" aria-label="Cerrar">×</a>
  <?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?><?php endif; ?>
  <h2><?= $edit ? 'Editar ' . e($edit['ssid']) : 'Nueva red' ?></h2>
  <div class="rejilla">
    <div class="campo"><label>SSID</label><input name="ssid" required value="<?= e($edit['ssid'] ?? '') ?>"></div>
    <div class="campo"><label>Clave<?= $edit ? ' (vacio = no cambia)' : '' ?></label><input type="password" name="clave" autocomplete="new-password"></div>
    <div class="campo"><label>Banda</label><input name="banda" value="<?= e($edit['banda'] ?? '') ?>" placeholder="2.4 + 5 GHz"></div>
    <div class="campo"><label>Seguridad</label><input name="seguridad" value="<?= e($edit['seguridad'] ?? '') ?>" placeholder="WPA2"></div>
    <div class="campo ancho"><label>APs que la emiten</label><input name="aps" value="<?= e($edit['aps'] ?? '') ?>"></div>
    <div class="campo ancho"><label>Notas</label><input name="notas" value="<?= e($edit['notas'] ?? '') ?>"></div>
  </div>
  <p><button class="btn btn-primario">Guardar</button><?php if ($edit): ?> <a class="btn btn-borde" href="wifi.php">Cancelar</a><?php endif; ?></p>
</form>
<?php if ($edit): ?></div><?php endif; ?>

<div class="dos-col">
  <div class="tabla-envoltura"><table class="tabla">
    <thead><tr><th colspan="4">Access points</th></tr></thead><tbody>
    <?php foreach ($aps as $a): ?>
      <tr><td class="mono"><a href="item.php?id=<?= $a['id'] ?>"><?= e($a['etiqueta']) ?></a></td><td><?= e(trim($a['marca'] . ' ' . $a['modelo'])) ?></td>
        <td class="mono"><?= e($a['ip'] ?: '—') ?></td><td><?= e($a['ubicacion'] ?: '—') ?> <?= chip_estado($a['estado']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$aps): ?><tr><td class="vacio">Sin access points</td></tr><?php endif; ?>
    </tbody></table></div>
  <div class="tarjeta"><h2>Ultimas consultas de claves</h2>
    <ul class="historial"><?php foreach ($log as $l): ?><li><time><?= fecha_hora($l['fecha']) ?></time><div><?= e($l['nombre']) ?> · <?= e($l['tipo']) ?> #<?= $l['ref_id'] ?></div></li><?php endforeach; ?></ul>
    <?php if (!$log): ?><div class="tenue">Nadie ha consultado claves</div><?php endif; ?></div>
</div>
<?php require __DIR__ . '/inc/footer.php';
