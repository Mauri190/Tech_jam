<?php
/**
 * RedVecinal El Salvador · Red comunitaria de emergencia (MVP)
 * Punto de entrada: carga la configuración y reparte hacia fotos, API o vista.
 * La estructura de carpetas está explicada en LEEME.txt.
 * Sin CDN, sin fuentes ni mapas externos: funciona sin Internet.
 * Mapa: Leaflet (BSD-2) incluido en js/leaflet.js. Base sin conexión: Natural Earth
 * (dominio público). Calles detalladas: OpenStreetMap, solo cuando hay Internet.
 */
declare(strict_types=1);

require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/sesion.php';
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/funciones.php';

if (isset($_GET['foto'])) {
    require __DIR__ . '/api/fotos.php';
}
if (isset($_GET['api'])) {
    require __DIR__ . '/api/router.php';
}

// ---------------- Vista ----------------
$usuario = $_SESSION['usuario'] ?? null;
if ($usuario && !isset($usuario['departamento'])) {        // sesión de la versión anterior
    unset($_SESSION['usuario']);
    $usuario = null;
}
$nonce = base64_encode(random_bytes(16));
$origenCalles = URL_CALLES === '' ? '' : ' https://' . parse_url(URL_CALLES, PHP_URL_HOST);
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; img-src 'self' data: blob:$origenCalles; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');
require __DIR__ . '/includes/vista.php';
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#31513f">
<title>Help Connection · Red comunitaria de El Salvador</title>
<link rel="icon" href="data:,">
<?php foreach (['leaflet', 'base', 'landing', 'plataforma', 'chat', 'tarjetas', 'mapa', 'fotos', 'guia', 'dialogos', 'responsive'] as $css): ?>
<link rel="stylesheet" nonce="<?= e($nonce) ?>" href="<?= e(recurso("css/$css.css")) ?>">
<?php endforeach; ?>
</head>
<body class="<?= $usuario ? 'en-app' : '' ?>">

<?php
require __DIR__ . '/vistas/partes/iconos.php';
require __DIR__ . '/vistas/partes/encabezado.php';
require __DIR__ . ($usuario ? '/vistas/plataforma.php' : '/vistas/landing.php');
require __DIR__ . '/vistas/dialogos/visor.php';
?>

<script nonce="<?= e($nonce) ?>">
// Datos que PHP entrega al JavaScript.
const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
const YO = <?= json_encode($usuario ? (int) $usuario['id'] : null) ?>;
const MI_DEPARTAMENTO = <?= json_encode($usuario['departamento'] ?? 'general') ?>;
const URL_CALLES = <?= json_encode(URL_CALLES) ?>;
</script>
<?php
$scripts = ['leaflet', 'datos-mapa', 'comun', 'mapa'];
$scripts = array_merge($scripts, $usuario ? ['cola', 'chat', 'personas', 'avisos', 'app'] : ['landing']);
$scripts[] = 'inicio';
foreach ($scripts as $js): ?>
<script nonce="<?= e($nonce) ?>" src="<?= e(recurso("js/$js.js")) ?>"></script>
<?php endforeach; ?>
</body>
</html>
