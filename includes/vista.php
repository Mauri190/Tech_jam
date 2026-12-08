<?php
// Ayudas para pintar el HTML
declare(strict_types=1);

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
function icono(string $n): string
{
    return '<svg class="ico" aria-hidden="true"><use href="#i-' . $n . '"/></svg>';
}
function selectorFoto(string $id): string
{
    return '<div class="adjunto"><input type="file" accept="image/*" id="' . $id . '">'
        . '<label for="' . $id . '">' . icono('camara') . ' Foto</label>'
        . '<img id="' . $id . 'Vista" alt="Vista previa" hidden>'
        . '<button type="button" id="' . $id . 'Quitar" hidden>Quitar</button></div>';
}
function opcionesDepto(string $actual = ''): string
{
    $h = '';
    foreach (DEPARTAMENTOS as $d) {
        $h .= '<option' . ($d === $actual ? ' selected' : '') . '>' . e($d) . '</option>';
    }
    return $h;
}

/** Ruta de un archivo CSS/JS con su fecha, para que el navegador no use una copia vieja. */
function recurso(string $ruta): string
{
    return $ruta . '?v=' . filemtime(dirname(__DIR__) . '/' . $ruta);
}
