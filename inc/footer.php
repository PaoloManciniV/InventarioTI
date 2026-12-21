<?php if (function_exists('usuario') && usuario() && function_exists('puede') && puede('tareas')) { try { require __DIR__ . '/tarea_rapida.php'; } catch (Throwable $e) { } } ?>
    </main>
  </div>
</div>
<script src="assets/app.js?v=19"></script>
</body>
</html>
