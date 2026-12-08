<?php declare(strict_types=1); ?>
<div class="mapa-cuerpo">
  <div class="chips leyenda" id="capas">
    <button type="button" data-capa="segura" aria-pressed="true">Zonas seguras</button>
    <button type="button" data-capa="senal" aria-pressed="true">Con señal</button>
    <button type="button" data-capa="sin_senal" aria-pressed="true">Sin señal</button>
    <button type="button" data-capa="riesgo" aria-pressed="true">Zona de riesgo</button>
    <button type="button" data-capa="salud" aria-pressed="true">Salud</button>
    <button type="button" data-capa="agua" aria-pressed="true">Agua</button>
  </div>
  <div class="herramientas">
<?php if ($usuario): ?>
    <button type="button" class="btn-primario" id="agregar" aria-pressed="false">+ Agregar zona o punto</button>
<?php endif; ?>
    <p class="nota" id="modoMapa">Cargando mapa…</p>
  </div>
  <div class="mapa" id="mapa" role="region" aria-label="Mapa de El Salvador"></div>
  <p class="nota" id="ayudaMapa">Toca el mapa para marcar dónde estás. No se envía a nadie.</p>
  <div class="ubicador">
    <label for="aqui">Estoy en</label>
    <select id="aqui"><?= opcionesDepto($usuario['departamento'] ?? 'San Salvador') ?></select>
  </div>
  <div class="ficha" id="ficha" aria-live="polite">Toca un punto del mapa para ver sus detalles.</div>
  <h3>Lo más cercano a ti</h3>
  <div class="cercanos" id="cercanos"></div>
  <p class="nota">Distancias en línea recta, no son rutas. Los puntos con borde punteado los agregó un vecino y no están verificados: no aparecen en esta lista hasta que dos personas los confirmen.</p>
</div>
