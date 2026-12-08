<?php declare(strict_types=1); ?>
<main>
  <div class="landing">
    <section>
      <div class="etiqueta-hero"><?= icono('escudo') ?> <?= e(NOMBRE_NODO) ?> · Red comunitaria</div>
      <h1>No estás solo.<br><span>Tu comunidad sigue conectada.</span></h1>
      <p class="intro">Aunque no haya Internet, aquí puedes avisar que estás a salvo, pedir ayuda y encontrar zonas seguras. Conéctate para avisar que estás a salvo, pedir ayuda y encontrar zonas seguras.</p>
      <div class="metricas">
        <div class="metrica"><strong id="mLinea">–</strong><small>usuarios activos</small></div>
        <div class="metrica"><strong id="mSalvo">–</strong><small>a salvo</small></div>
        <div class="metrica"><strong id="mReportes">–</strong><small>avisos activos</small></div>
      </div>
      <ul class="pasos">
        <li><?= icono('mapa') ?><span><b>Mapa de El Salvador</b> con zonas seguras, señal, salud y agua.</span></li>
        <li><?= icono('personas') ?><span><b>Encuentra a los tuyos:</b> mira quién avisó que está a salvo.</span></li>
        <li><?= icono('senal') ?><span><b>Resiste cortes:</b> tus mensajes esperan y se envían al volver la señal.</span></li>
      </ul>
    </section>
    <section class="tarjeta">
      <h2>Entrar a la red</h2>
      <p class="nota">Tres datos, sin contraseñas.</p>
      <form id="formEntrar">
        <div><label for="alias">Nombre o alias</label>
          <input id="alias" name="alias" maxlength="30" required autocomplete="nickname" placeholder="Ej. Marta R."></div>
        <div><label for="departamento">Departamento</label>
          <select id="departamento" name="departamento" required><option value="">Elige tu departamento</option><?= opcionesDepto() ?></select></div>
        <div><label for="comunidad">Colonia, cantón o comunidad</label>
          <input id="comunidad" name="comunidad" maxlength="40" required placeholder="Ej. Col. Las Flores"></div>
        <button class="btn-primario" type="submit">Conectarme ahora</button>
        <div class="error" id="errorEntrar" role="alert"></div>
        <p class="nota">Los nombres no se verifican y lo que publiques lo ve toda la red. No compartas datos sensibles.</p>
      </form>
    </section>
  </div>
  <div class="publico">
    <section><h2>Mapa de apoyo</h2><p class="nota">Puedes consultarlo sin registrarte. Para agregar lugares, entra a la red.</p>
      <?php require __DIR__ . '/partes/mapa_cuerpo.php'; ?>
    </section>
    <section>
      <?php require __DIR__ . '/partes/numeros.php'; ?>
    </section>
  </div>
</main>
