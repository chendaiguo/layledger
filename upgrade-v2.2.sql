-- LayLedger v2.1 → v2.2：凭证审批字段
-- 老库执行本脚本；新装库 install.sql 已包含这些字段，不需要执行。
ALTER TABLE `ll_voucher`
  ADD COLUMN `approval_status` ENUM('none','approved','rejected') NOT NULL DEFAULT 'none'
      COMMENT '审批状态：none未审批/approved已审批/rejected已驳回' AFTER `void_at`,
  ADD COLUMN `approver` VARCHAR(50) NOT NULL DEFAULT '' COMMENT '审批人姓名快照' AFTER `approval_status`,
  ADD COLUMN `approval_note` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '驳回/审批意见' AFTER `approver`,
  ADD COLUMN `approval_at` DATETIME NULL COMMENT '审批或驳回时间' AFTER `approval_note`,
  ADD KEY `idx_approval` (`period`,`approval_status`);
