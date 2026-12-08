<?php
// Conexión a la base de datos
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        // Extensiones compatibles con instalaciones existentes.
        $col = $pdo->query("SHOW COLUMNS FROM mensajes_chat LIKE 'canal'")->fetch();
        if (!$col) $pdo->exec("ALTER TABLE mensajes_chat ADD COLUMN canal VARCHAR(60) NOT NULL DEFAULT 'general'");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rv_aviso_estados (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reporte_id BIGINT UNSIGNED NOT NULL,
            usuario_id BIGINT UNSIGNED NOT NULL,
            estado ENUM('en_camino','informado') NOT NULL,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_aviso_usuario (reporte_id, usuario_id),
            KEY idx_aviso_reporte (reporte_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rv_aviso_chat (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reporte_id BIGINT UNSIGNED NOT NULL,
            usuario_id BIGINT UNSIGNED NOT NULL,
            mensaje VARCHAR(500) NOT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_aviso_chat (reporte_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    return $pdo;
}
