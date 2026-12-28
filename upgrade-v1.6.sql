-- ============================================================
-- LayLedger 莱账 v1.6 升级脚本（v1.5 → v1.6：凭证电子附件）
-- 用法：mysql -uroot -p layledger < upgrade-v1.6.sql
-- 说明：全新安装请直接导入 install.sql，不需要跑这个脚本
-- ============================================================

USE `layledger`;

CREATE TABLE IF NOT EXISTS `ll_attach` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `voucher_id` INT UNSIGNED NOT NULL,
  `file_name`  VARCHAR(160) NOT NULL COMMENT '原始文件名',
  `store_path` VARCHAR(120) NOT NULL COMMENT '相对 uploads 的存储路径',
  `size_kb`    INT          NOT NULL DEFAULT 0,
  `mime`       VARCHAR(100) NOT NULL DEFAULT '',
  `uploader`   VARCHAR(50)  NOT NULL DEFAULT '',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_voucher` (`voucher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='凭证电子附件';
