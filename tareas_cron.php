<?php
// lo corre el cron de Hestia cada hora:  php /ruta/a/inventarioti/tareas_cron.php
// (si el cron no esta, los avisos igual salen solos cuando alguien usa el sistema; ver inc/tareas_avisos.php)
// desde el navegador no hace nada
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/config.php';
require_once __DIR__ . '/inc/tareas_avisos.php';
$log = correr_avisos_tareas();
echo implode("\n", $log) . "\n";
