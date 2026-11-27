<?php
// encabezado y menu lateral
// antes de incluir definir $titulo y $menu
$u = usuario();
$pend = (int)db()->query("SELECT COUNT(*) FROM actas WHERE estado = 'pendiente'")->fetchColumn();
if (es_admin()) cifrar_pendientes();
$menu = $menu ?? '';
// menu: nombres sencillos y agrupados; lo que se usa poco va en "Más"
$enlaces = [
    'inicio' => ['index.php', 'Inicio', '🏠'],
    'tareas' => ['tareas.php', 'Mis tareas', '✅'],
    'firma' => ['firma.php', 'Firmar', '✍️'],
    'solicitudes' => ['solicitudes.php', 'Solicitudes', '📋'],
    'items' => ['items.php', 'Equipos', '📦'],
    'colaboradores' => ['colaboradores.php', 'Personas', '👤'],
    'actas' => ['actas.php', 'Entregas (actas)', '📝'],
    'mant' => ['mantenimientos.php', 'Mantenimientos', '🔧'],
    'impresoras' => ['impresoras.php', 'Impresoras', '🖨️'],
    'red' => ['red.php', 'IPs y extensiones', '🌐'],
    'wifi' => ['wifi.php', 'Redes WiFi', '📶'],
    'copias' => ['copias.php', 'Copia de seguridad', '💾'],
    'web' => ['pagina_web.php', 'Página web', '🛒'],
    'informe' => ['informe.php', 'Informe anual', '📊'],
    'herramientas' => ['herramientas.php', 'Herramientas', '🧰'],
    'importar' => ['importar.php', 'Importar Excel', '📥'],
    'config' => ['config_panel.php', 'Configuración', '⚙️'],
];
$grupos_menu = [
    'día a día' => ['inicio', 'tareas', 'firma', 'solicitudes'],
    'equipos' => ['items', 'colaboradores', 'actas', 'mant', 'impresoras'],
    'red' => ['red', 'wifi'],
    'más' => ['copias', 'web', 'informe', 'herramientas', 'importar', 'config'],
];
// el menu solo muestra los modulos que el usuario tiene permitidos
if (!puede('herramientas') && puede('contactos')) $enlaces['herramientas'] = ['herramientas.php?ver=contactos', 'Contactos de soporte', '☎️'];
foreach (array_keys($enlaces) as $k) {
    $mod = $k === 'firma' ? 'actas' : $k;
    if ($k === 'herramientas' && (puede('herramientas') || puede('contactos'))) continue;
    if (!puede($mod) || ($k === 'firma' && !es_admin())) unset($enlaces[$k]);
}
$puede_entregar = es_admin() && puede('actas');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#000000">
<title><?= e($titulo ?? 'Inventario') ?> · Inventario Agro-Costa</title>
<meta name="csrf" content="<?= csrf() ?>">
<script>try{if(localStorage.getItem("tema")==="claro")document.documentElement.setAttribute("data-tema","claro")}catch(e){}</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/app.css?v=36">
</head>
<body>
<div class="app">
  <aside class="lateral" id="lateral">
    <a class="marca" href="<?= e(primer_modulo() ?? 'index.php') ?>"><span class="logo">AC</span><span>inventario<small>agro-costa:~/sistemas$</small></span></a>
    <nav>
      <?php foreach ($grupos_menu as $g => $claves):
        $ks = array_values(array_filter($claves, fn($k) => isset($enlaces[$k])));
        if (!$ks) continue;
        $mas = $g === 'más'; ?>
        <?php if ($mas): ?><details class="nav-mas"<?= in_array($menu, $ks, true) ? ' open' : '' ?>><summary class="nav-titulo">más opciones</summary><?php else: ?><div class="nav-titulo"><?= $g ?></div><?php endif; ?>
        <?php foreach ($ks as $k): [$href, $txt, $ico] = $enlaces[$k]; ?>
        <a href="<?= $href ?>" class="<?= $menu === $k ? 'activo' : '' ?>"><span class="ico"><?= $ico ?></span><?= $txt ?>
          <?php if (($k === 'actas' || $k === 'firma') && $pend): ?><span class="badge"><?= $pend ?></span><?php endif; ?>
          <?php if ($k === 'mant' && ($venc = mant_vencidos_total())): ?><span class="badge"><?= $venc ?></span><?php endif; ?>
          <?php if ($k === 'solicitudes') { try { if ($ns = (int)db()->query("SELECT COUNT(*) FROM solicitudes WHERE estado IN ('por_aprobar','aprobada','pendiente','en_compra')")->fetchColumn()) echo '<span class="badge" title="Abiertas (sin recibir)">' . $ns . '</span>'; } catch (Throwable $e) { } } ?>
          <?php if ($k === 'tareas') { require_once __DIR__ . '/tareas.php'; if ($nt = tareas_urgentes((int)$u['id'])) echo '<span class="badge" title="Vencidas o para hoy">' . $nt . '</span>'; } ?></a>
        <?php endforeach; ?>
        <?php if ($mas): ?></details><?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <div class="lateral-pie">
      <div class="quien"><span class="avatar"><?= e(iniciales($u['nombre'])) ?></span>
        <div><b><?= e($u['nombre']) ?></b><small><?= $u['rol'] === 'admin' ? 'Administrador' : 'Consulta' ?> · <a href="cuenta.php">Mi cuenta</a></small></div></div>
      <a class="btn btn-sm btn-borde" href="logout.php">Cerrar sesion</a>
    </div>
  </aside>
  <div class="principal">
    <header class="barra">
      <button class="hamburguesa" onclick="document.getElementById('lateral').classList.toggle('abierto')">&#9776;</button>
      <?php if (puede('items')): ?><form class="buscador" action="items.php"><input name="q" placeholder="Buscar por etiqueta, serial, marca, modelo o persona..." value="<?= e($_GET['q'] ?? '') ?>"></form><?php else: ?><div class="buscador"></div><?php endif; ?>
      <button type="button" class="tema-btn" data-tema-toggle title="Cambiar modo claro / oscuro"><svg class="luna" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg><svg class="sol" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg></button>
      <?php if ($puede_entregar): ?>
        <a class="btn btn-borde" href="firma.php">Firmar</a>
        <a class="btn btn-borde" href="acta_nueva.php?tipo=entrega">Entregar</a>
      <?php endif; ?>
      <?php if (es_admin() && puede('items')): ?><a class="btn btn-primario" href="item.php">+ Nuevo item</a><?php endif; ?>
    </header>
    <?php if ($puede_entregar && $menu !== 'firma'): ?><a class="fab-firmar" href="firma.php">&#9997; Firmar<?= $pend ? ' <b>' . $pend . '</b>' : '' ?></a><?php endif; ?>
    <main class="contenido">
    <?php // ayuda corta de cada pagina (se puede cerrar y no vuelve a salir en ese navegador)
    $ayudas = [
        'items' => 'Aquí están <b>todos los equipos</b>. Escribe arriba para buscar y haz clic en uno para ver su hoja de vida. Para agregar uno, botón <b>+ Nuevo item</b>.',
        'colaboradores' => 'Las <b>personas</b> de la empresa y qué equipos tiene cada una. Haz clic en una persona para ver sus equipos y actas.',
        'actas' => 'Cada vez que se <b>entrega, presta o recibe</b> un equipo queda un acta firmada. Para hacer una nueva usa <b>+ Entrega</b> o <b>Devolución</b>.',
        'firma' => 'Actas que <b>esperan firma</b>. Abre una y pásale el celular a la persona para que firme con el dedo.',
        'mant' => 'Equipos a los que les toca <b>revisión</b>. En rojo los vencidos. Cuando termines uno, regístralo para que quede en su hoja de vida.',
        'red' => '<b>¿Buscas una IP?</b> Escríbela en el cuadro de abajo (por ejemplo 107) y dale Buscar. Verde = libre, rojo = repetida. Arriba cambias entre IPs, extensiones e IPs libres.',
        'wifi' => 'Las <b>redes WiFi</b> de la empresa, con su clave y desde dónde se emiten.',
        'impresoras' => 'Las <b>impresoras</b> por piso. Aquí se registra cada cambio de tóner y cada reparación.',
        'tareas' => 'Tus <b>pendientes</b>. Marca la casilla cuando termines; si no alcanzas, ábrela y transfiérela a un compañero.',
        'solicitudes' => 'Para <b>pedir algo a administración</b>: radica la solicitud, espera la aprobación, imprímela y entrégala.',
        'copias' => 'Después de hacer la copia al disco, dale doble clic a <b>REPORTAR_COPIA.bat</b> en el disco y aparece aquí.',
        'web' => 'Cada vez que el actualizador <b>sube el inventario a la página web</b> queda aquí, con la hora y quién lo hizo.',
        'informe' => 'Conteo de equipos por tipo para contabilidad. Se puede descargar en Excel.',
        'herramientas' => 'Programas, enlaces y generadores (firmas de correo, stickers). También los contactos de soporte.',
    ];
    if (isset($ayudas[$menu])): ?><div class="ayuda" data-ayuda="<?= e($menu) ?>"><span>💡</span><div><?= $ayudas[$menu] ?></div><button type="button" title="Ya entendí, no mostrar más" onclick="try{localStorage.setItem('ayuda_'+this.parentNode.dataset.ayuda,'1')}catch(e){}this.parentNode.remove()">Entendido</button></div>
    <script>try{if(localStorage.getItem('ayuda_<?= e($menu) ?>'))document.querySelector('[data-ayuda]').remove()}catch(e){}</script><?php endif; ?>
    <?php if ($f = flash()): ?><div class="aviso aviso-<?= e($f[1]) ?>" data-flash><?= e($f[0]) ?></div><?php endif; ?>
    <?php // en la vista general: aviso si la copia de seguridad esta atrasada
    if ($menu === 'inicio' && puede('copias')) {
        try {
            require_once __DIR__ . '/copias.php';
            $uc = ultima_copia();
            if (copia_atrasada($uc)) {
                echo '<div class="aviso aviso-error"><b>Copia de seguridad atrasada:</b> ' . ($uc ? 'la última fue el ' . e(fecha_hora($uc['fecha'])) . ' y la siguiente era a más tardar el ' . date('d/m/Y', strtotime(copia_limite($uc['fecha']))) : 'todavía no hay ninguna registrada') . '. <a href="copias.php">Ver copias</a></div>';
            }
        } catch (Throwable $t) { }
    } ?>
