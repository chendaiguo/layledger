-- ============================================================
-- LayLedger 莱账 v1.9 升级脚本（v1.8 → v1.9）
-- 新增：凭证录入人字段 user_id，用于“只能改自己的凭证、所有人都能看”
-- 用法：mysql -uroot -p layledger < upgrade-v1.9.sql
-- 注意：本脚本只需执行一次；重复执行会因字段/索引已存在而报错。
-- ============================================================

USE `layledger`;

ALTER TABLE `ll_voucher`
  ADD COLUMN `user_id` INT NOT NULL DEFAULT 0 COMMENT '录入人账号 id（0=升级前老凭证）' AFTER `maker`;

ALTER TABLE `ll_voucher`
  ADD KEY `idx_user` (`user_id`);

-- 老凭证按“制单人姓名”回填账号 id（姓名或账号名匹配）
UPDATE `ll_voucher` v
  JOIN `ll_user` u ON (v.`maker` = u.`real_name` OR v.`maker` = u.`username`)
SET v.`user_id` = u.`id`
WHERE v.`user_id` = 0 AND v.`maker` <> '';

-- 仍匹配不上的（原录入人已删除/改名）归到第一个管理员，保证老账可管理
UPDATE `ll_voucher`
SET `user_id` = COALESCE((SELECT `id` FROM `ll_user` WHERE `role` = 'admin' AND `status` = 1 ORDER BY `id` LIMIT 1), 0)
WHERE `user_id` = 0;

-- 说明：升级后，每个人只能编辑/记账/反记账/作废/删除自己录入的凭证；
-- 查询、明细账、报表所有人都能看全部凭证。管理员对 user_id=0 的历史凭证保留管理权。
