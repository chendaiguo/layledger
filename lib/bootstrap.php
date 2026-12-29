<?php
/**
 * LayLedger 基础引导：配置、数据库、会话、JSON 输入输出、权限
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');
mb_internal_encoding('UTF-8');

define('LL_ROOT', dirname(__DIR__));

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('LLSESSID');
    session_start();
}

/** 读取配置（静态缓存） */
function cfg(): array
{
    static $cfg = null;
    if (is_array($cfg)) {
        return $cfg;
    }
    $file = LL_ROOT . '/config.php';
    if (!is_file($file)) {
        json_out(['code' => 500, 'msg' => '缺少 config.php 配置文件']);
    }
    $cfg = require $file;
    return $cfg;
}

/** PDO 单例 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = cfg()['db'];
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . (int)$c['port'] . ';dbname=' . $c['name'] . ';charset=' . $c['charset'];
    try {
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        json_out(['code' => 500, 'msg' => '数据库连接失败：' . $e->getMessage()]);
    }
    return $pdo;
}

/** 输出 JSON 并结束 */
function json_out(array $payload): void
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ok($data = null, string $msg = ''): void
{
    json_out(['code' => 0, 'msg' => $msg, 'data' => $data]);
}

function fail(string $msg, int $code = 1): void
{
    json_out(['code' => $code, 'msg' => $msg]);
}

/** 读取请求参数：兼容 JSON body 与 form-post */
function req_input(): array
{
    static $in = null;
    if (is_array($in)) {
        return $in;
    }
    $in = [];
    $raw = file_get_contents('php://input');
    if ($raw !== '' && $raw !== false) {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $in = $j;
        }
    }
    if (!$in) {
        $in = $_POST ?: [];
    }
    return $in;
}

function inp(string $key, $default = null)
{
    $d = req_input();
    return array_key_exists($key, $d) ? $d[$key] : $default;
}

/** 金额 → 分（整数），避免浮点误差 */
function to_cents($v): int
{
    $v = str_replace([',', ' ', '，', '￥', '¥'], '', (string)$v);
    if ($v === '' || !is_numeric($v)) {
        return 0;
    }
    return (int)round((float)$v * 100);
}

/** 分 → 金额字符串 */
function fmt_cents(int $c): string
{
    $sign = $c < 0 ? '-' : '';
    $c = abs($c);
    return $sign . intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
}

/** 头像对外访问地址（空则返回空串）；放在 bootstrap 里，登录页渲染也要用 */
function avatar_url(string $rel): string
{
    return $rel === '' ? '' : 'uploads/' . $rel;
}

/** 密码强度校验：≥8 位，且大写/小写/数字/符号至少三类。返回 null 表示合格 */
function password_error(string $pwd): ?string
{
    if (mb_strlen($pwd) < 8) {
        return '密码至少 8 位';
    }
    $types = 0;
    if (preg_match('/[A-Z]/', $pwd)) $types++;
    if (preg_match('/[a-z]/', $pwd)) $types++;
    if (preg_match('/[0-9]/', $pwd)) $types++;
    if (preg_match('/[^A-Za-z0-9]/', $pwd)) $types++;
    if ($types < 3) {
        return '密码需包含大写字母、小写字母、数字、符号中的至少三类';
    }
    return null;
}

/** 是否处于锁屏状态（会话仍在，只是界面锁定） */
function session_locked(): bool
{
    return !empty($_SESSION['locked']);
}

/**
 * 写一条操作日志（v1.8）。
 * 日志只增不改不删；写失败不影响主业务，避免审计把正常操作拖死。
 */
function log_write(string $action, string $category, string $target = '', string $detail = '',
                   ?int $uid = null, string $username = '', string $realName = ''): void
{
    try {
        if ($uid === null) {
            $uid = (int)($_SESSION['uid'] ?? 0);
        }
        if ($username === '') {
            $username = (string)($_SESSION['uname'] ?? '');
        }
        if ($realName === '') {
            $realName = (string)($_SESSION['ureal'] ?? '');
        }
        $cut = static function (string $v, int $n): string {
            $v = trim($v);
            return mb_strlen($v) > $n ? mb_substr($v, 0, $n) . '…' : $v;
        };
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $st = db()->prepare('INSERT INTO ll_log (user_id, username, real_name, category, action, target, detail, ip, ua, created_at)
                             VALUES (?,?,?,?,?,?,?,?,?,NOW())');
        $st->execute([$uid, $cut($username, 50), $cut($realName, 50), $cut($category, 20),
                      $cut($action, 40), $cut($target, 160), $cut($detail, 500), $cut($ip, 45), $cut($ua, 200)]);
    } catch (Throwable $e) {
        // 老库还没执行 upgrade-v1.8.sql 时不要让业务 500，只记到 PHP 错误日志
        error_log('LayLedger log_write failed: ' . $e->getMessage());
    }
}

/** 当前登录用户，未登录返回 null */
function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    // 锁屏状态下保留会话（锁屏本身就是“空闲”的结果），避免解锁时被判定为未登录
    if (session_locked()) {
        $_SESSION['last_active'] = time();
    }
    $timeout = (int)(cfg()['idle_timeout'] ?? 0);
    if (!session_locked() && $timeout > 0 && !empty($_SESSION['last_active']) && time() - (int)$_SESSION['last_active'] > $timeout) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['last_active'] = time();
    $id  = (int)$_SESSION['uid'];
    $role = (string)($_SESSION['urole'] ?? 'viewer');
    $p = perms_of($id, $role);
    return [
        'id'        => $id,
        'username'  => (string)($_SESSION['uname'] ?? ''),
        'real_name' => (string)($_SESSION['ureal'] ?? ''),
        'avatar'    => avatar_url((string)($_SESSION['uavatar'] ?? '')),
        'role'      => $role,
        'perms'     => $p['menus'],
        'acts'      => $p['acts'],
    ];
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        json_out(['code' => 401, 'msg' => '登录已失效，请重新登录']);
    }
    if (session_locked()) {
        json_out(['code' => 423, 'msg' => '屏幕已锁定，请输入登录密码解锁']);
    }
    return $u;
}

/** 角色校验：传入允许的角色列表 */
function require_role(array $roles): array
{
    $u = require_login();
    if (!in_array($u['role'], $roles, true)) {
        fail('当前账号没有该操作权限');
    }
    return $u;
}

function is_readonly_role(string $role): bool
{
    return $role === 'viewer';
}

/** 规范化期间 YYYY-MM */
function norm_period($p): string
{
    $p = trim((string)$p);
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) {
        fail('会计期间格式应为 YYYY-MM，月份为 01～12');
    }
    $y = (int)substr($p, 0, 4);
    if ($y < 1900 || $y > 2999) {
        fail('会计期间年份应在 1900～2999 之间');
    }
    return $p;
}

function period_next(string $p): string
{
    [$y, $m] = array_map('intval', explode('-', $p));
    $m++;
    if ($m > 12) {
        $y++;
        $m = 1;
    }
    return sprintf('%04d-%02d', $y, $m);
}

/** 系统参数读写 */
function opt_get(string $k, string $default = ''): string
{
    $st = db()->prepare('SELECT v FROM ll_option WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function opt_set(string $k, string $v): void
{
    $st = db()->prepare('INSERT INTO ll_option (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    $st->execute([$k, $v]);
}

/** 列表每页条数：统一限制在 5～100，旧库没有配置时回退默认值 */
function page_size_option(string $key, int $default = 20): int
{
    $v = (int)opt_get('page_size_' . $key, (string)$default);
    return max(5, min(100, $v > 0 ? $v : $default));
}

/** 全部菜单权限码 */
function menu_list(): array
{
    return ['home', 'dashboard', 'accounts', 'opening', 'voucher', 'vouchers', 'detail',
            'trial', 'balance', 'profit', 'period', 'password', 'setting', 'users', 'roles', 'logs', 'backup'];
}

/** 全部操作权限码 */
function act_list(): array
{
    return ['account.manage', 'opening.edit', 'voucher.edit', 'voucher.post', 'voucher.unpost',
            'voucher.void', 'voucher.delete', 'period.close', 'period.reopen', 'setting.save', 'user.manage',
            'log.view'];
}

/**
 * ---------------- v3.2.3 角色（内置 + 自定义） ----------------
 * ll_role 只负责「这套权限叫什么名字」，真正的管理员特权仍由 base（admin/accountant/viewer）决定。
 */
function role_fetch(int $id): ?array
{
    static $cache = [];
    if ($id <= 0) {
        return null;
    }
    if (array_key_exists($id, $cache)) {
        return $cache[$id];
    }
    $st = db()->prepare('SELECT * FROM ll_role WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $cache[$id] = ($row ?: null);
}

/** 全部角色（默认只返回启用的，按 sort、id 排序） */
function role_all(bool $onlyEnabled = false): array
{
    $sql = 'SELECT * FROM ll_role' . ($onlyEnabled ? ' WHERE status = 1' : '') . ' ORDER BY sort, id';
    return db()->query($sql)->fetchAll();
}

/** 账号角色展示名：有角色定义用定义名，否则用内置名 */
function user_role_label(int $roleId, string $base): string
{
    if ($roleId > 0) {
        $r = role_fetch($roleId);
        if ($r) {
            return (string)$r['name'];
        }
    }
    $t = ['admin' => '管理员', 'accountant' => '会计', 'viewer' => '只读'];
    return $t[$base] ?? $base;
}

/** 角色定义里声明的菜单/操作权限；内置角色或未配置时返回 null，表示按 base 默认 */
function role_declared_perms(array $role): ?array
{
    if (($role['kind'] ?? '') === 'builtin') {
        return null;
    }
    $menus = $role['perms'] === null || $role['perms'] === '' ? null : json_decode((string)$role['perms'], true);
    $acts  = $role['acts']  === null || $role['acts']  === '' ? null : json_decode((string)$role['acts'], true);
    if ($menus === null && $acts === null) {
        return null;
    }
    return [
        'menus' => $menus === null ? null : array_values(array_intersect(menu_list(), array_map('strval', $menus))),
        'acts'  => $acts  === null ? null : array_values(array_intersect(act_list(), array_map('strval', $acts))),
    ];
}

/** 角色默认权限（账号上没单独配 perms/acts 时使用） */
function role_default_perms(string $role): array
{
    $allMenus = menu_list();
    $allActs  = act_list();
    if ($role === 'admin') {
        return ['menus' => $allMenus, 'acts' => $allActs];
    }
    if ($role === 'accountant') {
        return [
            // 系统设置只给管理员；会计保留日常账务与自己的修改密码页
            'menus' => array_values(array_diff($allMenus, ['setting', 'users', 'roles', 'logs', 'backup'])),
            'acts'  => array_values(array_diff($allActs, ['period.reopen', 'setting.save', 'user.manage', 'log.view'])),
        ];
    }
    return [
        'menus' => ['home', 'dashboard', 'password', 'vouchers', 'detail', 'trial', 'balance', 'profit'],
        'acts'  => [],
    ];
}

/** 取某账号的有效权限（账号自定义优先，否则按角色默认） */
function perms_of(int $uid, string $role): array
{
    static $cache = [];
    if (isset($cache[$uid])) {
        return $cache[$uid];
    }
    $def   = role_default_perms($role);
    $menus = $def['menus'];
    $acts  = $def['acts'];

    $st = db()->prepare('SELECT role_id, perms, acts FROM ll_user WHERE id = ?');
    $st->execute([$uid]);
    $row = $st->fetch();

    // 先套用角色定义（自定义角色会带自己的菜单/操作清单），再套账号级自定义
    if ($row && (int)($row['role_id'] ?? 0) > 0) {
        $roleRow = role_fetch((int)$row['role_id']);
        if ($roleRow && (int)($roleRow['status'] ?? 0) === 1) {
            $declared = role_declared_perms($roleRow);
            if ($declared !== null) {
                // 角色定义里的菜单/操作即这套角色的全部权限，不再叠加 base 默认
                if (is_array($declared['menus'])) {
                    $menus = $declared['menus'];
                }
                if (is_array($declared['acts'])) {
                    $acts = $declared['acts'];
                }
            }
        }
    }

    if ($row) {
        if ($row['perms'] !== null && $row['perms'] !== '') {
            $m = json_decode((string)$row['perms'], true);
            if (is_array($m)) {
                $menus = array_values(array_intersect(menu_list(), array_map('strval', $m)));
            }
        }
        if ($row['acts'] !== null && $row['acts'] !== '') {
            $a = json_decode((string)$row['acts'], true);
            if (is_array($a)) {
                $acts = array_values(array_intersect(act_list(), array_map('strval', $a)));
            }
        }
    }
    // “修改密码”是所有登录账号的自助功能，不受角色和自定义权限影响
    $menus = array_values(array_unique(array_merge($menus, ['password'])));
    // 系统设置属于管理功能：非管理员即使被勾了自定义权限也不可见、不可保存
    if ($role !== 'admin') {
        $menus = array_values(array_diff($menus, ['setting', 'backup']));
        $acts  = array_values(array_diff($acts, ['setting.save']));
    }
    return $cache[$uid] = ['menus' => $menus, 'acts' => $acts];
}

function can_act(array $u, string $act): bool
{
    return in_array($act, $u['acts'] ?? [], true);
}

/**
 * 按接口统一鉴权：菜单类接口看菜单权限，写入类接口看操作权限。
 * 不在表里的接口（login/logout/me/lock/unlock/password.change）不处理。
 */
function guard_act(string $act): void
{
    $MENU = [
        'dashboard'      => 'dashboard',
        'opening.list'   => 'opening',
        'voucher.list'   => 'vouchers',
        'voucher.get'    => 'vouchers',
        'voucher.print'  => 'vouchers',
        'attach.list'    => 'vouchers',
        'attach.download'=> 'vouchers',
        'voucher.save'   => 'voucher',
        'report.trial'   => 'trial',
        'report.detail'  => 'detail',
        'report.balance' => 'balance',
        'report.profit'  => 'profit',
        'period.list'    => 'period',
        'users.list'     => 'users',
        'log.list'       => 'logs',
        'backup.list'    => 'backup',
        'backup.download'=> 'backup',
        'backup.create'  => 'backup',
        'backup.delete'  => 'backup',
        'backup.config'  => 'backup',
    ];
    $WRITE = [
        'account.list'   => null,           // 只读公共数据，下拉框要用，登录即可
        'account.save'   => 'account.manage',
        'account.delete' => 'account.manage',
        'opening.save'   => 'opening.edit',
        'voucher.save'   => 'voucher.edit',
        'voucher.post'   => 'voucher.post',
        'voucher.submit' => 'voucher.post',
        'voucher.withdraw' => null,       // API 内再限制为制单人或管理员
        'voucher.unpost' => 'voucher.unpost',
        'voucher.void'   => 'voucher.void',
        'voucher.approve' => null,        // 审批人由审批步骤指定，API 内校验
        'voucher.reject'  => null,        // 审批人由审批步骤指定，API 内校验
        'voucher.unapprove' => null,       // API 内再限制为管理员
        'voucher.delete' => 'voucher.delete',
        'attach.upload'  => 'voucher.edit',
        'attach.delete'  => 'voucher.edit',
        'period.close'   => 'period.close',
        'period.create'  => 'period.close',
        'period.reopen'  => 'period.reopen',
        'option.save'    => 'setting.save',
        'users.save'     => 'user.manage',
        'users.delete'   => 'user.manage',
        'users.resetpwd' => 'user.manage',
        'log.list'       => 'log.view',
    ];

    if (!isset($MENU[$act]) && !array_key_exists($act, $WRITE)) {
        return;
    }
    $u = require_login();

    if (isset($MENU[$act]) && !in_array($MENU[$act], $u['perms'] ?? [], true)) {
        json_out(['code' => 403, 'msg' => '当前账号没有该菜单的访问权限']);
    }
    if (array_key_exists($act, $WRITE)) {
        $need = $WRITE[$act];
        if ($need !== null && !can_act($u, $need)) {
            json_out(['code' => 403, 'msg' => '当前账号没有该操作权限']);
        }
    }
}
