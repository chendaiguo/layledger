-- LayLedger v3.1.1 → v3.1.2：期末处理、操作日志分页
-- 本版只补两个列表每页条数默认参数，不改任何业务表。
-- 执行：mysql -uroot -p layledger < upgrade-v3.1.2.sql

INSERT INTO `ll_option` (`k`,`v`) VALUES
('page_size_period', '20'),
('page_size_log',    '20')
ON DUPLICATE KEY UPDATE `k` = `k`;
