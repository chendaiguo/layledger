<?php
/**
 * LayLedger 接口层：所有前后端交互都走 ?act=xxx
 */
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/ledger.php';
require __DIR__ . '/lib/backup.php';

$act = isset($_GET['act']) ? (string)$_GET['act'] : '';

try {
    // 统一鉴权：菜单权限 / 操作权限
    // 上传内容超过 post_max_size 时，PHP 会清空 $_POST/$_FILES，这里给出可读提示
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0
    && empty($_POST) && empty($_FILES)
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $pm = ini_get('post_max_size') ?: '8M';
    fail('上传内容超过服务器限制 post_max_size=' . $pm . '，请调大 php.ini 的 post_max_size / upload_max_filesize，或压缩文件后重试');
}

guard_act($act);

    // 每日到点备份没有常驻进程：登录/任意接口请求时做一次轻量检查并补跑；
    // 需要严格准点可让 Windows 计划任务/服务器 cron 调 backup_cron.php。
    if (current_user()) {
        backup_auto_tick();
    }

    switch ($act) {

        // ---------------- 图形验证码（登录页，无需登录） ----------------
        case 'captcha': {
            $chars = 'ABCDEFGHJKLMNPQRSTUVWXY23456789';
            $code = '';
            for ($i = 0; $i < 4; $i++) {
                $code .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $_SESSION['captcha_code'] = $code;
            $_SESSION['captcha_at']   = time();
            if (function_exists('imagecreatetruecolor')) {
                $w = 120; $h = 40;
                $im = imagecreatetruecolor($w, $h);
                $bg = imagecolorallocate($im, 247, 249, 253);
                imagefilledrectangle($im, 0, 0, $w, $h, $bg);
                // 干扰线
                imagesetthickness($im, 1);
                for ($i = 0; $i < 5; $i++) {
                    $c = imagecolorallocate($im, random_int(150, 205), random_int(150, 205), random_int(190, 235));
                    imageline($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
                }
                // 噪点
                for ($i = 0; $i < 160; $i++) {
                    $c = imagecolorallocate($im, random_int(170, 225), random_int(170, 225), random_int(170, 225));
                    imagesetpixel($im, random_int(1, $w - 1), random_int(1, $h - 1), $c);
                }
                // 字符
                $x = 12;
                for ($i = 0; $i < 4; $i++) {
                    $c = imagecolorallocate($im, random_int(20, 70), random_int(30, 90), random_int(110, 180));
                    imagestring($im, 5, $x, random_int(6, 18), $code[$i], $c);
                    $x += 25;
                }
                imagerectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 214, 223, 235));
                while (ob_get_level() > 0) { ob_end_clean(); }
                header('Content-Type: image/png');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
                imagepng($im);
                imagedestroy($im);
                exit;
            }
            // 没有 GD 时退化为 SVG（保证登录页不空白）
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: image/svg+xml; charset=utf-8');
            header('Cache-Control: no-store');
            echo '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="40"><rect width="100%" height="100%" fill="#f7f9fd" stroke="#d6dfeb"/>'
               . '<text x="60" y="28" font-family="monospace" font-size="24" letter-spacing="6" text-anchor="middle" fill="#33507f">' . $code . '</text></svg>';
            exit;
        }

        // ---------------- 登录 ----------------
        case 'login': {
            $u = trim((string)inp('username', ''));
            $p = (string)inp('password', '');
            $loginFail = function (string $reason) use ($u): void {
                log_write('login.fail', 'auth', $u !== '' ? $u : '（未填账号）', $reason, 0, $u);
                fail($reason);
            };
            if ($u === '' || $p === '') {
                $loginFail('请输入账号和密码');
            }
            if (opt_get('login_captcha', '1') === '1') {
                $input  = strtoupper(trim((string)inp('captcha', '')));
                $expect = (string)($_SESSION['captcha_code'] ?? '');
                $at     = (int)($_SESSION['captcha_at'] ?? 0);
                unset($_SESSION['captcha_code'], $_SESSION['captcha_at']);
                if ($expect === '' || time() - $at > 300) {
                    $loginFail('验证码已过期，请点击图片刷新后重试');
                }
                if ($input === '') {
                    $loginFail('请输入图形验证码');
                }
                if ($input !== strtoupper($expect)) {
                    $loginFail('验证码不正确，请重新输入');
                }
            }
            $st = db()->prepare('SELECT * FROM ll_user WHERE username = ?');
            $st->execute([$u]);
            $row = $st->fetch();
            if (!$row || (int)$row['status'] !== 1) {
                $loginFail('账号不存在或已停用');
            }
            if (!password_verify($p, (string)$row['password'])) {
                $loginFail('密码不正确');
            }
            $_SESSION['uid']   = (int)$row['id'];
            $_SESSION['uname'] = $row['username'];
            $_SESSION['ureal'] = $row['real_name'];
            $_SESSION['urole'] = $row['role'];
            $_SESSION['uavatar'] = (string)($row['avatar'] ?? '');
            $_SESSION['last_active'] = time();
            db()->prepare('UPDATE ll_user SET last_login = NOW() WHERE id = ?')->execute([(int)$row['id']]);
            log_write('login', 'auth', '账号 ' . $row['username'], '登录成功', (int)$row['id'], (string)$row['username'], (string)$row['real_name']);
            ok([
                'id'        => (int)$row['id'],
                'username'  => $row['username'],
                'real_name' => $row['real_name'],
                'role'      => $row['role'],
                'avatar'    => avatar_url((string)($row['avatar'] ?? '')),
            ], '登录成功');
        }

        case 'logout': {
            log_write('logout', 'auth', '账号 ' . (string)($_SESSION['uname'] ?? ''), '主动退出登录');
            $_SESSION = [];
            session_destroy();
            ok(null, '已退出');
        }

        case 'me': {
            // 注意：锁屏状态下也要能取到用户信息（用于渲染锁屏页），所以这里不用 require_login()
            $me = current_user();
            if (!$me) {
                json_out(['code' => 401, 'msg' => '登录已失效，请重新登录']);
            }
            $periods = db()->query('SELECT period, status FROM ll_period ORDER BY period DESC')->fetchAll();
            $cur = '';
            $today = date('Y-m');
            foreach ($periods as $p) {
                if ($p['status'] === 'open' && $p['period'] <= $today && $p['period'] > $cur) {
                    $cur = $p['period'];
                }
            }
            if ($cur === '' && $periods) {
                $cur = $periods[0]['period'];
            }
            $stAv = db()->prepare('SELECT avatar FROM ll_user WHERE id = ?');
            $stAv->execute([(int)$me['id']]);
            $me['avatar'] = avatar_url((string)$stAv->fetchColumn());
            $apCfg = approval_config();
            ok([
                'user'          => $me,
                'perms'         => $me['perms'],
                'acts'          => $me['acts'],
                'roles'         => array_map(function ($r) {
                    return [
                        'id'    => (int)$r['id'],
                        'name'  => $r['name'],
                        'kind'  => $r['kind'],
                        'base'  => $r['base'],
                        'status'=> (int)$r['status'],
                    ];
                }, role_all()),
                'readonly'      => !in_array('voucher.edit', $me['acts'], true),
                'locked'        => session_locked(),
                'company_name'  => opt_get('company_name', '示例有限公司'),
                'system_name'   => opt_get('system_name', 'LayLedger 莱账'),
                'title_prefix'  => opt_get('title_prefix', 'LayLedger 莱账'),
                'icp_no'        => opt_get('icp_no', ''),
                'police_no'     => opt_get('police_no', ''),
                'copyright_text'=> opt_get('copyright_text', 'All rights reserved.'),
                'lock_minutes'  => (int)opt_get('lock_minutes', '10'),
                'tab_max'       => max(3, min(20, (int)opt_get('tab_max', '8'))),
                'login_captcha' => (int)opt_get('login_captcha', '1'),
                'voucher_no_rule' => opt_get('voucher_no_rule', '{SEQ}'),
                'page_sizes'    => [
                    'account' => page_size_option('account'),
                    'voucher' => page_size_option('voucher'),
                    'detail'  => page_size_option('detail'),
                    'opening' => page_size_option('opening'),
                    'period'  => page_size_option('period'),
                    'log'     => page_size_option('log'),
                    'backup'  => page_size_option('backup'),
                    'user'    => page_size_option('user'),
                ],
                'approval'      => [
                    'enabled' => $apCfg['enabled'],
                    'mode' => $apCfg['mode'],
                    'mode_text' => approval_mode_text($apCfg['mode']),
                    'family' => $apCfg['family'],
                    'unit' => $apCfg['unit'],
                    'allow_self' => $apCfg['allow_self'],
                    'finance_uid' => $apCfg['finance_uid'],
                    'leader_uid' => $apCfg['leader_uid'],
                    'threshold' => $apCfg['threshold_text'],
                ],
                // 主题按账号保存，避免同一浏览器里 A 账号换色影响 B 账号
                'theme'         => opt_get('user_theme_' . $me['id'], ''),
                'idle_timeout'  => (int)(cfg()['idle_timeout'] ?? 0),
                'periods'       => $periods,
                'current_period'=> $cur,
                'server_date'   => date('Y-m-d'),
            ]);
        }

        case 'dashboard': {
            $u = require_login();
            $period = norm_period(inp('period', date('Y-m')));
            $b = balances($period);
            $cnt = db()->prepare('SELECT status, COUNT(*) c FROM ll_voucher WHERE period = ? GROUP BY status');
            $cnt->execute([$period]);
            $stat = ['draft' => 0, 'posted' => 0, 'void' => 0];
            foreach ($cnt->fetchAll() as $r) {
                $stat[$r['status']] = (int)$r['c'];
            }
            // 审批待办按“全部未结/已建期间”统计：工作台只显示本期账务，但审批不能因为切换期间被漏掉
            $apCnt = db()->query("SELECT COUNT(*) FROM ll_voucher WHERE status='posted' AND approval_status='pending'");
            $pendingApproval = (int)$apCnt->fetchColumn();
            // 当前登录人真正待办的审批节点；是否含自己录入的凭证由「允许自审」开关决定
            $allowSelf = approval_config()['allow_self'];
            $mineCntSql = "SELECT COUNT(*)
                    FROM ll_voucher v
                    INNER JOIN ll_voucher_approval a
                       ON a.voucher_id = v.id AND a.round_no = v.approval_round
                   WHERE v.status='posted' AND v.approval_status='pending'
                     AND a.status='pending' AND a.approver_id = ?";
            if (!$allowSelf) {
                $mineCntSql .= ' AND v.user_id <> ?';
            }
            $mineCnt = db()->prepare($mineCntSql);
            $mineCnt->execute($allowSelf ? [(int)$u['id']] : [(int)$u['id'], (int)$u['id']]);
            $pendingMine = (int)$mineCnt->fetchColumn();
            $todoSql = "SELECT v.id, v.period, v.voucher_no, v.voucher_date, v.total_debit, v.maker,
                        a.id AS step_id, a.step_type, a.created_at AS step_created_at,
                        COALESCE(NULLIF(u.real_name, ''), u.username, v.maker) AS maker_name,
                        (SELECT GROUP_CONCAT(DISTINCT e.summary ORDER BY e.line_no SEPARATOR '；')
                           FROM ll_entry e WHERE e.voucher_id = v.id) AS summary
                    FROM ll_voucher v
                    INNER JOIN ll_voucher_approval a
                       ON a.voucher_id = v.id AND a.round_no = v.approval_round
                    LEFT JOIN ll_user u ON u.id = v.user_id
                   WHERE v.status='posted' AND v.approval_status='pending'
                     AND a.status='pending' AND a.approver_id = ?";
            if (!$allowSelf) {
                $todoSql .= ' AND v.user_id <> ?';
            }
            $todoSql .= ' ORDER BY a.created_at DESC, v.id DESC LIMIT 20';
            $todoSt = db()->prepare($todoSql);
            $todoSt->execute($allowSelf ? [(int)$u['id']] : [(int)$u['id'], (int)$u['id']]);
            $approvalTodos = [];
            foreach ($todoSt->fetchAll() as $t) {
                $approvalTodos[] = [
                    'id'          => (int)$t['id'],
                    'period'      => (string)$t['period'],
                    'voucher_no'  => $t['voucher_no'] === null ? '' : (string)$t['voucher_no'],
                    'voucher_date'=> (string)$t['voucher_date'],
                    'summary'     => mb_substr((string)$t['summary'], 0, 50),
                    'amount'      => fmt_cents(to_cents($t['total_debit'])),
                    'maker'       => (string)$t['maker_name'],
                    'step_id'     => (int)$t['step_id'],
                    'step_type'   => (string)$t['step_type'],
                    'step_label'  => approval_step_label((string)$t['step_type']),
                    'submitted_at'=> (string)$t['step_created_at'],
                ];
            }
            // 最近凭证：分页（每页 8 张）
            $page  = max(1, (int)inp('page', 1));
            $limit = 8;
            $cntAll = db()->prepare('SELECT COUNT(*) FROM ll_voucher WHERE period = ?');
            $cntAll->execute([$period]);
            $recentTotal = (int)$cntAll->fetchColumn();
            $pages = max(1, (int)ceil($recentTotal / $limit));
            if ($page > $pages) {
                $page = $pages;
            }
            $offset = ($page - 1) * $limit;
            $last = db()->prepare('SELECT v.id, v.voucher_no, v.voucher_date, v.status, v.total_debit,
                        (SELECT GROUP_CONCAT(DISTINCT e.summary ORDER BY e.line_no SEPARATOR \'；\') FROM ll_entry e WHERE e.voucher_id = v.id) AS summary
                    FROM ll_voucher v WHERE v.period = ? ORDER BY v.id DESC LIMIT ' . $offset . ',' . $limit);
            $last->execute([$period]);
            $recent = [];
            foreach ($last->fetchAll() as $r) {
                $recent[] = [
                    'id'           => (int)$r['id'],
                    'voucher_no'   => $r['voucher_no'] === null ? '' : (string)$r['voucher_no'],
                    'voucher_date' => $r['voucher_date'],
                    'status'       => $r['status'],
                    'amount'       => fmt_cents(to_cents($r['total_debit'])),
                    'summary'      => mb_substr((string)$r['summary'], 0, 40),
                ];
            }
            $bs = report_balance($period);
            ok([
                'period'        => $period,
                'period_status' => period_status($period),
                'voucher_stat'  => $stat,
                'approval_pending' => $pendingApproval,
                'approval_mine'    => $pendingMine,
                'approval_todos'   => $approvalTodos,
                'debit_total'  => fmt_cents($b['totals']['debit']),
                'credit_total' => fmt_cents($b['totals']['credit']),
                'balanced'     => $b['totals']['balanced'],
                'asset_total'  => $bs['asset_total'],
                'profit'       => $bs['profit'],
                'recent'       => $recent,
                'recent_total' => $recentTotal,
                'recent_page'  => $page,
                'recent_pages' => $pages,
                'recent_limit' => $limit,
            ]);
        }

        // ---------------- 期初余额 ----------------
        case 'opening.list': {
            require_login();
            $period = norm_period(inp('period', date('Y-m')));
            $b = balances($period);
            $rows = [];
            foreach (accounts_all() as $a) {
                $g = $b['rows'][$a['id']] ?? null;
                $parentName = '';
                if ($a['parent_id']) {
                    $p = account_by_id((int)$a['parent_id']);
                    $parentName = $p ? $p['name'] : '';
                }
                $rows[] = [
                    'id'          => $a['id'],
                    'code'        => $a['code'],
                    'name'        => $a['name'],
                    'type'        => $a['type'],
                    'type_text'   => $a['type_text'],
                    'direction'   => $a['direction'],
                    'parent_name' => $parentName,
                    'opening'     => fmt_cents($a['opening_c']),
                    'ytd_debit'   => fmt_cents($g ? $g['ytd_debit'] : 0),
                    'ytd_credit'  => fmt_cents($g ? $g['ytd_credit'] : 0),
                ];
            }
            // 期初合计按科目方向汇总（不能按余额正负判断，备抵科目会出现反向余额）
            $od = 0;
            $oc = 0;
            foreach ($rows as $r) {
                if ((int)$r['direction'] === 1) {
                    $od += to_cents($r['opening']);
                } else {
                    $oc += to_cents($r['opening']);
                }
            }
            // 列表分页：合计仍按全部科目计算，保存时只提交当前页的输入框
            $page = max(1, (int)inp('page', 1));
            $limit = min(100, max(5, (int)inp('limit', page_size_option('opening'))));
            $total = count($rows);
            $pages = max(1, (int)ceil($total / $limit));
            if ($page > $pages) {
                $page = $pages;
            }
            $offset = ($page - 1) * $limit;
            $pageRows = array_slice($rows, $offset, $limit);
            ok([
                'period'     => $period,
                'accounts'   => $pageRows,
                'open_debit' => fmt_cents($od),
                'open_credit'=> fmt_cents($oc),
                'balanced'   => ($od === $oc),
                'total'      => $total,
                'page'       => $page,
                'pages'      => $pages,
                'limit'      => $limit,
            ]);
        }

        case 'opening.save': {
            $me = require_role(['admin', 'accountant']);
            if (is_readonly_role($me['role'])) {
                fail('只读账号不能修改期初余额');
            }
            $items = inp('items', []);
            if (!is_array($items) || !$items) {
                fail('没有要保存的期初余额');
            }
            $closed = (int)db()->query("SELECT COUNT(*) FROM ll_period WHERE status = 'closed'")->fetchColumn();
            if ($closed > 0) {
                fail('已有期间结账，期初余额不能再修改；如需调整请先反结账');
            }

            $map = [];
            foreach (accounts_all() as $a) {
                $map[$a['id']] = $a;
            }

            $pdo = db();
            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare('UPDATE ll_account SET opening = ? WHERE id = ?');
                foreach ($items as $it) {
                    $id = (int)($it['id'] ?? 0);
                    if (!isset($map[$id])) {
                        throw new RuntimeException('科目不存在（id=' . $id . '）');
                    }
                    $c = to_cents($it['opening'] ?? 0);
                    if ($c < 0) {
                        throw new RuntimeException('科目「' . $map[$id]['code'] . ' ' . $map[$id]['name'] . '」的期初余额不能为负数，贷方余额请确认科目方向');
                    }
                    $st->execute([fmt_cents($c), $id]);
                    $map[$id]['opening_c'] = $c;
                }

                $d = 0;
                $cr = 0;
                foreach ($map as $a) {
                    if ($a['direction'] === 1) {
                        $d += $a['opening_c'];
                    } else {
                        $cr += $a['opening_c'];
                    }
                }
                if ($d !== $cr) {
                    throw new RuntimeException('期初借贷不平衡：借方合计 ' . fmt_cents($d) . '，贷方合计 ' . fmt_cents($cr) . '，差额 ' . fmt_cents($d - $cr));
                }

                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                fail($e->getMessage());
            }
            log_write('opening.save', 'opening', '期初余额', '批量保存 ' . count($items) . ' 个科目的期初余额');
            ok(null, '期初余额已保存');
        }

        // ---------------- 科目 ----------------
        case 'account.list': {
            require_login();
            $rows = [];
            foreach (accounts_all() as $a) {
                $rows[] = [
                    'id'        => $a['id'],
                    'code'      => $a['code'],
                    'name'      => $a['name'],
                    'type'      => $a['type'],
                    'type_text' => $a['type_text'],
                    'direction' => $a['direction'],
                    'direction_text' => $a['direction'] === 1 ? '借' : '贷',
                    'parent_id' => $a['parent_id'],
                    'is_leaf'   => $a['is_leaf'],
                    'opening'   => fmt_cents($a['opening_c']),
                    'status'    => $a['status'],
                ];
            }
            ok($rows);
        }

        case 'account.save': {
            $me = require_role(['admin', 'accountant']);
            if (is_readonly_role($me['role'])) {
                fail('只读账号不能修改科目');
            }
            $id     = (int)inp('id', 0);
            $isNew  = $id <= 0;
            $code   = trim((string)inp('code', ''));
            $name   = trim((string)inp('name', ''));
            $type   = (string)inp('type', '');
            $parent = (int)inp('parent_id', 0);
            $open   = to_cents(inp('opening', 0));
            $status = (int)inp('status', 1) === 1 ? 1 : 0;

            if (!preg_match('/^[0-9]{3,20}$/', $code)) {
                fail('科目编码只能由数字组成（3～20 位）');
            }
            if ($name === '') {
                fail('科目名称不能为空');
            }
            if (!isset(TYPE_TEXT[$type])) {
                fail('科目类型不合法');
            }
            // 方向：显式传入优先；编辑已有科目时保留原方向（累计折旧这类备抵科目不能按类型硬推）
            $oldRow = null;
            if ($id > 0) {
                $q = db()->prepare('SELECT code, type, direction FROM ll_account WHERE id = ?');
                $q->execute([$id]);
                $oldRow = $q->fetch() ?: null;
                if (!$oldRow) {
                    fail('要修改的科目不存在');
                }
            }
            if (inp('direction') !== null) {
                $direction = (int)inp('direction') === 2 ? 2 : 1;
            } elseif ($oldRow) {
                $direction = (int)$oldRow['direction'];
            } else {
                $direction = in_array($type, ['asset', 'expense'], true) ? 1 : 2;
            }

            $pdo = db();
            $pdo->beginTransaction();
            try {
                $dup = $pdo->prepare('SELECT id FROM ll_account WHERE code = ? AND id <> ?');
                $dup->execute([$code, $id]);
                if ($dup->fetchColumn()) {
                    throw new RuntimeException('科目编码 ' . $code . ' 已存在');
                }

                if ($parent > 0) {
                    if ($parent === $id) {
                        throw new RuntimeException('上级科目不能是自己');
                    }
                    $ps = $pdo->prepare('SELECT id FROM ll_account WHERE id = ?');
                    $ps->execute([$parent]);
                    if (!$ps->fetchColumn()) {
                        throw new RuntimeException('上级科目不存在');
                    }
                }

                if ($id > 0) {
                    $has = $pdo->prepare('SELECT COUNT(*) FROM ll_entry WHERE account_id = ?');
                    $has->execute([$id]);
                    $used = (int)$has->fetchColumn();
                    if ($used > 0 && $oldRow
                        && ($oldRow['code'] !== $code || $oldRow['type'] !== $type || (int)$oldRow['direction'] !== $direction)) {
                        throw new RuntimeException('该科目已有凭证发生额，不能再修改编码、类型和余额方向');
                    }
                    $pdo->prepare('UPDATE ll_account SET code=?, name=?, type=?, direction=?, parent_id=?, opening=?, status=? WHERE id=?')
                        ->execute([$code, $name, $type, $direction, $parent > 0 ? $parent : null, fmt_cents($open), $status, $id]);
                } else {
                    $pdo->prepare('INSERT INTO ll_account (code, name, type, direction, parent_id, is_leaf, opening, status, sort) VALUES (?,?,?,?,?,1,?,?,?)')
                        ->execute([$code, $name, $type, $direction, $parent > 0 ? $parent : null, fmt_cents($open), $status, (int)$code]);
                    $id = (int)$pdo->lastInsertId();
                }

                // 维护上级科目的 is_leaf 标记
                if ($parent > 0) {
                    $pdo->prepare('UPDATE ll_account SET is_leaf = 0 WHERE id = ?')->execute([$parent]);
                }

                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                fail($e->getMessage());
            }
            log_write($isNew ? 'account.create' : 'account.update', 'account', '科目 ' . $code . ' ' . $name,
                ($isNew ? '新增' : '修改') . '科目，类型 ' . (TYPE_TEXT[$type] ?? $type) . '，余额方向 ' . ($direction === 1 ? '借' : '贷'));

            // 新增明细科目后，上级科目变成汇总科目；若已有凭证直接用了上级科目，记账会被拦下，这里提前告知
            $note = '';
            if ($parent > 0) {
                $qs = db()->prepare('SELECT v.status AS st, COUNT(DISTINCT v.id) AS cnt FROM ll_entry e JOIN ll_voucher v ON v.id = e.voucher_id WHERE e.account_id = ? GROUP BY v.status');
                $qs->execute([$parent]);
                $draft = 0;
                $posted = 0;
                foreach ($qs->fetchAll() as $r) {
                    if ($r['st'] === 'draft') {
                        $draft = (int)$r['cnt'];
                    } elseif ($r['st'] === 'posted') {
                        $posted = (int)$r['cnt'];
                    }
                }
                if ($draft + $posted > 0) {
                    $pn = db()->prepare('SELECT code, name FROM ll_account WHERE id = ?');
                    $pn->execute([$parent]);
                    $prow = $pn->fetch();
                    $pname = $prow ? ($prow['code'] . ' ' . $prow['name']) : ('#' . $parent);
                    $parts = [];
                    if ($draft > 0) {
                        $parts[] = '草稿 ' . $draft . ' 张';
                    }
                    if ($posted > 0) {
                        $parts[] = '已记账 ' . $posted . ' 张';
                    }
                    $note = '；该明细已生效。提示：上级科目「' . $pname . '」目前仍有凭证直接使用它（' . implode('、', $parts) . '），这些凭证需要改选明细科目后才能记账';
                }
            }
            ok(['id' => $id], '保存成功' . $note);
        }

        case 'account.delete': {
            require_role(['admin']);
            $id = (int)inp('id', 0);
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare('SELECT * FROM ll_account WHERE id = ?');
                $st->execute([$id]);
                $a = $st->fetch();
                if (!$a) {
                    throw new RuntimeException('科目不存在');
                }
                $c1 = $pdo->prepare('SELECT COUNT(*) FROM ll_account WHERE parent_id = ?');
                $c1->execute([$id]);
                if ((int)$c1->fetchColumn() > 0) {
                    throw new RuntimeException('该科目下面还有子科目，请先处理子科目');
                }
                $c2 = $pdo->prepare('SELECT COUNT(*) FROM ll_entry WHERE account_id = ?');
                $c2->execute([$id]);
                if ((int)$c2->fetchColumn() > 0) {
                    throw new RuntimeException('该科目已有凭证发生额，不能删除（可改为停用）');
                }
                $pdo->prepare('DELETE FROM ll_account WHERE id = ?')->execute([$id]);
                if ($a['parent_id'] !== null) {
                    $c3 = $pdo->prepare('SELECT COUNT(*) FROM ll_account WHERE parent_id = ?');
                    $c3->execute([$a['parent_id']]);
                    if ((int)$c3->fetchColumn() === 0) {
                        $pdo->prepare('UPDATE ll_account SET is_leaf = 1 WHERE id = ?')->execute([$a['parent_id']]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                fail($e->getMessage());
            }
            log_write('account.delete', 'account', '科目 ' . $a['code'] . ' ' . $a['name'], '删除科目（无发生额）');
            ok(null, '已删除');
        }

        // ---------------- 凭证 ----------------
        case 'voucher.list': {
            $me = require_login();
            $periodRaw = (string)inp('period', '');
            $allPeriods = ($periodRaw === 'all');
            $period = $allPeriods ? '' : norm_period($periodRaw !== '' ? $periodRaw : date('Y-m'));
            $status = (string)inp('status', '');
            $kw     = trim((string)inp('keyword', ''));
            $page   = max(1, (int)inp('page', 1));
            $limit  = min(100, max(5, (int)inp('limit', page_size_option('voucher'))));

            $where  = [];
            $params = [];
            if (!$allPeriods) {
                $where[] = 'v.period = ?';
                $params[] = $period;
            }
            if (in_array($status, ['draft', 'posted', 'void'], true)) {
                $where[]  = 'v.status = ?';
                $params[] = $status;
            }
            // 审批筛选：none=已记账但未提交；pending=审批中；approved/rejected 按审批结果
            $approval = (string)inp('approval', '');
            if ($approval === 'none') {
                $where[] = "v.status = 'posted' AND v.approval_status = 'none'";
            } elseif ($approval === 'pending') {
                $where[] = "v.status = 'posted' AND v.approval_status = 'pending'";
            } elseif ($approval === 'mine') {
                // 允许自审时，自己录入的凭证也会出现在「待我审批」里
                $allowSelfList = approval_config()['allow_self'];
                $where[] = "v.status = 'posted' AND v.approval_status = 'pending'"
                            . ($allowSelfList ? '' : ' AND v.user_id <> ?')
                            . " AND EXISTS (SELECT 1 FROM ll_voucher_approval a
                                         WHERE a.voucher_id = v.id AND a.round_no = v.approval_round
                                           AND a.status = 'pending' AND a.approver_id = ?)";
                if (!$allowSelfList) {
                    $params[] = (int)$me['id'];
                }
                $params[] = (int)$me['id'];
            } elseif (in_array($approval, ['approved', 'rejected'], true)) {
                $where[]  = 'v.approval_status = ?';
                $params[] = $approval;
            }
            // 按录入人筛选：me=只看我的，数字=指定账号，空=全部（所有人都能看全部凭证）
            $uFilter = (string)inp('user', '');
            if ($uFilter === 'me') {
                $where[]  = 'v.user_id = ?';
                $params[] = (int)$me['id'];
            } elseif ($uFilter !== '' && ctype_digit($uFilter)) {
                $where[]  = 'v.user_id = ?';
                $params[] = (int)$uFilter;
            }
            if ($kw !== '') {
                // 只有关键词是数字时才按凭证号和金额匹配，否则会因 0.00 命中所有分录
                $or = ['v.remark LIKE ?', 'v.voucher_no = ?'];
                $params[] = '%' . $kw . '%';
                $params[] = is_numeric($kw) ? (int)$kw : -1;

                $inner = ['e2.summary LIKE ?'];
                $params[] = '%' . $kw . '%';
                if (is_numeric($kw)) {
                    $inner[] = 'e2.debit = ?';
                    $inner[] = 'e2.credit = ?';
                    $params[] = (float)$kw;
                    $params[] = (float)$kw;
                }
                $where[] = '(' . implode(' OR ', $or) . ' OR EXISTS (SELECT 1 FROM ll_entry e2 WHERE e2.voucher_id = v.id AND (' . implode(' OR ', $inner) . ')))';
            }
            $sqlWhere = implode(' AND ', $where);
            $whereSql = $sqlWhere === '' ? '' : ' WHERE ' . $sqlWhere;

            $apEnabled = approval_config()['enabled'];
            $cs = db()->prepare('SELECT COUNT(*) FROM ll_voucher v' . $whereSql);
            $cs->execute($params);
            $count = (int)$cs->fetchColumn();
            $totalPages = max(1, (int)ceil($count / $limit));
            if ($page > $totalPages) {
                $page = $totalPages;
            }

            // 列排序：列名走白名单，默认「最新（id 最大）在前」，与凭证号流水顺序一致
            $sortMap = [
                'voucher_no' => 'v.voucher_no',
                'date'       => 'v.voucher_date',
                'summary'    => 'summary',
                'amount'     => 'v.total_debit',
                'lines'      => 'line_count',
                'attachment' => 'v.attachment',
                'status'     => 'v.status',
                'approval'   => 'v.approval_status',
                'maker'      => 'v.maker',
            ];
            $sortKey = (string)inp('sort', '');
            $orderRaw = strtolower((string)inp('order', ''));
            $orderDir = $orderRaw === 'asc' ? 'ASC' : 'DESC';
            if ($sortKey === 'voucher_no') {
                // 凭证号排序：按数值大小比（'10' 要排在 '9' 之后，不能按字符串），
                // 还没记账（没号）的草稿按「最新录入」排在同侧最前，不会沉到最后一页
                $orderBy = "(v.voucher_no IS NULL OR v.voucher_no = '') " . $orderDir
                         . ', CAST(v.voucher_no AS UNSIGNED) ' . $orderDir . ', v.voucher_no ' . $orderDir . ', v.id DESC';
            } elseif (isset($sortMap[$sortKey])) {
                $orderBy = $sortMap[$sortKey] . ' ' . $orderDir . ', v.id DESC';
            } else {
                $orderBy = 'v.id DESC';
            }

            $sql = 'SELECT v.*, (SELECT GROUP_CONCAT(DISTINCT e.summary ORDER BY e.line_no SEPARATOR \'；\') FROM ll_entry e WHERE e.voucher_id = v.id) AS summary,
                           (SELECT COUNT(*) FROM ll_entry e WHERE e.voucher_id = v.id) AS line_count,
                           (SELECT COUNT(*) FROM ll_attach a WHERE a.voucher_id = v.id) AS attach_count
                    FROM ll_voucher v' . $whereSql . ' ORDER BY ' . $orderBy . ' LIMIT ' . (($page - 1) * $limit) . ',' . $limit;
            $st = db()->prepare($sql);
            $st->execute($params);

            $data = [];
            $statusText = ['draft' => '草稿', 'posted' => '已记账', 'void' => '已作废'];
            foreach ($st->fetchAll() as $r) {
                $mine = voucher_owner_ok($r, $me);
                $round = (int)($r['approval_round'] ?? 0);
                $steps = $round > 0 ? approval_steps((int)$r['id'], $round) : [];
                $current = $round > 0 ? approval_current_step((int)$r['id'], $round) : null;
                $canActCurrent = approval_can_act($r, $me);
                $canWithdraw = $r['status'] === 'posted'
                               && ($r['approval_status'] ?? 'none') === 'pending'
                               && $mine
                               && !approval_has_approved_step((int)$r['id'], $round);
                $data[] = [
                    'id'           => (int)$r['id'],
                    'voucher_no'   => $r['voucher_no'] === null ? '' : (string)$r['voucher_no'],
                    'voucher_date' => $r['voucher_date'],
                    'summary'      => mb_substr((string)$r['summary'], 0, 60),
                    'amount'       => fmt_cents(to_cents($r['total_debit'])),
                    'attachment'   => (int)$r['attachment'],
                    'line_count'   => (int)($r['line_count'] ?? 0),
                    'attach_count' => (int)($r['attach_count'] ?? 0),
                    'status'       => $r['status'],
                    'status_text'  => $statusText[$r['status']] ?? $r['status'],
                    'approval_status' => (string)($r['approval_status'] ?? 'none'),
                    'approval_text'   => voucher_approval_text($r['approval_status'] ?? 'none'),
                    'approver'        => (string)($r['approver'] ?? ''),
                    'approval_note'   => (string)($r['approval_note'] ?? ''),
                    'approval_at'     => $r['approval_at'] ?? null,
                    'approval_route'  => (string)($r['approval_route'] ?? ''),
                    'approval_current'=> (string)($r['approval_current'] ?? ''),
                    'approval_round'  => $round,
                    'approval_steps'  => array_map('approval_step_json', $steps),
                    'current_step'    => $current ? approval_step_json($current) : null,
                    'maker'        => $r['maker'],
                    'user_id'      => (int)$r['user_id'],
                    'mine'         => $mine,
                    'can_approve'  => $canActCurrent,
                    'can_reject'   => $canActCurrent,
                    'can_withdraw' => $canWithdraw,
                    'can_submit'   => $r['status'] === 'posted' && ($r['approval_status'] ?? 'none') === 'none'
                                      && $mine && $apEnabled,
                    'can_unapprove' => $r['status'] === 'posted' && ($r['approval_status'] ?? 'none') !== 'none'
                                      && (string)$me['role'] === 'admin',
                    'poster'       => $r['poster'],
                    'void_reason'  => $r['void_reason'],
                ];
            }

            // 录入人分面：本次筛选范围内出现过的账号（含已删除账号的历史快照）
            $usSql = 'SELECT v.user_id,
                                        COALESCE(NULLIF(u.real_name, \'\'), u.username, MAX(v.maker)) AS name,
                                        COUNT(*) AS cnt
                                   FROM ll_voucher v
                                   LEFT JOIN ll_user u ON u.id = v.user_id
                                  WHERE 1=1';
            $usParams = [];
            if (!$allPeriods) {
                $usSql .= ' AND v.period = ?';
                $usParams[] = $period;
            }
            $usSql .= ' GROUP BY v.user_id, u.real_name, u.username
                                  ORDER BY cnt DESC, v.user_id ASC';
            $us = db()->prepare($usSql);
            $us->execute($usParams);
            $users = [];
            foreach ($us->fetchAll() as $u) {
                $users[] = [
                    'id'   => (int)$u['user_id'],
                    'name' => (int)$u['user_id'] === 0 ? '历史凭证（未归属）' : (string)$u['name'],
                    'count' => (int)$u['cnt'],
                ];
            }
            json_out(['code' => 0, 'msg' => '', 'count' => $count, 'page' => $page, 'limit' => $limit, 'data' => $data, 'users' => $users]);
        }

        case 'voucher.route.preview': {
            $me = require_login();
            $amount = to_cents(inp('amount', 0));
            $route = approval_route_for($amount, (int)$me['id']);
            ok([
                'enabled' => true,
                'amount' => fmt_cents($amount),
                'threshold' => fmt_cents($route['threshold']),
                'need_leader' => $route['need_leader'],
                'route' => $route['route'],
                'steps' => $route['steps'],
            ]);
        }

        case 'voucher.get': {
            $me = require_login();
            $v = voucher_get((int)inp('id', 0));
            $v['mine'] = voucher_owner_ok($v, $me);
            $v['can_edit'] = $v['mine'] && (string)$v['status'] === 'draft'
                             && in_array((string)$me['role'], ['admin', 'accountant'], true);
            $v['can_approve'] = approval_can_act($v, $me);
            $v['can_reject'] = $v['can_approve'];
            $v['can_withdraw'] = (string)$v['status'] === 'posted'
                                && (string)$v['approval_status'] === 'pending'
                                && $v['mine']
                                && !approval_has_approved_step((int)$v['id'], (int)$v['approval_round']);
            $v['can_submit'] = (string)$v['status'] === 'posted'
                                && (string)$v['approval_status'] === 'none'
                                && $v['mine']
                                && approval_config()['enabled'];
            $v['can_unapprove'] = (string)$v['status'] === 'posted'
                                  && (string)$v['approval_status'] !== 'none'
                                  && (string)$me['role'] === 'admin';
            ok($v);
        }

        case 'voucher.print': {
            require_login();
            $v = voucher_get((int)($_GET['id'] ?? 0));
            if (!headers_sent()) {
                header('Content-Type: text/html; charset=utf-8');
            }
            echo voucher_print_html($v);
            exit;
        }

        case 'voucher.save': {
            $me = require_role(['admin', 'accountant']);
            $head  = [
                'id'           => (int)inp('id', 0),
                'period'       => inp('period', ''),
                'voucher_date' => inp('voucher_date', ''),
                'attachment'   => (int)inp('attachment', 0),
                'remark'       => inp('remark', ''),
            ];
            $lines = inp('lines', []);
            if (!is_array($lines)) {
                fail('凭证分录格式不正确');
            }
            if ($head['id'] > 0) {
                voucher_require_owner($head['id'], $me, '修改');
            }
            $id = voucher_save($head, $lines, $me['real_name'] !== '' ? $me['real_name'] : $me['username'], (int)$me['id']);
            $st = db()->prepare('SELECT period, voucher_no, status FROM ll_voucher WHERE id = ?');
            $st->execute([$id]);
            $v = $st->fetch() ?: ['period' => $head['period'], 'voucher_no' => '', 'status' => 'draft'];
            $sum = 0;
            foreach ($lines as $ln) { $sum += to_cents($ln['debit'] ?? 0); }
            $target = '凭证 ' . $v['period'] . ' · ' . (trim((string)$v['voucher_no']) !== '' ? $v['voucher_no'] : '草稿#' . $id);
            $vDetail = '保存草稿，共 ' . count($lines) . ' 行，借方合计 ' . fmt_cents($sum);
            if (trim((string)$head['remark']) !== '') {
                $vDetail .= '，备注：' . mb_substr(trim((string)$head['remark']), 0, 80);
            }
            log_write($head['id'] > 0 ? 'voucher.update' : 'voucher.create', 'voucher', $target, $vDetail);
            ok(['id' => $id], '草稿已保存');
        }

        case 'voucher.post': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $vRow = voucher_require_owner($vid, $me, '记账');
            $vPeriod = (string)$vRow['period'];
            $cfg = approval_config();
            // 先校验审批路线，避免记账成功后才发现审批人未配置
            if ($cfg['enabled']) {
                approval_route_for(to_cents($vRow['total_debit']), (int)$vRow['user_id']);
            }
            $res = voucher_post($vid, $me['real_name'] !== '' ? $me['real_name'] : $me['username']);
            $res['approval'] = null;
            if ($cfg['enabled']) {
                $res['approval'] = voucher_start_approval($vid, $me);
            }
            log_write('voucher.post', 'voucher', '凭证 ' . $vPeriod . ' · ' . $res['voucher_no'],
                '记账，凭证号 ' . $res['voucher_no'] . ($res['approval'] ? '；提交审批：' . $res['approval']['route'] : ''));
            $msg = '记账成功，凭证号 ' . $res['voucher_no'];
            if ($res['approval']) {
                $msg .= '；已提交审批：' . $res['approval']['route'];
            }
            ok($res, $msg);
        }

        case 'voucher.submit': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $v = voucher_require_owner($vid, $me, '提交审批');
            $res = voucher_start_approval($vid, $me);
            log_write('voucher.submit', 'voucher',
                '凭证 ' . $v['period'] . ' · ' . ($v['voucher_no'] !== '' ? $v['voucher_no'] : '#' . $vid),
                '提交审批：' . $res['route']);
            ok($res, '已提交审批：' . $res['route']);
        }

        case 'voucher.withdraw': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $v = voucher_get($vid);
            $res = voucher_withdraw_approval($vid, $me);
            log_write('voucher.withdraw', 'voucher',
                '凭证 ' . $v['period'] . ' · ' . ($v['voucher_no'] !== '' ? $v['voucher_no'] : '#' . $vid),
                '撤回审批，凭证回到未提交状态');
            ok($res, '已撤回审批，可重新修改或提交');
        }

        case 'voucher.unpost': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $v = voucher_require_owner($vid, $me, '反记账');
            voucher_unpost($vid, $me['username']);
            log_write('voucher.unpost', 'voucher', '凭证 ' . $v['period'] . ' · ' . $v['voucher_no'], '反记账，凭证回到草稿');
            ok(null, '已反记账，可继续修改');
        }

        case 'voucher.void': {
            $me = require_role(['admin', 'accountant']);
            $reason = trim((string)inp('reason', ''));
            if ($reason === '') {
                fail('请填写作废原因');
            }
            $vid = (int)inp('id', 0);
            $v = voucher_require_owner($vid, $me, '作废');
            voucher_void($vid, $reason, $me['username']);
            log_write('voucher.void', 'voucher', '凭证 ' . $v['period'] . ' · ' . $v['voucher_no'], '作废原因：' . $reason);
            ok(null, '已作废');
        }

        case 'voucher.approve': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $stepId = (int)inp('step_id', 0);
            $v = voucher_get($vid);
            $res = voucher_approve_step($vid, $me, $stepId);
            $detail = ($res['stage_label'] ?? '审批') . '通过，审批人 ' . ($me['real_name'] !== '' ? $me['real_name'] : $me['username']);
            if (!empty($res['approved'])) {
                $detail .= '；整张凭证审批通过，录入人此后不能修改';
            } else {
                $detail .= '；转下一节点 ' . ($res['current'] ?? '');
            }
            log_write('voucher.approve', 'voucher',
                '凭证 ' . $v['period'] . ' · ' . ($v['voucher_no'] !== '' ? $v['voucher_no'] : '#' . $vid),
                $detail);
            $cfgAp = approval_config();
            if (!empty($res['approved'])) {
                $msg = $cfgAp['family'] ? '审批通过，凭证已锁定' : '审批通过（含终审），凭证已锁定';
            } else {
                $msg = '财务审核通过，已转单位领导终审';
            }
            ok($res, $msg);
        }

        // 批量审批：逐张走当前节点，失败的单张跳过并回传原因
        case 'voucher.approve_batch': {
            $me = require_role(['admin', 'accountant']);
            $ids = inp('ids', []);
            if (!is_array($ids)) {
                fail('请先勾选要审批的凭证');
            }
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $ids = array_values(array_filter($ids, function ($x) { return $x > 0; }));
            if (!$ids) {
                fail('请先勾选要审批的凭证');
            }
            if (count($ids) > 200) {
                fail('一次最多批量审批 200 张凭证');
            }
            $cfg = approval_config();
            if (!$cfg['enabled']) {
                fail('当前「审批方式」是「不需要审批」，没有需要审批的凭证（历史审批中的凭证可单张处理）');
            }
            $approved = 0;
            $failed = [];
            $doneList = [];
            foreach ($ids as $vid) {
                $no = '#' . $vid;
                try {
                    $row = voucher_get($vid);
                    $no = (string)$row['period'] . ' · ' . ($row['voucher_no'] !== '' ? $row['voucher_no'] : '#' . $vid);
                    $res = voucher_approve_step_raw($vid, $me, 0);
                    $approved++;
                    $detail = ($res['stage_label'] ?? '审批') . '通过，审批人 ' . ($me['real_name'] !== '' ? $me['real_name'] : $me['username']);
                    if (!empty($res['approved'])) {
                        $detail .= '；整张凭证审批通过，录入人此后不能修改';
                    } else {
                        $detail .= '；转下一节点 ' . ($res['current'] ?? '');
                    }
                    $doneList[] = $no;
                    log_write('voucher.approve', 'voucher', '凭证 ' . $no, $detail . '（批量审批）');
                } catch (Throwable $e) {
                    $failed[] = ['id' => $vid, 'no' => $no, 'msg' => $e->getMessage()];
                }
            }
            $failText = '';
            if ($failed) {
                $parts = [];
                foreach (array_slice($failed, 0, 3) as $f) {
                    $parts[] = $f['no'] . '（' . $f['msg'] . '）';
                }
                $failText = implode('；', $parts) . (count($failed) > 3 ? ' 等 ' . count($failed) . ' 张' : '');
            }
            if ($approved > 0 && !$failed) {
                $msg = '批量审批完成：' . $approved . ' 张已通过';
            } elseif ($approved > 0) {
                $msg = '批量通过 ' . $approved . ' 张，' . count($failed) . ' 张未处理：' . $failText;
            } else {
                fail('这 ' . count($failed) . ' 张都没能通过审批：' . $failText);
            }
            ok(['approved' => $approved, 'failed' => $failed, 'done' => $doneList], $msg);
        }

        case 'voucher.reject': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $reason = trim((string)inp('reason', ''));
            $stepId = (int)inp('step_id', 0);
            $v = voucher_get($vid);
            $res = voucher_reject_step($vid, $reason, $me, $stepId);
            log_write('voucher.reject', 'voucher',
                '凭证 ' . $v['period'] . ' · ' . ($v['voucher_no'] !== '' ? $v['voucher_no'] : '#' . $vid),
                ($res['stage_label'] ?? '审批') . '驳回：' . mb_substr($reason, 0, 120));
            ok($res, '已驳回，录入人可反记账修改');
        }

        case 'voucher.unapprove': {
            $me = require_role(['admin']);
            $vid = (int)inp('id', 0);
            $v = voucher_get($vid);
            $res = voucher_cancel_approval($vid);
            log_write('voucher.unapprove', 'voucher',
                '凭证 ' . $v['period'] . ' · ' . ($v['voucher_no'] !== '' ? $v['voucher_no'] : '#' . $vid),
                '管理员撤销审批流程（原状态 ' . voucher_approval_text($res['old_status'])
                . ($res['old_approver'] !== '' ? '，原审批人 ' . $res['old_approver'] : '') . '）');
            ok($res, '已撤销审批流程，录入人可继续修改');
        }

        case 'voucher.delete': {
            $me = require_role(['admin', 'accountant']);
            $vid = (int)inp('id', 0);
            $v = voucher_require_owner($vid, $me, '删除');
            voucher_delete($vid);
            log_write('voucher.delete', 'voucher', '凭证 ' . $v['period'] . ' · ' . (trim((string)$v['voucher_no']) !== '' ? $v['voucher_no'] : '草稿#' . $vid), '删除草稿凭证');
            ok(null, '已删除');
        }

        // ---------------- 报表 ----------------
        case 'report.trial': {
            require_login();
            $period = norm_period(inp('period', date('Y-m')));
            $b = balances($period);
            $rows = [];
            $t = ['open_d' => 0, 'open_c' => 0, 'debit' => 0, 'credit' => 0, 'end_d' => 0, 'end_c' => 0];
            foreach ($b['rows'] as $r) {
                $openD = $openC = $endD = $endC = 0;
                $debitSide = ($r['direction'] === 1);

                $openAbs = abs($r['opening']);
                if ($r['opening'] >= 0) {
                    if ($debitSide) { $openD = $openAbs; } else { $openC = $openAbs; }
                } else {
                    if ($debitSide) { $openC = $openAbs; } else { $openD = $openAbs; }
                }

                $endAbs = abs($r['ending']);
                if ($r['ending'] >= 0) {
                    if ($debitSide) { $endD = $endAbs; } else { $endC = $endAbs; }
                } else {
                    if ($debitSide) { $endC = $endAbs; } else { $endD = $endAbs; }
                }
                if ($openD === 0 && $openC === 0 && $endD === 0 && $endC === 0
                    && $r['cur_debit'] === 0 && $r['cur_credit'] === 0) {
                    continue;
                }
                $t['open_d'] += $openD; $t['open_c'] += $openC;
                $t['debit']  += $r['cur_debit'];
                $t['credit'] += $r['cur_credit'];
                $t['end_d']  += $endD; $t['end_c'] += $endC;
                $rows[] = [
                    'code'        => $r['code'],
                    'name'        => $r['name'],
                    'type_text'   => $r['type_text'],
                    'open_d'      => fmt_cents($openD),
                    'open_c'      => fmt_cents($openC),
                    'debit'       => fmt_cents($r['cur_debit']),
                    'credit'      => fmt_cents($r['cur_credit']),
                    'end_d'       => fmt_cents($endD),
                    'end_c'       => fmt_cents($endC),
                ];
            }
            ok([
                'period' => $period,
                'rows'   => $rows,
                'total'  => [
                    'open_d' => fmt_cents($t['open_d']),
                    'open_c' => fmt_cents($t['open_c']),
                    'debit'  => fmt_cents($t['debit']),
                    'credit' => fmt_cents($t['credit']),
                    'end_d'  => fmt_cents($t['end_d']),
                    'end_c'  => fmt_cents($t['end_c']),
                ],
                'balanced' => ($t['debit'] === $t['credit'])
                    && ($t['open_d'] === $t['open_c'])
                    && ($t['end_d'] === $t['end_c']),
            ]);
        }

        case 'report.detail': {
            require_login();
            $accountId = (int)inp('account_id', 0);
            $period    = norm_period(inp('period', date('Y-m')));
            $page      = max(1, (int)inp('page', 1));
            $limit     = min(100, max(5, (int)inp('limit', page_size_option('detail'))));
            if ($accountId <= 0) {
                fail('请选择会计科目');
            }
            // v3.2.5：明细账表头排序
            $dSort = (string)inp('sort', 'date');
            $dOrder = strtolower((string)inp('order', 'asc')) === 'desc' ? 'desc' : 'asc';
            ok(report_detail($accountId, $period, $page, $limit, $dSort, $dOrder));
        }

        case 'report.balance': {
            require_login();
            $period = norm_period(inp('period', date('Y-m')));
            ok(report_balance($period));
        }

        case 'report.profit': {
            require_login();
            $period = norm_period(inp('period', date('Y-m')));
            ok(report_profit($period));
        }

        // ---------------- 期间 ----------------
        case 'period.list': {
            require_login();
            $page = max(1, (int)inp('page', 1));
            $limit = min(100, max(5, (int)inp('limit', page_size_option('period'))));
            $total = (int)db()->query('SELECT COUNT(*) FROM ll_period')->fetchColumn();
            $pages = max(1, (int)ceil($total / $limit));
            if ($page > $pages) {
                $page = $pages;
            }
            $offset = ($page - 1) * $limit;
            $rows = db()->query('SELECT p.*, (SELECT COUNT(*) FROM ll_voucher v WHERE v.period = p.period) AS voucher_count
                FROM ll_period p ORDER BY p.period DESC LIMIT ' . $limit . ' OFFSET ' . $offset)->fetchAll();
            $today = date('Y-m');
            $out = [];
            foreach ($rows as $r) {
                $type = $r['period'] < $today ? 'past' : ($r['period'] > $today ? 'future' : 'current');
                $out[] = [
                    'period'        => $r['period'],
                    'period_type'   => $type,
                    'type_text'     => ['past' => '历史月份', 'current' => '本月', 'future' => '未来月份'][$type],
                    'status'        => $r['status'],
                    'status_text'   => $r['status'] === 'closed' ? '已结账' : '未结账',
                    'voucher_count' => (int)$r['voucher_count'],
                    'closed_at'     => $r['closed_at'],
                ];
            }
            ok([
                'rows'  => $out,
                'total' => $total,
                'page'  => $page,
                'pages' => $pages,
                'limit' => $limit,
            ]);
        }

        case 'period.create': {
            require_role(['admin', 'accountant']);
            $p = norm_period(inp('period', ''));
            $res = period_create($p);
            if ($res['created']) {
                $today = date('Y-m');
                $kind = $p < $today ? '补建历史月份' : ($p > $today ? '预建未来月份' : '建立本月期间');
                log_write('period.create', 'period', '会计期间 ' . $p, $kind . '，状态：未结账');
                ok($res, '会计期间已创建');
            }
            $statusText = $res['status'] === 'closed' ? '已结账' : '未结账';
            ok($res, '该会计期间已存在（' . $statusText . '），未重复创建');
        }

        case 'period.close': {
            $me = require_role(['admin', 'accountant']);
            $p = norm_period(inp('period', ''));
            $res = period_close($p, $me['username']);
            log_write('period.close', 'period', '会计期间 ' . $p, '月结完成，自动建立下一期间 ' . $res['next']);
            ok($res, '结账完成');
        }

        case 'period.reopen': {
            require_role(['admin']);
            $p = norm_period(inp('period', ''));
            $st = db()->prepare("UPDATE ll_period SET status='open', closed_at=NULL WHERE period=? AND status='closed'");
            $st->execute([$p]);
            if ($st->rowCount() === 0) {
                fail('该期间不是已结账状态');
            }
            log_write('period.reopen', 'period', '会计期间 ' . $p, '反结账，期间重新开放');
            ok(null, '已反结账');
        }

        // ---------------- 系统设置 ----------------
        // ---------------- 数据库备份 ----------------
        case 'backup.list': {
            require_role(['admin']);
            $page = max(1, (int)inp('page', 1));
            $limit = min(100, max(5, (int)inp('limit', page_size_option('backup'))));
            $order = strtolower((string)inp('order', 'desc')) === 'asc' ? 'asc' : 'desc';
            $d = backup_list($page, $limit, $order);
            $st = db()->query("SELECT created_at FROM ll_backup WHERE type='auto' ORDER BY id DESC LIMIT 1");
            $lastAuto = (string)$st->fetchColumn();
            json_out([
                'code' => 0,
                'msg' => '',
                'data' => $d['rows'],
                'total' => $d['total'],
                'page' => $d['page'],
                'pages' => $d['pages'],
                'limit' => $d['limit'],
                'order' => $order,
                'schedule' => [
                    'enabled' => opt_get('backup_enabled', '0') === '1',
                    'time' => opt_get('backup_time', '02:00'),
                ],
                'last_auto' => $lastAuto,
                'server_time' => date('Y-m-d H:i:s'),
            ]);
        }

        case 'backup.create': {
            require_role(['admin']);
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            try {
                $b = backup_create('manual', (int)(current_user()['id'] ?? 0));
            } catch (Throwable $e) {
                log_write('backup.fail', 'backup', '数据库备份', '手动备份失败：' . $e->getMessage());
                fail('备份失败：' . $e->getMessage());
            }
            log_write('backup.create', 'backup', '数据库备份', '手动备份 ' . $b['filename']);
            ok($b, '备份完成');
        }

        case 'backup.download': {
            require_role(['admin']);
            // 下载走浏览器直链，id 在 query string 里；同时兼容 POST body
            $id = (int)($_GET['id'] ?? inp('id', 0));
            $b = backup_find($id);
            if (!$b || ($b['status'] ?? '') !== 'success') {
                fail('备份记录不存在或备份失败');
            }
            $name = basename((string)$b['filename']);
            if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]+\.sql$/', $name)) {
                fail('备份文件名不合法');
            }
            $path = backup_dir() . '/' . $name;
            if (!is_file($path)) {
                fail('备份文件已丢失，请重新备份');
            }
            log_write('backup.download', 'backup', '数据库备份', $name);
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Content-Length: ' . (string)filesize($path));
            header('X-Content-Type-Options: nosniff');
            readfile($path);
            exit;
        }

        case 'backup.restore': {
            require_role(['admin']);
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            @ignore_user_abort(true);
            $id = (int)inp('id', 0);
            $uid = (int)(current_user()['id'] ?? 0);
            try {
                $d = backup_restore($id, $uid);
            } catch (Throwable $e) {
                fail($e->getMessage());
            }
            ok($d, '恢复完成');
        }

        case 'backup.restore_stream': {
            require_role(['admin']);
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            @ignore_user_abort(true);
            $id = (int)inp('id', 0);
            $uid = (int)(current_user()['id'] ?? 0);

            // 流式输出 NDJSON：浏览器一边读一边更新进度条，不会等到整库恢复完才看到结果。
            @ini_set('display_errors', '0');
            @ini_set('output_buffering', '0');
            @ini_set('zlib.output_compression', '0');
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            if (!headers_sent()) {
                header('Content-Type: application/x-ndjson; charset=utf-8');
                header('Cache-Control: no-cache, no-store, must-revalidate');
                header('Pragma: no-cache');
                header('X-Accel-Buffering: no');
                header('X-Content-Type-Options: nosniff');
            }
            $emit = static function (array $event): void {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            };
            $emit(['type' => 'hello', 'at' => time()]);
            // 部分 Apache/FPM 默认有 4KB 输出缓冲，先送一段空白，让第一条进度立刻到浏览器
            echo str_repeat(' ', 4096) . "\n";
            @flush();

            try {
                $d = backup_restore($id, $uid, static function (int $percent, string $stage, string $detail) use ($emit): void {
                    $emit([
                        'type' => 'progress',
                        'percent' => $percent,
                        'stage' => $stage,
                        'detail' => $detail,
                    ]);
                });
                $emit(['type' => 'result', 'data' => $d]);
            } catch (Throwable $e) {
                $emit(['type' => 'error', 'msg' => $e->getMessage()]);
            }
            exit;
        }

        case 'backup.delete': {
            require_role(['admin']);
            $id = (int)inp('id', 0);
            $b = backup_find($id);
            if (!$b) {
                fail('备份记录不存在');
            }
            $name = basename((string)$b['filename']);
            if ($name !== '' && preg_match('/^[A-Za-z0-9_.-]+\.sql$/', $name)) {
                $path = backup_dir() . '/' . $name;
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            $st = db()->prepare('DELETE FROM ll_backup WHERE id = ?');
            $st->execute([$id]);
            log_write('backup.delete', 'backup', '数据库备份', $name !== '' ? $name : ('#' . $id));
            ok(null, '已删除');
        }

        case 'backup.config': {
            require_role(['admin']);
            $enabled = inp('enabled', null);
            $time = inp('time', null);
            if ($enabled !== null) {
                opt_set('backup_enabled', ((int)$enabled === 1) ? '1' : '0');
            }
            if ($time !== null) {
                $time = trim((string)$time);
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                    fail('备份时间格式应为 HH:MM，例如 02:30');
                }
                opt_set('backup_time', $time);
            }
            log_write('backup.config', 'backup', '数据库备份', '自动备份：' . (opt_get('backup_enabled', '0') === '1' ? '启用' : '关闭') . '，时间 ' . opt_get('backup_time', '02:00'));
            ok([
                'enabled' => opt_get('backup_enabled', '0') === '1',
                'time' => opt_get('backup_time', '02:00'),
            ], '已保存');
        }

        case 'option.save': {
            require_role(['admin']);
            // 公司名称属于必填项，但允许只提交审批配置等部分字段
            $name = inp('company_name', null);
            if ($name !== null) {
                $name = trim((string)$name);
                if ($name === '') {
                    fail('公司名称不能为空');
                }
                opt_set('company_name', $name);
            }

            // 以下为可选项：仅保存本次提交的字段
            $texts = [
                'title_prefix'   => 40,   // 网页标题前缀（含公司名）
                'icp_no'         => 60,   // ICP 备案号
                'police_no'      => 80,   // 公安联网备案号
                'copyright_text' => 80,   // 版权文案
            ];
            foreach ($texts as $k => $max) {
                $v = inp($k, null);
                if ($v === null) {
                    continue;
                }
                $v = trim((string)$v);
                if (mb_strlen($v) > $max) {
                    fail('「' . $k . '」长度不能超过 ' . $max . ' 个字符');
                }
                opt_set($k, $v);
            }

            $rule = inp('voucher_no_rule', null);
            if ($rule !== null) {
                $rule = trim((string)$rule);
                if ($rule === '' || mb_strlen($rule) > 40) {
                    fail('凭证号规则不能为空，且不超过 40 个字符');
                }
                if (!preg_match('/\{SEQ(?::\d+)?\}/', $rule)) {
                    fail('凭证号规则里必须包含流水段 {SEQ} 或 {SEQ:n}');
                }
                if (preg_match_all('/\{([A-Z]+)(?::\d+)?\}/', $rule, $mm)) {
                    foreach ($mm[1] as $token) {
                        if (!in_array($token, ['CODE', 'YYYY', 'YY', 'MM', 'DD', 'SEQ'], true)) {
                            fail('凭证号规则里有不认识的占位符 {' . $token . '}');
                        }
                    }
                }
                if (substr_count($rule, '{SEQ') > 1) {
                    fail('流水段 {SEQ} 只能出现一次');
                }
                opt_set('voucher_no_rule', $rule);
            }

            $cap = inp('login_captcha', null);
            if ($cap !== null) {
                opt_set('login_captcha', ((int)$cap === 1) ? '1' : '0');
            }

            $lm = inp('lock_minutes', null);
            if ($lm !== null && $lm !== '') {
                $m = (int)$lm;
                if ($m < 1 || $m > 120) {
                    fail('锁屏空闲分钟数应在 1 ～ 120 之间');
                }
                opt_set('lock_minutes', (string)$m);
            }

            $tm = inp('tab_max', null);
            if ($tm !== null && $tm !== '') {
                $n = (int)$tm;
                if ($n < 3 || $n > 20) {
                    fail('标签页数量上限应在 3 ～ 20 个之间');
                }
                opt_set('tab_max', (string)$n);
            }

            // 列表每页条数：会计科目 / 期初余额 / 凭证查询 / 明细账 / 期末处理 / 操作日志 / 数据库备份（5～100 条）
            foreach (['account', 'opening', 'voucher', 'detail', 'period', 'log', 'backup', 'user'] as $pk) {
                $pv = inp('page_size_' . $pk, null);
                if ($pv === null || $pv === '') {
                    continue;
                }
                $pn = (int)$pv;
                if ($pn < 5 || $pn > 100) {
                    fail('每页显示条数应在 5 ～ 100 之间');
                }
                opt_set('page_size_' . $pk, (string)$pn);
            }

            // 审批设置：三种模式单选（不需要审批 / 家庭审批 / 单位审批）
            $apMode = inp('approval_mode', null);
            $apFinance = inp('approval_finance_uid', null);
            $apLeader  = inp('approval_leader_uid', null);
            $apThreshold = inp('approval_leader_threshold', null);
            $apAllowSelf = inp('approval_allow_self', null);
            if ($apMode !== null) {
                $mode = trim((string)$apMode);
                if (!in_array($mode, ['off', 'family', 'unit'], true)) {
                    fail('审批方式只能是「不需要审批 / 家庭审批 / 单位审批」三者之一');
                }
                $financeId = $apFinance === null ? (int)opt_get('approval_finance_uid', '0') : (int)$apFinance;
                $leaderId  = $apLeader === null ? (int)opt_get('approval_leader_uid', '0') : (int)$apLeader;
                $thresholdRaw = $apThreshold === null ? opt_get('approval_leader_threshold', '5000.00') : trim((string)$apThreshold);
                if ($thresholdRaw === '' || !is_numeric($thresholdRaw)) {
                    fail('单位领导终审金额阈值必须是数字');
                }
                $thresholdCents = to_cents($thresholdRaw);
                if ($thresholdCents < 0) {
                    fail('单位领导终审金额阈值不能为负数');
                }
                if ($mode !== 'unit') {
                    $leaderId = 0;
                }
                if ($mode !== 'off') {
                    $fin = approval_active_user($financeId);
                    if (!$fin) {
                        fail($mode === 'family' ? '家庭审批需要选择财务审核人（家庭记账里通常就是家里的记账负责人）'
                                               : '单位审批需要选择财务审核人');
                    }
                    if (!in_array((string)$fin['role'], ['admin', 'accountant'], true)) {
                        fail('财务审核人必须是管理员或会计角色');
                    }
                }
                if ($mode === 'unit') {
                    $lead = approval_active_user($leaderId);
                    if (!$lead) {
                        fail('单位审批需要选择单位领导终审人');
                    }
                    if (!in_array((string)$lead['role'], ['admin', 'accountant'], true)) {
                        fail('单位领导终审人必须是管理员或会计角色');
                    }
                    if ($financeId === $leaderId) {
                        fail('财务审核人与单位领导终审人不能是同一人');
                    }
                }
                $allowSelf = ($apAllowSelf === null)
                    ? opt_get('approval_allow_self', $mode === 'family' ? '1' : '0')
                    : (((int)$apAllowSelf === 1) ? '1' : '0');
                opt_set('approval_mode', $mode);
                opt_set('approval_enabled', $mode === 'off' ? '0' : '1');   // 兼容旧字段与旧前端
                // 关闭审批时把在途审批直接收尾，页面上不再残留「审批中 / 撤销流程」按钮
                $closedCnt = 0;
                if ($mode === 'off') {
                    $closedCnt = (int)db()->query("SELECT COUNT(*) FROM ll_voucher WHERE approval_status='pending'")->fetchColumn();
                    if ($closedCnt > 0) {
                        db()->exec("UPDATE ll_voucher_approval SET status='cancelled'
                                     WHERE status IN ('pending','waiting')");
                        db()->exec("UPDATE ll_voucher SET approval_status='none', approval_current=''
                                     WHERE approval_status='pending'");
                    }
                }
                opt_set('approval_allow_self', $allowSelf);
                opt_set('approval_finance_uid', (string)$financeId);
                opt_set('approval_leader_uid', (string)$leaderId);
                opt_set('approval_leader_threshold', fmt_cents($thresholdCents));
            }
            $changed = [];
            foreach (['company_name' => '公司名称', 'title_prefix' => '标题前缀', 'copyright_text' => '版权文案',
                      'icp_no' => 'ICP 备案', 'police_no' => '公安备案', 'voucher_no_rule' => '凭证号规则',
                      'login_captcha' => '登录验证码', 'lock_minutes' => '锁屏空闲',
                      'page_size_voucher' => '凭证列表每页条数', 'page_size_detail' => '明细账每页条数', 'page_size_backup' => '备份列表每页条数',
                      'page_size_user' => '账号列表每页条数',
                      'approval_mode' => '审批方式', 'approval_allow_self' => '允许自审',
                      'approval_finance_uid' => '财务审核人', 'approval_leader_uid' => '单位领导终审人',
                      'approval_leader_threshold' => '终审金额阈值'] as $k => $label) {
                if (inp($k, null) !== null) { $changed[] = $label; }
            }
            if (!empty($closedCnt)) {
                log_write('setting.save', 'setting', '系统设置',
                    '关闭凭证审批，结束在途审批 ' . $closedCnt . ' 张');
            }
            log_write('setting.save', 'setting', '系统设置', '修改：' . implode('、', $changed));
            ok(null, '已保存' . (!empty($closedCnt) ? '；已结束在途审批 ' . $closedCnt . ' 张' : ''));
        }

        // ---------------- 个人主题（只保存当前账号，不影响其他账号） ----------------
        case 'theme.save': {
            $me = require_login();
            $t = inp('theme', null);
            if (!is_array($t)) {
                fail('主题数据格式不正确');
            }
            $preset = trim((string)($t['preset'] ?? 'blue-light'));
            if (!preg_match('/^[a-z0-9_-]{1,40}$/', $preset)) {
                $preset = 'blue-light';
            }
            $side  = (($t['side'] ?? '') === 'dark') ? 'dark' : 'light';
            $color = strtolower(trim((string)($t['color'] ?? '')));
            if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
                $color = '#4d8bfd';
            }
            $footer = array_key_exists('footer', $t) ? (bool)$t['footer'] : true;
            $tabs   = array_key_exists('tabs', $t) ? (bool)$t['tabs'] : true;
            $nav    = (string)($t['nav'] ?? 'default');
            if (!in_array($nav, ['default', 'arrow', 'plus'], true)) {
                $nav = 'default';
            }
            $data = json_encode([
                'preset' => $preset,
                'side'   => $side,
                'color'  => $color,
                'footer' => $footer,
                'tabs'   => $tabs,
                'nav'    => $nav,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            opt_set('user_theme_' . $me['id'], $data);
            ok(['theme' => $data], '主题已保存');
        }

        // ---------------- 锁屏 ----------------
        case 'lock': {
            $me = current_user();
            if (!$me) {
                json_out(['code' => 401, 'msg' => '登录已失效，请重新登录']);
            }
            $_SESSION['locked'] = 1;
            ok(null, '已锁屏');
        }

        case 'unlock': {
            $me = current_user();
            if (!$me) {
                json_out(['code' => 401, 'msg' => '登录已失效，请重新登录']);
            }
            $pwd = (string)inp('password', '');
            if ($pwd === '') {
                fail('请输入登录密码');
            }
            $st = db()->prepare('SELECT password FROM ll_user WHERE id = ?');
            $st->execute([$me['id']]);
            $hash = (string)$st->fetchColumn();
            if (!password_verify($pwd, $hash)) {
                fail('密码不正确');
            }
            unset($_SESSION['locked']);
            $_SESSION['last_active'] = time();
            log_write('unlock', 'auth', '账号 ' . $me['username'], '锁屏解锁成功');
            ok(null, '已解锁');
        }

        // ---------------- 账号与权限 ----------------
        /* 上传 / 更换头像：本人可改自己的，管理员可改任意账号 */
        case 'user.avatar': {
            $me = require_login();
            $uid = (int)($_POST['user_id'] ?? 0);
            if ($uid <= 0) $uid = (int)$me['id'];
            if ($uid !== (int)$me['id'] && !can_act($me, 'user.manage')) {
                json_out(['code' => 403, 'msg' => '只能更换自己的头像，修改他人头像需要账号管理权限']);
            }
            $st = db()->prepare('SELECT id, username FROM ll_user WHERE id = ?');
            $st->execute([$uid]);
            $avUser = $st->fetch();
            if (!$avUser) {
                fail('账号不存在');
            }
            if (empty($_FILES['file'])) {
                fail('没有收到图片，请重新选择');
            }
            $rel = avatar_save($uid, $_FILES['file']);
            if ($uid === (int)$me['id']) {
                $_SESSION['uavatar'] = $rel;
            }
            log_write('user.avatar', 'user', '账号 ' . $avUser['username'],
                $uid === (int)$me['id'] ? '本人更换头像' : '管理员修改他人头像');
            ok(['avatar' => avatar_url($rel), 'path' => $rel], '头像已更新');
        }

        /* ===== v1.8 操作日志：只读查询，不提供修改/删除接口 ===== */
        case 'log.list': {
            require_login();
            $page = max(1, (int)inp('page', 1));
            $limit = min(100, max(5, (int)inp('limit', page_size_option('log'))));
            $where = [];
            $args  = [];

            $fUser = trim((string)inp('user', ''));
            if ($fUser !== '') {
                $where[] = 'username = ?';
                $args[]  = $fUser;
            }
            $fCat = trim((string)inp('category', ''));
            if ($fCat !== '') {
                $where[] = 'category = ?';
                $args[]  = $fCat;
            }
            $fFrom = trim((string)inp('from', ''));
            if ($fFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fFrom)) {
                $where[] = 'created_at >= ?';
                $args[]  = $fFrom . ' 00:00:00';
            }
            $fTo = trim((string)inp('to', ''));
            if ($fTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fTo)) {
                $where[] = 'created_at <= ?';
                $args[]  = $fTo . ' 23:59:59';
            }
            $fQ = trim((string)inp('q', ''));
            if ($fQ !== '') {
                $where[] = '(target LIKE ? OR detail LIKE ? OR action LIKE ? OR username LIKE ? OR real_name LIKE ?)';
                $like = '%' . $fQ . '%';
                array_push($args, $like, $like, $like, $like, $like);
            }
            $ws = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

            // v3.2.5：表头排序（列名白名单，避免注入）
            $logSortMap = [
                'created_at' => 'created_at',
                'username'   => 'username',
                'real_name'  => 'real_name',
                'category'   => 'category',
                'action'     => 'action',
                'target'     => 'target',
                'detail'     => 'detail',
                'ip'         => 'ip',
                'id'         => 'id',
            ];
            $logSortKey = (string)inp('sort', 'created_at');
            $logSortCol = $logSortMap[$logSortKey] ?? 'created_at';
            $logSortDir = strtolower((string)inp('order', 'desc')) === 'asc' ? 'ASC' : 'DESC';
            $logOrder   = ' ORDER BY ' . $logSortCol . ' ' . $logSortDir . ', id ' . $logSortDir;

            $cst = db()->prepare('SELECT COUNT(*) FROM ll_log' . $ws);
            $cst->execute($args);
            $total = (int)$cst->fetchColumn();
            $pages = max(1, (int)ceil($total / $limit));
            if ($page > $pages) { $page = $pages; }

            $st = db()->prepare('SELECT id, user_id, username, real_name, category, action, target, detail, ip, created_at
                                 FROM ll_log' . $ws . $logOrder . ' LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit));
            $st->execute($args);
            $rows = $st->fetchAll();

            $users = db()->query("SELECT username, MAX(real_name) AS real_name, COUNT(*) AS total, MAX(id) AS last_id
                                  FROM ll_log WHERE username <> '' GROUP BY username ORDER BY last_id DESC LIMIT 100")->fetchAll();
            ok([
                'rows'  => $rows,
                'total' => $total,
                'page'  => $page,
                'pages' => $pages,
                'limit' => $limit,
                'sort'  => $logSortCol,
                'order' => strtolower($logSortDir),
                'users' => $users,
            ]);
        }

        case 'roles.list': {
            $me = require_login();
            require_role(['admin']);
            $rows = role_all();
            $cnt = [];
            $st = db()->query('SELECT role_id, COUNT(*) c FROM ll_user WHERE role_id IS NOT NULL GROUP BY role_id');
            foreach ($st->fetchAll() as $r) {
                $cnt[(int)$r['role_id']] = (int)$r['c'];
            }
            $defs = [
                'admin'      => role_default_perms('admin'),
                'accountant' => role_default_perms('accountant'),
                'viewer'     => role_default_perms('viewer'),
            ];
            $out = [];
            foreach ($rows as $r) {
                $declared = role_declared_perms($r);
                $eff = $declared !== null
                    ? [
                        'menus' => $declared['menus'] === null ? $defs[$r['base']]['menus'] : $declared['menus'],
                        'acts'  => $declared['acts']  === null ? $defs[$r['base']]['acts']  : $declared['acts'],
                    ]
                    : $defs[$r['base']];
                $out[] = [
                    'id'     => (int)$r['id'],
                    'name'   => $r['name'],
                    'kind'   => $r['kind'],
                    'base'   => $r['base'],
                    'base_text' => user_role_label(0, (string)$r['base']),
                    'perms'  => $declared === null ? null : $declared['menus'],
                    'acts'   => $declared === null ? null : $declared['acts'],
                    'menus'  => $eff['menus'],
                    'acts_eff' => $eff['acts'],
                    'remark' => $r['remark'],
                    'status' => (int)$r['status'],
                    'sort'   => (int)$r['sort'],
                    'users'  => $cnt[(int)$r['id']] ?? 0,
                    'created_at' => $r['created_at'],
                ];
            }

            // v3.2.5：表头排序（数据是内置+自定义，量小，PHP 端排序即可）
            $roleSortKey = (string)inp('sort', '');
            $roleSortDir = strtolower((string)inp('order', 'desc')) === 'asc' ? 1 : -1;
            if ($roleSortKey !== '') {
                $valid = [
                    'name'   => 'name',
                    'kind'   => 'kind',
                    'base'   => 'base',
                    'users'  => 'users',
                    'status' => 'status',
                    'sort'   => 'sort',
                    'created_at' => 'created_at',
                ];
                if (!isset($valid[$roleSortKey])) {
                    fail('不支持按这一列排序');
                }
                $k = $roleSortKey;
                usort($out, function ($a, $b) use ($k, $roleSortDir) {
                    $va = $a[$k];
                    $vb = $b[$k];
                    if (is_numeric($va) && is_numeric($vb)) {
                        $cmp = ($va <=> $vb);
                    } else {
                        $cmp = strcmp((string)$va, (string)$vb);
                    }
                    if ($cmp === 0) {
                        $cmp = ($a['id'] <=> $b['id']);
                        return $cmp;
                    }
                    return $cmp * $roleSortDir;
                });
            }
            ok([
                'rows'  => $out,
                'sort'  => $roleSortKey,
                'order' => $roleSortDir === 1 ? 'asc' : 'desc',
            ]);
        }

        case 'roles.save': {
            $me = require_login();
            require_role(['admin']);
            $id     = (int)inp('id', 0);
            $name   = trim((string)inp('name', ''));
            $base   = (string)inp('base', 'accountant');
            $perms  = inp('perms', null);
            $acts   = inp('acts', null);
            $remark = trim((string)inp('remark', ''));
            $status = (int)inp('status', 1) === 1 ? 1 : 0;
            $sort   = (int)inp('sort', 0);

            if ($name === '' || mb_strlen($name) > 50) {
                fail('角色名称必填，且不超过 50 个字');
            }
            if (mb_strlen($remark) > 200) {
                fail('备注不能超过 200 个字');
            }
            if (!in_array($base, ['admin', 'accountant', 'viewer'], true)) {
                fail('基础角色只能是 管理员 / 会计 / 只读');
            }
            if (is_array($perms)) {
                $perms = array_values(array_intersect(menu_list(), array_map('strval', $perms)));
            } else {
                $perms = null;
            }
            if (is_array($acts)) {
                $acts = array_values(array_intersect(act_list(), array_map('strval', $acts)));
            } else {
                $acts = null;
            }
            // 非管理员类角色不允许拥有系统设置/备份
            if ($base !== 'admin') {
                if ($perms !== null) { $perms = array_values(array_diff($perms, ['setting', 'backup'])); }
                if ($acts !== null) { $acts = array_values(array_diff($acts, ['setting.save'])); }
            }

            $st = db()->prepare('SELECT id, name, kind, base FROM ll_role WHERE name = ? AND id <> ?');
            $st->execute([$name, $id]);
            if ($st->fetch()) {
                fail('已存在同名角色');
            }

            if ($id <= 0) {
                db()->prepare('INSERT INTO ll_role (name, kind, base, perms, acts, remark, status, sort, updated_at) VALUES (?,?,?,?,?,?,?,?,NOW())')
                    ->execute([$name, 'custom', $base,
                        $perms === null ? null : json_encode($perms), $acts === null ? null : json_encode($acts),
                        $remark, $status, $sort]);
                $newId = (int)db()->lastInsertId();
                log_write('role.create', 'role', '角色 ' . $name, '新增角色，基础角色 ' . user_role_label(0, $base));
                ok(['id' => $newId], '角色已创建');
            }

            $row = role_fetch($id);
            if (!$row) {
                fail('角色不存在');
            }
            if ($row['kind'] === 'builtin') {
                fail('内置角色不能改名或改基础类型，请另建角色');
            }
            db()->prepare('UPDATE ll_role SET name=?, base=?, perms=?, acts=?, remark=?, status=?, sort=?, updated_at=NOW() WHERE id=?')
                ->execute([$name, $base,
                    $perms === null ? null : json_encode($perms), $acts === null ? null : json_encode($acts),
                    $remark, $status, $sort, $id]);
            // 基础角色变了，已挂在该角色上的账号 role 字段要跟着改，否则管理员类接口会错判
            if ((string)$row['base'] !== $base) {
                db()->prepare('UPDATE ll_user SET role = ? WHERE role_id = ?')->execute([$base, $id]);
            }
            log_write('role.update', 'role', '角色 ' . $name, '修改角色，基础角色 ' . user_role_label(0, $base) . '，状态 ' . ($status === 1 ? '启用' : '停用'));
            ok(['id' => $id], '已保存');
        }

        case 'roles.delete': {
            $me = require_login();
            require_role(['admin']);
            $id = (int)inp('id', 0);
            $row = role_fetch($id);
            if (!$row) {
                fail('角色不存在');
            }
            if ($row['kind'] === 'builtin') {
                fail('内置角色不能删除');
            }
            $st = db()->prepare('SELECT COUNT(*) FROM ll_user WHERE role_id = ?');
            $st->execute([$id]);
            $used = (int)$st->fetchColumn();
            if ($used > 0) {
                fail('还有 ' . $used . ' 个账号使用该角色，请先把这些账号改到别的角色');
            }
            db()->prepare('DELETE FROM ll_role WHERE id = ?')->execute([$id]);
            log_write('role.delete', 'role', '角色 ' . $row['name'], '删除角色');
            ok([], '角色已删除');
        }

        case 'users.list': {
            $me = require_login();
            // 分页 + 最新添加的账号在最前（v3.2.4）
            $page  = max(1, (int)inp('page', 1));
            $limit = min(100, max(5, (int)inp('limit', page_size_option('user'))));
            $count = (int)db()->query('SELECT COUNT(*) FROM ll_user')->fetchColumn();
            // all=1：审批人下拉这类需要完整账号清单的调用，不分页
            if ((int)inp('all', 0) === 1) {
                $limit = max(1, $count);
                $page = 1;
            }
            $pages = max(1, (int)ceil($count / $limit));
            if ($page > $pages) {
                $page = $pages;
            }
            $offset = ($page - 1) * $limit;
            // v3.2.5：表头排序（列名白名单；角色列按角色名排，未挂角色的按内置角色名）
            $userSortMap = [
                'username'   => 'u.username',
                'real_name'  => 'u.real_name',
                'role'       => "COALESCE(r.name, u.role)",
                'status'     => 'u.status',
                'last_login' => "IFNULL(u.last_login,'')",
                'created_at' => 'u.created_at',
                'id'         => 'u.id',
            ];
            $userSortKey = (string)inp('sort', 'id');
            $userSortCol = $userSortMap[$userSortKey] ?? 'u.id';
            $userSortDir = strtolower((string)inp('order', 'desc')) === 'asc' ? 'ASC' : 'DESC';
            $rows = db()->query('SELECT u.id, u.username, u.real_name, u.avatar, u.role, u.role_id, u.status, u.perms, u.acts,
                                        u.last_login, u.created_at, r.name AS rname
                                 FROM ll_user u LEFT JOIN ll_role r ON r.id = u.role_id
                                 ORDER BY ' . $userSortCol . ' ' . $userSortDir . ', u.id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset)->fetchAll();
            $roleMap = [];
            foreach (role_all() as $rr) {
                $roleMap[(int)$rr['id']] = $rr;
            }
            $out = [];
            foreach ($rows as $r) {
                $p = perms_of((int)$r['id'], (string)$r['role']);
                $rid = (int)($r['role_id'] ?? 0);
                $rname = !empty($r['rname']) ? (string)$r['rname']
                    : (isset($roleMap[$rid]) ? (string)$roleMap[$rid]['name'] : ($rid > 0 ? '未知名角色' : ''));
                $out[] = [
                    'id'        => (int)$r['id'],
                    'username'  => $r['username'],
                    'real_name' => $r['real_name'],
                    'avatar'    => avatar_url((string)$r['avatar']),
                    'role'      => $r['role'],
                    'role_id'   => $rid,
                    'role_name' => $rname,
                    'status'    => (int)$r['status'],
                    'custom'    => ($r['perms'] !== null || $r['acts'] !== null),
                    'menus'     => $p['menus'],
                    'acts'      => $p['acts'],
                    'last_login'=> $r['last_login'],
                    'created_at'=> $r['created_at'],
                    'is_me'     => ((int)$r['id'] === (int)$me['id']),
                ];
            }
            json_out([
                'code'  => 0,
                'msg'   => '',
                'data'  => $out,
                'total' => $count,
                'page'  => $page,
                'pages' => $pages,
                'limit' => $limit,
                'sort'  => $userSortKey,
                'order' => strtolower($userSortDir),
            ]);
        }

        case 'users.save': {
            $me = require_login();
            $id       = (int)inp('id', 0);
            $username = trim((string)inp('username', ''));
            $realName = trim((string)inp('real_name', ''));
            $roleId   = (int)inp('role_id', 0);
            $role     = (string)inp('role', 'accountant');
            $status   = (int)inp('status', 1) === 1 ? 1 : 0;
            $pwd      = (string)inp('password', '');
            $perms    = inp('perms', null);
            $acts     = inp('acts', null);

            // 角色：选了角色定义就以定义里的 base 为准（避免前端传错导致权限错位）
            if ($roleId > 0) {
                $roleRow = role_fetch($roleId);
                if (!$roleRow) {
                    fail('角色不存在，请刷新后重选');
                }
                if ((int)$roleRow['status'] !== 1) {
                    fail('角色「' . $roleRow['name'] . '」已停用，不能分配给账号');
                }
                $role = (string)$roleRow['base'];
            } else {
                $roleId = 0;
            }
            if (!in_array($role, ['admin', 'accountant', 'viewer'], true)) {
                fail('角色只能是 admin / accountant / viewer');
            }
            if ($username === '' || !preg_match('/^[A-Za-z0-9_.@-]{2,50}$/', $username)) {
                fail('账号需 2～50 位，只能包含字母、数字、下划线、点、@、短横线');
            }
            if (mb_strlen($realName) > 50) {
                fail('姓名不能超过 50 个字');
            }
            if ($id > 0 && $id === (int)$me['id'] && $status !== 1) {
                fail('不能停用当前登录的账号');
            }
            if (is_array($perms)) {
                $perms = array_values(array_intersect(menu_list(), array_map('strval', $perms)));
            } else {
                $perms = null;
            }
            if (is_array($acts)) {
                $acts = array_values(array_intersect(act_list(), array_map('strval', $acts)));
            } else {
                $acts = null;
            }

            if ($id <= 0) {
                if ($pwd === '') {
                    fail('新增账号必须设置初始密码');
                }
                if (($perr = password_error($pwd)) !== null) {
                    fail($perr);
                }
                $st = db()->prepare('SELECT id FROM ll_user WHERE username = ?');
                $st->execute([$username]);
                if ($st->fetchColumn()) {
                    fail('账号已存在');
                }
                db()->prepare('INSERT INTO ll_user (username, password, real_name, role, role_id, status, perms, acts) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([$username, password_hash($pwd, PASSWORD_DEFAULT), $realName, $role, $roleId ?: null, $status,
                        $perms === null ? null : json_encode($perms), $acts === null ? null : json_encode($acts)]);
                $newId = (int)db()->lastInsertId();
                log_write('user.create', 'user', '账号 ' . $username, '新增账号，姓名 ' . ($realName !== '' ? $realName : '—') . '，角色 ' . user_role_label($roleId, $role));
                ok(['id' => $newId], '账号已创建');
            }

            $st = db()->prepare('SELECT * FROM ll_user WHERE id = ?');
            $st->execute([$id]);
            $old = $st->fetch();
            if (!$old) {
                fail('账号不存在');
            }
            // 账号名重复校验（排除自己）
            $st = db()->prepare('SELECT id FROM ll_user WHERE username = ? AND id <> ?');
            $st->execute([$username, $id]);
            if ($st->fetchColumn()) {
                fail('账号已存在');
            }
            // 不能把最后一个可用的管理员降级/停用
            if ($old['role'] === 'admin' && ($role !== 'admin' || $status !== 1)) {
                $st = db()->query("SELECT COUNT(*) FROM ll_user WHERE role='admin' AND status=1");
                if ((int)$st->fetchColumn() <= 1 && (int)$old['id'] === (int)$me['id']) {
                    fail('至少要保留一个启用状态的管理员');
                }
            }

            // 密码强度必须先校验：否则账号资料已更新、密码却因不合规没改，前端提示失败但权限已经变了
            if ($pwd !== '' && ($perr = password_error($pwd)) !== null) {
                fail($perr);
            }

            db()->prepare('UPDATE ll_user SET username=?, real_name=?, role=?, role_id=?, status=?, perms=?, acts=? WHERE id=?')
                ->execute([$username, $realName, $role, $roleId ?: null, $status,
                    $perms === null ? null : json_encode($perms),
                    $acts === null ? null : json_encode($acts), $id]);

            if ($pwd !== '') {
                db()->prepare('UPDATE ll_user SET password = ? WHERE id = ?')->execute([password_hash($pwd, PASSWORD_DEFAULT), $id]);
            }
            $detail = '修改账号，角色 ' . user_role_label($roleId, $role) . '，状态 ' . ($status === 1 ? '启用' : '停用');
            if ($pwd !== '') { $detail .= '，同时重置密码'; }
            if ($perms !== null || $acts !== null) { $detail .= '，自定义权限'; }
            log_write('user.update', 'user', '账号 ' . $username, $detail);
            ok(['id' => $id], '已保存');
        }

        case 'users.delete': {
            $me = require_login();
            $id = (int)inp('id', 0);
            if ($id <= 0) {
                fail('参数错误');
            }
            if ($id === (int)$me['id']) {
                fail('不能删除当前登录的账号');
            }
            $st = db()->prepare('SELECT username, role, status FROM ll_user WHERE id = ?');
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) {
                fail('账号不存在');
            }
            if ($row['role'] === 'admin' && (int)$row['status'] === 1) {
                $c = db()->query("SELECT COUNT(*) FROM ll_user WHERE role='admin' AND status=1");
                if ((int)$c->fetchColumn() <= 1) {
                    fail('至少要保留一个启用状态的管理员');
                }
            }
            db()->prepare('DELETE FROM ll_user WHERE id = ?')->execute([$id]);
            log_write('user.delete', 'user', '账号 ' . $row['username'], '删除账号，原角色 ' . $row['role']);
            ok(null, '账号已删除');
        }

        case 'users.resetpwd': {
            require_login();
            $id  = (int)inp('id', 0);
            $pwd = (string)inp('password', '');
            if ($id <= 0) {
                fail('参数错误');
            }
            if (($perr = password_error($pwd)) !== null) {
                fail($perr);
            }
            $st = db()->prepare('SELECT username FROM ll_user WHERE id = ?');
            $st->execute([$id]);
            $uname = (string)($st->fetchColumn() ?: ('#' . $id));
            db()->prepare('UPDATE ll_user SET password = ? WHERE id = ?')->execute([password_hash($pwd, PASSWORD_DEFAULT), $id]);
            log_write('users.resetpwd', 'user', '账号 ' . $uname, '管理员重置登录密码');
            ok(null, '密码已重置');
        }

        /* ===== v1.6 凭证电子附件 ===== */
        case 'attach.list': {
            $me = require_login();
            $vid = (int)inp('voucher_id', 0);
            if ($vid <= 0) {
                ok([]);
            }
            ok(attach_list($vid));
        }

        case 'attach.upload': {
            // 文件上传走 multipart，不读 JSON，字段来自 $_POST / $_FILES
            $me = require_login();
            if (!can_act($me, 'voucher.edit')) {
                json_out(['code' => 403, 'msg' => '当前账号没有凭证编辑权限']);
            }
            $vid = (int)($_POST['voucher_id'] ?? 0);
            if ($vid <= 0) {
                fail('请先保存凭证草稿，再上传附件');
            }
            voucher_require_owner($vid, $me, '操作');
            if (empty($_FILES['file'])) {
                fail('没有收到文件，请重新选择');
            }
            $ids = [];
            $files = $_FILES['file'];
            if (is_array($files['name'])) {
                foreach ($files['name'] as $i => $n) {
                    $one = [
                        'name' => $n,
                        'type' => $files['type'][$i] ?? '',
                        'tmp_name' => $files['tmp_name'][$i] ?? '',
                        'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                        'size' => $files['size'][$i] ?? 0,
                    ];
                    if ((int)$one['error'] === UPLOAD_ERR_NO_FILE) continue;
                    $ids[] = attach_save($vid, $one, (string)$me['username']);
                }
            } else {
                if ((int)$files['error'] === UPLOAD_ERR_NO_FILE) {
                    fail('没有选择文件');
                }
                $ids[] = attach_save($vid, $files, (string)$me['username']);
            }
            if (!$ids) {
                fail('没有可上传的文件');
            }
            $vn = db()->prepare('SELECT period, voucher_no FROM ll_voucher WHERE id = ?');
            $vn->execute([$vid]);
            $vv = $vn->fetch() ?: ['period' => '', 'voucher_no' => ''];
            $names = [];
            if (is_array($files['name'])) { foreach ($files['name'] as $n) { $names[] = (string)$n; } }
            else { $names[] = (string)$files['name']; }
            log_write('attach.upload', 'attach', '凭证 ' . $vv['period'] . ' · ' . (trim((string)$vv['voucher_no']) !== '' ? $vv['voucher_no'] : '#' . $vid),
                '上传 ' . count($ids) . ' 个附件：' . implode('、', array_slice($names, 0, 5)));
            ok(['ids' => $ids, 'list' => attach_list($vid)], '已上传 ' . count($ids) . ' 个附件');
        }

        case 'attach.delete': {
            $me = require_login();
            if (!can_act($me, 'voucher.edit')) {
                json_out(['code' => 403, 'msg' => '当前账号没有凭证编辑权限']);
            }
            $id = (int)inp('id', 0);
            $row = attach_find($id);
            if (!$row) { fail('附件不存在'); }
            voucher_require_owner((int)$row['voucher_id'], $me, '操作');
            $vn = db()->prepare('SELECT period, voucher_no FROM ll_voucher WHERE id = ?');
            $vn->execute([(int)$row['voucher_id']]);
            $vv = $vn->fetch() ?: ['period' => '', 'voucher_no' => ''];
            attach_delete($id);
            log_write('attach.delete', 'attach', '凭证 ' . $vv['period'] . ' · ' . (trim((string)$vv['voucher_no']) !== '' ? $vv['voucher_no'] : '#' . $row['voucher_id']),
                '删除附件：' . (string)$row['file_name']);
            ok(null, '附件已删除');
        }

        case 'attach.download': {
            require_login();
            $id = (int)($_GET['id'] ?? 0);
            $row = attach_find($id);
            if (!$row) {
                fail('附件不存在');
            }
            $path = attach_real_path($row);
            if (!$path) {
                fail('附件文件已丢失，请联系管理员检查 uploads 目录');
            }
            $name = (string)$row['file_name'];
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mime = (string)$row['mime'];
            if ($mime === '') $mime = 'application/octet-stream';
            $inline = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'txt'], true)
                      && empty($_GET['dl']);
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($path));
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=0');
            readfile($path);
            exit;
        }

        case 'password.change': {
            $me = require_login();
            $old = (string)inp('old_password', '');
            $new = (string)inp('new_password', '');
            if (($perr = password_error($new)) !== null) {
                fail($perr);
            }
            $st = db()->prepare('SELECT password FROM ll_user WHERE id = ?');
            $st->execute([$me['id']]);
            $hash = (string)$st->fetchColumn();
            if (!password_verify($old, $hash)) {
                fail('原密码不正确');
            }
            db()->prepare('UPDATE ll_user SET password = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            log_write('password.change', 'user', '账号 ' . $me['username'], '本人修改登录密码');
            ok(null, '密码已修改');
        }

        default:
            fail('未知的接口：' . $act);
    }
} catch (PDOException $e) {
    // 把常见的数据库错误转成可读提示
    $msg = $e->getMessage();
    if (strpos($msg, 'Duplicate entry') !== false) {
        $msg = '存在重复数据（编码或凭证号重复），请检查后重试';
    } elseif (strpos($msg, 'Table') !== false && strpos($msg, "doesn't exist") !== false) {
        $msg = '数据表不存在，请先导入 install.sql 建库';
    } elseif (strpos($msg, 'Unknown database') !== false) {
        $msg = '数据库不存在，请先导入 install.sql 建库';
    } elseif (strpos($msg, 'Access denied') !== false) {
        $msg = '数据库账号或密码不正确，请检查 config.php';
    }
    fail('数据库错误：' . $msg);
} catch (Throwable $e) {
    fail($e->getMessage());
}
