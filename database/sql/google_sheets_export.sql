-- ============================================================
-- Exportación diaria de ventas a Google Sheets (ver GOOGLE_SHEETS_EXPORT.md).
-- - sheet_destinations: planillas de Google (interna y de proveedores),
--   con la retención en meses de cada una.
-- - product_sheet_configs: configuración de exportación por producto.
-- - sheet_export_logs: qué línea de venta se escribió y dónde (evita
--   duplicados y permite reintentar las que fallaron).
-- Equivalente en SQL crudo a la migración
-- database/migrations/2026_12_21_000000_create_google_sheets_export_tables.php
-- Se puede ejecutar más de una vez (IF NOT EXISTS).
-- ============================================================

CREATE TABLE IF NOT EXISTS `sheet_destinations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` ENUM('internal','supplier') COLLATE utf8mb4_unicode_ci NOT NULL,
  `spreadsheet_id` VARCHAR(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `textil_tab` VARCHAR(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Textil',
  `vinilo_tab` VARCHAR(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Vinilo',
  `retention_months` SMALLINT UNSIGNED NOT NULL DEFAULT 2,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_sheet_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `sheet_destination_id` BIGINT UNSIGNED DEFAULT NULL,
  `tab` ENUM('textil','vinilo','own') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'own',
  `own_tab_name` VARCHAR(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantity_mode` ENUM('column','rows') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'column',
  `apply_to_combos` TINYINT(1) NOT NULL DEFAULT 0,
  `combo_product_ids` JSON DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_sheet_configs_product_id_unique` (`product_id`),
  KEY `product_sheet_configs_sheet_destination_id_foreign` (`sheet_destination_id`),
  CONSTRAINT `product_sheet_configs_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_sheet_configs_sheet_destination_id_foreign` FOREIGN KEY (`sheet_destination_id`) REFERENCES `sheet_destinations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sale_product_id es BIGINT con signo porque sales_products.id lo es.
CREATE TABLE IF NOT EXISTS `sheet_export_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sale_product_id` BIGINT NOT NULL,
  `product_sheet_config_id` BIGINT UNSIGNED NOT NULL,
  `sale_id` BIGINT UNSIGNED NOT NULL,
  `sheet_destination_id` BIGINT UNSIGNED DEFAULT NULL,
  `tab` VARCHAR(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rows_written` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('success','error') COLLATE utf8mb4_unicode_ci NOT NULL,
  `error` TEXT COLLATE utf8mb4_unicode_ci,
  `exported_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sheet_export_logs_line_config_unique` (`sale_product_id`,`product_sheet_config_id`),
  KEY `sheet_export_logs_product_sheet_config_id_foreign` (`product_sheet_config_id`),
  KEY `sheet_export_logs_sale_id_index` (`sale_id`),
  CONSTRAINT `sheet_export_logs_product_sheet_config_id_foreign` FOREIGN KEY (`product_sheet_config_id`) REFERENCES `product_sheet_configs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sheet_export_logs_sale_product_id_foreign` FOREIGN KEY (`sale_product_id`) REFERENCES `sales_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
