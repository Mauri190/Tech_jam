<?php
// Portada: contadores públicos, entrar y salir
declare(strict_types=1);

function apiEstadoPublico(string $accion): void
{
    if ($accion === 'estado') {
        $r = db()->query(
            "SELECT
              (SELECT COUNT(*) FROM usuarios WHERE ultima_actividad > NOW() - INTERVAL 2 MINUTE) AS en_linea,
              (SELECT COUNT(*) FROM usuarios WHERE estado_seguridad = 'a_salvo') AS a_salvo,
              (SELECT COUNT(*) FROM reportes_comunidad WHERE estado = 'activo') AS reportes"
        )->fetch();
        responder(['ok' => true] + array_map('intval', $r));
    }
}

function apiEntrada(string $accion): void
{
    if ($accion === 'entrar') {
        $alias = campo('alias', 30);
        $comunidad = campo('comunidad', 40);
        $depto = opcion('departamento', DEPARTAMENTOS);
        limitar('entrar', 5, 60);
        db()->prepare('INSERT INTO usuarios (alias, comunidad, departamento) VALUES (?, ?, ?)')
            ->execute([$alias, $comunidad, $depto]);
        $id = (int) db()->lastInsertId();
        session_regenerate_id(true);
        $_SESSION['usuario'] = ['id' => $id, 'alias' => $alias, 'comunidad' => $comunidad, 'departamento' => $depto];
        responder(['ok' => true]);
    }

    if ($accion === 'salir') {
        unset($_SESSION['usuario']);
        session_regenerate_id(true);
        responder(['ok' => true]);
    }
}
