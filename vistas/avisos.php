<?php declare(strict_types=1); ?>
<aside class="panel">
  <div class="panel-titulo"><h2>Tablón de alertas y recursos</h2></div>
  <details id="nuevoReporte">
    <summary>+ Publicar aviso</summary>
    <form id="formReporte">
      <select name="tipo" aria-label="Tipo de aviso">
        <option value="alerta">Alerta</option>
        <option value="recurso">Recurso disponible</option>
        <option value="necesidad">Necesidad</option>
        <option value="via">Estado de vía</option>
      </select>
      <input name="titulo" maxlength="100" required placeholder="Título breve" aria-label="Título">
      <textarea name="detalle" maxlength="300" rows="2" placeholder="Detalle (opcional)" aria-label="Detalle"></textarea>
      <select name="departamento" aria-label="Departamento"><?= opcionesDepto($usuario['departamento']) ?></select>
      <input name="zona" maxlength="40" required value="<?= e($usuario['comunidad']) ?>" aria-label="Lugar">
      <?= selectorFoto('fotoReporte') ?>
      <button class="btn-primario" type="submit">Publicar</button>
    </form>
  </details>
  <div class="lista" id="reportes"></div>
</aside>
