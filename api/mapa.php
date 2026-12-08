<?php
// Mapa: consultar, agregar, votar y borrar lugares
declare(strict_types=1);

function apiMapaPublico(string $accion): void
{
    if ($accion === 'puntos') {
        $yo = (int) ($_SESSION['usuario']['id'] ?? 0);
        $q = db()->prepare(
            "SELECT p.id, p.tipo, p.nombre, p.departamento, p.detalle, p.lat, p.lon, p.foto_id AS foto,
                    u.alias AS autor, COALESCE(p.usuario_id = ?, 0) AS mio,
                    COALESCE(SUM(v.voto = 'confirma'), 0) AS confirman,
                    COALESCE(SUM(v.voto = 'no_disponible'), 0) AS niegan,
                    MAX(CASE WHEN v.usuario_id = ? THEN v.voto END) AS mi_voto
             FROM puntos_mapa p
             LEFT JOIN usuarios u ON u.id = p.usuario_id
             LEFT JOIN puntos_votos v ON v.punto_id = p.id
             GROUP BY p.id, u.alias
             HAVING NOT (niegan >= 3 AND niegan > confirman)
             ORDER BY p.id LIMIT 500"
        );
        $q->execute([$yo, $yo]);
        $puntos = $q->fetchAll();
        foreach ($puntos as &$p) {
            $p['lat'] = (float) $p['lat'];
            $p['lon'] = (float) $p['lon'];
            foreach (['mio', 'confirman', 'niegan'] as $c) {
                $p[$c] = (int) $p[$c];
            }
        }
        unset($p);
        responder(['ok' => true, 'puntos' => $puntos]);
    }
}

function apiMapa(string $accion, array $u): void
{
    if ($accion === 'lugar') {                         // refugio u otro punto agregado por un vecino
        $tipo = opcion('tipo', ['segura', 'senal', 'salud', 'agua', 'sin_senal', 'riesgo']);
        $nombre = campo('nombre', 80);
        $detalle = campo('detalle', 200);
        $depto = opcion('departamento', DEPARTAMENTOS);
        $lat = filter_var($_POST['lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $lon = filter_var($_POST['lon'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lon === false || $lat < 13.0 || $lat > 14.5 || $lon < -90.2 || $lon > -87.6) {
            responder(['ok' => false, 'error' => 'La ubicación debe estar dentro de El Salvador.'], 422);
        }
        limitar('lugar', 4, 300);
        db()->beginTransaction();
        $foto = guardarFoto($u['id']);
        db()->prepare(
            'INSERT INTO puntos_mapa (tipo, nombre, departamento, detalle, lat, lon, usuario_id, foto_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tipo, $nombre, $depto, $detalle, $lat, $lon, $u['id'], $foto]);
        $nuevo = (int) db()->lastInsertId();
        db()->commit();
        responder(['ok' => true, 'id' => $nuevo]);
    }

    if ($accion === 'votar_lugar') {                   // un voto por persona, nunca al propio
        $voto = opcion('voto', ['confirma', 'no_disponible']);
        db()->prepare(
            'INSERT INTO puntos_votos (punto_id, usuario_id, voto)
             SELECT id, ?, ? FROM puntos_mapa WHERE id = ? AND (usuario_id IS NULL OR usuario_id <> ?)
             ON DUPLICATE KEY UPDATE voto = ?'
        )->execute([$u['id'], $voto, (int) ($_POST['id'] ?? 0), $u['id'], $voto]);
        responder(['ok' => true]);
    }

    if ($accion === 'borrar_lugar') {                  // solo quien lo agregó
        $id = (int) ($_POST['id'] ?? 0);
        $q = db()->prepare('SELECT foto_id FROM puntos_mapa WHERE id = ? AND usuario_id = ?');
        $q->execute([$id, $u['id']]);
        $fila = $q->fetch();
        if (!$fila) {
            responder(['ok' => false]);
        }
        db()->prepare('DELETE FROM puntos_mapa WHERE id = ?')->execute([$id]);
        db()->prepare('DELETE FROM fotos WHERE id = ?')->execute([$fila['foto_id']]);
        responder(['ok' => true]);
    }
}
