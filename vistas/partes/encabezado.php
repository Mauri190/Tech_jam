<?php declare(strict_types=1); ?>
<header>
  <div class="marca"><img class="logo-img" src="<?= e(recurso('img/logo-icono.png')) ?>" alt="" width="48" height="48"><span>Help<b> Connection</b><small>El Salvador</small></span></div>
  <div class="estado lento" id="estado" role="status"><i></i><span id="estadoTexto">Conectando con Help Connection…</span></div>
  <div class="derecha">
    <button type="button" id="noche" aria-pressed="false"><?= icono('bateria') ?> Ahorro</button>
<?php if ($usuario): ?>
    <span class="quien"><?= e($usuario['alias']) ?> · <?= e($usuario['comunidad']) ?> · <b id="enLinea">–</b> en línea</span>
<?php endif; ?>

<?php if ($usuario): ?>
    <button type="button" id="salir">Salir</button>
<?php endif; ?>
  </div>
</header>
<?php if (MODO_DEMO): ?>
<div class="demo">DEMOSTRACIÓN: personas, avisos y ubicaciones son ficticios.</div>
<?php endif; ?>
