<?php
/**
 * LayLedger 记账核心逻辑：科目、余额、凭证校验、报表
 */
declare(strict_types=1);

const TYPE_TEXT = [
    'asset'     => '资产',
    'liability' => '负债',
    'equity'    => '所有者权益',
    'income'    => '收入',
    'expense'   => '费用',
];

function type_text(string $t): string
{
    return TYPE_TEXT[$t] ?? $t;
}

/** 全部科目（含停用），按编码排序 */
function accounts_all(): array
{
    $rows = db()->query('SELECT * FROM ll_account ORDER BY code ASC, sort ASC')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $r['id']        = (int)$r['id'];
        $r['parent_id'] = $r['parent_id'] === null ? null : (int)$r['parent_id'];
        $r['is_leaf']   = (int)$r['is_leaf'];
        $r['direction'] = (int)$r['direction'];
        $r['status']    = (int)$r['status'];
        $r['opening_c'] = to_cents($r['opening']);
        $r['type_text'] = type_text($r['type']);
        $out[] = $r;
    }
    return $out;
}

function account_by_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM ll_account WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $r['id']        = (int)$r['id'];
    $r['direction'] = (int)$r['direction'];
    $r['is_leaf']   = (int)$r['is_leaf'];
    $r['opening_c'] = to_cents($r['opening']);
    return $r;
}

/** 期间状态 */
function period_status(string $p): ?string
{
    $st = db()->prepare('SELECT status FROM ll_period WHERE period = ?');
    $st->execute([$p]);
    $s = $st->fetchColumn();
    return $s === false ? null : (string)$s;
}

function period_ensure(string $p): void
{
    $st = db()->prepare("INSERT IGNORE INTO ll_period (period, status) VALUES (?, 'open')");
    $st->execute([$p]);
}

function period_require_open(string $p): void
{
    $s = period_status($p);
    if ($s === null) {
        fail('会计期间 ' . $p . ' 不存在，请先在「期末处理」中建立期间');
    }
    if ($s !== 'open') {
        fail('会计期间 ' . $p . ' 已结账，不能再录入或修改凭证');
    }
}

/**
 * 汇总所有科目的期初、本期发生额、本年累计发生额、期末余额（单位：分）
 *
 * @return array{rows: array<int,array>, totals: array}
 */
function balances(string $period): array
{
    $yearStart = substr($period, 0, 4) . '-01';

    $sql = "SELECT e.account_id,
                SUM(CASE WHEN v.period < ?  THEN e.debit  ELSE 0 END) AS pre_d,
                SUM(CASE WHEN v.period < ?  THEN e.credit ELSE 0 END) AS pre_c,
                SUM(CASE WHEN v.period = ?  THEN e.debit  ELSE 0 END) AS cur_d,
                SUM(CASE WHEN v.period = ?  THEN e.credit ELSE 0 END) AS cur_c,
                SUM(CASE WHEN v.period >= ? AND v.period <= ? THEN e.debit  ELSE 0 END) AS ytd_d,
                SUM(CASE WHEN v.period >= ? AND v.period <= ? THEN e.credit ELSE 0 END) AS ytd_c
            FROM ll_entry e
            INNER JOIN ll_voucher v ON v.id = e.voucher_id
            WHERE v.status = 'posted' AND v.period <= ?
            GROUP BY e.account_id";
    $st = db()->prepare($sql);
    $st->execute([$period, $period, $period, $period, $yearStart, $period, $yearStart, $period, $period]);
    $agg = [];
    foreach ($st->fetchAll() as $r) {
        $agg[(int)$r['account_id']] = [
            'pre_d' => to_cents($r['pre_d']),
            'pre_c' => to_cents($r['pre_c']),
            'cur_d' => to_cents($r['cur_d']),
            'cur_c' => to_cents($r['cur_c']),
            'ytd_d' => to_cents($r['ytd_d']),
            'ytd_c' => to_cents($r['ytd_c']),
        ];
    }

    $rows = [];
    foreach (accounts_all() as $a) {
        $g = $agg[$a['id']] ?? ['pre_d' => 0, 'pre_c' => 0, 'cur_d' => 0, 'cur_c' => 0, 'ytd_d' => 0, 'ytd_c' => 0];
        $open = $a['opening_c'];
        $open += $a['direction'] === 1 ? $g['pre_d'] - $g['pre_c'] : $g['pre_c'] - $g['pre_d'];
        $end   = $open + ($a['direction'] === 1 ? $g['cur_d'] - $g['cur_c'] : $g['cur_c'] - $g['cur_d']);

        $rows[$a['id']] = [
            'id'          => $a['id'],
            'code'        => $a['code'],
            'name'        => $a['name'],
            'type'        => $a['type'],
            'type_text'   => $a['type_text'],
            'direction'   => $a['direction'],
            'status'      => $a['status'],
            'is_leaf'     => $a['is_leaf'],
            'opening'     => $open,
            'cur_debit'   => $g['cur_d'],
            'cur_credit'  => $g['cur_c'],
            'ytd_debit'   => $g['ytd_d'],
            'ytd_credit'  => $g['ytd_c'],
            'ending'      => $end,
        ];
    }

    // 合计：借方发生额合计 = 贷方发生额合计（复式记账恒等式）
    $t = ['debit' => 0, 'credit' => 0, 'open_d' => 0, 'open_c' => 0, 'end_d' => 0, 'end_c' => 0];
    foreach ($rows as $r) {
        $t['debit']  += $r['cur_debit'];
        $t['credit'] += $r['cur_credit'];
        if ($r['opening'] >= 0) {
            $t['open_d'] += $r['opening'];
        } else {
            $t['open_c'] += -$r['opening'];
        }
        if ($r['ending'] >= 0) {
            $t['end_d'] += $r['ending'];
        } else {
            $t['end_c'] += -$r['ending'];
        }
    }
    $t['balanced']       = ($t['debit'] === $t['credit']);
    $t['opening_balanced'] = ($t['open_d'] === $t['open_c']);

    return ['rows' => $rows, 'totals' => $t];
}

/** 凭证编号：同一期间内连续递增，记账时分配 */
/**
 * 凭证号编码规则：{CODE:n} 首行科目编码(可截前 n 位) / {YYYY} {YY} {MM} {DD} / {SEQ:n} 流水(补零到 n 位)
 * 例：{CODE:4}-{YYYY}{MM}{DD}-{SEQ:3}  →  1403-20261228-001
 */
function voucher_no_rule(): string
{
    $r = trim(opt_get('voucher_no_rule', '{SEQ}'));
    if ($r === '') {
        $r = '{SEQ}';
    }
    // 规则里必须有流水段，否则补在末尾
    if (!preg_match('/\{SEQ(?::\d+)?\}/', $r)) {
        $r .= '{SEQ}';
    }
    return mb_substr($r, 0, 40);
}

/** 渲染凭证号前缀与流水位数 */
function voucher_no_prefix(string $rule, string $date, string $code): array
{
    if (!preg_match('/\{SEQ(?::(\d+))?\}/', $rule, $m, PREG_OFFSET_CAPTURE)) {
        return [$rule, 0];
    }
    $len = (isset($m[1][0]) && $m[1][0] !== '') ? (int)$m[1][0] : 0;
    $tpl = substr($rule, 0, $m[0][1]);
    [$y, $mo, $d] = array_pad(explode('-', $date), 3, '');
    $tpl = str_replace(['{YYYY}', '{YY}', '{MM}', '{DD}'], [$y, substr($y, 2, 2), $mo, $d], $tpl);
    $tpl = preg_replace_callback('/\{CODE(?::(\d+))?\}/', function ($mm) use ($code) {
        $c = $code;
        if (isset($mm[1]) && $mm[1] !== '') {
            $c = substr($c, 0, (int)$mm[1]);
        }
        return $c;
    }, $tpl);
    return [$tpl, $len];
}

/** 同期间、同前缀的下一个流水号 */
function voucher_next_seq(string $period, string $prefix): int
{
    $st = db()->prepare('SELECT COALESCE(MAX(no_seq), 0) FROM ll_voucher WHERE period = ? AND no_prefix = ?');
    $st->execute([$period, $prefix]);
    $max = (int)$st->fetchColumn();
    if ($max > 0) {
        return $max + 1;
    }
    // 兼容没有 no_seq 的历史数据：按字符串前缀取尾部数字
    $st = db()->prepare('SELECT voucher_no FROM ll_voucher WHERE period = ? AND no_prefix = ? AND voucher_no IS NOT NULL');
    $st->execute([$period, $prefix]);
    $mx = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) {
        $tail = substr((string)$no, strlen($prefix));
        if ($tail !== '' && ctype_digit($tail)) {
            $mx = max($mx, (int)$tail);
        }
    }
    return $mx + 1;
}

/**
 * 校验并规范化凭证分录
 * @return array{lines: array, total_debit: int, total_credit: int}
 */
function voucher_normalize(array $rawLines): array
{
    $accMap = [];
    foreach (accounts_all() as $a) {
        $accMap[$a['id']] = $a;
    }

    $lines  = [];
    $no     = 0;
    $sumD   = 0;
    $sumC   = 0;

    foreach ($rawLines as $raw) {
        $no++;
        if (!is_array($raw)) {
            continue;
        }
        $d = to_cents($raw['debit'] ?? 0);
        $c = to_cents($raw['credit'] ?? 0);
        $accId  = (int)($raw['account_id'] ?? 0);
        $sumTxt = trim((string)($raw['summary'] ?? ''));

        if ($d === 0 && $c === 0 && $accId === 0 && $sumTxt === '') {
            continue; // 完全空行，跳过
        }
        if ($accId <= 0) {
            fail('第 ' . $no . ' 行还没有选择会计科目');
        }
        if (!isset($accMap[$accId])) {
            fail('第 ' . $no . ' 行的会计科目不存在');
        }
        $acc = $accMap[$accId];
        if ($acc['status'] !== 1) {
            fail('科目「' . $acc['code'] . ' ' . $acc['name'] . '」已停用，不能使用');
        }
        if ($acc['is_leaf'] !== 1) {
            $kids = [];
            foreach ($accMap as $k) {
                if ($k['parent_id'] !== null && (int)$k['parent_id'] === (int)$acc['id'] && (int)$k['status'] === 1) {
                    $kids[] = $k['code'] . ' ' . $k['name'];
                }
            }
            $tip = $kids
                ? '，请改选它下面的明细科目（' . implode(' / ', array_slice($kids, 0, 3)) . (count($kids) > 3 ? ' 等' : '') . '）后重新保存'
                : '，请先到「基础档案 → 会计科目」为它新增明细科目';
            fail('第 ' . $no . ' 行科目「' . $acc['code'] . ' ' . $acc['name'] . '」是汇总科目' . $tip);
        }
        if ($d < 0 || $c < 0) {
            fail('第 ' . $no . ' 行金额不能为负数，请把方向写正确');
        }
        if ($d > 0 && $c > 0) {
            fail('第 ' . $no . ' 行不能同时填借方和贷方');
        }
        if ($d === 0 && $c === 0) {
            fail('第 ' . $no . ' 行没有填金额');
        }
        if ($sumTxt === '') {
            fail('第 ' . $no . ' 行摘要不能为空');
        }
        $sumD += $d;
        $sumC += $c;
        $lines[] = [
            'line_no'    => count($lines) + 1,
            'account_id' => $accId,
            'summary'    => mb_substr($sumTxt, 0, 200),
            'debit'      => $d,
            'credit'     => $c,
        ];
    }

    if (count($lines) < 2) {
        fail('凭证至少需要两条分录（一借一贷）');
    }
    if ($sumD !== $sumC) {
        fail('借贷不平衡：借方合计 ' . fmt_cents($sumD) . '，贷方合计 ' . fmt_cents($sumC));
    }
    if ($sumD === 0) {
        fail('凭证金额不能为 0');
    }

    return ['lines' => $lines, 'total_debit' => $sumD, 'total_credit' => $sumC];
}

/** 保存凭证（新增或修改草稿/已记账前），返回凭证 id */
function voucher_save(array $head, array $rawLines, string $maker, int $userId = 0): int
{
    $period = norm_period($head['period'] ?? '');
    $date   = trim((string)($head['voucher_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        fail('凭证日期格式应为 YYYY-MM-DD');
    }
    if (substr($date, 0, 7) !== $period) {
        fail('凭证日期必须落在所选会计期间 ' . $period . ' 内');
    }
    period_require_open($period);

    $norm = voucher_normalize($rawLines);
    $id   = (int)($head['id'] ?? 0);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $st = $pdo->prepare('SELECT status FROM ll_voucher WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $cur = $st->fetchColumn();
            if ($cur === false) {
                throw new RuntimeException('凭证不存在');
            }
            if ($cur !== 'draft') {
                throw new RuntimeException('只有草稿状态的凭证才能修改，请先反记账或作废');
            }
            $up = $pdo->prepare("UPDATE ll_voucher SET period=?, voucher_date=?, attachment=?, remark=?, total_debit=?, total_credit=?, approval_status='none', approver='', approval_note='', approval_at=NULL, approval_route='', approval_current='', approval_started_at=NULL WHERE id=?");
            $up->execute([
                $period, $date, (int)($head['attachment'] ?? 0), mb_substr((string)($head['remark'] ?? ''), 0, 255),
                fmt_cents($norm['total_debit']), fmt_cents($norm['total_credit']), $id,
            ]);
            $pdo->prepare('DELETE FROM ll_entry WHERE voucher_id = ?')->execute([$id]);
        } else {
            $ins = $pdo->prepare('INSERT INTO ll_voucher (period, voucher_date, attachment, remark, status, total_debit, total_credit, maker, user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $ins->execute([
                $period, $date, (int)($head['attachment'] ?? 0), mb_substr((string)($head['remark'] ?? ''), 0, 255),
                'draft', fmt_cents($norm['total_debit']), fmt_cents($norm['total_credit']), $maker, $userId,
            ]);
            $id = (int)$pdo->lastInsertId();
        }

        $ie = $pdo->prepare('INSERT INTO ll_entry (voucher_id, line_no, account_id, summary, debit, credit) VALUES (?,?,?,?,?,?)');
        foreach ($norm['lines'] as $ln) {
            $ie->execute([$id, $ln['line_no'], $ln['account_id'], $ln['summary'], fmt_cents($ln['debit']), fmt_cents($ln['credit'])]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }

    return $id;
}

/**
 * ---------------- v2.9 分级审批 ----------------
 * 规则：金额 < 阈值 → 财务审核后通过；金额 ≥ 阈值 → 财务审核 → 单位领导终审。
 * 审批人由系统设置指定；制单人不能审批自己的凭证，财务审核人与单位领导不能是同一人。
 */
/**
 * 审批模式：off 不需要审批 / family 家庭审批（一级财务审核）/ unit 单位审批（按金额分级 + 领导终审）
 * 兼容老配置：没有 approval_mode 时，按原 approval_enabled 推断（1 → unit，0 → off）。
 */
function approval_mode(): string
{
    $m = trim((string)opt_get('approval_mode', ''));
    if ($m === '') {
        $m = opt_get('approval_enabled', '0') === '1' ? 'unit' : 'off';
    }
    return in_array($m, ['off', 'family', 'unit'], true) ? $m : 'off';
}

function approval_config(): array
{
    $threshold = to_cents(opt_get('approval_leader_threshold', '5000.00'));
    if ($threshold < 0) {
        $threshold = 0;
    }
    $mode = approval_mode();
    $defaultSelf = $mode === 'family' ? '1' : '0';
    return [
        'mode'      => $mode,
        'enabled'   => $mode !== 'off',
        'family'    => $mode === 'family',
        'unit'      => $mode === 'unit',
        'allow_self'=> opt_get('approval_allow_self', $defaultSelf) === '1',
        'finance_uid' => (int)opt_get('approval_finance_uid', '0'),
        'leader_uid'  => (int)opt_get('approval_leader_uid', '0'),
        'threshold'   => $threshold,
        'threshold_text' => fmt_cents($threshold),
    ];
}

function approval_mode_text(string $mode): string
{
    if ($mode === 'family') {
        return '家庭审批（一级：财务审核）';
    }
    if ($mode === 'unit') {
        return '单位审批（按金额分级 + 领导终审）';
    }
    return '不需要审批';
}

function approval_step_label(string $type): string
{
    return $type === 'leader' ? '单位领导终审' : '财务审核';
}

function approval_active_user(int $uid): ?array
{
    if ($uid <= 0) {
        return null;
    }
    $st = db()->prepare('SELECT id, username, real_name, role, status FROM ll_user WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u || (int)$u['status'] !== 1) {
        return null;
    }
    $u['name'] = trim((string)$u['real_name']) !== '' ? (string)$u['real_name'] : (string)$u['username'];
    return $u;
}

/**
 * 按金额和制单人计算审批路线；配置不完整或自审时抛出可读错误。
 * @return array{steps:array,route:string,amount:int,threshold:int,need_leader:bool}
 */
function approval_route_for(int $amountCents, int $makerUid): array
{
    $cfg = approval_config();
    if (!$cfg['enabled']) {
        fail('当前「审批方式」是「不需要审批」，请管理员先在「系统设置 → 凭证审批」选择家庭或单位审批');
    }
    $finance = approval_active_user($cfg['finance_uid']);
    if (!$finance) {
        fail('请先在「系统设置 → 凭证审批」指定启用的财务审核人');
    }
    if ((int)$finance['id'] === $makerUid && !$cfg['allow_self']) {
        fail('财务审核人不能是制单人本人；如确实需要本人审核，请在系统设置勾选「允许审批人审核自己录入的凭证」');
    }
    // 家庭审批只有一级财务审核，不设领导终审、不看阈值
    $needLeader = $cfg['unit'] && $amountCents >= $cfg['threshold'];
    $leader = null;
    if ($needLeader) {
        $leader = approval_active_user($cfg['leader_uid']);
        if (!$leader) {
            fail('本凭证金额达到 ' . fmt_cents($cfg['threshold']) . ' 元，请先在系统设置指定单位领导终审人');
        }
        if ((int)$leader['id'] === $makerUid && !$cfg['allow_self']) {
            fail('单位领导终审人不能是制单人本人；如确实需要本人终审，请在系统设置勾选「允许审批人审核自己录入的凭证」');
        }
        if ((int)$leader['id'] === (int)$finance['id']) {
            fail('财务审核人与单位领导终审人不能是同一人，请分别指定');
        }
    }

    $steps = [[
        'step_no' => 1,
        'step_type' => 'finance',
        'approver_id' => (int)$finance['id'],
        'approver_name' => (string)$finance['name'],
    ]];
    if ($needLeader) {
        $steps[] = [
            'step_no' => 2,
            'step_type' => 'leader',
            'approver_id' => (int)$leader['id'],
            'approver_name' => (string)$leader['name'],
        ];
    }
    $route = [];
    foreach ($steps as $s) {
        $route[] = approval_step_label($s['step_type']) . '：' . $s['approver_name'];
    }
    return [
        'steps' => $steps,
        'route' => implode(' → ', $route),
        'amount' => $amountCents,
        'threshold' => $cfg['threshold'],
        'need_leader' => $needLeader,
    ];
}

/** 读取某张凭证当前轮次的审批步骤 */
function approval_steps(int $voucherId, int $round = 0): array
{
    $sql = 'SELECT * FROM ll_voucher_approval WHERE voucher_id = ?';
    $params = [$voucherId];
    if ($round > 0) {
        $sql .= ' AND round_no = ?';
        $params[] = $round;
    }
    $sql .= ' ORDER BY round_no DESC, step_no ASC';
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function approval_current_step(int $voucherId, int $round): ?array
{
    $st = db()->prepare("SELECT * FROM ll_voucher_approval
                          WHERE voucher_id = ? AND round_no = ? AND status = 'pending'
                          ORDER BY step_no ASC LIMIT 1");
    $st->execute([$voucherId, $round]);
    $row = $st->fetch();
    return $row ?: null;
}

function approval_has_approved_step(int $voucherId, int $round): bool
{
    $st = db()->prepare("SELECT COUNT(*) FROM ll_voucher_approval
                          WHERE voucher_id = ? AND round_no = ? AND status = 'approved'");
    $st->execute([$voucherId, $round]);
    return (int)$st->fetchColumn() > 0;
}

function approval_step_json(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'round_no' => (int)$row['round_no'],
        'step_no' => (int)$row['step_no'],
        'step_type' => (string)$row['step_type'],
        'step_label' => approval_step_label((string)$row['step_type']),
        'approver_id' => (int)$row['approver_id'],
        'approver_name' => (string)$row['approver_name'],
        'status' => (string)$row['status'],
        'note' => (string)$row['note'],
        'acted_at' => $row['acted_at'] ?? null,
    ];
}

/** 当前登录人是否可处理这张凭证的当前审批节点 */
function approval_can_act(array $v, array $me): bool
{
    if ((string)($v['status'] ?? '') !== 'posted' || (string)($v['approval_status'] ?? 'none') !== 'pending') {
        return false;
    }
    $step = approval_current_step((int)$v['id'], (int)($v['approval_round'] ?? 0));
    if (!$step) {
        return false;
    }
    if ((int)$step['approver_id'] !== (int)($me['id'] ?? 0)) {
        return false;
    }
    if ((int)($v['user_id'] ?? 0) === (int)($me['id'] ?? 0) && !approval_config()['allow_self']) {
        return false;
    }
    return true;
}

/** 提交审批：创建当前轮次步骤，凭证进入审批中 */
function voucher_start_approval(int $id, array $me): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // 先锁凭证再判断，避免双击/并发提交生成两个审批轮次
        $st = $pdo->prepare('SELECT * FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $v = $st->fetch();
        if (!$v) {
            fail('凭证不存在');
        }
        if ((string)$v['status'] !== 'posted') {
            fail('只有已记账凭证才能提交审批；请先记账');
        }
        if ((string)$v['approval_status'] === 'approved') {
            fail('该凭证已经审批通过，无需重复提交');
        }
        if ((string)$v['approval_status'] === 'pending') {
            fail('该凭证已在审批中，请等待审批人处理');
        }
        if (!approval_config()['enabled']) {
            fail('当前「审批方式」是「不需要审批」，无需提交审批');
        }
        $amount = to_cents($v['total_debit']);
        $route = approval_route_for($amount, (int)$v['user_id']);
        $round = (int)($v['approval_round'] ?? 0) + 1;

        $ins = $pdo->prepare('INSERT INTO ll_voucher_approval
            (voucher_id, round_no, step_no, step_type, approver_id, approver_name, status)
            VALUES (?,?,?,?,?,?,?)');
        foreach ($route['steps'] as $i => $s) {
            $ins->execute([$id, $round, (int)$s['step_no'], $s['step_type'], (int)$s['approver_id'], $s['approver_name'],
                $i === 0 ? 'pending' : 'waiting']);
        }
        $first = $route['steps'][0];
        $current = approval_step_label((string)$first['step_type']) . '：' . $first['approver_name'];
        $pdo->prepare("UPDATE ll_voucher
                          SET approval_status='pending', approval_route=?, approval_current=?,
                              approval_started_at=NOW(), approval_round=?, approver='', approval_note='', approval_at=NULL
                        WHERE id=? AND status='posted'")
            ->execute([$route['route'], $current, $round, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fail($e->getMessage());
    }
    return [
        'id' => $id,
        'round' => $round,
        'route' => $route['route'],
        'current' => $current,
        'need_leader' => $route['need_leader'],
        'steps' => array_map('approval_step_json', approval_steps($id, $round)),
    ];
}

/** 审批通过当前节点；最后一步通过后整张凭证才变为已通过 */
function voucher_approve_step(int $id, array $me, int $stepId = 0): array
{
    try {
        return voucher_approve_step_raw($id, $me, $stepId);
    } catch (Throwable $e) {
        fail($e->getMessage());
    }
}

/** 审批通过（内部实现，出错抛 RuntimeException，便于批量审批逐张处理） */
function voucher_approve_step_raw(int $id, array $me, int $stepId = 0): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $v = $st->fetch();
        if (!$v) {
            throw new RuntimeException('凭证不存在');
        }
        if ((string)$v['status'] !== 'posted') {
            throw new RuntimeException('只有已记账凭证才能审批');
        }
        if ((string)$v['approval_status'] === 'approved') {
            throw new RuntimeException('该凭证已经审批通过');
        }
        if ((string)$v['approval_status'] !== 'pending') {
            throw new RuntimeException('该凭证当前不在审批中');
        }
        $round = (int)$v['approval_round'];
        $cur = approval_current_step($id, $round);
        if (!$cur) {
            throw new RuntimeException('找不到当前审批节点，请刷新后重试');
        }
        if ($stepId > 0 && (int)$cur['id'] !== $stepId) {
            throw new RuntimeException('审批节点已变化，请刷新后重试');
        }
        if ((int)$cur['approver_id'] !== (int)$me['id']) {
            throw new RuntimeException('当前节点不是你审批；请让「' . $cur['approver_name'] . '」处理');
        }
        if ((int)$v['user_id'] === (int)$me['id'] && !approval_config()['allow_self']) {
            throw new RuntimeException('不能审批自己录入的凭证（如需本人审核，请在系统设置勾选「允许审批人审核自己录入的凭证」）');
        }
        $name = trim((string)($me['real_name'] ?? '')) !== '' ? (string)$me['real_name'] : (string)$me['username'];
        $pdo->prepare("UPDATE ll_voucher_approval SET status='approved', note='', acted_at=NOW() WHERE id=?")
            ->execute([(int)$cur['id']]);

        $next = $pdo->prepare("SELECT * FROM ll_voucher_approval
                                WHERE voucher_id=? AND round_no=? AND status='waiting'
                                ORDER BY step_no ASC LIMIT 1");
        $next->execute([$id, $round]);
        $nx = $next->fetch();
        if ($nx) {
            $pdo->prepare("UPDATE ll_voucher_approval SET status='pending' WHERE id=?")->execute([(int)$nx['id']]);
            $current = approval_step_label((string)$nx['step_type']) . '：' . $nx['approver_name'];
            $pdo->prepare("UPDATE ll_voucher SET approval_current=? WHERE id=?")->execute([$current, $id]);
            $done = false;
        } else {
            $pdo->prepare("UPDATE ll_voucher
                              SET approval_status='approved', approver=?, approval_note='', approval_at=NOW(),
                                  approval_current=''
                            WHERE id=?")
                ->execute([mb_substr($name, 0, 50), $id]);
            $current = '';
            $done = true;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage());
    }

    $fresh = voucher_get($id);
    return [
        'id' => $id,
        'stage' => (string)$cur['step_type'],
        'stage_label' => approval_step_label((string)$cur['step_type']),
        'approved' => $done,
        'current' => $current ?? '',
        'approval_status' => $fresh['approval_status'],
        'approval_text' => $fresh['approval_text'],
        'approver' => $fresh['approver'],
        'route' => $fresh['approval_route'],
        'steps' => $fresh['approval_steps'],
    ];
}

/** 驳回当前节点；后续等待节点标记跳过，整张凭证变为已驳回 */
function voucher_reject_step(int $id, string $reason, array $me, int $stepId = 0): array
{
    $reason = trim($reason);
    if ($reason === '') {
        fail('请填写驳回原因');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $v = $st->fetch();
        if (!$v) {
            throw new RuntimeException('凭证不存在');
        }
        if ((string)$v['status'] !== 'posted') {
            throw new RuntimeException('只有已记账凭证才能驳回');
        }
        if ((string)$v['approval_status'] === 'approved') {
            throw new RuntimeException('该凭证已经审批通过，不能直接驳回');
        }
        if ((string)$v['approval_status'] !== 'pending') {
            throw new RuntimeException('该凭证当前不在审批中');
        }
        $round = (int)$v['approval_round'];
        $cur = approval_current_step($id, $round);
        if (!$cur) {
            throw new RuntimeException('找不到当前审批节点，请刷新后重试');
        }
        if ($stepId > 0 && (int)$cur['id'] !== $stepId) {
            throw new RuntimeException('审批节点已变化，请刷新后重试');
        }
        if ((int)$cur['approver_id'] !== (int)$me['id']) {
            fail('当前节点不是你审批；请让「' . $cur['approver_name'] . '」处理', 403);
        }
        if ((int)$v['user_id'] === (int)$me['id'] && !approval_config()['allow_self']) {
            fail('不能驳回自己录入的凭证', 403);
        }
        $name = trim((string)($me['real_name'] ?? '')) !== '' ? (string)$me['real_name'] : (string)$me['username'];
        $pdo->prepare("UPDATE ll_voucher_approval SET status='rejected', note=?, acted_at=NOW() WHERE id=?")
            ->execute([mb_substr($reason, 0, 255), (int)$cur['id']]);
        $pdo->prepare("UPDATE ll_voucher_approval SET status='skipped'
                        WHERE voucher_id=? AND round_no=? AND status='waiting'")
            ->execute([$id, $round]);
        $pdo->prepare("UPDATE ll_voucher
                          SET approval_status='rejected', approver=?, approval_note=?, approval_at=NOW(),
                              approval_current=''
                        WHERE id=?")
            ->execute([mb_substr($name, 0, 50), mb_substr($reason, 0, 255), $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
    $fresh = voucher_get($id);
    return [
        'id' => $id,
        'stage' => (string)$cur['step_type'],
        'stage_label' => approval_step_label((string)$cur['step_type']),
        'approval_status' => $fresh['approval_status'],
        'approval_text' => $fresh['approval_text'],
        'route' => $fresh['approval_route'],
        'steps' => $fresh['approval_steps'],
    ];
}

/** 制单人撤回审批：仅允许尚未有节点通过的“审批中”凭证 */
function voucher_withdraw_approval(int $id, array $me): array
{
    $v = voucher_get($id);
    if ((string)$v['status'] !== 'posted') {
        fail('只有已记账凭证才有审批记录');
    }
    if ((string)$v['approval_status'] !== 'pending') {
        fail('只有审批中的凭证才能撤回');
    }
    if ((int)$v['user_id'] !== (int)$me['id'] && (string)($me['role'] ?? '') !== 'admin') {
        fail('只能撤回自己提交的审批', 403);
    }
    $round = (int)$v['approval_round'];
    $st = db()->prepare("SELECT COUNT(*) FROM ll_voucher_approval
                          WHERE voucher_id=? AND round_no=? AND status='approved'");
    $st->execute([$id, $round]);
    if ((int)$st->fetchColumn() > 0) {
        fail('已有审批节点通过，制单人不能撤回；如确需修改，请让管理员撤销整个审批流程');
    }
    db()->prepare("UPDATE ll_voucher_approval SET status='cancelled'
                    WHERE voucher_id=? AND round_no=? AND status IN ('pending','waiting')")
        ->execute([$id, $round]);
    db()->prepare("UPDATE ll_voucher
                      SET approval_status='none', approval_current='', approval_route='',
                          approval_started_at=NULL, approver='', approval_note='', approval_at=NULL
                    WHERE id=?")
        ->execute([$id]);
    return ['id' => $id, 'round' => $round];
}

/** 管理员撤销整个审批流程：审批中/已通过/已驳回都回到未提交 */
function voucher_cancel_approval(int $id): array
{
    $v = voucher_get($id);
    if ((string)$v['status'] !== 'posted') {
        fail('只有已记账凭证才有审批记录');
    }
    if ((string)$v['approval_status'] === 'none') {
        fail('该凭证尚未提交审批，无需撤销');
    }
    $round = (int)$v['approval_round'];
    $oldStatus = (string)$v['approval_status'];
    $oldApprover = (string)$v['approver'];
    db()->prepare("UPDATE ll_voucher_approval SET status='cancelled'
                    WHERE voucher_id=? AND round_no=? AND status IN ('pending','waiting','approved','rejected')")
        ->execute([$id, $round]);
    db()->prepare("UPDATE ll_voucher
                      SET approval_status='none', approval_current='', approval_route='',
                          approval_started_at=NULL, approver='', approval_note='', approval_at=NULL
                    WHERE id=?")
        ->execute([$id]);
    return ['id' => $id, 'old_status' => $oldStatus, 'old_approver' => $oldApprover, 'round' => $round];
}


function voucher_post(int $id, string $poster): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $v = $st->fetch();
        if (!$v) {
            throw new RuntimeException('凭证不存在');
        }
        if ($v['status'] === 'posted') {
            throw new RuntimeException('该凭证已经记账');
        }
        if ($v['status'] === 'void') {
            throw new RuntimeException('已作废的凭证不能记账');
        }
        period_require_open($v['period']);

        $es = $pdo->prepare('SELECT * FROM ll_entry WHERE voucher_id = ? ORDER BY line_no');
        $es->execute([$id]);
        $lines = $es->fetchAll();

        $norm = voucher_normalize($lines);
        if (fmt_cents($norm['total_debit']) !== (string)$v['total_debit']
            || fmt_cents($norm['total_credit']) !== (string)$v['total_credit']) {
            $pdo->prepare('UPDATE ll_voucher SET total_debit=?, total_credit=? WHERE id=?')
                ->execute([fmt_cents($norm['total_debit']), fmt_cents($norm['total_credit']), $id]);
        }

        // 按编码规则生成凭证号：科目编码 + 年月日 + 流水
        $code = '';
        if (!empty($lines)) {
            $ac = $pdo->prepare('SELECT code FROM ll_account WHERE id = ?');
            $ac->execute([(int)$lines[0]['account_id']]);
            $code = (string)$ac->fetchColumn();
        }
        $rule = voucher_no_rule();
        [$prefix, $seqLen] = voucher_no_prefix($rule, (string)$v['voucher_date'], $code);

        $no = '';
        for ($try = 1; $try <= 5; $try++) {
            $seq = voucher_next_seq($v['period'], $prefix);
            $no  = $prefix . ($seqLen > 0 ? str_pad((string)$seq, $seqLen, '0', STR_PAD_LEFT) : (string)$seq);
            try {
                $pdo->prepare("UPDATE ll_voucher SET status='posted', voucher_no=?, no_prefix=?, no_seq=?, poster=?, posted_at=NOW(), approval_status='none', approver='', approval_note='', approval_at=NULL, approval_route='', approval_current='', approval_started_at=NULL WHERE id=?")
                    ->execute([$no, $prefix, $seq, $poster, $id]);
                break;
            } catch (PDOException $e) {
                // 并发下号段冲突，重算一次流水
                if ($try >= 5) {
                    throw $e;
                }
            }
        }

        $pdo->commit();
        return ['id' => $id, 'voucher_no' => $no, 'no_rule' => $rule];
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
}

/** 反记账（已记账 → 草稿），用于登账后发现错误 */
function voucher_unpost(int $id, string $operator): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $v = $st->fetch();
        if (!$v) {
            throw new RuntimeException('凭证不存在');
        }
        if ($v['status'] !== 'posted') {
            throw new RuntimeException('只有已记账凭证才能反记账');
        }
        if (($v['approval_status'] ?? 'none') === 'approved') {
            fail('该凭证已审批通过，录入人不能再反记账；如确需修改，请先由管理员撤销审批', 403);
        }
        if (($v['approval_status'] ?? 'none') === 'pending') {
            fail('该凭证正在审批中，不能反记账；请先撤回审批，或让管理员撤销审批流程', 403);
        }
        period_require_open($v['period']);
        $pdo->prepare("UPDATE ll_voucher SET status='draft', voucher_no=NULL, no_prefix='', no_seq=NULL, poster='', posted_at=NULL WHERE id=?")->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
}

/** 作废（保留凭证号与分录，退出统计） */
function voucher_void(int $id, string $reason, string $operator): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $v = $st->fetch();
        if (!$v) {
            throw new RuntimeException('凭证不存在');
        }
        if ($v['status'] === 'void') {
            throw new RuntimeException('凭证已经作废');
        }
        if (($v['approval_status'] ?? 'none') === 'approved') {
            fail('该凭证已审批通过，录入人不能再作废；如确需作废，请先由管理员撤销审批', 403);
        }
        if (($v['approval_status'] ?? 'none') === 'pending') {
            fail('该凭证正在审批中，不能作废；请先撤回审批，或让管理员撤销审批流程', 403);
        }
        period_require_open($v['period']);
        $pdo->prepare("UPDATE ll_voucher SET status='void', void_reason=?, void_at=NOW() WHERE id=?")
            ->execute([mb_substr($reason, 0, 255), $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
}

/** 兼容旧调用：审批当前节点（新逻辑见 voucher_approve_step） */
function voucher_approve(int $id, array $me): array
{
    return voucher_approve_step($id, $me);
}

/** 兼容旧调用：驳回当前节点（新逻辑见 voucher_reject_step） */
function voucher_reject(int $id, string $reason, array $me): array
{
    return voucher_reject_step($id, $reason, $me);
}

/** 兼容旧调用：管理员撤销整个审批流程 */
function voucher_unapprove(int $id): array
{
    return voucher_cancel_approval($id);
}


/** 删除（仅草稿） */
function voucher_delete(int $id): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT status FROM ll_voucher WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $s = $st->fetchColumn();
        if ($s === false) {
            throw new RuntimeException('凭证不存在');
        }
        if ($s !== 'draft') {
            throw new RuntimeException('只有草稿凭证可以删除；已记账凭证请作废');
        }
        $pdo->prepare('DELETE FROM ll_entry WHERE voucher_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM ll_voucher WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
}

/** 凭证详情 */
/**
 * 凭证是否属于当前账号：录入人本人可操作；user_id=0 的升级前老凭证仅管理员可管理。
 * 查看权限不受此限制，所有人可看全部凭证。
 */
function voucher_owner_ok(array $v, array $me): bool
{
    $uid = (int)($v['user_id'] ?? 0);
    if ($uid > 0) {
        return $uid === (int)($me['id'] ?? 0);
    }
    return (string)($me['role'] ?? '') === 'admin';
}

/** 操作前校验凭证归属，返回凭证行；不属于当前账号直接 403 */
function voucher_require_owner(int $id, array $me, string $verb = '操作'): array
{
    $st = db()->prepare('SELECT * FROM ll_voucher WHERE id = ?');
    $st->execute([$id]);
    $v = $st->fetch();
    if (!$v) {
        fail('凭证不存在');
    }
    if (!voucher_owner_ok($v, $me)) {
        fail('只能' . $verb . '自己录入的凭证；其他人的凭证可以查看，但不能修改', 403);
    }
    return $v;
}


/**
 * 人民币金额转中文大写（输入：分）。
 * 例：12345678912 → 壹亿贰仟叁佰肆拾伍万陆仟柒佰捌拾玖元壹角贰分
 */
function rmb_upper(int $cents): string
{
    $neg = $cents < 0;
    $cents = abs($cents);
    $digit = ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖'];
    $unit1 = ['', '拾', '佰', '仟'];
    $unit2 = ['', '万', '亿', '万亿'];

    $yuan = intdiv($cents, 100);
    $jiao = intdiv($cents % 100, 10);
    $fen  = $cents % 10;

    $intStr = '';
    if ($yuan > 0) {
        $groups = [];
        $n = $yuan;
        while ($n > 0) {
            $groups[] = $n % 10000;
            $n = intdiv($n, 10000);
        }
        for ($gi = count($groups) - 1; $gi >= 0; $gi--) {
            $g = $groups[$gi];
            if ($g === 0) {
                continue;
            }
            $sec = '';
            $zero = false;
            for ($i = 3; $i >= 0; $i--) {
                $p = intdiv($g, 10 ** $i) % 10;
                if ($p === 0) {
                    if ($sec !== '') {
                        $zero = true;
                    }
                } else {
                    if ($zero) {
                        $sec .= '零';
                        $zero = false;
                    }
                    $sec .= $digit[$p] . $unit1[$i];
                }
            }
            if ($intStr !== '' && $g < 1000) {
                $intStr .= '零';
            }
            $intStr .= $sec . $unit2[$gi];
        }
        $intStr .= '元';
    }

    if ($jiao === 0 && $fen === 0) {
        return ($neg ? '负' : '') . ($yuan === 0 ? '零元整' : $intStr . '整');
    }

    $out = $yuan === 0 ? '零元' : $intStr;
    if ($jiao > 0) {
        $out .= $digit[$jiao] . '角';
    } elseif ($yuan > 0 && $fen > 0) {
        $out .= '零';
    }
    if ($fen > 0) {
        $out .= $digit[$fen] . '分';
    }
    return ($neg ? '负' : '') . $out;
}

/** 审批状态文字（草稿/已作废不显示审批） */
function voucher_approval_text($s): string
{
    return [
        'none' => '未提交',
        'pending' => '审批中',
        'approved' => '已通过',
        'rejected' => '已驳回',
    ][(string)$s] ?? '未提交';
}

/** 生成记账凭证打印页（HTML，自带打印样式，打开即调起打印） */
function voucher_print_html(array $v): string
{
    $e = static function ($s): string {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    };
    $company = opt_get('company_name', '');
    $company = $company !== '' ? $company : 'LayLedger 莱账';
    $no = trim((string)($v['voucher_no'] ?? ''));
    $status = (string)($v['status'] ?? 'posted');
    $statusText = ['draft' => '草稿', 'posted' => '', 'void' => '作废'][$status] ?? '';
    $lines = $v['lines'] ?? [];

    $rows = '';
    $minRows = max(5, count($lines));
    for ($i = 0; $i < $minRows; $i++) {
        $ln = $lines[$i] ?? null;
        $summary = $ln ? (string)$ln['summary'] : '';
        $account = $ln ? (string)$ln['account'] : '';
        $debit   = $ln && to_cents($ln['debit']) !== 0 ? fmt_cents(to_cents($ln['debit'])) : '';
        $credit  = $ln && to_cents($ln['credit']) !== 0 ? fmt_cents(to_cents($ln['credit'])) : '';
        $rows .= '<tr><td class="sum">' . $e($summary) . '</td><td>' . $e($account) . '</td>'
               . '<td class="num">' . $debit . '</td><td class="num">' . $credit . '</td></tr>';
    }

    $totalCents = to_cents($v['total_debit'] ?? 0);
    $total = fmt_cents($totalCents);
    $upper = rmb_upper($totalCents);
    $maker = (string)($v['maker'] ?? '');
    $poster = (string)($v['poster'] ?? '');
    $approver = (string)($v['approver'] ?? '');
    $financeName = '';
    $leaderName = '';
    foreach (($v['approval_steps'] ?? []) as $step) {
        if ((string)($step['status'] ?? '') !== 'approved') {
            continue;
        }
        if ((string)$step['step_type'] === 'finance') {
            $financeName = (string)$step['approver_name'];
        } elseif ((string)$step['step_type'] === 'leader') {
            $leaderName = (string)$step['approver_name'];
        }
    }
    if ($financeName === '' && $leaderName === '') {
        $financeName = $approver;
    }
    $attach = (int)($v['attachment'] ?? 0);

    $stamp = $statusText !== ''
        ? '<div class="stamp">' . $e($statusText) . '</div>'
        : '';

    $noText = $no !== '' ? ('记 - ' . $no) : '未编号';

    return '<!DOCTYPE html>
<html lang="zh-CN"><head><meta charset="utf-8">
<title>记账凭证 ' . $e($noText) . '</title>
<style>
  @page { size: A4 landscape; margin: 8mm; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #eef1f6; color: #000; font-family: "Microsoft YaHei", "SimSun", "Songti SC", serif; }
  .toolbar { position: fixed; top: 12px; right: 16px; z-index: 9; }
  .toolbar button { font: 13px/1 "Microsoft YaHei", sans-serif; padding: 8px 14px; margin-left: 8px; border: 1px solid #c9d3e3; background: #fff; border-radius: 4px; cursor: pointer; }
  .toolbar button.primary { background: #2d8cf0; border-color: #2d8cf0; color: #fff; }
  .sheet { width: 260mm; min-height: 150mm; margin: 12mm auto; padding: 7mm 9mm 6mm; background: #fff; border: 1px solid #000; position: relative; }
  .company { text-align: center; font-size: 12pt; letter-spacing: 2px; margin-bottom: 2mm; }
  .title { text-align: center; font-size: 24pt; font-weight: 700; letter-spacing: 10px; margin: 1mm 0 3mm; }
  .meta { display: flex; justify-content: space-between; font-size: 10.5pt; margin-bottom: 2mm; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; }
  th, td { border: 1px solid #000; padding: 2.4mm 2mm; font-size: 10.5pt; vertical-align: middle; line-height: 1.35; }
  th { font-weight: 600; text-align: center; background: #fff; }
  td.sum { width: 27%; }
  td.num, th.num { width: 17%; text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  tr.total td { font-weight: 600; }
  .upper { letter-spacing: 1px; }
  .sign { display: flex; justify-content: space-between; margin-top: 4mm; font-size: 10.5pt; }
  .sign span { min-width: 42mm; }
  .stamp { position: absolute; right: 18mm; top: 38mm; font-size: 34pt; font-weight: 700; color: rgba(200, 0, 0, .55); border: 4px double rgba(200, 0, 0, .55); padding: 2mm 6mm; transform: rotate(-16deg); letter-spacing: 6px; }
  .foot { margin-top: 3mm; font-size: 9pt; color: #333; display: flex; justify-content: space-between; }
  @media print {
    body { background: #fff; }
    .toolbar { display: none; }
    .sheet { margin: 0 auto; border: 1px solid #000; width: 260mm; min-height: 0; }
  }
</style></head><body>
<div class="toolbar"><button class="primary" onclick="window.print()">打印</button><button onclick="window.close()">关闭</button></div>
<div class="sheet">
  ' . $stamp . '
  <div class="company">' . $e($company) . '</div>
  <div class="title">记账凭证</div>
  <div class="meta"><span>日期：' . $e($v['voucher_date'] ?? '') . '</span><span>凭证号：' . $e($noText) . '</span><span>附单据：' . $attach . ' 张</span></div>
  <table>
    <thead><tr><th class="sum">摘 要</th><th>会计科目（编码 / 名称）</th><th class="num">借方金额</th><th class="num">贷方金额</th></tr></thead>
    <tbody>' . $rows . '
      <tr class="total"><td class="sum">合计</td><td class="upper">' . $e($upper) . '</td><td class="num">' . $total . '</td><td class="num">' . $total . '</td></tr>
    </tbody>
  </table>
  <div class="sign"><span>单位领导：' . $e($leaderName) . '</span><span>记账：' . $e($poster) . '</span><span>财务审核：' . $e($financeName) . '</span><span>制单：' . $e($maker) . '</span><span>出纳：</span></div>
  <div class="foot"><span>LayLedger 莱账 · 记账凭证</span><span>' . $e($v['period'] ?? '') . '</span></div>
</div>
<script>window.addEventListener("load", function () { setTimeout(function () { window.print(); }, 350); });</script>
</body></html>';
}

function voucher_get(int $id): array
{
    $st = db()->prepare('SELECT * FROM ll_voucher WHERE id = ?');
    $st->execute([$id]);
    $v = $st->fetch();
    if (!$v) {
        fail('凭证不存在');
    }
    $es = db()->prepare('SELECT e.*, a.code, a.name FROM ll_entry e LEFT JOIN ll_account a ON a.id = e.account_id WHERE e.voucher_id = ? ORDER BY e.line_no');
    $es->execute([$id]);
    $lines = [];
    foreach ($es->fetchAll() as $ln) {
        $lines[] = [
            'line_no'    => (int)$ln['line_no'],
            'account_id' => (int)$ln['account_id'],
            'account'    => $ln['code'] . ' ' . $ln['name'],
            'summary'    => $ln['summary'],
            'debit'      => fmt_cents(to_cents($ln['debit'])),
            'credit'     => fmt_cents(to_cents($ln['credit'])),
        ];
    }
    $round = (int)($v['approval_round'] ?? 0);
    $steps = $round > 0 ? approval_steps((int)$v['id'], $round) : [];
    $current = $round > 0 ? approval_current_step((int)$v['id'], $round) : null;
    return [
        'id'           => (int)$v['id'],
        'period'       => $v['period'],
        'voucher_date' => $v['voucher_date'],
        'voucher_no'   => $v['voucher_no'] === null ? '' : (string)$v['voucher_no'],
        'attachment'   => (int)$v['attachment'],
        'remark'       => $v['remark'],
        'status'       => $v['status'],
        'total_debit'  => $v['total_debit'],
        'total_credit' => $v['total_credit'],
        'maker'        => $v['maker'],
        'user_id'      => (int)$v['user_id'],
        'poster'       => $v['poster'],
        'approval_status' => (string)($v['approval_status'] ?? 'none'),
        'approval_text'   => voucher_approval_text($v['approval_status'] ?? 'none'),
        'approver'        => (string)($v['approver'] ?? ''),
        'approval_note'   => (string)($v['approval_note'] ?? ''),
        'approval_at'     => $v['approval_at'] ?? null,
        'approval_route'  => (string)($v['approval_route'] ?? ''),
        'approval_current'=> (string)($v['approval_current'] ?? ''),
        'approval_started_at' => $v['approval_started_at'] ?? null,
        'approval_round'  => $round,
        'approval_steps'  => array_map('approval_step_json', $steps),
        'approval_step'   => $current ? approval_step_json($current) : null,
        'void_reason'  => $v['void_reason'],
        'lines'        => $lines,
    ];
}

/** 明细账：某科目在某期间的连续账页 */
function report_detail(int $accountId, string $period, int $page = 1, int $limit = 20, string $sort = 'date', string $order = 'asc'): array
{
    $acc = account_by_id($accountId);
    if (!$acc) {
        fail('科目不存在');
    }
    $limit = max(5, min(100, $limit));
    $page  = max(1, $page);

    // 期初余额 = 启用期初 + 该期间之前的全部已记账发生额
    $st = db()->prepare("SELECT
            COALESCE(SUM(CASE WHEN v.period < ? THEN e.debit  ELSE 0 END),0) pre_d,
            COALESCE(SUM(CASE WHEN v.period < ? THEN e.credit ELSE 0 END),0) pre_c
        FROM ll_entry e INNER JOIN ll_voucher v ON v.id=e.voucher_id
        WHERE v.status='posted' AND e.account_id = ? AND v.period <= ?");
    $st->execute([$period, $period, $accountId, $period]);
    $pre = $st->fetch();
    $open = $acc['opening_c'] + ($acc['direction'] === 1
        ? to_cents($pre['pre_d']) - to_cents($pre['pre_c'])
        : to_cents($pre['pre_c']) - to_cents($pre['pre_d']));

    // v3.2.5：表头排序（日期/凭证号/摘要/借方/贷方）；余额列始终按当前行序累计
    $detSortMap = [
        'date'    => 'v.voucher_date',
        'no'      => 'CAST(v.voucher_no AS UNSIGNED)',
        'summary' => 'e.summary',
        'debit'   => 'CAST(e.debit AS DECIMAL(18,2))',
        'credit'  => 'CAST(e.credit AS DECIMAL(18,2))',
        'line'    => 'e.line_no',
    ];
    $detSortKey = isset($detSortMap[$sort]) ? $sort : 'date';
    $detDir     = $order === 'desc' ? 'DESC' : 'ASC';
    $detOrder   = ' ORDER BY ' . $detSortMap[$detSortKey] . ' ' . $detDir .
                  ($detSortKey === 'date' ? ', v.id ' . $detDir : ', v.voucher_date ASC, v.id ASC') .
                  ', e.line_no ASC';

    $st = db()->prepare("SELECT v.voucher_date, v.voucher_no, v.id, e.summary, e.debit, e.credit, e.line_no
        FROM ll_entry e INNER JOIN ll_voucher v ON v.id = e.voucher_id
        WHERE v.status='posted' AND e.account_id = ? AND v.period = ?" . $detOrder);
    $st->execute([$accountId, $period]);

    $bal  = $open;
    $rows = [];
    $td   = 0;
    $tc   = 0;
    foreach ($st->fetchAll() as $r) {
        $d = to_cents($r['debit']);
        $c = to_cents($r['credit']);
        $bal += $acc['direction'] === 1 ? $d - $c : $c - $d;
        $td  += $d;
        $tc  += $c;
        $rows[] = [
            'voucher_date' => $r['voucher_date'],
            'voucher_no'   => $r['voucher_no'] === null ? '' : (string)$r['voucher_no'],
            'voucher_id'   => (int)$r['id'],
            'summary'      => $r['summary'],
            'debit'        => fmt_cents($d),
            'credit'       => fmt_cents($c),
            'direction'    => $bal >= 0 ? '借' : '贷',
            'balance'      => fmt_cents(abs($bal)),
        ];
    }

    $totalRows = count($rows);
    $pages = max(1, (int)ceil($totalRows / $limit));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $limit;
    $pageOpenDir = $open >= 0 ? '借' : '贷';
    if ($offset > 0 && isset($rows[$offset - 1])) {
        $pageOpenDir = $rows[$offset - 1]['direction'];
    }

    return [
        'account'   => $acc['code'] . ' ' . $acc['name'],
        'account_id'=> $acc['id'],
        'period'    => $period,
        'opening'   => fmt_cents(abs($open)),
        'open_dir'  => $open >= 0 ? '借' : '贷',
        'page_opening' => $offset > 0 ? $rows[$offset - 1]['balance'] : fmt_cents(abs($open)),
        'page_open_dir' => $pageOpenDir,
        'rows'      => array_slice($rows, $offset, $limit),
        'total'     => $totalRows,
        'page'      => $page,
        'pages'     => $pages,
        'limit'     => $limit,
        'total_debit'  => fmt_cents($td),
        'total_credit' => fmt_cents($tc),
        'ending'    => fmt_cents(abs($bal)),
        'end_dir'   => $bal >= 0 ? '借' : '贷',
        'sort'      => $detSortKey,
        'order'     => strtolower($detDir),
    ];
}

/** 资产负债表（按科目类型汇总） */
function report_balance(string $period): array
{
    $b = balances($period);
    $assets = [];
    $liabs  = [];
    $equity = [];
    $assetTotal = 0;
    $liabTotal  = 0;
    $equityTotal = 0;
    $incomeToDate = 0;
    $expenseToDate = 0;

    foreach ($b['rows'] as $r) {
        $signed = $r['direction'] === 1 ? $r['ending'] : -$r['ending'];
        switch ($r['type']) {
            case 'asset':
                if ($r['ending'] !== 0) {
                    $assets[] = ['code' => $r['code'], 'name' => $r['name'], 'amount' => fmt_cents($signed)];
                    $assetTotal += $signed;
                }
                break;
            case 'liability':
                if ($r['ending'] !== 0) {
                    $liabs[] = ['code' => $r['code'], 'name' => $r['name'], 'amount' => fmt_cents(-$signed)];
                    $liabTotal += -$signed;
                }
                break;
            case 'equity':
                if ($r['ending'] !== 0) {
                    $equity[] = ['code' => $r['code'], 'name' => $r['name'], 'amount' => fmt_cents(-$signed)];
                    $equityTotal += -$signed;
                }
                break;
            case 'income':
                $incomeToDate += $r['ending'];
                break;
            case 'expense':
                $expenseToDate += $r['ending'];
                break;
        }
    }

    // 本年利润（收入 - 费用累计到所选期间）
    $profit = $incomeToDate - $expenseToDate;
    $equity[] = ['code' => '—', 'name' => '本年利润（未结转）', 'amount' => fmt_cents($profit)];
    $equityTotal += $profit;

    return [
        'period'       => $period,
        'assets'       => $assets,
        'liabilities'  => $liabs,
        'equity'       => $equity,
        'profit'       => fmt_cents($profit),
        'asset_total'  => fmt_cents($assetTotal),
        'liab_total'   => fmt_cents($liabTotal),
        'equity_total' => fmt_cents($equityTotal),
        'liab_equity_total' => fmt_cents($liabTotal + $equityTotal),
        'diff'         => fmt_cents($assetTotal - $liabTotal - $equityTotal),
        'balanced'     => ($assetTotal - $liabTotal - $equityTotal) === 0,
    ];
}

/** 利润表 */
function report_profit(string $period): array
{
    $b = balances($period);
    $incomes = [];
    $expenses = [];
    $incCur = $incYtd = 0;
    $expCur = $expYtd = 0;

    foreach ($b['rows'] as $r) {
        if ($r['type'] === 'income') {
            $cur = $r['direction'] === 2 ? $r['cur_credit'] - $r['cur_debit'] : $r['cur_debit'] - $r['cur_credit'];
            $ytd = $r['direction'] === 2 ? $r['ytd_credit'] - $r['ytd_debit'] : $r['ytd_debit'] - $r['ytd_credit'];
            if ($cur !== 0 || $ytd !== 0) {
                $incomes[] = ['code' => $r['code'], 'name' => $r['name'], 'cur' => fmt_cents($cur), 'ytd' => fmt_cents($ytd)];
                $incCur += $cur;
                $incYtd += $ytd;
            }
        } elseif ($r['type'] === 'expense') {
            $cur = $r['direction'] === 1 ? $r['cur_debit'] - $r['cur_credit'] : $r['cur_credit'] - $r['cur_debit'];
            $ytd = $r['direction'] === 1 ? $r['ytd_debit'] - $r['ytd_credit'] : $r['ytd_credit'] - $r['ytd_debit'];
            if ($cur !== 0 || $ytd !== 0) {
                $expenses[] = ['code' => $r['code'], 'name' => $r['name'], 'cur' => fmt_cents($cur), 'ytd' => fmt_cents($ytd)];
                $expCur += $cur;
                $expYtd += $ytd;
            }
        }
    }

    return [
        'period'      => $period,
        'incomes'     => $incomes,
        'expenses'    => $expenses,
        'income_cur'  => fmt_cents($incCur),
        'income_ytd'  => fmt_cents($incYtd),
        'expense_cur' => fmt_cents($expCur),
        'expense_ytd' => fmt_cents($expYtd),
        'profit_cur'  => fmt_cents($incCur - $expCur),
        'profit_ytd'  => fmt_cents($incYtd - $expYtd),
    ];
}

/** 新增会计期间（默认未结账）；已存在时返回现有状态，不重复建 */
function period_create(string $p): array
{
    $existing = period_status($p);
    if ($existing !== null) {
        return ['period' => $p, 'created' => false, 'status' => $existing];
    }
    $st = db()->prepare("INSERT IGNORE INTO ll_period (period, status) VALUES (?, 'open')");
    $st->execute([$p]);
    if ($st->rowCount() === 0) {
        return ['period' => $p, 'created' => false, 'status' => (string)(period_status($p) ?? 'open')];
    }
    return ['period' => $p, 'created' => true, 'status' => 'open'];
}

/** 结账 */
function period_close(string $period, string $operator): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT status FROM ll_period WHERE period = ? FOR UPDATE');
        $st->execute([$period]);
        $s = $st->fetchColumn();
        if ($s === false) {
            throw new RuntimeException('会计期间不存在');
        }
        if ($s === 'closed') {
            throw new RuntimeException('该期间已经结账');
        }

        $ds = $pdo->prepare("SELECT COUNT(*) FROM ll_voucher WHERE period = ? AND status = 'draft'");
        $ds->execute([$period]);
        $draft = (int)$ds->fetchColumn();
        if ($draft > 0) {
            throw new RuntimeException('本期间还有 ' . $draft . ' 张草稿凭证未记账，请先处理');
        }

        $pdo->prepare("UPDATE ll_period SET status='closed', closed_at=NOW() WHERE period=?")->execute([$period]);
        $next = period_next($period);
        $pdo->prepare("INSERT IGNORE INTO ll_period (period, status) VALUES (?, 'open')")->execute([$next]);
        $pdo->commit();
        return ['closed' => $period, 'next' => $next];
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail($e->getMessage());
    }
}

/* ================= 凭证电子附件（v1.6） ================= */

/** 附件根目录（站点下 uploads，按年月分目录） */
function attach_root(): string
{
    $dir = __DIR__ . '/../uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/** 允许的附件扩展名 */
function attach_ext_allow(): array
{
    return ['pdf', 'ofd', 'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip', 'rar', '7z'];
}

/** 某张凭证的附件列表 */
function attach_list(int $voucherId): array
{
    $st = db()->prepare('SELECT id, voucher_id, file_name, size_kb, mime, uploader, created_at
                           FROM ll_attach WHERE voucher_id = ? ORDER BY id');
    $st->execute([$voucherId]);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = [
            'id'         => (int)$r['id'],
            'voucher_id' => (int)$r['voucher_id'],
            'file_name'  => (string)$r['file_name'],
            'size_kb'    => (int)$r['size_kb'],
            'mime'       => (string)$r['mime'],
            'uploader'   => (string)$r['uploader'],
            'created_at' => (string)$r['created_at'],
            'ext'        => strtolower(pathinfo((string)$r['file_name'], PATHINFO_EXTENSION)),
        ];
    }
    return $rows;
}

/** 保存上传文件，返回附件 id。$file 为 $_FILES 单项 */
function attach_save(int $voucherId, array $file, string $user): int
{
    if ($voucherId <= 0) {
        throw new RuntimeException('请先保存凭证草稿，再上传附件');
    }
    $st = db()->prepare('SELECT status, period FROM ll_voucher WHERE id = ?');
    $st->execute([$voucherId]);
    $v = $st->fetch();
    if (!$v) {
        throw new RuntimeException('凭证不存在');
    }
    if ($v['status'] !== 'draft') {
        throw new RuntimeException('只有草稿凭证可以上传附件；已记账请先反记账');
    }
    if (!isset($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $map = [
            UPLOAD_ERR_INI_SIZE   => '文件超过服务器上传上限（php.ini upload_max_filesize）',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单上限',
            UPLOAD_ERR_PARTIAL    => '文件只上传了一部分，请重试',
            UPLOAD_ERR_NO_FILE    => '没有选择文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '服务器写入临时文件失败',
        ];
        $code = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        throw new RuntimeException($map[$code] ?? ('上传失败（错误码 ' . $code . '）'));
    }
    $size = (int)$file['size'];
    if ($size <= 0) {
        throw new RuntimeException('文件内容为空');
    }
    if ($size > 10 * 1024 * 1024) {
        throw new RuntimeException('单个附件不能超过 10MB');
    }
    $orig = trim((string)($file['name'] ?? ''));
    $orig = preg_replace('/[\\\\\/\x00-\x1F]/u', '_', $orig);
    if (mb_strlen($orig) > 120) {
        $orig = mb_substr($orig, 0, 120);
    }
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, attach_ext_allow(), true)) {
        throw new RuntimeException('不支持的文件类型 .' . $ext . '，允许 PDF/OFD/图片/Office/压缩包');
    }
    $sub = date('Ym');
    $dir = attach_root() . '/' . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('上传目录不可写，请给 uploads 目录写权限');
    }
    $store = $sub . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
    $target = attach_root() . '/' . $store;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        throw new RuntimeException('保存文件失败，请检查 uploads 目录权限');
    }
    $mime = 'application/octet-stream';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $m = $fi ? finfo_file($fi, $target) : false;
        if ($fi) finfo_close($fi);
        if ($m) $mime = (string)$m;
    }
    db()->prepare('INSERT INTO ll_attach (voucher_id, file_name, store_path, size_kb, mime, uploader, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$voucherId, $orig, $store, (int)ceil($size / 1024), $mime, $user, date('Y-m-d H:i:s')]);
    return (int)db()->lastInsertId();
}

/** 删除附件（返回被删记录，调用方先取文件名） */
function attach_find(int $id): ?array
{
    $st = db()->prepare('SELECT a.*, v.status FROM ll_attach a LEFT JOIN ll_voucher v ON v.id = a.voucher_id WHERE a.id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function attach_delete(int $id): void
{
    $r = attach_find($id);
    if (!$r) {
        throw new RuntimeException('附件不存在');
    }
    if ($r['status'] !== 'draft') {
        throw new RuntimeException('只有草稿凭证可以删除附件');
    }
    $path = attach_root() . '/' . $r['store_path'];
    if (is_file($path)) {
        @unlink($path);
    }
    db()->prepare('DELETE FROM ll_attach WHERE id = ?')->execute([$id]);
}

/** 附件真实磁盘路径（防目录穿越） */
function attach_real_path(array $row): ?string
{
    $root = realpath(attach_root());
    $path = realpath(attach_root() . '/' . $row['store_path']);
    if ($root === false || $path === false) {
        return null;
    }
    if (strpos($path, $root . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    return $path;
}

/* ================= 账号头像（v1.7） ================= */

function avatar_dir(): string
{
    $dir = attach_root() . '/avatar';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/** 清掉账号旧头像文件（只动 uploads/avatar 下的文件） */
function avatar_remove_old(int $uid): void
{
    $st = db()->prepare('SELECT avatar FROM ll_user WHERE id = ?');
    $st->execute([$uid]);
    $old = (string)$st->fetchColumn();
    if ($old === '' || strpos($old, 'avatar/') !== 0) {
        return;
    }
    $oldPath = realpath(attach_root() . '/' . $old);
    $root = realpath(avatar_dir());
    if ($oldPath && $root && strpos($oldPath, $root . DIRECTORY_SEPARATOR) === 0 && is_file($oldPath)) {
        @unlink($oldPath);
    }
}

/** 没有 GD 或 GD 解不开时，原图入库（前端按方形裁切显示） */
function avatar_store_original(int $uid, array $file, string $ext): string
{
    $dir = avatar_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('头像目录不可写：' . $dir . '，请给该目录写权限（Linux: chmod 775，属主为 PHP 运行用户）');
    }
    $rel = 'avatar/u' . $uid . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $target = attach_root() . '/' . $rel;
    if (!@move_uploaded_file($file['tmp_name'], $target) && !@copy($file['tmp_name'], $target)) {
        throw new RuntimeException('头像保存失败：无法写入 ' . $target . '，请检查 uploads/avatar 目录权限');
    }
    avatar_remove_old($uid);
    db()->prepare('UPDATE ll_user SET avatar = ? WHERE id = ?')->execute([$rel, $uid]);
    return $rel;
}

/**
 * 保存头像，返回相对 uploads 的路径。
 * 优先用 GD 裁成 160×160 JPG；服务器没装 GD 或 GD 读不了该格式（如 WebP）时，
 * 校验图片有效后原图入库，保证头像功能不因扩展缺失而不可用。
 */
function avatar_save(int $uid, array $file): string
{
    if (!isset($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('没有收到图片，请重新选择');
    }
    if ((int)$file['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException('头像图片不能超过 2MB（当前 ' . round((int)$file['size'] / 1024) . 'KB），请压缩后再传');
    }
    $info = @getimagesize($file['tmp_name']);
    if (!$info || empty($info['mime'])) {
        throw new RuntimeException('不是有效的图片文件，请选择 JPG / PNG / GIF / WebP');
    }
    $mime = strtolower((string)$info['mime']);
    $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!isset($map[$mime])) {
        throw new RuntimeException('头像仅支持 JPG / PNG / GIF / WebP，当前文件是 ' . $mime);
    }
    $ext = $map[$mime];

    if (function_exists('imagecreatetruecolor')) {
        switch ($mime) {
            case 'image/jpeg': $src = @imagecreatefromjpeg($file['tmp_name']); break;
            case 'image/png':  $src = @imagecreatefrompng($file['tmp_name']);  break;
            case 'image/gif':  $src = @imagecreatefromgif($file['tmp_name']);  break;
            default:           $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false;
        }
        if ($src) {
            $w = imagesx($src); $h = imagesy($src);
            $side = min($w, $h);
            $sx = (int)(($w - $side) / 2); $sy = (int)(($h - $side) / 2);
            $dst = imagecreatetruecolor(160, 160);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, 160, 160, $white);
            imagecopyresampled($dst, $src, 0, 0, $sx, $sy, 160, 160, $side, $side);
            imagedestroy($src);

            $dir = avatar_dir();
            if (!is_dir($dir) || !is_writable($dir)) {
                imagedestroy($dst);
                throw new RuntimeException('头像目录不可写：' . $dir . '，请给该目录写权限（Linux: chmod 775，属主为 PHP 运行用户）');
            }
            $rel = 'avatar/u' . $uid . '_' . bin2hex(random_bytes(6)) . '.jpg';
            $target = attach_root() . '/' . $rel;
            if (!imagejpeg($dst, $target, 88)) {
                imagedestroy($dst);
                throw new RuntimeException('头像保存失败：无法写入 ' . $target . '，请检查 uploads/avatar 目录权限');
            }
            imagedestroy($dst);
            avatar_remove_old($uid);
            db()->prepare('UPDATE ll_user SET avatar = ? WHERE id = ?')->execute([$rel, $uid]);
            return $rel;
        }
    }

    // 无 GD / GD 读不了（如 WebP）：原图入库，不阻断头像功能
    return avatar_store_original($uid, $file, $ext);
}
