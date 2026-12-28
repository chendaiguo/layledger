-- LayLedger v3.0 → v3.1：数据库备份
-- 本版只新增备份记录表与三个默认参数，不改原有业务表。
-- 执行：mysql -uroot -p layledger < upgrade-v3.1.sql

CREATE TABLE IF NOT EXISTS `ll_backup` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `filename`   VARCHAR(255) NOT NULL DEFAULT '' COMMENT '备份文件名',
  `size`       BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '文件字节数',
  `type`       VARCHAR(10) NOT NULL DEFAULT 'manual' COMMENT 'manual/auto',
  `status`     VARCHAR(10) NOT NULL DEFAULT 'success' COMMENT 'success/failed',
  `created_by` INT NOT NULL DEFAULT 0 COMMENT '手动备份人 id；自动备份为 0',
  `created_at` DATETIME NOT NULL,
  `note`       VARCHAR(255) NOT NULL DEFAULT '',
  `error`      VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_time` (`created_at`),
  KEY `idx_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='数据库备份记录';

INSERT INTO `ll_option` (`k`,`v`) VALUES
('page_size_backup', '20'),
('backup_enabled',  '0'),
('backup_time',     '02:00')
ON DUPLICATE KEY UPDATE `k` = `k`;
