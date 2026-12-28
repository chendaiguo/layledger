<?php
/**
 * LayLedger 自动备份 CLI 入口（严格准点方案）
 *
 * Windows 任务计划程序示例（每天 02:30）：
 *   D:\php\php.exe D:\Apache24\htdocs\layledger\backup_cron.php
 * Linux cron 示例：
 *   30 2 * * * /usr/bin/php /var/www/layledger/backup_cron.php
 *
 * 只有系统计划任务调用它才会在指定时间准点运行；
 * 普通网页请求也会在登录时补跑当天漏掉的自动备份。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/backup.php';

try {
    $b = backup_auto_tick(true);
    if ($b) {
        echo 'backup ok: ' . $b['filename'] . ' (' . $b['size_text'] . ")\n";
        exit(0);
    }
    echo "backup skipped: disabled, already done today, or locked\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
