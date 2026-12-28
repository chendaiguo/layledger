-- LayLedger v2.8 → v2.9：按金额分级审批（财务审核 + 单位领导终审）
-- 老库执行本脚本；新装库 install.sql 已包含这些字段和表，不需要执行。

ALTER TABLE `ll_voucher`
  MODIFY COLUMN `approval_status` ENUM('none','pending','approved','rejected')
      NOT NULL DEFAULT 'none'
      COMMENT '审批状态：none未提交/pending审批中/approved已通过/rejected已驳回',
  ADD COLUMN `approval_route` VARCHAR(255) NOT NULL DEFAULT ''
      COMMENT '审批路线快照，如 财务审核：张三 → 单位领导：李四' AFTER `approval_at`,
  ADD COLUMN `approval_current` VARCHAR(100) NOT NULL DEFAULT ''
      COMMENT '当前审批节点，如 财务审核：张三' AFTER `approval_route`,
  ADD COLUMN `approval_started_at` DATETIME NULL
      COMMENT '本轮审批提交时间' AFTER `approval_current`,
  ADD COLUMN `approval_round` INT NOT NULL DEFAULT 0
      COMMENT '审批轮次，每次重新提交加 1' AFTER `approval_started_at`;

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

INSERT INTO `ll_option` (`k`,`v`) VALUES
('approval_enabled', '0'),
('approval_finance_uid', '0'),
('approval_leader_uid', '0'),
('approval_leader_threshold', '5000.00')
ON DUPLICATE KEY UPDATE `v`=`v`;
