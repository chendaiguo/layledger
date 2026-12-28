-- ============================================================
-- LayLedger 莱账 v1.4 升级脚本（从 v1.3 及更早版本升级到 v1.4）
-- 适用：MySQL 5.7 / 8.0，库名 layledger
-- 用法：mysql -uroot -p layledger < upgrade-v1.4.sql
-- 说明：全新安装请直接导入 install.sql，不需要跑这个脚本
-- ============================================================

USE `layledger`;

-- 1) 凭证号改为字符串（支持“科目+年月日+流水”这类编码规则）
ALTER TABLE `ll_voucher`
  MODIFY `voucher_no` VARCHAR(32) NULL COMMENT '记账时按编码规则生成的凭证号';

-- 2) 凭证号前缀与流水数字（流水按“期间 + 前缀”独立递增）
ALTER TABLE `ll_voucher`
  ADD COLUMN `no_prefix` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '凭证号前缀（不含流水）' AFTER `voucher_no`,
  ADD COLUMN `no_seq`    INT          NULL COMMENT '凭证号流水数字' AFTER `no_prefix`;

-- 旧数据：整串即流水，前缀为空
UPDATE `ll_voucher`
   SET `no_prefix` = '', `no_seq` = CAST(`voucher_no` AS UNSIGNED)
 WHERE `status` = 'posted' AND `voucher_no` IS NOT NULL AND `no_seq` IS NULL;

-- 3) 账号权限：菜单权限 / 操作权限 / 最后登录
ALTER TABLE `ll_user`
  ADD COLUMN `perms`      TEXT     NULL COMMENT '菜单权限 JSON 数组，NULL=按角色默认' AFTER `status`,
  ADD COLUMN `acts`       TEXT     NULL COMMENT '操作权限 JSON 数组，NULL=按角色默认' AFTER `perms`,
  ADD COLUMN `last_login` DATETIME NULL AFTER `acts`;

-- 4) 凭证号编码规则默认值
INSERT INTO `ll_option` (`k`,`v`) VALUES ('voucher_no_rule', '{SEQ}')
ON DUPLICATE KEY UPDATE `v` = `v`;
