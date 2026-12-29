-- ============================================================
-- LayLedger（莱账）复式记账系统 - 建库脚本
-- 适用：MySQL 5.7 / 8.0，字符集 utf8mb4
-- 用法：mysql -uroot -p < install.sql  或 在 phpMyAdmin 中导入
-- ============================================================

CREATE DATABASE IF NOT EXISTS `layledger`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

USE `layledger`;

-- ---------- 用户 ----------
CREATE TABLE IF NOT EXISTS `ll_user` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`   VARCHAR(50)  NOT NULL,
  `password`   VARCHAR(255) NOT NULL COMMENT 'password_hash',
  `real_name`  VARCHAR(50)  NOT NULL DEFAULT '',
  `avatar`     VARCHAR(160) NOT NULL DEFAULT '' COMMENT '头像：相对 uploads 的路径',
  `role`       ENUM('admin','accountant','viewer') NOT NULL DEFAULT 'accountant',
  `role_id`    INT UNSIGNED NULL COMMENT '角色定义 id（ll_role），NULL=按 role 内置默认',
  `status`     TINYINT      NOT NULL DEFAULT 1,
  `perms`      TEXT         NULL COMMENT '菜单权限 JSON 数组，NULL=按角色默认',
  `acts`       TEXT         NULL COMMENT '操作权限 JSON 数组，NULL=按角色默认',
  `last_login` DATETIME     NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户';

-- ---------- 角色 ----------
CREATE TABLE IF NOT EXISTS `ll_role` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(50)  NOT NULL,
  `kind`       ENUM('builtin','custom') NOT NULL DEFAULT 'custom' COMMENT '内置角色不可改名/删除',
  `base`       ENUM('admin','accountant','viewer') NOT NULL DEFAULT 'accountant' COMMENT '基础角色：决定管理员特权与账号 role 字段',
  `perms`      TEXT         NULL COMMENT '菜单权限 JSON；NULL=按 base 默认',
  `acts`       TEXT         NULL COMMENT '操作权限 JSON；NULL=按 base 默认',
  `remark`     VARCHAR(200) NOT NULL DEFAULT '',
  `status`     TINYINT      NOT NULL DEFAULT 1,
  `sort`       INT          NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_kind` (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='角色（内置 + 自定义）';

INSERT INTO `ll_role` (`id`,`name`,`kind`,`base`,`perms`,`acts`,`remark`,`status`,`sort`) VALUES
(1,'管理员','builtin','admin',NULL,NULL,'系统内置：全部菜单与操作',1,1),
(2,'会计','builtin','accountant',NULL,NULL,'系统内置：日常账务，不含系统设置',1,2),
(3,'只读','builtin','viewer',NULL,NULL,'系统内置：只能查看报表与凭证',1,3)
ON DUPLICATE KEY UPDATE `name`=`name`;

-- ---------- 系统参数 ----------
CREATE TABLE IF NOT EXISTS `ll_option` (
  `k` VARCHAR(64) NOT NULL,
  `v` TEXT,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='参数';

-- ---------- 会计科目 ----------
CREATE TABLE IF NOT EXISTS `ll_account` (
  `id`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`      VARCHAR(20)  NOT NULL,
  `name`      VARCHAR(80)  NOT NULL,
  `type`      ENUM('asset','liability','equity','income','expense') NOT NULL,
  `direction` TINYINT      NOT NULL DEFAULT 1 COMMENT '1=借 2=贷',
  `parent_id` INT UNSIGNED NULL,
  `is_leaf`   TINYINT      NOT NULL DEFAULT 1,
  `opening`   DECIMAL(18,2) NOT NULL DEFAULT 0.00 COMMENT '启用期初余额（按科目方向）',
  `status`    TINYINT      NOT NULL DEFAULT 1,
  `sort`      INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_parent` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会计科目';

-- ---------- 会计期间 ----------
CREATE TABLE IF NOT EXISTS `ll_period` (
  `period`    CHAR(7) NOT NULL COMMENT 'YYYY-MM',
  `status`    ENUM('open','closed') NOT NULL DEFAULT 'open',
  `closed_at` DATETIME NULL,
  PRIMARY KEY (`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会计期间';

-- ---------- 凭证头 ----------
CREATE TABLE IF NOT EXISTS `ll_voucher` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `period`      CHAR(7)      NOT NULL,
  `voucher_date` DATE        NOT NULL,
  `voucher_no`  VARCHAR(32)  NULL COMMENT '记账时按编码规则生成的凭证号',
  `no_prefix`   VARCHAR(32)  NOT NULL DEFAULT '' COMMENT '凭证号前缀（不含流水）',
  `no_seq`      INT          NULL COMMENT '凭证号流水数字',
  `attachment`  TINYINT      NOT NULL DEFAULT 0 COMMENT '附单据数',
  `remark`      VARCHAR(255) NOT NULL DEFAULT '',
  `status`      ENUM('draft','posted','void') NOT NULL DEFAULT 'draft',
  `total_debit`  DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `total_credit` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `maker`       VARCHAR(50)  NOT NULL DEFAULT '' COMMENT '录入人姓名快照',
  `user_id`     INT          NOT NULL DEFAULT 0 COMMENT '录入人账号 id（0=升级前老凭证）',
  `poster`      VARCHAR(50)  NOT NULL DEFAULT '',
  `posted_at`   DATETIME     NULL,
  `void_reason` VARCHAR(255) NOT NULL DEFAULT '',
  `void_at`     DATETIME     NULL,
  `approval_status` ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none' COMMENT '审批状态：none未提交/pending审批中/approved已通过/rejected已驳回',
  `approver`    VARCHAR(50)  NOT NULL DEFAULT '' COMMENT '最终审批人姓名快照',
  `approval_note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '最终审批意见/驳回原因',
  `approval_at` DATETIME     NULL COMMENT '最终审批通过或驳回时间',
  `approval_route` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '审批路线快照，如 财务审核：张三 → 单位领导：李四',
  `approval_current` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '当前审批节点，如 财务审核：张三',
  `approval_started_at` DATETIME NULL COMMENT '本轮审批提交时间',
  `approval_round` INT NOT NULL DEFAULT 0 COMMENT '审批轮次，每次重新提交加 1',
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_period_no` (`period`,`voucher_no`),
  KEY `idx_period_status` (`period`,`status`),
  KEY `idx_user` (`user_id`),
  KEY `idx_approval` (`period`,`approval_status`),
  KEY `idx_date` (`voucher_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='记账凭证';

-- ---------- 凭证审批步骤（v2.9） ----------
CREATE TABLE IF NOT EXISTS `ll_voucher_approval` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `voucher_id`    INT UNSIGNED NOT NULL,
  `round_no`      INT          NOT NULL DEFAULT 1 COMMENT '审批轮次',
  `step_no`       TINYINT      NOT NULL DEFAULT 1 COMMENT '本轮第几步',
  `step_type`     ENUM('finance','leader') NOT NULL COMMENT 'finance=财务审核 / leader=单位领导终审',
  `approver_id`   INT UNSIGNED NOT NULL,
  `approver_name` VARCHAR(50)  NOT NULL DEFAULT '',
  `status`        ENUM('waiting','pending','approved','rejected','skipped','cancelled') NOT NULL DEFAULT 'waiting',
  `note`          VARCHAR(255) NOT NULL DEFAULT '' COMMENT '审批意见',
  `acted_at`      DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_voucher_round` (`voucher_id`,`round_no`,`step_no`),
  KEY `idx_approver_status` (`approver_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='凭证审批步骤（v2.9 分级审批）';

-- ---------- 凭证分录 ----------
CREATE TABLE IF NOT EXISTS `ll_entry` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `voucher_id` INT UNSIGNED NOT NULL,
  `line_no`    SMALLINT     NOT NULL DEFAULT 1,
  `account_id` INT UNSIGNED NOT NULL,
  `summary`    VARCHAR(200) NOT NULL DEFAULT '',
  `debit`      DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `credit`     DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_voucher` (`voucher_id`),
  KEY `idx_account` (`account_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='凭证分录';

-- ---------- 凭证电子附件 ----------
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

-- ---------- 操作日志（v1.8） ----------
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

-- ---------- 数据库备份（v3.1） ----------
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

-- ---------- 演示数据：管理员 ----------
INSERT INTO `ll_user` (`username`,`password`,`real_name`,`role`,`role_id`) VALUES
('admin', '$2y$10$r/yZ8nq26Mxd.wDLp68YYuY7Yy80D.npKQRluNcjKKmpdiYbWIEXC', '系统管理员', 'admin', 1)
ON DUPLICATE KEY UPDATE `username`=`username`;

-- ---------- 演示数据：参数 ----------
INSERT INTO `ll_option` (`k`,`v`) VALUES
('company_name',   '示例有限公司'),
('system_name',    'LayLedger 莱账'),
('title_prefix',   'LayLedger 莱账'),
('copyright_text', 'All rights reserved.'),
('icp_no',         ''),
('police_no',      ''),
('lock_minutes',   '10'),
('tab_max',        '8'),
('voucher_no_rule','{SEQ}'),
('login_captcha',  '1'),
('page_size_account', '20'),
('page_size_opening', '20'),
('page_size_voucher', '20'),
('page_size_detail',  '20'),
('page_size_period',  '20'),
('page_size_log',     '20'),
('page_size_backup',  '20'),
('backup_enabled',   '0'),
('backup_time',      '02:00'),
('start_period',   '2026-12'),
('approval_mode', 'off'),
('approval_allow_self', '0'),
('approval_enabled', '0'),
('approval_finance_uid', '0'),
('approval_leader_uid', '0'),
('approval_leader_threshold', '5000.00')
ON DUPLICATE KEY UPDATE `v`=VALUES(`v`);

-- ---------- 演示数据：会计期间 ----------
INSERT INTO `ll_period` (`period`,`status`) VALUES
('2026-12','open')
ON DUPLICATE KEY UPDATE `status`=`status`;

-- ---------- 演示数据：小企业会计准则常用科目 ----------
INSERT INTO `ll_account` (`code`,`name`,`type`,`direction`,`is_leaf`,`sort`) VALUES
('1001','库存现金','asset',1,1,1001),
('1002','银行存款','asset',1,1,1002),
('1012','其他货币资金','asset',1,1,1012),
('1122','应收账款','asset',1,1,1122),
('1123','预付账款','asset',1,1,1123),
('1221','其他应收款','asset',1,1,1221),
('1403','原材料','asset',1,1,1403),
('1405','库存商品','asset',1,1,1405),
('1601','固定资产','asset',1,1,1601),
('1602','累计折旧','asset',2,1,1602),
('1701','无形资产','asset',1,1,1701),
('2001','短期借款','liability',2,1,2001),
('2202','应付账款','liability',2,1,2202),
('2203','预收账款','liability',2,1,2203),
('2211','应付职工薪酬','liability',2,1,2211),
('2221','应交税费','liability',2,1,2221),
('2241','其他应付款','liability',2,1,2241),
('2501','长期借款','liability',2,1,2501),
('3001','实收资本','equity',2,1,3001),
('3104','利润分配','equity',2,1,3104),
('5001','主营业务收入','income',2,1,5001),
('5051','其他业务收入','income',2,1,5051),
('5111','投资收益','income',2,1,5111),
('5301','营业外收入','income',2,1,5301),
('5401','主营业务成本','expense',1,1,5401),
('5402','其他业务成本','expense',1,1,5402),
('5403','税金及附加','expense',1,1,5403),
('5601','销售费用','expense',1,1,5601),
('5602','管理费用','expense',1,1,5602),
('5603','财务费用','expense',1,1,5603),
('5711','营业外支出','expense',1,1,5711)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);
