<?php
// Personas: quién está a salvo
declare(strict_types=1);

function apiPersonas(string $accion): void
{
    if ($accion === 'personas') {
        usuarioActual();
        session_write_close();
        $buscar = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 40) : '';
        $patron = '%' . addcslashes($buscar, '%_\\') . '%';
        $q = db()->prepare(
            "SELECT alias, comunidad, departamento, estado_seguridad AS estado, nota_estado AS nota,
                    UNIX_TIMESTAMP(estado_en) AS ts
             FROM usuarios
             WHERE estado_seguridad <> 'sin_dato' AND (alias LIKE ? OR comunidad LIKE ? OR departamento LIKE ?)
             ORDER BY (estado_seguridad = 'necesita_ayuda') DESC, estado_en DESC LIMIT 100"
        );
        $q->execute([$patron, $patron, $patron]);
        $personas = $q->fetchAll();
        $m = db()->prepare('SELECT alias FROM usuarios WHERE alias LIKE ? ORDER BY alias LIMIT 100');
        $m->execute([$patron]);
        responder(['ok' => true, 'personas' => $personas, 'menciones' => $m->fetchAll(PDO::FETCH_COLUMN)]);
    }
}
