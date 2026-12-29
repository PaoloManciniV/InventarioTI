<?php
// encabezado y menu lateral
// antes de incluir definir $titulo y $menu
require_once __DIR__ . '/iconos.php';
$u = usuario();
$pend = (int)db()->query("SELECT COUNT(*) FROM actas WHERE estado = 'pendiente'")->fetchColumn();
if (es_admin()) cifrar_pendientes();
$menu = $menu ?? '';
// menu: nombres sencillos y agrupados; lo que se usa poco va en "Más"
$enlaces = [
    'inicio' => ['index.php', 'Inicio', 'inicio'],
    'tareas' => ['tareas.php', 'Mis tareas', 'tareas'],
    'firma' => ['firma.php', 'Firmar', 'firma'],
    'solicitudes' => ['solicitudes.php', 'Solicitudes', 'solicitudes'],
    'items' => ['items.php', 'Equipos', 'items'],
    'colaboradores' => ['colaboradores.php', 'Personas', 'colaboradores'],
    'actas' => ['actas.php', 'Entregas (actas)', 'actas'],
    'mant' => ['mantenimientos.php', 'Mantenimientos', 'mant'],
    'impresoras' => ['impresoras.php', 'Impresoras', 'impresoras'],
    'red' => ['red.php', 'IPs y extensiones', 'red'],
    'wifi' => ['wifi.php', 'Redes WiFi', 'wifi'],
    'copias' => ['copias.php', 'Copia de seguridad', 'copias'],
    'web' => ['pagina_web.php', 'Página web', 'web'],
    'informe' => ['informe.php', 'Informe anual', 'informe'],
    'herramientas' => ['herramientas.php', 'Herramientas', 'herramientas'],
    'importar' => ['importar.php', 'Importar Excel', 'importar'],
    'config' => ['config_panel.php', 'Configuración', 'config'],
];
$grupos_menu = [
    'día a día' => ['inicio', 'tareas', 'firma', 'solicitudes'],
    'equipos' => ['items', 'colaboradores', 'actas', 'mant', 'impresoras'],
    'red' => ['red', 'wifi'],
    'más' => ['copias', 'web', 'informe', 'herramientas', 'importar', 'config'],
];
// el menu solo muestra los modulos que el usuario tiene permitidos
if (!puede('herramientas') && puede('contactos')) $enlaces['herramientas'] = ['herramientas.php?ver=contactos', 'Contactos de soporte', 'contactos'];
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
<link rel="stylesheet" href="assets/app.css?v=39">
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
        <a href="<?= $href ?>" class="<?= $menu === $k ? 'activo' : '' ?>"><span class="ico"><?= icono($ico) ?></span><?= $txt ?>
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
      <?php if (puede('tareas')): ?><button type="button" class="btn btn-borde" data-notas-panel title="Tus notas: se abren a un lado y se guardan solas (Alt+N)">📝 Notas</button><?php endif; ?>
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
        'items' => 'Escribe arriba para buscar. Clic en un equipo para ver su hoja de vida. Para registrar uno: + Nuevo item.',
        'colaboradores' => 'Clic en una persona para ver sus equipos y sus actas.',
        'actas' => 'Toda entrega, préstamo o devolución queda en un acta firmada. Nueva: + Entrega o Devolución.',
        'firma' => 'Abre el acta y pásale el celular a la persona para que firme con el dedo.',
        'mant' => 'En rojo, los vencidos. Al terminar uno, regístralo para que quede en la hoja de vida.',
        'red' => 'Escribe la IP (ej. 107) y dale Buscar. Verde: libre · Rojo: repetida.',
        'impresoras' => 'Aquí se registra cada cambio de tóner y cada reparación.',
        'tareas' => 'Marca la casilla al terminar. Si no alcanzas, ábrela y transfiérela.',
        'solicitudes' => 'Radicar → aprobación → imprimir → entregar a administración.',
        'copias' => 'Después de copiar al disco: doble clic en REPORTAR_COPIA.bat.',
    ];
    // solo en la pagina principal del modulo (no en la ficha ni al editar)
    if (isset($ayudas[$menu]) && isset($enlaces[$menu]) && basename($_SERVER['SCRIPT_NAME']) === strtok($enlaces[$menu][0], '?') && empty($_GET['ver']) && empty($_GET['ed'])): ?><div class="ayuda" data-ayuda="<?= e($menu) ?>"><?= icono('info', 16) ?><span><?= e($ayudas[$menu]) ?></span><button type="button" aria-label="Ocultar esta ayuda" title="Ocultar" onclick="try{localStorage.setItem('ayuda_'+this.parentNode.dataset.ayuda,'1')}catch(e){}this.parentNode.remove()">×</button></div>
    <script>try{if(localStorage.getItem('ayuda_<?= e($menu) ?>'))document.querySelector('[data-ayuda]').remove()}catch(e){}</script><?php endif; ?>
    <?php if ($f = flash()): ?><div class="aviso aviso-<?= e($f[1]) ?>" data-flash><?= e($f[0]) ?></div><?php endif; ?>
    <?php // en todas las paginas: alerta si tengo tareas vencidas o para hoy, o si las que mande estan vencidas
    if (puede('tareas') && basename($_SERVER['SCRIPT_NAME']) !== 'tareas.php') {
        try {
            require_once __DIR__ . '/tareas.php';
            $al_uid = (int)usuario()['id'];
            $al_v = $al_h = 0;
            foreach (pendientes_de($al_uid) as $al_t) {
                if (tarea_vencida($al_t)) $al_v++;
                elseif ($al_t['vence'] && substr($al_t['vence'], 0, 10) === date('Y-m-d')) $al_h++;
            }
            $al_m = count(array_filter(mandadas_por($al_uid), fn($x) => !$x['hecha'] && tarea_vencida($x)));
            if ($al_v || $al_h || $al_m) {
                $al_p = [];
                if ($al_v) $al_p[] = '<b>' . $al_v . ' tarea' . ($al_v === 1 ? ' vencida' : 's vencidas') . '</b>';
                if ($al_h) $al_p[] = $al_h . ' para hoy';
                $al_txt = $al_p ? 'Tienes ' . implode(' y ', $al_p) : '';
                if ($al_m) $al_txt .= ($al_txt ? ' · ' : '') . '<b>' . $al_m . '</b> que mandaste ' . ($al_m === 1 ? 'está vencida' : 'están vencidas');
                $al_firma = $al_v . '-' . $al_h . '-' . $al_m . '-' . date('YmdH');
                echo '<div class="aviso ' . ($al_v || $al_m ? 'aviso-error alerta-tareas-urgente' : 'aviso-info') . '" data-alerta-tareas="' . $al_firma . '" style="display:flex;align-items:center;gap:10px">'
                    . '<span style="font-size:18px">' . ($al_v || $al_m ? '🔴' : '⏰') . '</span><span style="flex:1">' . $al_txt . '.</span>'
                    . '<a class="btn btn-sm ' . ($al_v || $al_m ? 'btn-primario' : 'btn-borde') . '" href="tareas.php' . ($al_v || $al_h ? '?vista=mias' : '?vista=mande') . '">Ver tareas</a>'
                    . '<button type="button" class="btn btn-sm btn-borde" title="Ocultar por una hora" onclick="try{localStorage.setItem(\'alerta_tareas\',this.parentNode.dataset.alertaTareas)}catch(e){}this.parentNode.remove()">×</button></div>'
                    . '<script>try{var a=document.querySelector("[data-alerta-tareas]");if(localStorage.getItem("alerta_tareas")===a.dataset.alertaTareas)a.remove()}catch(e){}</script>';
            }
        } catch (Throwable $t) { }
    }
    // en la vista general: aviso si la copia de seguridad esta atrasada
    if ($menu === 'inicio' && puede('copias')) {
        try {
            require_once __DIR__ . '/copias.php';
            $uc = ultima_copia();
            if (copia_atrasada($uc)) {
                echo '<div class="aviso aviso-error"><b>Copia de seguridad atrasada:</b> ' . ($uc ? 'la última fue el ' . e(fecha_hora($uc['fecha'])) . ' y la siguiente era a más tardar el ' . date('d/m/Y', strtotime(copia_limite($uc['fecha']))) : 'todavía no hay ninguna registrada') . '. <a href="copias.php">Ver copias</a></div>';
            }
        } catch (Throwable $t) { }
    } ?>
