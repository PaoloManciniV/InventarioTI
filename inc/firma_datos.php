<?php
// nombre y cedula de quien firma: si el acta ya los trae, solo se muestran (la persona solo firma)
$f_nom = trim((string)($_POST['firma_nombre'] ?? $a['colaborador']));
$f_ced = trim((string)($_POST['firma_cedula'] ?? $a['cedula']));
if (mb_strlen($f_nom) >= 5 && strlen(preg_replace('/[^0-9A-Za-z]/', '', $f_ced)) >= 5): ?>
  <input type="hidden" name="firma_nombre" value="<?= e($f_nom) ?>"><input type="hidden" name="firma_cedula" value="<?= e($f_ced) ?>">
  <p style="margin:0 0 12px"><b><?= e($f_nom) ?></b> · CC <?= e($f_ced) ?></p>
<?php else: ?>
  <div class="rejilla" style="margin-bottom:12px">
    <div class="campo"><label>Nombre completo</label><input name="firma_nombre" required value="<?= e($f_nom) ?>"></div>
    <div class="campo"><label>Cédula</label><input name="firma_cedula" required inputmode="numeric" value="<?= e($f_ced) ?>"></div>
  </div>
<?php endif; ?>
