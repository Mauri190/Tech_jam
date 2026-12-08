<?php
// Tablón de avisos y chat de cada aviso
declare(strict_types=1);

function apiLeerAviso(string $accion): void
{
    if ($accion === 'leer_aviso') {
        usuarioActual();
        session_write_close();
        $id = (int) ($_GET['id'] ?? 0);
        $desde = max(0, (int) ($_GET['desde'] ?? 0));
        $q = db()->prepare(
            'SELECT c.id, c.mensaje, u.alias, UNIX_TIMESTAMP(c.creado_en) AS ts, c.usuario_id
             FROM rv_aviso_chat c JOIN usuarios u ON u.id = c.usuario_id
             WHERE c.reporte_id = ? AND c.id > ? ORDER BY c.id ASC LIMIT 100'
        );
        $q->execute([$id, $desde]);
        responder(['ok' => true, 'mensajes' => $q->fetchAll()]);
    }
}

function apiAvisos(string $accion, array $u): void
{
    if ($accion === 'reporte') {
        $tipo = opcion('tipo', ['alerta', 'recurso', 'necesidad', 'via']);
        $titulo = campo('titulo', 100);
        $detalle = campo('detalle', 300, false);
        $zona = campo('zona', 40);
        $depto = opcion('departamento', DEPARTAMENTOS);
        limitar('reporte', 5, 60);
        db()->beginTransaction();
        $foto = guardarFoto($u['id']);
        db()->prepare(
            'INSERT INTO reportes_comunidad (usuario_id, tipo, titulo, detalle, zona, departamento, foto_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$u['id'], $tipo, $titulo, $detalle, $zona, $depto, $foto]);
        db()->commit();
        responder(['ok' => true]);
    }

    if ($accion === 'estado_aviso') {
        $id = (int) ($_POST['id'] ?? 0);
        $estado = opcion('estado', ['en_camino', 'informado']);
        db()->prepare(
            'INSERT INTO rv_aviso_estados (reporte_id, usuario_id, estado) SELECT id, ?, ? FROM reportes_comunidad WHERE id = ?
             ON DUPLICATE KEY UPDATE estado = VALUES(estado), actualizado_en = CURRENT_TIMESTAMP'
        )->execute([$u['id'], $estado, $id]);
        responder(['ok' => true]);
    }

    if ($accion === 'mensaje_aviso') {
        $id = (int) ($_POST['id'] ?? 0);
        $texto = campo('mensaje', 500);
        $q = db()->prepare('SELECT 1 FROM reportes_comunidad WHERE id = ?');
        $q->execute([$id]);
        if (!$q->fetchColumn()) responder(['ok' => false, 'error' => 'Aviso no encontrado'], 404);
        limitar('mensaje_aviso', 15, 30);
        db()->prepare('INSERT INTO rv_aviso_chat (reporte_id, usuario_id, mensaje) VALUES (?, ?, ?)')
            ->execute([$id, $u['id'], $texto]);
        responder(['ok' => true]);
    }

    if ($accion === 'confirmar') {                     // un voto por persona, nunca al propio
        $id = (int) ($_POST['id'] ?? 0);
        db()->prepare(
            "INSERT IGNORE INTO confirmaciones (reporte_id, usuario_id)
             SELECT id, ? FROM reportes_comunidad WHERE id = ? AND usuario_id <> ? AND estado = 'activo'"
        )->execute([$u['id'], $id, $u['id']]);
        responder(['ok' => true]);
    }

    if ($accion === 'resolver') {                      // solo el autor del reporte
        $q = db()->prepare("UPDATE reportes_comunidad SET estado = 'resuelto' WHERE id = ? AND usuario_id = ?");
        $q->execute([(int) ($_POST['id'] ?? 0), $u['id']]);
        responder(['ok' => $q->rowCount() > 0]);
    }
}
