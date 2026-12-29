-- LayLedger v3.1.9 → v3.2.0：审批方式改为三选一（不需要审批 / 家庭审批一级 / 单位审批分级）
-- 只新增两条配置项，不改表结构；老库执行本脚本，新装库 install.sql 已包含。
-- 按旧的「分级审批开关」回填审批方式：开启过 → 单位审批，从未开启 → 不需要审批。

INSERT INTO `ll_option` (`k`,`v`) VALUES
('approval_mode', 'off'),
('approval_allow_self', '0')
ON DUPLICATE KEY UPDATE `v`=`v`;

UPDATE `ll_option`
   SET `v` = CASE
       WHEN (SELECT `v` FROM (SELECT `v` FROM `ll_option` WHERE `k`='approval_enabled' LIMIT 1) t) = '1'
       THEN 'unit' ELSE 'off' END
 WHERE `k` = 'approval_mode';

-- 老库若之前没配过「允许自审」，家庭审批默认放开、单位审批默认不放开，
-- 运行时会按模式给默认值，此处保持 0，需要时在「系统设置」里勾选即可。
