-- Migración de RedVecinal El Salvador
-- Compatible con MariaDB 10.11 / MySQL 8
-- Ejecutar seleccionando primero la base de datos red_vecinal.
-- Hacer una copia de seguridad antes de ejecutar.

-- 1) Habilitar los nuevos tipos de puntos del mapa.
ALTER TABLE `puntos_mapa`
  MODIFY `tipo` ENUM('segura','senal','salud','agua','sin_senal','riesgo') NOT NULL;

-- 2) Agregar el canal del chat solo si todavía no existe.
SET @col_canal_existe := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'mensajes_chat'
    AND COLUMN_NAME = 'canal'
);
SET @sql_canal := IF(
  @col_canal_existe = 0,
  'ALTER TABLE `mensajes_chat` ADD COLUMN `canal` VARCHAR(60) NOT NULL DEFAULT ''general''',
  'SELECT ''La columna canal ya existe'' AS resultado'
);
PREPARE stmt_canal FROM @sql_canal;
EXECUTE stmt_canal;
DEALLOCATE PREPARE stmt_canal;

-- 3) Estados de respuesta a cada alerta.
CREATE TABLE IF NOT EXISTS `rv_aviso_estados` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reporte_id` BIGINT UNSIGNED NOT NULL,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `estado` ENUM('en_camino','informado') NOT NULL,
  `actualizado_en` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_aviso_usuario` (`reporte_id`,`usuario_id`),
  KEY `idx_aviso_reporte` (`reporte_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Chat independiente por alerta.
CREATE TABLE IF NOT EXISTS `rv_aviso_chat` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reporte_id` BIGINT UNSIGNED NOT NULL,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `mensaje` VARCHAR(500) NOT NULL,
  `creado_en` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_aviso_chat` (`reporte_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
