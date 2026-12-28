-- LayLedger v3.1.2 → v3.1.3：会计科目/期初余额分页 + 标签页数量上限
-- 本版只补三个默认参数，不改任何业务表。
-- 执行：mysql -uroot -p layledger < upgrade-v3.1.3.sql

INSERT INTO `ll_option` (`k`,`v`) VALUES
('page_size_account', '20'),
('page_size_opening', '20'),
('tab_max',           '8')
ON DUPLICATE KEY UPDATE `k` = `k`;
