-- ============================================================
-- LayLedger（莱账）演示账套数据（可选导入）
-- 用法：先导入 install.sql 建库，再导入本文件
-- 内容：7 个科目期初余额（合计 505,000 借贷平衡）+ 10 张已记账凭证 + 1 张草稿
-- ============================================================
USE `layledger`;

-- 期初余额
UPDATE ll_account SET opening=5000.00 WHERE code='1001';
UPDATE ll_account SET opening=300000.00 WHERE code='1002';
UPDATE ll_account SET opening=120000.00 WHERE code='1405';
UPDATE ll_account SET opening=80000.00 WHERE code='1601';
UPDATE ll_account SET opening=15000.00 WHERE code='1602';
UPDATE ll_account SET opening=40000.00 WHERE code='2202';
UPDATE ll_account SET opening=450000.00 WHERE code='3001';

-- 凭证与分录
INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (1,'2026-12','2026-12-03',1,1,'采购入库','posted',60000.00,60000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:38');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (1,1,(SELECT id FROM ll_account WHERE code='1405'),'采购 A 商品',60000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (1,2,(SELECT id FROM ll_account WHERE code='2202'),'采购 A 商品',0.00,60000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (2,'2026-12','2026-12-05',2,1,'销售出库','posted',88000.00,88000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:39');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (2,1,(SELECT id FROM ll_account WHERE code='1122'),'销售 A 商品',88000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (2,2,(SELECT id FROM ll_account WHERE code='5001'),'销售 A 商品',0.00,80000.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (2,3,(SELECT id FROM ll_account WHERE code='2221'),'销项税额',0.00,8000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (3,'2026-12','2026-12-08',3,1,'银行收款','posted',88000.00,88000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:40');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (3,1,(SELECT id FROM ll_account WHERE code='1002'),'收到货款',88000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (3,2,(SELECT id FROM ll_account WHERE code='1122'),'收到货款',0.00,88000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (4,'2026-12','2026-12-10',4,1,'银行付款','posted',30000.00,30000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:40');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (4,1,(SELECT id FROM ll_account WHERE code='2202'),'支付货款',30000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (4,2,(SELECT id FROM ll_account WHERE code='1002'),'支付货款',0.00,30000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (5,'2026-12','2026-12-15',5,1,'成本结转','posted',45000.00,45000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:41');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (5,1,(SELECT id FROM ll_account WHERE code='5401'),'结转销售成本',45000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (5,2,(SELECT id FROM ll_account WHERE code='1405'),'结转销售成本',0.00,45000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (6,'2026-12','2026-12-18',6,1,'费用报销','posted',1800.00,1800.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:41');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (6,1,(SELECT id FROM ll_account WHERE code='5602'),'办公费',1800.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (6,2,(SELECT id FROM ll_account WHERE code='1002'),'办公费',0.00,1800.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (7,'2026-12','2026-12-20',7,1,'差旅报销','posted',5000.00,5000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:42');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (7,1,(SELECT id FROM ll_account WHERE code='5602'),'差旅费',5000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (7,2,(SELECT id FROM ll_account WHERE code='1002'),'差旅费',0.00,5000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (8,'2026-12','2026-12-22',8,1,'提现','posted',5000.00,5000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:42');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (8,1,(SELECT id FROM ll_account WHERE code='1001'),'提现备用金',5000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (8,2,(SELECT id FROM ll_account WHERE code='1002'),'提现备用金',0.00,5000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (9,'2026-12','2026-12-25',9,1,'工资计提','posted',12000.00,12000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:43');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (9,1,(SELECT id FROM ll_account WHERE code='5602'),'计提工资',12000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (9,2,(SELECT id FROM ll_account WHERE code='2211'),'计提工资',0.00,12000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (10,'2026-12','2026-12-26',10,1,'缴税','posted',8000.00,8000.00,'系统管理员',1,'系统管理员','2026-12-28 12:57:43');
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (10,1,(SELECT id FROM ll_account WHERE code='2221'),'缴纳增值税',8000.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (10,2,(SELECT id FROM ll_account WHERE code='1002'),'缴纳增值税',0.00,8000.00);

INSERT INTO ll_voucher (id,period,voucher_date,voucher_no,attachment,remark,status,total_debit,total_credit,maker,user_id,poster,posted_at) VALUES (11,'2026-12','2026-12-27',NULL,1,'待确认','draft',1500.00,1500.00,'系统管理员',1,'',NULL);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (11,1,(SELECT id FROM ll_account WHERE code='5601'),'广告费',1500.00,0.00);
INSERT INTO ll_entry (voucher_id,line_no,account_id,summary,debit,credit) VALUES (11,2,(SELECT id FROM ll_account WHERE code='1001'),'广告费',0.00,1500.00);

-- 期间（保证 2026-12 存在）
INSERT IGNORE INTO ll_period (period,status) VALUES ('2026-12','open');
