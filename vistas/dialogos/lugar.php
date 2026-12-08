<?php declare(strict_types=1); ?>
<dialog id="dlgLugar" aria-labelledby="lugarTitulo">
  <h2 id="lugarTitulo">Agregar un lugar</h2>
  <p class="nota">Se mostrará como <b>sin verificar</b>. Agrega solo lugares que conozcas y que puedan recibir personas.</p>
  <form id="formLugar">
    <select name="tipo" aria-label="Tipo de lugar">
      <option value="segura">Refugio o zona segura</option><option value="senal">Punto con señal</option><option value="sin_senal">Zona sin señal</option>
      <option value="riesgo">Zona de riesgo</option><option value="salud">Atención de salud</option><option value="agua">Agua</option>
    </select>
    <input name="nombre" maxlength="80" required placeholder="Nombre del lugar" aria-label="Nombre">
    <textarea name="detalle" maxlength="200" rows="3" required placeholder="Describe el riesgo o agrega referencias, capacidad, horario…" aria-label="Detalle"></textarea>
    <?= selectorFoto('fotoLugar') ?>
    <p class="nota">La foto del lugar será visible para cualquiera en la red. Evita mostrar rostros sin permiso.</p>
    <button class="btn-primario" type="submit">Publicar en el mapa</button>
    <button type="button" id="lugarCancelar">Cancelar</button>
  </form>
</dialog>
