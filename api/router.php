<?php
// API interna:  index.php?api=accion
declare(strict_types=1);

require __DIR__ . '/landing.php';
require __DIR__ . '/mapa.php';
require __DIR__ . '/chat.php';
require __DIR__ . '/personas.php';
require __DIR__ . '/avisos.php';
require __DIR__ . '/sync.php';

// Cada función responde y termina si la acción es suya; si no, sigue la siguiente.
$accion = is_string($_GET['api']) ? $_GET['api'] : '';
try {
    // ----- Público: disponible sin registrarse -----
    apiEstadoPublico($accion);
    apiMapaPublico($accion);

    // ----- Privado: requiere sesión -----
    apiSync($accion);
    apiPersonas($accion);
    apiLeerAviso($accion);

        // A partir de aquí: solo POST con token CSRF
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            responder(['ok' => false, 'error' => 'Método no permitido'], 405);
        }
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!hash_equals($_SESSION['csrf'], $token)) {
            responder(['ok' => false, 'error' => 'Token no válido. Recarga la página.'], 403);
        }

    apiEntrada($accion);

    $u = usuarioActual();

    apiChat($accion, $u);
    apiMapa($accion, $u);
    apiAvisos($accion, $u);

        responder(['ok' => false, 'error' => 'Acción desconocida'], 404);
    } catch (PDOException $e) {
        error_log('HelpConnection: ' . $e->getMessage());      // el detalle queda en el log, no en pantalla
        responder(['ok' => false, 'error' => 'Base de datos no disponible. Revisa MySQL y database.sql.'], 503);
    }
