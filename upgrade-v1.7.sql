-- ============================================================
-- LayLedger 莱账 v1.7 升级脚本（v1.6 → v1.7）
-- 新增：账号头像字段、登录验证码参数
-- 用法：mysql -uroot -p layledger < upgrade-v1.7.sql
-- ============================================================

USE `layledger`;

ALTER TABLE `ll_user`
  ADD COLUMN `avatar` VARCHAR(160) NOT NULL DEFAULT '' COMMENT '头像：相对 uploads 的路径' AFTER `real_name`;

INSERT INTO `ll_option` (`k`,`v`) VALUES ('login_captcha','1')
ON DUPLICATE KEY UPDATE `v`=`v`;

-- 说明：升级后登录页开始要求输入图形验证码；
-- 头像可在「账号权限」编辑账号或右上角用户菜单「更换头像」上传。
