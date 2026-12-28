<?php
/**
 * LayLedger（莱账）配置文件
 * 正式部署前请修改数据库账号密码，并建议把本文件放到站点根目录之外。
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'layledger',
        'user'    => 'root',
        'pass'    => 'your_mysql_password',
        'charset' => 'utf8mb4',
    ],

    // 站点显示名（logo 文案），实际公司名称存在 ll_option.company_name
    'brand'      => 'LayLedger',

    // 会话空闲超时（秒），0 表示不限制
    'idle_timeout' => 3600,

    // 是否允许在页面上直接修改数据库连接（调试用，正式环境建议 false）
    'debug'      => false,
];
