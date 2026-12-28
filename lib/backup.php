<?php
/**
 * LayLedger 数据库备份：纯 PHP 导出 SQL，不依赖 mysqldump。
 * 备份文件放在 uploads/backups/，该目录用 .htaccess 禁止直接访问，下载必须走后台接口。
 */
declare(strict_types=1);

/** 备份目录（不存在则创建，并写入拒绝直接访问的 .htaccess） */
function backup_dir(): string
{
    $dir = LL_ROOT . '/uploads/backups';
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('备份目录创建失败：' . $dir);
        }
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n");
    }
    return $dir;
}

/** 备份元数据表是否已安装 */
function backup_meta_ready(): bool
{
    try {
        $driver = db()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $st = db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ll_backup'");
        } else {
            $st = db()->query("SHOW TABLES LIKE 'll_backup'");
        }
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function backup_require_meta(): void
{
    if (!backup_meta_ready()) {
        throw new RuntimeException('备份表尚未安装，请先执行 upgrade-v3.1.sql');
    }
}

function backup_size_text(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 * 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return number_format($bytes / 1024 / 1024, 1) . ' MB';
}

function backup_record(string $type, string $status, string $filename, int $size, int $uid,
                       string $note = '', string $error = ''): int
{
    $st = db()->prepare('INSERT INTO ll_backup (filename, size, type, status, created_by, created_at, note, error)
                         VALUES (?,?,?,?,?,?,?,?)');
    $st->execute([
        $filename, $size, $type, $status, $uid, date('Y-m-d H:i:s'),
        mb_substr($note, 0, 255), mb_substr($error, 0, 500),
    ]);
    return (int)db()->lastInsertId();
}

/** 当前连接的库中有哪些业务表 */
function backup_tables(): array
{
    $driver = db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $rows = db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $rows = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    }
    return array_values(array_filter(array_map('strval', $rows), function ($t) {
        return $t !== '';
    }));
}

function backup_create_sql_for(string $table): string
{
    $driver = db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $st = db()->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");
        $st->execute([$table]);
        $sql = (string)$st->fetchColumn();
        if ($sql === '') {
            throw new RuntimeException('读取表结构失败：' . $table);
        }
        return $sql;
    }
    $st = db()->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`');
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $sql = $row['Create Table'] ?? '';
    if ($sql === '') {
        throw new RuntimeException('读取表结构失败：' . $table);
    }
    return $sql;
}

/** 生成一份 SQL 备份，成功返回备份记录，失败会记录 failed 并抛出异常 */
function backup_create(string $type = 'manual', int $uid = 0): array
{
    backup_require_meta();
    $type = $type === 'auto' ? 'auto' : 'manual';
    $note = $type === 'auto' ? '每日自动备份' : '手动备份';
    $pdo = db();
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $dir = backup_dir();
    if (!is_writable($dir)) {
        throw new RuntimeException('备份目录不可写：' . $dir);
    }

    $rand = function_exists('random_bytes') ? bin2hex(random_bytes(3)) : substr(md5(uniqid('', true)), 0, 6);
    $filename = 'layledger_' . date('Ymd_His') . '_' . $type . '_' . $rand . '.sql';
    $path = $dir . '/' . $filename;
    $fh = @fopen($path, 'wb');
    if (!$fh) {
        throw new RuntimeException('备份文件创建失败：' . $filename);
    }

    try {
        $write = function (string $s) use ($fh): void {
            if (@fwrite($fh, $s) === false) {
                throw new RuntimeException('写入备份文件失败');
            }
        };
        $write("-- LayLedger 数据库备份\n");
        $write('-- 生成时间：' . date('Y-m-d H:i:s') . "\n");
        $write('-- 备份类型：' . ($type === 'auto' ? '每日自动' : '手动') . "\n");
        if ($driver !== 'sqlite') {
            $write("SET NAMES utf8mb4;\n");
            $write("SET FOREIGN_KEY_CHECKS=0;\n\n");
        }

        foreach (backup_tables() as $table) {
            $q = '`' . str_replace('`', '``', $table) . '`';
            $write("-- ----------------------------\n-- Table `" . $table . "`\n-- ----------------------------\n");
            $write('DROP TABLE IF EXISTS ' . $q . ";\n");
            $write(backup_create_sql_for($table) . ";\n");

            $st = $pdo->query('SELECT * FROM ' . $q);
            while (true) {
                // 每次只取 100 行，避免大表一次性读进内存
                $rows = [];
                while (count($rows) < 100) {
                    $row = $st->fetch(PDO::FETCH_ASSOC);
                    if ($row === false) {
                        break;
                    }
                    $rows[] = $row;
                }
                if (!$rows) {
                    break;
                }
                $cols = array_keys($rows[0]);
                $colSql = '`' . implode('`,`', array_map(function ($c) {
                    return str_replace('`', '``', (string)$c);
                }, $cols)) . '`';
                $write('INSERT INTO ' . $q . ' (' . $colSql . ") VALUES\n");
                $vals = [];
                foreach ($rows as $row) {
                    $one = [];
                    foreach ($cols as $c) {
                        $v = $row[$c] ?? null;
                        $one[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
                    }
                    $vals[] = '(' . implode(',', $one) . ')';
                }
                $write(implode(",\n", $vals) . ";\n");
            }
            $write("\n");
        }
        if ($driver !== 'sqlite') {
            $write("SET FOREIGN_KEY_CHECKS=1;\n");
        }
        fclose($fh);
        $size = (int)@filesize($path);
        $id = backup_record($type, 'success', $filename, $size, $uid, $note);
        return [
            'id' => $id,
            'filename' => $filename,
            'size' => $size,
            'size_text' => backup_size_text($size),
            'type' => $type,
            'type_text' => $type === 'auto' ? '每日自动' : '手动',
            'status' => 'success',
            'created_at' => date('Y-m-d H:i:s'),
            'note' => $note,
        ];
    } catch (Throwable $e) {
        if (is_resource($fh)) {
            fclose($fh);
        }
        @unlink($path);
        try {
            backup_record($type, 'failed', '', 0, $uid, $note, $e->getMessage());
        } catch (Throwable $ignored) {
            // 备份记录也写不进去时，保留原始异常
        }
        throw $e;
    }
}

/** 读取一页备份记录 */
function backup_list(int $page, int $limit): array
{
    backup_require_meta();
    $limit = max(5, min(100, $limit));
    $page = max(1, $page);
    $total = (int)db()->query('SELECT COUNT(*) FROM ll_backup')->fetchColumn();
    $pages = max(1, (int)ceil($total / $limit));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $limit;
    $st = db()->query('SELECT b.*, COALESCE(NULLIF(u.real_name, \'\'), u.username, \'\') AS creator
                       FROM ll_backup b LEFT JOIN ll_user u ON u.id = b.created_by
                       ORDER BY b.id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset);
    $dir = backup_dir();
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $exists = $r['filename'] !== '' && is_file($dir . '/' . basename((string)$r['filename']));
        $rows[] = [
            'id' => (int)$r['id'],
            'filename' => (string)$r['filename'],
            'size' => (int)$r['size'],
            'size_text' => backup_size_text((int)$r['size']),
            'type' => (string)$r['type'],
            'type_text' => $r['type'] === 'auto' ? '每日自动' : '手动',
            'status' => (string)$r['status'],
            'status_text' => $r['status'] === 'success' ? '成功' : '失败',
            'created_at' => (string)$r['created_at'],
            'creator' => $r['type'] === 'auto' ? '系统计划' : ((string)$r['creator'] !== '' ? (string)$r['creator'] : '系统'),
            'note' => (string)$r['note'],
            'error' => (string)$r['error'],
            'exists' => $exists,
        ];
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'limit' => $limit];
}

function backup_find(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM ll_backup WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

/** 到点自动备份：没有守护进程，由登录/接口请求补跑；也可用 backup_cron.php 交给系统计划任务 */
function backup_auto_tick(bool $force = false): ?array
{
    try {
        if (!backup_meta_ready()) {
            return null;
        }
        if (opt_get('backup_enabled', '0') !== '1') {
            return null;
        }
        $time = trim(opt_get('backup_time', '02:00'));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $time = '02:00';
        }
        if (!$force && date('H:i') < $time) {
            return null;
        }
        $st = db()->prepare("SELECT COUNT(*) FROM ll_backup WHERE type='auto' AND created_at >= ?");
        $st->execute([date('Y-m-d') . ' 00:00:00']);
        if ((int)$st->fetchColumn() > 0) {
            return null;
        }
        $dir = backup_dir();
        $lockPath = $dir . '/.backup.lock';
        $lock = @fopen($lockPath, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return null;
        }
        try {
            return backup_create('auto', 0);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    } catch (Throwable $e) {
        error_log('LayLedger auto backup failed: ' . $e->getMessage());
        return null;
    }
}
