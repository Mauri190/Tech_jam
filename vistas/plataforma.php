<?php declare(strict_types=1); ?>
<?php require __DIR__ . '/seguridad.php'; ?>
<nav class="tabs" aria-label="Páginas de Help Connection">
  <button type="button" data-vista="vChat" aria-pressed="true"><?= icono('chat') ?> Chat</button>
  <button type="button" data-vista="vMapa" aria-pressed="false"><?= icono('mapa') ?> Mapa</button>
  <button type="button" data-vista="vPersonas" aria-pressed="false"><?= icono('personas') ?> Personas</button>
  <button type="button" data-vista="vGuia" aria-pressed="false"><?= icono('guia') ?> Guía</button>
  <button type="button" class="solo-movil" data-vista="tablon" aria-pressed="false"><span>Avisos (<span id="numActivos">0</span>)</span></button>
</nav>
<main class="app" id="app">
  <div class="panel">
<?php
require __DIR__ . '/chat.php';
require __DIR__ . '/mapa.php';
require __DIR__ . '/personas.php';
require __DIR__ . '/guia.php';
?>
  </div>

<?php require __DIR__ . '/avisos.php'; ?>
</main>

<?php
require __DIR__ . '/dialogos/aviso_chat.php';
require __DIR__ . '/dialogos/sos.php';
require __DIR__ . '/dialogos/lugar.php';
?>
