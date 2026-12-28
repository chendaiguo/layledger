-- ============================================================
-- LayLedger 莱账 v1.8 升级脚本（v1.7 → v1.8）
-- 新增：操作日志表（登录、凭证、科目、期初、结账、设置、账号、附件）
-- 用法：mysql -uroot -p layledger < upgrade-v1.8.sql
-- ============================================================

USE `layledger`;

CREATE TABLE IF NOT EXISTS `ll_log` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT NOT NULL DEFAULT 0 COMMENT '操作人 id，登录失败为 0',
  `username`   VARCHAR(50) NOT NULL DEFAULT '' COMMENT '操作人账号快照',
  `real_name`  VARCHAR(50) NOT NULL DEFAULT '' COMMENT '操作人姓名快照',
  `category`   VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'auth/voucher/account/opening/period/setting/user/attach',
  `action`     VARCHAR(40) NOT NULL COMMENT '动作码，如 login / voucher.post',
  `target`     VARCHAR(160) NOT NULL DEFAULT '' COMMENT '操作对象，如 凭证 2026-12-001',
  `detail`     VARCHAR(500) NOT NULL DEFAULT '' COMMENT '补充说明',
  `ip`         VARCHAR(45) NOT NULL DEFAULT '',
  `ua`         VARCHAR(200) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_time` (`created_at`),
  KEY `idx_user` (`user_id`,`username`),
  KEY `idx_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='操作日志（只增不改不删）';

-- 说明：菜单「操作日志」与操作权限 log.view 由程序内置，升级后管理员自动可见；
-- 会计、只读账号默认看不到，可在「账号权限」里逐账号勾选授权。
