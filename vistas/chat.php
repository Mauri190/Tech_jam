<?php declare(strict_types=1); ?>
<section class="vista activo" id="vChat" aria-label="Página de chat">
  <div class="panel-titulo">
    <h2>Chat comunitario</h2>
    <label class="selector-canal" for="canalChat">Canal
      <select id="canalChat" aria-label="Seleccionar canal de chat">
        <option value="general">General</option><option value="ayuda">Ayuda</option><option value="info">Información</option>
        <?php foreach (DEPARTAMENTOS as $d): ?><option value="<?= e($d) ?>"><?= e($d) ?></option><?php endforeach; ?>
      </select>
    </label>
    <div class="chips" id="filtros">
      <button type="button" data-f="todos" aria-pressed="true">Todos</button>
      <button type="button" data-f="ayuda" aria-pressed="false">Ayuda</button>
      <button type="button" data-f="info" aria-pressed="false">Info</button>
      <button type="button" data-f="normal" aria-pressed="false">Normal</button>
    </div>
  </div>
  <div class="lista" id="chat" aria-live="polite"></div>
  <form class="redactor" id="formMensaje">
    <div class="barra">
      <fieldset class="urgencias" aria-label="Urgencia">
        <label><input type="radio" name="urgencia" value="normal" checked><span>Normal</span></label>
        <label><input type="radio" name="urgencia" value="ayuda"><span>Ayuda</span></label>
        <label><input type="radio" name="urgencia" value="info"><span>Info</span></label>
      </fieldset>
      <?= selectorFoto('fotoChat') ?>
    </div>
    <div class="fila">
      <input id="texto" maxlength="500" placeholder="Escribe… usa @ para mencionar a alguien" aria-label="Mensaje" autocomplete="off" list="menciones">
      <datalist id="menciones"></datalist>
      <button class="btn-primario" type="submit">Enviar</button>
    </div>
    <p class="nota">Puedes mencionar a una persona escribiendo @ seguido de su alias.</p>
  </form>
</section>
