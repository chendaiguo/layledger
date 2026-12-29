-- LayLedger v3.2.2 → v3.2.3：新增角色（内置 + 自定义），账号可挂角色
-- 1) 新建 ll_role 表并预置三个内置角色；2) ll_user 增加 role_id 并回填；
-- 3) 原有「按账号自定义菜单/操作权限」（ll_user.perms / acts）继续有效，优先级高于角色定义。

CREATE TABLE IF NOT EXISTS `ll_role` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(50)  NOT NULL,
  `kind`       ENUM('builtin','custom') NOT NULL DEFAULT 'custom',
  `base`       ENUM('admin','accountant','viewer') NOT NULL DEFAULT 'accountant',
  `perms`      TEXT         NULL,
  `acts`       TEXT         NULL,
  `remark`     VARCHAR(200) NOT NULL DEFAULT '',
  `status`     TINYINT      NOT NULL DEFAULT 1,
  `sort`       INT          NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_kind` (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='角色（内置 + 自定义）';

INSERT INTO `ll_role` (`id`,`name`,`kind`,`base`,`perms`,`acts`,`remark`,`status`,`sort`) VALUES
(1,'管理员','builtin','admin',NULL,NULL,'系统内置：全部菜单与操作',1,1),
(2,'会计','builtin','accountant',NULL,NULL,'系统内置：日常账务，不含系统设置',1,2),
(3,'只读','builtin','viewer',NULL,NULL,'系统内置：只能查看报表与凭证',1,3)
ON DUPLICATE KEY UPDATE `name`=`name`;

ALTER TABLE `ll_user` ADD COLUMN `role_id` INT UNSIGNED NULL COMMENT '角色定义 id（ll_role）' AFTER `role`;

-- 老账号按原 role 回填角色 id
UPDATE `ll_user` SET `role_id` = CASE `role`
    WHEN 'admin' THEN 1 WHEN 'accountant' THEN 2 WHEN 'viewer' THEN 3 ELSE 2 END
 WHERE `role_id` IS NULL;
