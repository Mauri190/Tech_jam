<?php
// Sincronización: chat + tablón en una sola petición
declare(strict_types=1);

function apiSync(string $accion): void
{
    if ($accion === 'sync') {                          // chat + tablón en una sola petición
        $u = usuarioActual();
        session_write_close();                         // no bloquear otras peticiones
        db()->prepare('UPDATE usuarios SET ultima_actividad = NOW() WHERE id = ?')->execute([$u['id']]);

        $desde = max(0, (int) ($_GET['desde'] ?? 0));
        $columnas = 'SELECT m.id, m.mensaje, m.urgencia, m.foto_id AS foto, m.client_uid, m.usuario_id, u.alias, u.comunidad,
                            u.departamento, m.canal, UNIX_TIMESTAMP(m.creado_en) AS ts
                     FROM mensajes_chat m JOIN usuarios u ON u.id = m.usuario_id';
        if ($desde === 0) {                            // primera carga: últimos 100
            $mensajes = array_reverse(db()->query("$columnas ORDER BY m.id DESC LIMIT 100")->fetchAll());
        } else {
            $q = db()->prepare("$columnas WHERE m.id > ? ORDER BY m.id ASC LIMIT 100");
            $q->execute([$desde]);
            $mensajes = $q->fetchAll();
        }

        $q = db()->prepare(
            "SELECT r.id, r.tipo, r.titulo, r.detalle, r.zona, r.departamento, r.estado, r.foto_id AS foto, r.usuario_id, u.alias,
                    UNIX_TIMESTAMP(r.creado_en) AS ts,
                    (SELECT COUNT(*) FROM confirmaciones c WHERE c.reporte_id = r.id) AS confirmaciones,
                    (SELECT COUNT(*) FROM confirmaciones c WHERE c.reporte_id = r.id AND c.usuario_id = ?) AS confirmado,
                    (SELECT COUNT(*) FROM rv_aviso_estados s WHERE s.reporte_id = r.id AND s.estado = 'en_camino') AS en_camino,
                    (SELECT COUNT(*) FROM rv_aviso_estados s WHERE s.reporte_id = r.id AND s.estado = 'informado') AS informados,
                    (SELECT estado FROM rv_aviso_estados s WHERE s.reporte_id = r.id AND s.usuario_id = ? LIMIT 1) AS mi_estado_aviso
             FROM reportes_comunidad r JOIN usuarios u ON u.id = r.usuario_id
             ORDER BY (r.estado = 'activo') DESC, r.id DESC LIMIT 50"
        );
        $q->execute([$u['id'], $u['id']]);
        $reportes = $q->fetchAll();

        $enLinea = (int) db()->query(
            'SELECT COUNT(*) FROM usuarios WHERE ultima_actividad > NOW() - INTERVAL 2 MINUTE'
        )->fetchColumn();

        responder(['ok' => true, 'mensajes' => $mensajes, 'reportes' => $reportes,
                   'en_linea' => $enLinea, 'mi_estado' => $u['estado_seguridad']]);
    }
}
