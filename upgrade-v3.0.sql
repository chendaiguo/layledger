-- LayLedger v2.9 → v3.0：列表分页设置
-- 本版没有表结构变更；只补两个系统参数（已有配置不会被覆盖）。
-- 执行：mysql -uroot -p layledger < upgrade-v3.0.sql

INSERT INTO `ll_option` (`k`, `v`) VALUES
('page_size_voucher', '20'),
('page_size_detail',  '20')
ON DUPLICATE KEY UPDATE `k` = `k`;
