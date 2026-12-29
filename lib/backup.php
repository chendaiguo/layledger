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
    $type = in_array($type, ['auto', 'manual', 'pre'], true) ? $type : 'manual';
    $note = $type === 'auto' ? '每日自动备份' : ($type === 'pre' ? '恢复前自动备份' : '手动备份');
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
        $write('-- 备份类型：' . ($type === 'auto' ? '每日自动' : ($type === 'pre' ? '恢复前自动' : '手动')) . "\n");
        $write('-- 数据库驱动：' . $driver . "\n");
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
            'type_text' => $type === 'auto' ? '每日自动' : ($type === 'pre' ? '恢复前自动' : '手动'),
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
function backup_list(int $page, int $limit, string $order = 'desc'): array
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
    // 默认按备份时间倒序（最新在最上），order=asc 时正序（最早在最上）
    $dir = strtolower($order) === 'asc' ? 'ASC' : 'DESC';
    $st = db()->query('SELECT b.*, COALESCE(NULLIF(u.real_name, \'\'), u.username, \'\') AS creator
                       FROM ll_backup b LEFT JOIN ll_user u ON u.id = b.created_by
                       ORDER BY b.created_at ' . $dir . ', b.id ' . $dir . ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset);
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
            'type_text' => $r['type'] === 'auto' ? '每日自动' : ($r['type'] === 'pre' ? '恢复前自动' : '手动'),
            'status' => (string)$r['status'],
            'status_text' => $r['status'] === 'success' ? '成功' : '失败',
            'created_at' => (string)$r['created_at'],
            'creator' => in_array((string)$r['type'], ['auto', 'pre'], true) ? '系统计划' : ((string)$r['creator'] !== '' ? (string)$r['creator'] : '系统'),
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

/**
 * 把备份 SQL 拆成单条语句。
 * 不能简单 explode(';')：摘要、备注、文件名里都可能带分号。
 */
function backup_split_sql(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $quote = null;
    $lineComment = false;
    $blockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        if ($lineComment) {
            if ($ch === "\n") {
                $lineComment = false;
                $buf .= "\n";
            }
            continue;
        }
        if ($blockComment) {
            if ($ch === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\' && $quote !== '`') {
                if ($i + 1 < $len) {
                    $buf .= $sql[++$i];
                }
                continue;
            }
            if ($ch === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $buf .= $sql[++$i];
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
            $buf .= $ch;
            continue;
        }
        if ($ch === '-' && $next === '-') {
            $prev = $i > 0 ? $sql[$i - 1] : "\n";
            if ($i === 0 || $prev === "\n" || $prev === "\r" || ctype_space($prev)) {
                $lineComment = true;
                $i++;
                continue;
            }
        }
        if ($ch === '/' && $next === '*') {
            $blockComment = true;
            $i++;
            continue;
        }
        if ($ch === ';') {
            $one = trim($buf);
            if ($one !== '') {
                $out[] = $one;
            }
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $one = trim($buf);
    if ($one !== '') {
        $out[] = $one;
    }
    return $out;
}

/** 执行一份 LayLedger 备份 SQL；返回执行的语句数。$onProgress($done,$total) 可选 */
function backup_apply_sql(string $path, string $expectedDriver = '', ?callable $onProgress = null): int
{
    if (!is_file($path)) {
        throw new RuntimeException('备份文件不存在：' . basename($path));
    }
    $sql = @file_get_contents($path);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('备份文件为空或无法读取');
    }
    $head = substr($sql, 0, 4096);
    if (strpos($head, '-- LayLedger 数据库备份') !== 0) {
        throw new RuntimeException('不是 LayLedger 生成的备份文件，已拒绝恢复');
    }
    if ($expectedDriver !== '' && preg_match('/^--\s*数据库驱动：([A-Za-z0-9_]+)\s*$/m', $head, $m)) {
        if (strtolower($m[1]) !== strtolower($expectedDriver)) {
            throw new RuntimeException('备份文件来自 ' . $m[1] . ' 数据库，不能恢复到当前 ' . $expectedDriver . ' 数据库');
        }
    }

    $statements = backup_split_sql($sql);
    if (!$statements) {
        throw new RuntimeException('备份文件里没有可执行的 SQL');
    }
    $pdo = db();
    $done = 0;
    $total = count($statements);
    // 语句很多时不用每条都回调，约 80 次更新足够让进度条平滑推进
    $step = max(1, (int)floor($total / 80));
    foreach ($statements as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') {
            continue;
        }
        if (!preg_match('/^(?:SET|DROP\s+TABLE|CREATE\s+TABLE|INSERT\s+INTO|LOCK\s+TABLES|UNLOCK\s+TABLES|ALTER\s+TABLE)\b/i', $stmt)) {
            throw new RuntimeException('备份文件包含不支持的语句，已停止恢复：' . mb_substr($stmt, 0, 80));
        }
        try {
            $pdo->exec($stmt);
        } catch (Throwable $e) {
            throw new RuntimeException('执行第 ' . ($done + 1) . ' 条 SQL 失败：' . $e->getMessage());
        }
        $done++;
        if ($onProgress !== null && ($done === 1 || $done === $total || $done % $step === 0)) {
            $onProgress($done, $total);
        }
    }
    if ($done === 0) {
        throw new RuntimeException('备份文件里没有可执行的 SQL');
    }
    return $done;
}

/**
 * 从指定备份恢复数据库。
 * 与旧接口的区别：支持进度回调，流式恢复弹窗用它把真实执行进度推给前端。
 * 成功返回恢复信息；失败抛出 RuntimeException（已尽量自动回滚并写操作日志）。
 *
 * @param callable|null $onProgress function(int $percent, string $stage, string $detail): void
 */
function backup_restore(int $id, int $uid, ?callable $onProgress = null): array
{
    $notify = static function (int $percent, string $stage, string $detail) use ($onProgress): void {
        if ($onProgress === null) {
            return;
        }
        try {
            $onProgress(max(0, min(100, $percent)), $stage, $detail);
        } catch (Throwable $ignored) {
            // 进度输出失败不能影响真正的恢复流程
        }
    };

    $notify(2, 'verify', '正在校验备份记录与 SQL 文件');
    $b = backup_find($id);
    if (!$b || ($b['status'] ?? '') !== 'success') {
        throw new RuntimeException('备份记录不存在或备份失败，不能恢复');
    }
    $name = basename((string)$b['filename']);
    if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]+\.sql$/', $name)) {
        throw new RuntimeException('备份文件名不合法');
    }
    $dir = backup_dir();
    $path = $dir . '/' . $name;
    $realPath = realpath($path);
    $realDir = realpath($dir);
    if (!$realPath || !$realDir || strpos($realPath, $realDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($realPath)) {
        throw new RuntimeException('备份文件已丢失，请重新备份后再恢复');
    }

    $driver = (string)db()->getAttribute(PDO::ATTR_DRIVER_NAME);

    // 恢复会 DROP/CREATE 业务表，先自动留一份当前数据，失败时也能回退。
    $notify(5, 'safety', '正在自动备份当前数据，完成后才开始覆盖');
    try {
        $safety = backup_create('pre', $uid);
    } catch (Throwable $e) {
        throw new RuntimeException('恢复前自动备份当前数据失败，已取消恢复：' . $e->getMessage());
    }
    $safetyName = (string)$safety['filename'];
    $safetyPath = $dir . '/' . $safetyName;
    $notify(15, 'restore', '恢复前备份已完成，开始执行恢复');

    $done = 0;
    $rollback = false;
    $err = '';
    try {
        $done = backup_apply_sql($realPath, $driver, static function (int $doneNow, int $total) use ($notify): void {
            $percent = 18 + (int)floor($doneNow / max(1, $total) * 70);
            $notify($percent, 'sql', '已执行 ' . $doneNow . ' / ' . $total . ' 条 SQL');
        });
    } catch (Throwable $e) {
        $err = $e->getMessage();
        $notify(90, 'rollback', '恢复失败，正在用恢复前备份自动回滚');
        try {
            backup_apply_sql($safetyPath, $driver);
            $rollback = true;
        } catch (Throwable $e2) {
            $err .= '；自动回滚也失败：' . $e2->getMessage();
        }
        try {
            backup_record('pre', 'success', $safetyName, (int)$safety['size'], $uid,
                '恢复失败后的回滚备份：' . $name);
        } catch (Throwable $ignored) {
        }
        log_write('backup.restore.fail', 'backup', '数据库备份',
            '恢复 ' . $name . ' 失败：' . $err . ($rollback ? '（已自动回滚）' : ''));
        throw new RuntimeException('恢复失败：' . $err . ($rollback
            ? '。已自动回滚到恢复前数据。'
            : '。请立即检查数据，并可从备份列表恢复最近备份。'));
    }

    $notify(92, 'records', '正在补登备份记录并整理列表');
    // 目标备份里的 ll_backup 会覆盖恢复前的记录。恢复成功后补登被恢复的备份本身
    // 和“恢复前自动备份”，否则刚恢复的那条记录会从列表里消失。
    try {
        $chk = db()->prepare('SELECT COUNT(*) FROM ll_backup WHERE filename = ?');
        $chk->execute([$name]);
        if ((int)$chk->fetchColumn() === 0) {
            $tid = backup_record((string)($b['type'] ?? 'manual'), 'success', $name, (int)($b['size'] ?? 0),
                (int)($b['created_by'] ?? 0), (string)($b['note'] ?? ''));
            if ($tid > 0 && !empty($b['created_at'])) {
                db()->prepare('UPDATE ll_backup SET created_at = ? WHERE id = ?')
                    ->execute([(string)$b['created_at'], $tid]);
            }
        }
    } catch (Throwable $ignored) {
    }
    try {
        backup_record('pre', 'success', $safetyName, (int)$safety['size'], $uid,
            '恢复前自动备份：' . $name);
    } catch (Throwable $ignored) {
    }
    log_write('backup.restore', 'backup', '数据库备份',
        '从 ' . $name . ' 恢复，执行 ' . $done . ' 条 SQL；恢复前备份 ' . $safetyName);
    $notify(100, 'done', '恢复完成，共执行 ' . $done . ' 条 SQL');

    return [
        'filename' => $name,
        'statements' => $done,
        'safety_filename' => $safetyName,
        'safety_size_text' => (string)$safety['size_text'],
    ];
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
