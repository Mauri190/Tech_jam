<?php
// Fotos:  index.php?foto=ID
declare(strict_types=1);

if (isset($_GET['foto'])) {
    $id = is_string($_GET['foto']) ? $_GET['foto'] : '';
    $conSesion = !empty($_SESSION['usuario']);
    session_write_close();
    try {
        // Las fotos de lugares del mapa son públicas; las demás requieren haber entrado.
        $q = db()->prepare(
            'SELECT datos, EXISTS(SELECT 1 FROM puntos_mapa p WHERE p.foto_id = f.id) AS publica
             FROM fotos f WHERE f.id = ?'
        );
        $q->execute([$id]);
        $foto = $q->fetch();
    } catch (PDOException $ex) {
        error_log('HelpConnection: ' . $ex->getMessage());
        http_response_code(503);
        exit;
    }
    if (!$foto || (!$foto['publica'] && !$conSesion)) {
        http_response_code(404);
        exit;
    }
    header_remove('Pragma');
    header_remove('Expires');
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'");
    echo $foto['datos'];
    exit;
}
