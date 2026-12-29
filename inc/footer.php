<?php if (function_exists('usuario') && usuario() && function_exists('puede') && puede('tareas')) { try { require __DIR__ . '/tarea_rapida.php'; } catch (Throwable $e) { } } ?>
<?php // los avisos de tareas por correo salen aunque el cron de Hestia no este (maximo cada 20 min, despues de responder)
if (function_exists('usuario') && usuario()) { try { require_once __DIR__ . '/tareas_avisos.php'; avisos_tareas_al_usar(); } catch (Throwable $e) { } } ?>
    </main>
  </div>
</div>
<script src="assets/app.js?v=19"></script>
</body>
</html>
