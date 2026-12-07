ALTER TABLE `la_geo_diag_batch` ADD COLUMN `core_product` VARCHAR(120) DEFAULT NULL;
ALTER TABLE `la_geo_diag_run` ADD COLUMN `intent` VARCHAR(24) NOT NULL DEFAULT 'custom';
