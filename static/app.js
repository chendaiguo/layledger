/* ============================================================
 * LayLedger（莱账）前端逻辑
 * 依赖：layui（layer 弹层）+ layui 自带 jQuery
 * ============================================================ */
layui.use(['layer'], function () {
  var jq = layui.$;
  var layer = layui.layer;

  var API = 'api.php';

  var S = {
    user: null,
    role: '',
    readonly: false,
    periods: [],
    period: '',
    accounts: [],
    accMap: {},
    tab: '',
    tabs: [],
    locked: false,
    lockSeconds: 600,
    tabMax: 8,
    branding: null,
    perms: [],
    acts: [],
    approval: { enabled: false, finance_uid: 0, leader_uid: 0, threshold: '5000.00' },
    hist: ['home'],
    histIdx: 0,
    dash: null,
    dashPage: 1,
    dashPages: 1,
    dashTotal: 0,
    v: { id: 0, status: 'draft', canEdit: true, approval: 'none', approver: '',
         approvalRoute: '', approvalSteps: [], approvalStep: null,
         canApprove: false, canWithdraw: false, canSubmit: false, canUnapprove: false, mine: false },
    accountPage: 1,
    accountLimit: 20,
    openingPage: 1,
    openingLimit: 20,
    openingTotals: { debit: 0, credit: 0 },
    openingBase: {},
    vPage: 1,
    vLimit: 20,
    userPage: 1,
    userLimit: 20,
    detailPage: 1,
    detailLimit: 20,
    periodPage: 1,
    periodLimit: 20,
    logPage: 1,
    logLimit: 20,
    backupPage: 1,
    backupLimit: 20,
    restoring: false,
    pageSizes: { account: 20, opening: 20, voucher: 20, detail: 20, period: 20, log: 20, backup: 20 },
    approvalTodos: []
  };

  var STATUS_TEXT = { draft: '草稿', posted: '已记账', void: '已作废' };
  var APPROVAL_TEXT = { none: '未提交', pending: '审批中', approved: '已通过', rejected: '已驳回' };
  var APPROVAL_STEP_TEXT = {
    waiting: '待流转', pending: '待审批', approved: '已通过',
    rejected: '已驳回', skipped: '已跳过', cancelled: '已取消'
  };
  var TYPE_TEXT = { asset: '资产', liability: '负债', equity: '所有者权益', income: '收入', expense: '费用' };

  /* ---------------- 基础工具 ---------------- */
  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (m) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
    });
  }
  function n(v) {
    var x = parseFloat(String(v === null || v === undefined ? '' : v).replace(/[,，\s￥¥]/g, ''));
    return isFinite(x) ? x : 0;
  }
  function money(x) { return (Math.round(n(x) * 100) / 100).toFixed(2); }
  function $(q) { return document.querySelector(q); }

  /**
   * 统一分页组件：工作台、凭证查询、明细账、操作日志、数据库备份共用同一套样式。
   * 页码少时全部列出；页码多时显示「首页 … 当前附近 … 末页」，并给页码很多的分页加「跳至 __ 页」。
   */
  function pagerHtml(page, pages, total, unit, pageSize) {
    page = Math.max(1, parseInt(page, 10) || 1);
    pages = Math.max(1, parseInt(pages, 10) || 1);
    total = Math.max(0, parseInt(total, 10) || 0);
    pageSize = Math.max(1, parseInt(pageSize, 10) || 20);
    if (total <= 0) return '';
    if (page > pages) page = pages;
    var from = (page - 1) * pageSize + 1;
    var to = Math.min(total, page * pageSize);

    var seq = [];
    if (pages <= 7) {
      for (var a = 1; a <= pages; a++) seq.push(a);
    } else {
      var start = Math.max(2, page - 2);
      var end = Math.min(pages - 1, page + 2);
      if (page <= 4) { start = 2; end = 5; }
      if (page >= pages - 3) { start = pages - 4; end = pages - 1; }
      seq.push(1);
      if (start > 2) seq.push('gap');
      for (var b = start; b <= end; b++) seq.push(b);
      if (end < pages - 1) seq.push('gap');
      seq.push(pages);
    }

    var btns = '<button class="ll-pg" data-pg="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>上一页</button>';
    seq.forEach(function (p) {
      if (p === 'gap') {
        btns += '<span class="ll-pg-gap">…</span>';
      } else {
        btns += '<button class="ll-pg' + (p === page ? ' active' : '') + '" data-pg="' + p + '">' + p + '</button>';
      }
    });
    btns += '<button class="ll-pg" data-pg="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>下一页</button>';
    if (pages > 10) {
      btns += '<span class="ll-pg-jump">跳至<input class="ll-pg-input" data-pg-input type="number" min="1" max="' + pages + '" inputmode="numeric" placeholder="页码">页' +
        '<button class="ll-pg" data-pg-go>跳转</button></span>';
    }
    return '<div class="ll-pager-info">共 ' + total + ' ' + esc(unit) + '，第 ' + from + '～' + to + ' ' + esc(unit) + ' · 第 ' + page + ' / ' + pages + ' 页</div>' +
      '<div class="ll-pager-btns">' + btns + '</div>';
  }

  /**
   * 可排序表头（v3.2.4）：同一套写法给凭证查询、数据库备份用。
   * state 形如 {key:'voucher_no', order:'desc'}，默认按 state.default 初始化。
   */
  function sortHead(state, key, label, width, cls, center) {
    var active = state.key === key;
    var arrow = active ? (state.order === 'asc' ? '▲' : '▼') : '⇅';
    var style = width ? ' style="width:' + width + '"' : '';
    return '<th class="ll-th-sort' + (center ? ' center' : '') + (cls ? ' ' + cls : '') + '"' + style +
      ' data-sort="' + key + '" title="点击按「' + label + '」排序（再点一次切换正序/倒序）">' +
      esc(label) + '<i class="ll-sort-arrow' + (active ? ' on' : '') + '">' + arrow + '</i></th>';
  }

  function bindSortHeads(box, state, onChange) {
    if (!box) return;
    box.querySelectorAll('th[data-sort]').forEach(function (th) {
      th.addEventListener('click', function () {
        var key = th.getAttribute('data-sort');
        if (state.key === key) {
          state.order = state.order === 'asc' ? 'desc' : 'asc';
        } else {
          state.key = key;
          // 新点一列默认先看「最新的/大的」，再点一次翻成升序
          state.order = 'desc';
        }
        onChange();
      });
    });
  }

  function bindPager(box, pages, onChange) {
    if (!box) return;
    box.querySelectorAll('button[data-pg]').forEach(function (b) {
      b.addEventListener('click', function () {
        if (b.disabled) return;
        var p = parseInt(b.getAttribute('data-pg'), 10);
        if (!isFinite(p) || p < 1 || p > pages) return;
        onChange(p);
      });
    });
    var jump = box.querySelector('[data-pg-go]');
    var jumpInput = box.querySelector('[data-pg-input]');
    if (jump && jumpInput) {
      var doJump = function () {
        var p = parseInt(jumpInput.value, 10);
        if (!isFinite(p) || p < 1 || p > pages) {
          if (window.layer) layer.msg('请输入 1 ～ ' + pages + ' 之间的页码', { icon: 2 });
          return;
        }
        onChange(p);
      };
      jump.addEventListener('click', doJump);
      jumpInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') doJump();
      });
    }
  }


  /**
   * 统一的原因输入弹窗。
   * 不使用 layer.prompt：layui 2.13 的 prompt 在部分弹层/主题组合下输入框会被遮挡或无法聚焦，
   * 作废、驳回都改成显式 textarea，保证原因一定可填。
   */
  function askReason(title, placeholder, onOk) {
    var idx = layer.open({
      type: 1,
      title: title,
      area: ['460px', 'auto'],
      shadeClose: false,
      content: '<div class="ll-reason-wrap">' +
        '<textarea id="llReasonInput" class="layui-textarea" maxlength="255" placeholder="' + esc(placeholder) + '"></textarea>' +
        '<div class="ll-reason-tip">必填，最多 255 个字符；会写入凭证记录和操作日志。</div>' +
        '</div>',
      btn: ['确定', '取消'],
      success: function () {
        setTimeout(function () {
          var el = $('#llReasonInput');
          if (el) el.focus();
        }, 50);
      },
      yes: function (index) {
        var el = $('#llReasonInput');
        var val = el ? el.value.trim() : '';
        if (!val) {
          layer.msg('原因不能为空', { icon: 2 });
          if (el) el.focus();
          return;
        }
        layer.close(index);
        onOk(val);
      }
    });
    return idx;
  }
  function canMenu(k) {
    if (!S.perms || !S.perms.length) return true;
    return S.perms.indexOf(k) !== -1;
  }
  function canAct(a) {
    return !!(S.acts && S.acts.indexOf(a) !== -1);
  }
  function pad2(x) { return String(x).padStart(2, '0'); }

  function api(act, data, onOk, onErr, timeout) {
    return jq.ajax({
      url: API + '?act=' + act,
      type: 'POST',
      data: JSON.stringify(data || {}),
      contentType: 'application/json; charset=utf-8',
      dataType: 'json',
      timeout: timeout || 30000
    }).done(function (r) {
      if (r && r.code === 0) {
        if (onOk) onOk(r.data, r);
      } else if (r && r.code === 401) {
        showLogin();
      } else if (r && r.code === 423) {
        showLock();
      } else if (onErr) {
        onErr((r && r.msg) || '操作失败');
      } else {
        layer.msg((r && r.msg) || '操作失败', { icon: 2, time: 3000 });
      }
    }).fail(function (x, textStatus) {
      var msg = '请求失败（HTTP ' + x.status + '）';
      if (textStatus === 'timeout') msg = '请求超时（30 秒），请检查网络或刷新页面后重试';
      else if (x.status === 0) msg = '无法连接服务器，请检查 Apache / PHP 是否已启动';
      else if (x.responseText) msg += '：' + String(x.responseText).slice(0, 120);
      if (onErr) onErr(msg); else layer.msg(msg, { icon: 2, time: 5000 });
    });
  }

  /* ---------------- 登录 ---------------- */
  function showLogin() {
    $('#ll-app').style.display = 'none';
    $('#ll-login').style.display = 'flex';
    initLoginForm();
  }
  function showApp() {
    $('#ll-login').style.display = 'none';
    $('#ll-app').style.display = 'flex';
  }

  var REMEMBER_USER = 'll_remember_user';
  var REMEMBER_ON   = 'll_remember_on';
  var LOGIN_CAPTCHA = $('#ll-login').getAttribute('data-captcha') !== '0';

  function applyLoginCaptcha(enabled) {
    LOGIN_CAPTCHA = !!enabled;
    var row = $('#loginCaptchaRow');
    if (row) row.style.display = LOGIN_CAPTCHA ? '' : 'none';
    var input = $('#loginCaptcha');
    if (input) input.value = '';
    var img = $('#loginCaptchaImg');
    if (LOGIN_CAPTCHA) {
      if (img) {
        img.style.display = '';
        refreshCaptcha();
      }
    } else if (img) {
      img.removeAttribute('src');
    }
  }

  function refreshCaptcha() {
    if (!LOGIN_CAPTCHA) return;
    var img = $('#loginCaptchaImg');
    if (img) img.src = 'api.php?act=captcha&t=' + Date.now();
    var input = $('#loginCaptcha');
    if (input) input.value = '';
  }

  function initLoginForm() {
    var saved = localStorage.getItem(REMEMBER_USER) || '';
    var on = localStorage.getItem(REMEMBER_ON);
    $('#loginRemember').checked = (on === null) ? true : (on === '1');
    if (saved && $('#loginRemember').checked) $('#loginUser').value = saved;
    $('#loginPass').value = '';
    applyLoginCaptcha(LOGIN_CAPTCHA);
  }

  function doLogin() {
    var u = $('#loginUser').value.trim();
    var p = $('#loginPass').value;
    var c = ($('#loginCaptcha').value || '').trim();
    if (!u || !p) { layer.msg('请输入账号和密码', { icon: 2 }); return; }
    if (LOGIN_CAPTCHA && !c) { layer.msg('请输入图形验证码', { icon: 2 }); $('#loginCaptcha').focus(); return; }
    api('login', { username: u, password: p, captcha: LOGIN_CAPTCHA ? c : '' }, function () {
      // 只记住账号，密码从不落盘
      if ($('#loginRemember').checked) localStorage.setItem(REMEMBER_USER, u);
      else localStorage.removeItem(REMEMBER_USER);
      localStorage.setItem(REMEMBER_ON, $('#loginRemember').checked ? '1' : '0');
      $('#loginPass').value = '';
      $('#loginCaptcha').value = '';
      boot();
    }, function (msg) {
      layer.msg(msg || '登录失败', { icon: 2, time: 3000 });
      refreshCaptcha();
      if (LOGIN_CAPTCHA) $('#loginCaptcha').focus();
    });
  }

  $('#loginBtn').addEventListener('click', doLogin);
  $('#loginCaptchaImg').addEventListener('click', refreshCaptcha);
  $('#loginPass').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    if (LOGIN_CAPTCHA) $('#loginCaptcha').focus();
    else doLogin();
  });
  $('#loginCaptcha').addEventListener('keydown', function (e) { if (e.key === 'Enter') doLogin(); });
  $('#loginUser').addEventListener('keydown', function (e) { if (e.key === 'Enter') $('#loginPass').focus(); });
  $('#loginRemember').addEventListener('change', function () {
    if (!this.checked) localStorage.removeItem(REMEMBER_USER);
  });

  /* ---------------- 密码生成（满足强度要求：≥8 位 + 大小写/数字/符号三类） ---------------- */
  function genPassword(len) {
    len = len || 12;
    var U = 'ABCDEFGHJKLMNPQRSTUVWXYZ', L = 'abcdefghijkmnpqrstuvwxyz', D = '23456789', SY = '!@#$%^&*-_=+';
    var all = U + L + D + SY;
    function pick(str) {
      var buf = new Uint32Array(1);
      if (window.crypto && window.crypto.getRandomValues) {
        window.crypto.getRandomValues(buf);
        return str[buf[0] % str.length];
      }
      return str[Math.floor(Math.random() * str.length)];
    }
    var arr = [pick(U), pick(L), pick(D), pick(SY)];
    while (arr.length < len) arr.push(pick(all));
    for (var i = arr.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1));
      var t = arr[i]; arr[i] = arr[j]; arr[j] = t;
    }
    return arr.join('').slice(0, len);
  }

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () { layer.msg('已复制到剪贴板', { icon: 1 }); });
      return;
    }
    var ta = document.createElement('textarea');
    ta.value = text; document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); layer.msg('已复制到剪贴板', { icon: 1 }); } catch (e) { layer.msg('复制失败，请手动选中复制', { icon: 2 }); }
    document.body.removeChild(ta);
  }

  function fillGenPassword(targetId) {
    var el = document.getElementById(targetId);
    if (!el) return;
    var pwd = genPassword(12);
    el.value = pwd;
    el.focus();
    var idx = layer.open({
      type: 1,
      title: '已生成 12 位强密码',
      area: ['420px', 'auto'],
      content: '<div class="ll-gen-box"><div class="ll-gen-pwd" id="genPwdText">' + esc(pwd) + '</div>'
        + '<p>已自动填入密码框；请复制后妥善保存，关闭后不再显示。</p></div>',
      btn: ['复制', '关闭'],
      yes: function (i) { copyText(pwd); layer.close(i); }
    });
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-genpwd]');
    if (!btn) return;
    e.preventDefault();
    fillGenPassword(btn.getAttribute('data-genpwd'));
  });

  /* ---------------- 头像 ---------------- */
  function avatarHtml(url, name, cls) {
    var letter = String(name || 'U').slice(0, 1).toUpperCase();
    var klass = 'll-avatar' + (cls ? ' ' + cls : '');
    if (url) {
      return '<span class="' + klass + '"><img src="' + esc(url) + '" alt="' + esc(letter) + '"></span>';
    }
    return '<span class="' + klass + '">' + esc(letter) + '</span>';
  }

  function renderTopAvatar(u) {
    var el = $('#topAvatar');
    if (!el) return;
    var name = (u && (u.real_name || u.username)) || 'U';
    el.innerHTML = (u && u.avatar) ? '<img src="' + esc(u.avatar) + '" alt="">' : esc(String(name).slice(0, 1).toUpperCase());
  }

  function uploadAvatar(uid, file, cb) {
    if (!file) { if (cb) cb(); return; }
    var fd = new FormData();
    fd.append('user_id', uid);
    fd.append('file', file);
    var loading = layer.load(1, { shade: 0.1 });
    fetch('api.php?act=user.avatar', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        layer.close(loading);
        if (res.code === 0) {
          if (S.user && Number(uid) === Number(S.user.id)) {
            S.user.avatar = res.data.avatar;
            renderTopAvatar(S.user);
          }
          layer.msg('头像已更新', { icon: 1 });
          if (cb) cb(true, '');
        } else {
          layer.msg(res.msg || '头像上传失败', { icon: 2, time: 4000 });
          if (cb) cb(false, res.msg || '头像上传失败');
        }
      })
      .catch(function () {
        layer.close(loading);
        layer.msg('头像上传失败：网络错误', { icon: 2, time: 4000 });
        if (cb) cb(false, '网络错误');
      });
  }

  /* ---------------- 凭证号规则（系统设置） ---------------- */
  function rulePreview() {
    var el = $('#setNoRule');
    if (!el) return;
    var rule = el.value || '{SEQ}';
    var d = new Date();
    var y = String(d.getFullYear());
    var mo = pad2(d.getMonth() + 1);
    var day = pad2(d.getDate());
    var code = '1002';
    var len = 0;
    var m = rule.match(/\{SEQ(?::(\d+))?\}/);
    var tpl = rule;
    if (m) {
      len = m[1] ? parseInt(m[1], 10) : 0;
      tpl = rule.slice(0, m.index);
    }
    tpl = tpl.replace(/\{YYYY\}/g, y)
             .replace(/\{YY\}/g, y.slice(2))
             .replace(/\{MM\}/g, mo)
             .replace(/\{DD\}/g, day)
             .replace(/\{CODE(?::(\d+))?\}/g, function (_, n) {
               return n ? code.slice(0, parseInt(n, 10)) : code;
             });
    var seq = '1';
    if (len > 0) {
      while (seq.length < len) seq = '0' + seq;
    }
    $('#noRulePreview').textContent = (tpl + seq) || '1';
  }

  function bindNoRuleUI() {
    var input = $('#setNoRule');
    if (!input) return;
    input.addEventListener('input', rulePreview);
    document.querySelectorAll('.ll-token').forEach(function (b) {
      b.addEventListener('click', function () {
        var tk = b.getAttribute('data-token');
        var pos = input.selectionStart === null ? input.value.length : input.selectionStart;
        input.value = input.value.slice(0, pos) + tk + input.value.slice(input.selectionEnd || pos);
        input.focus();
        input.selectionStart = input.selectionEnd = pos + tk.length;
        rulePreview();
      });
    });
    document.querySelectorAll('[data-rule]').forEach(function (a) {
      a.addEventListener('click', function () {
        input.value = a.getAttribute('data-rule');
        rulePreview();
      });
    });
    rulePreview();
  }

  /* ---------------- 账号与权限 ---------------- */
  var MENU_OPTS = [
    { k: 'home', t: '首页' }, { k: 'dashboard', t: '工作台' },
    { k: 'accounts', t: '会计科目' }, { k: 'opening', t: '期初余额' },
    { k: 'voucher', t: '凭证录入' }, { k: 'vouchers', t: '凭证查询' },
    { k: 'detail', t: '明细账' }, { k: 'trial', t: '科目余额表' },
    { k: 'balance', t: '资产负债表' }, { k: 'profit', t: '利润表' },
    { k: 'period', t: '期末处理' }, { k: 'password', t: '修改密码' },
    { k: 'setting', t: '系统设置' },
    { k: 'users', t: '账号权限' }, { k: 'roles', t: '角色管理' },
    { k: 'logs', t: '操作日志' },
    { k: 'backup', t: '数据库备份' }
  ];
  var ACT_OPTS = [
    { k: 'account.manage', t: '维护科目' }, { k: 'opening.edit', t: '编辑期初' },
    { k: 'voucher.edit', t: '录入/保存凭证' }, { k: 'voucher.post', t: '记账' },
    { k: 'voucher.unpost', t: '反记账' }, { k: 'voucher.void', t: '作废凭证' },
    { k: 'voucher.delete', t: '删除草稿' }, { k: 'period.close', t: '期末结账' },
    { k: 'period.reopen', t: '反结账' }, { k: 'setting.save', t: '保存系统设置' },
    { k: 'user.manage', t: '管理账号与权限' }, { k: 'log.view', t: '查看操作日志' }
  ];
  var ROLE_TEXT = { admin: '管理员', accountant: '会计', viewer: '只读' };

  function roleMenus(role) {
    if (role === 'viewer') return ['home', 'dashboard', 'password', 'vouchers', 'detail', 'trial', 'balance', 'profit'];
    if (role === 'accountant') return MENU_OPTS.map(function (m) { return m.k; }).filter(function (k) { return k !== 'setting' && k !== 'users' && k !== 'roles' && k !== 'logs' && k !== 'backup'; });
    return MENU_OPTS.map(function (m) { return m.k; });
  }
  function roleActs(role) {
    if (role === 'viewer') return [];
    if (role === 'accountant') return ACT_OPTS.map(function (a) { return a.k; }).filter(function (k) {
      return ['period.reopen', 'setting.save', 'user.manage', 'log.view'].indexOf(k) === -1;
    });
    return ACT_OPTS.map(function (a) { return a.k; });
  }

  // 账号列表排序状态（v3.2.5）：默认不指定列，按最新添加的账号在最前（id 倒序）
  S.userSort = { key: '', order: 'desc' };

  function loadUsers(page) {
    if (page) S.userPage = page;
    api('users.list', {
      page: S.userPage || 1,
      limit: S.userLimit || 20,
      sort: S.userSort.key || 'id',
      order: S.userSort.order
    }, function (rows, res) {
      S.userPage = (res && res.page) || 1;
      var pages = (res && res.pages) || 1;
      var total = (res && res.total) || rows.length;
      var html = '<table class="ll-table"><thead><tr>' +
        sortHead(S.userSort, 'username', '账号', '130px') +
        sortHead(S.userSort, 'real_name', '姓名', '110px') +
        sortHead(S.userSort, 'role', '角色', '90px', null, true) +
        '<th>权限</th>' +
        sortHead(S.userSort, 'status', '状态', '80px', null, true) +
        sortHead(S.userSort, 'last_login', '最后登录', '150px') +
        '<th style="width:180px" class="center">操作</th></tr></thead><tbody>';
      rows.forEach(function (r) {
        var permText = (r.custom ? '<span class="ll-badge posted">账号自定义</span> ' : '<span class="ll-badge draft">' + (r.role_name ? '角色「' + esc(r.role_name) + '」' : '角色默认') + '</span> ') +
          '菜单 ' + (r.menus || []).length + '/' + MENU_OPTS.length +
          ' · 操作 ' + (r.acts || []).length + '/' + ACT_OPTS.length;
        html += '<tr>' +
          '<td><div class="ll-user-cell">' + avatarHtml(r.avatar, r.real_name || r.username, 'll-avatar-sm') + '<b>' + esc(r.username) + '</b>' + (r.is_me ? ' <span class="ll-badge void">当前</span>' : '') + '</div></td>' +
          '<td>' + esc(r.real_name) + '</td>' +
          '<td class="center">' + (r.role_name
            ? '<b>' + esc(r.role_name) + '</b><div class="ll-muted" style="font-size:12px">' + (ROLE_TEXT[r.role] || esc(r.role)) + '</div>'
            : (ROLE_TEXT[r.role] || esc(r.role))) + '</td>' +
          '<td class="ll-perm-cell">' + permText + '</td>' +
          '<td class="center">' + (r.status === 1 ? '<span class="ll-badge posted">启用</span>' : '<span class="ll-badge void">停用</span>') + '</td>' +
          '<td>' + (r.last_login ? esc(r.last_login) : '<span class="ll-muted">从未登录</span>') + '</td>' +
          '<td class="center">' +
            '<a class="ll-link" data-edit="' + r.id + '">编辑</a>　' +
            '<a class="ll-link" data-pwd="' + r.id + '">重置密码</a>　' +
            (r.is_me ? '<span class="ll-muted">删除</span>' : '<a class="ll-link ll-danger" data-del="' + r.id + '">删除</a>') +
          '</td></tr>';
      });
      html += '</tbody></table>';
      $('#userTable').innerHTML = html;

      var upager = $('#userPager');
      if (upager) {
        upager.innerHTML = pagerHtml(S.userPage, pages, total, '个账号', S.userLimit || 20);
        bindPager(upager, pages, function (p) { loadUsers(p); });
      }
      bindSortHeads($('#userTable'), S.userSort, function () { loadUsers(1); });

      $('#userTable').querySelectorAll('[data-edit]').forEach(function (a) {
        a.addEventListener('click', function () {
          var id = Number(a.getAttribute('data-edit'));
          var row = rows.filter(function (x) { return x.id === id; })[0];
          openUserDlg(row);
        });
      });
      $('#userTable').querySelectorAll('[data-pwd]').forEach(function (a) {
        a.addEventListener('click', function () {
          var id = Number(a.getAttribute('data-pwd'));
          var html = '<div class="ll-reset-pwd">' +
            '<div class="ll-rule-hint" style="margin-bottom:8px">新密码至少 8 位，需包含大写字母、小写字母、数字、符号中的至少三类。</div>' +
            '<div class="ll-reset-row"><input id="resetPwdInput" type="password" class="layui-input" placeholder="输入或生成新密码">' +
            '<button type="button" class="layui-btn layui-btn-primary layui-btn-sm" data-genpwd="resetPwdInput"><i class="layui-icon layui-icon-vercode"></i> 生成</button></div></div>';
          layer.open({
            type: 1, title: '重置密码', area: ['440px', 'auto'], content: html,
            btn: ['确定', '取消'],
            success: function () { setTimeout(function () { $('#resetPwdInput').focus(); }, 80); },
            yes: function (idx) {
              var val = $('#resetPwdInput').value;
              if (!val) { layer.msg('请输入新密码', { icon: 2 }); return; }
              api('users.resetpwd', { id: id, password: val }, function () {
                layer.close(idx);
                layer.msg('密码已重置', { icon: 1 });
              });
            }
          });
        });
      });
      $('#userTable').querySelectorAll('[data-del]').forEach(function (a) {
        a.addEventListener('click', function () {
          var id = Number(a.getAttribute('data-del'));
          layer.confirm('删除后该账号立即失效，确定删除？', { icon: 3, title: '删除账号' }, function (idx) {
            api('users.delete', { id: id }, function () {
              layer.close(idx);
              layer.msg('已删除', { icon: 1 });
              loadUsers();
            });
          });
        });
      });
    });
  }

  // 角色定义列表（内置三角色 + 自定义角色）；接口拿不到时退回内置三角色
  function fetchRoles(cb) {
    if (S.roles && S.roles.length) { cb(S.roles); return; }
    api('roles.list', {}, function (d) {
      var list = (d && d.rows) || d || [];
      S.roles = list.map(function (r) {
        return {
          id: r.id, name: r.name, kind: r.kind, base: r.base, status: r.status,
          menus: r.perms, acts: r.acts, eff_menus: r.menus, eff_acts: r.acts_eff
        };
      });
      cb(S.roles);
    }, function () {
      S.roles = [
        { id: 1, name: '管理员', kind: 'builtin', base: 'admin', status: 1 },
        { id: 2, name: '会计', kind: 'builtin', base: 'accountant', status: 1 },
        { id: 3, name: '只读', kind: 'builtin', base: 'viewer', status: 1 }
      ];
      cb(S.roles);
    });
  }

  function roleDefPerms(r) {
    if (!r) return { menus: roleMenus('viewer'), acts: [] };
    if (r.kind === 'custom') {
      if (r.menus === null && r.acts === null) return { menus: roleMenus(r.base), acts: roleActs(r.base) };
      return { menus: r.menus || [], acts: r.acts || [] };
    }
    return { menus: roleMenus(r.base), acts: roleActs(r.base) };
  }

  /* ---------------- 角色管理（v3.2.3，列表排序 v3.2.5） ---------------- */
  var BASE_TEXT = { admin: '管理员', accountant: '会计', viewer: '只读' };
  // 默认不指定列，沿用「排序值 sort、id」的自定义顺序；点表头才切换
  S.roleSort = { key: '', order: 'asc' };

  function loadRoles() {
    if (!canMenu('roles')) return;
    api('roles.list', { sort: S.roleSort.key, order: S.roleSort.order }, function (d) {
      var rows = (d && d.rows) || [];
      S.roles = rows.map(function (r) {
        return {
          id: r.id, name: r.name, kind: r.kind, base: r.base, status: r.status,
          menus: r.perms, acts: r.acts, eff_menus: r.menus, eff_acts: r.acts_eff
        };
      });
      var html = '<table class="ll-table"><thead><tr>' +
        sortHead(S.roleSort, 'name', '角色名称', '170px') +
        sortHead(S.roleSort, 'kind', '类型', '100px', null, true) +
        sortHead(S.roleSort, 'base', '基础角色', '130px', null, true) +
        '<th>权限范围</th>' +
        sortHead(S.roleSort, 'users', '账号数', '70px', null, true) +
        sortHead(S.roleSort, 'status', '状态', '80px', null, true) +
        '<th style="width:170px" class="center">操作</th></tr></thead><tbody>';
      if (!rows.length) {
        html += '<tr><td colspan="7" class="center ll-muted" style="padding:30px">还没有角色</td></tr>';
      }
      (rows || []).forEach(function (r) {
        var permText = '菜单 ' + (r.menus || []).length + '/' + MENU_OPTS.length +
          ' · 操作 ' + (r.acts_eff || []).length + '/' + ACT_OPTS.length +
          (r.perms === null && r.acts === null ? ' <span class="ll-badge draft">按基础角色默认</span>' : ' <span class="ll-badge posted">自定义</span>');
        html += '<tr>' +
          '<td><b>' + esc(r.name) + '</b>' + (r.remark ? '<div class="ll-muted" style="font-size:12px">' + esc(r.remark) + '</div>' : '') + '</td>' +
          '<td class="center">' + (r.kind === 'builtin' ? '<span class="ll-badge posted">内置</span>' : '<span class="ll-badge draft">自定义</span>') + '</td>' +
          '<td class="center">' + (BASE_TEXT[r.base] || esc(r.base)) + '</td>' +
          '<td class="ll-perm-cell">' + permText + '</td>' +
          '<td class="center">' + r.users + '</td>' +
          '<td class="center">' + (r.status === 1 ? '<span class="ll-badge posted">启用</span>' : '<span class="ll-badge void">停用</span>') + '</td>' +
          '<td class="center">' +
            (r.kind === 'builtin'
              ? '<span class="ll-muted">内置角色不可改名</span>'
              : '<a class="ll-link" data-redit="' + r.id + '">编辑</a>　<a class="ll-link" data-rcopy="' + r.id + '">复制</a>　' +
                (r.users > 0 ? '<span class="ll-muted" title="还有账号在用，不能删除">删除</span>' : '<a class="ll-link ll-danger" data-rdel="' + r.id + '">删除</a>')) +
          '</td></tr>';
      });
      html += '</tbody></table>';
      $('#roleTable').innerHTML = html;
      bindSortHeads($('#roleTable'), S.roleSort, function () { loadRoles(); });

      $('#roleTable').querySelectorAll('[data-redit]').forEach(function (a) {
        a.addEventListener('click', function () {
          var id = Number(a.getAttribute('data-redit'));
          openRoleDlg(rows.filter(function (x) { return x.id === id; })[0]);
        });
      });
      $('#roleTable').querySelectorAll('[data-rcopy]').forEach(function (a) {
        a.addEventListener('click', function () {
          var id = Number(a.getAttribute('data-rcopy'));
          var src = rows.filter(function (x) { return x.id === id; })[0];
          var dup = {
            id: 0,
            name: src.name + '（副本）',
            base: src.base,
            kind: 'custom',
            perms: src.menus || [],
            acts: src.acts_eff || [],
            remark: src.remark,
            status: src.status,
            users: 0
          };
          openRoleDlg(dup, true);
        });
      });
      $('#roleTable').querySelectorAll('[data-rdel]').forEach(function (a) {
        a.addEventListener('click', function () {
          var id = Number(a.getAttribute('data-rdel'));
          var src = rows.filter(function (x) { return x.id === id; })[0];
          layer.confirm('确定删除角色「' + esc(src.name) + '」？删除后不可恢复。', { icon: 3, title: '删除角色' }, function (idx) {
            api('roles.delete', { id: id }, function () {
              layer.close(idx);
              layer.msg('角色已删除', { icon: 1 });
              loadRoles();
            });
          });
        });
      });
    });
  }

  function openRoleDlg(row, isCopy) {
    var isNew = !row || !row.id;
    var base = row ? row.base : 'accountant';
    var menus = row && row.perms !== null && row.perms !== undefined ? (row.perms || []) : roleMenus(base);
    var acts = row && row.acts !== null && row.acts !== undefined ? (row.acts || []) : roleActs(base);
    if (isCopy) { menus = row.perms || []; acts = row.acts || []; }

    var menuHtml = MENU_OPTS.map(function (m) {
      return '<label class="ll-check"><input type="checkbox" data-menu="' + m.k + '"' +
        (menus.indexOf(m.k) !== -1 ? ' checked' : '') + '><i></i>' + esc(m.t) + '</label>';
    }).join('');
    var actHtml = ACT_OPTS.map(function (a) {
      return '<label class="ll-check"><input type="checkbox" data-act="' + a.k + '"' +
        (acts.indexOf(a.k) !== -1 ? ' checked' : '') + '><i></i>' + esc(a.t) + '</label>';
    }).join('');

    var html = '<div class="ll-dlg ll-role-dlg">' +
      '<div class="ll-form-row"><label>角色名称</label><input id="rName" class="layui-input ll-w240" value="' + esc(row ? row.name : '') + '">' +
        '<span class="ll-rule-hint">必填，最多 50 个字，不能与已有角色重名' +
        (row && row.kind === 'builtin' ? '（内置角色名称不可改）' : '') + '</span></div>' +
      '<div class="ll-form-row"><label>基础角色</label><select id="rBase" class="layui-input ll-w160">' +
        ['admin', 'accountant', 'viewer'].map(function (b) {
          return '<option value="' + b + '"' + (b === base ? ' selected' : '') + '>' + BASE_TEXT[b] + '</option>';
        }).join('') + '</select>' +
        '<span class="ll-rule-hint">决定管理员特权：只有基础角色为「管理员」才能进系统设置、管理账号</span></div>' +
      '<div class="ll-form-row"><label>备注</label><input id="rRemark" class="layui-input ll-w320" value="' + esc(row ? (row.remark || '') : '') + '" placeholder="例如：出纳（只看凭证与日记账）"></div>' +
      '<div class="ll-form-row"><label>状态</label>' +
        '<label class="ll-check"><input type="checkbox" id="rStatus"' + (!row || row.status === 1 ? ' checked' : '') + '><i></i>启用</label>' +
        '<span class="ll-rule-hint">停用后不能再分配给账号，已在用的账号下次登录也不再生效</span></div>' +
      '<div class="ll-form-row"><label>权限</label><span class="ll-rule-hint">勾了菜单才能进该页，勾了操作才能执行对应动作；修改密码所有账号固定可用。</span></div>' +
      '<div class="ll-perm-box">' +
        '<div class="ll-perm-group"><div class="ll-perm-title">可访问菜单</div><div class="ll-checks" id="rMenus">' + menuHtml + '</div></div>' +
        '<div class="ll-perm-group"><div class="ll-perm-title">可执行操作</div><div class="ll-checks" id="rActs">' + actHtml + '</div></div>' +
        '<div class="ll-perm-tip" id="rPermTip"></div>' +
      '</div></div>';

    var idx = layer.open({
      type: 1,
      title: (isNew ? (isCopy ? '复制角色' : '新增角色') : '编辑角色 · ' + row.name),
      area: ['760px', '86%'],
      content: html,
      btn: ['保存', '取消'],
      success: function (layero) {
        var builtin = row && row.kind === 'builtin';
        if (builtin) { $('#rName').disabled = true; $('#rBase').disabled = true; }
        var sync = function () {
          var b = $('#rBase').value;
          document.querySelectorAll('#rMenus input').forEach(function (c) {
            var k = c.getAttribute('data-menu');
            if (k === 'password') { c.checked = true; c.disabled = true; return; }
            if (b !== 'admin' && (k === 'setting' || k === 'backup' || k === 'users' || k === 'roles')) { c.checked = false; c.disabled = true; return; }
            c.disabled = builtin;
          });
          document.querySelectorAll('#rActs input').forEach(function (c) {
            var k = c.getAttribute('data-act');
            if (b !== 'admin' && (k === 'setting.save' || k === 'user.manage')) { c.checked = false; c.disabled = true; return; }
            c.disabled = builtin;
          });
          var mc = document.querySelectorAll('#rMenus input:checked').length;
          var ac = document.querySelectorAll('#rActs input:checked').length;
          $('#rPermTip').textContent = builtin
            ? '内置角色权限固定，如需不同的权限组合请用「复制」另建一个自定义角色。'
            : '当前勾选：菜单 ' + mc + '/' + MENU_OPTS.length + '，操作 ' + ac + '/' + ACT_OPTS.length +
              '（基础角色 ' + BASE_TEXT[b] + '）';
        };
        $('#rBase').addEventListener('change', sync);
        document.querySelectorAll('#rMenus input, #rActs input').forEach(function (c) {
          c.addEventListener('change', sync);
        });
        sync();
      },
      yes: function (index) {
        var perms = [], actsArr = [];
        document.querySelectorAll('#rMenus input:checked').forEach(function (c) { perms.push(c.getAttribute('data-menu')); });
        document.querySelectorAll('#rActs input:checked').forEach(function (c) { actsArr.push(c.getAttribute('data-act')); });
        var payload = {
          id: isNew ? 0 : row.id,
          name: $('#rName').value.trim(),
          base: $('#rBase').value,
          perms: perms,
          acts: actsArr,
          remark: $('#rRemark').value.trim(),
          status: $('#rStatus').checked ? 1 : 0,
          sort: (row && row.sort) || 100
        };
        if (!payload.name) { layer.msg('请填写角色名称', { icon: 2 }); return; }
        api('roles.save', payload, function () {
          layer.close(index);
          layer.msg('角色已保存', { icon: 1 });
          S.roles = null;
          loadRoles();
        });
      }
    });
  }

  function openUserDlg(row) {
    fetchRoles(function (roles) { renderUserDlg(row, roles); });
  }

  function renderUserDlg(row, roles) {
    var isNew = !row;
    var curRoleId = isNew ? 2 : (row.role_id || 0);
    var roleRow = roles.filter(function (r) { return r.id === curRoleId; })[0];
    if (!roleRow) {
      // 老数据没有 role_id：按其基础角色找内置角色
      roleRow = roles.filter(function (r) { return r.kind === 'builtin' && r.base === (isNew ? 'accountant' : row.role); })[0] || roles[1] || roles[0];
      curRoleId = roleRow.id;
    }
    var role = roleRow ? roleRow.base : (isNew ? 'accountant' : row.role);
    var custom = isNew ? false : !!row.custom;
    var pickRole = function () {
      var sel = $('#uRole');
      var rid = Number(sel ? sel.value : curRoleId);
      var want = roles.filter(function (x) { return x.id === rid; })[0];
      if (want) return want;
      return roles.filter(function (x) { return x.id === curRoleId; })[0] || roles[0];
    };
    var defP = roleDefPerms(roleRow);
    var menus = isNew ? defP.menus : (row.menus || []);
    var acts = isNew ? defP.acts : (row.acts || []);

    var menuHtml = MENU_OPTS.map(function (m) {
      var on = menus.indexOf(m.k) !== -1;
      return '<label class="ll-check"><input type="checkbox" data-menu="' + m.k + '"' + (on ? ' checked' : '') + '><i></i>' + esc(m.t) + '</label>';
    }).join('');
    var actHtml = ACT_OPTS.map(function (a) {
      var on = acts.indexOf(a.k) !== -1;
      return '<label class="ll-check"><input type="checkbox" data-act="' + a.k + '"' + (on ? ' checked' : '') + '><i></i>' + esc(a.t) + '</label>';
    }).join('');

    var html = '<div class="ll-dlg ll-user-dlg">' +
      '<div class="ll-form-row"><label>账号</label><input id="uName" class="layui-input ll-w240" value="' + esc(isNew ? '' : row.username) + '"' + (isNew ? '' : '') + '>' +
        '<span class="ll-rule-hint">2～50 位字母/数字/下划线/点/@/短横线</span></div>' +
      '<div class="ll-form-row"><label>姓名</label><input id="uReal" class="layui-input ll-w240" value="' + esc(isNew ? '' : row.real_name) + '"></div>' +
      '<div class="ll-form-row"><label>头像</label>' +
        '<span id="uAvatarPrev">' + avatarHtml(isNew ? '' : row.avatar, isNew ? '?' : (row.real_name || row.username), 'll-avatar-lg') + '</span>' +
        '<input type="file" id="uAvatarFile" accept="image/*" style="display:none">' +
        '<button type="button" class="layui-btn layui-btn-primary layui-btn-sm" id="uAvatarPick"><i class="layui-icon layui-icon-picture"></i> 选择图片</button>' +
        '<span class="ll-rule-hint">JPG / PNG / WebP，≤2MB，自动裁成 160×160 方形</span></div>' +
      '<div class="ll-form-row"><label>角色</label><select id="uRole" class="layui-input ll-w180">' +
        roles.map(function (r) {
          var t = r.name + (r.status === 1 ? '' : '（已停用）') + ' · ' + (ROLE_TEXT[r.base] || r.base);
          return '<option value="' + r.id + '"' + (r.id === curRoleId ? ' selected' : '') + (r.status === 1 ? '' : ' disabled') + '>' + esc(t) + '</option>';
        }).join('') + '</select>' +
        '<a class="ll-link" id="uRoleMgr"><i class="layui-icon layui-icon-set"></i> 管理角色</a>' +
        '<label class="ll-check"><input type="checkbox" id="uStatus"' + (!row || row.status === 1 ? ' checked' : '') + '><i></i>启用</label></div>' +
      '<div class="ll-form-row"><label>' + (isNew ? '初始密码' : '重置密码') + '</label>' +
        '<input id="uPwd" type="password" class="layui-input ll-w240" placeholder="' + (isNew ? '至少 8 位，含大小写/数字/符号三类' : '留空则不修改') + '">' +
        '<button type="button" class="layui-btn layui-btn-primary layui-btn-sm" data-genpwd="uPwd"><i class="layui-icon layui-icon-vercode"></i> 生成强密码</button></div>' +
      '<div class="ll-form-row"><label>权限</label>' +
        '<label class="ll-check ll-custom"><input type="checkbox" id="uCustom"' + (custom ? ' checked' : '') + '><i></i>自定义权限（不勾选则跟随角色默认）</label></div>' +
      '<div class="ll-perm-box" id="uPermBox">' +
        '<div class="ll-perm-group"><div class="ll-perm-title">可访问菜单</div><div class="ll-checks" id="uMenus">' + menuHtml + '</div></div>' +
        '<div class="ll-perm-group"><div class="ll-perm-title">可执行操作</div><div class="ll-checks" id="uActs">' + actHtml + '</div></div>' +
        '<div class="ll-perm-tip" id="uPermTip"></div>' +
      '</div>' +
      '</div>';

    var idx = layer.open({
      type: 1,
      title: (isNew ? '新增账号' : '编辑账号 · ' + row.username),
      area: ['760px', '86%'],
      content: html,
      btn: ['保存', '取消'],
      success: function (layero) {
        var sync = function () {
          var customNow = $('#uCustom').checked;
          var rr = pickRole();
          var r = rr ? rr.base : 'accountant';
          var isAdmin = r === 'admin';
          if (!customNow) {
            var dp = roleDefPerms(rr);
            var mm = dp.menus, aa = dp.acts;
            document.querySelectorAll('#uMenus input').forEach(function (c) {
              c.checked = mm.indexOf(c.getAttribute('data-menu')) !== -1;
            });
            document.querySelectorAll('#uActs input').forEach(function (c) {
              c.checked = aa.indexOf(c.getAttribute('data-act')) !== -1;
            });
          }
          // 固定规则：修改密码所有账号必选；系统设置/保存设置只允许管理员
          document.querySelectorAll('#uMenus input').forEach(function (c) {
            var k = c.getAttribute('data-menu');
            if (k === 'password') { c.checked = true; c.disabled = true; return; }
            if (k === 'setting' && !isAdmin) { c.checked = false; c.disabled = true; return; }
            c.disabled = !customNow;
          });
          document.querySelectorAll('#uActs input').forEach(function (c) {
            var k = c.getAttribute('data-act');
            if (k === 'setting.save' && !isAdmin) { c.checked = false; c.disabled = true; return; }
            c.disabled = !customNow;
          });
          $('#uPermTip').textContent = customNow
            ? '按下面勾选生效：勾了菜单才能进该页，勾了操作才能执行对应动作。修改密码所有账号固定可用；系统设置只允许管理员。'
            : '当前按角色「' + (rr ? rr.name : '') + '」的权限生效，要改这套权限请到「角色管理」里编辑。修改密码所有账号固定可用；系统设置只允许管理员。';
        };
        $('#uRoleMgr').addEventListener('click', function () {
          layer.close(idx);
          openTab('roles');
        });
        $('#uCustom').addEventListener('change', sync);
        $('#uRole').addEventListener('change', sync);
        sync();
        $('#uAvatarPick').addEventListener('click', function () { $('#uAvatarFile').click(); });
        $('#uAvatarFile').addEventListener('change', function () {
          var f = this.files && this.files[0];
          if (!f) return;
          if (f.size > 2 * 1024 * 1024) { layer.msg('头像图片不能超过 2MB', { icon: 2 }); this.value = ''; return; }
          $('#uAvatarPrev').innerHTML = '<span class="ll-avatar ll-avatar-lg"><img src="' + URL.createObjectURL(f) + '" alt=""></span>';
        });
      },
      yes: function (index, layero) {
        var perms = null, actsArr = null;
        if ($('#uCustom').checked) {
          perms = [];
          document.querySelectorAll('#uMenus input:checked').forEach(function (c) { perms.push(c.getAttribute('data-menu')); });
          actsArr = [];
          document.querySelectorAll('#uActs input:checked').forEach(function (c) { actsArr.push(c.getAttribute('data-act')); });
        }
        var picked = pickRole();
        var payload = {
          id: isNew ? 0 : row.id,
          username: $('#uName').value.trim(),
          real_name: $('#uReal').value.trim(),
          role_id: picked ? picked.id : 0,
          role: picked ? picked.base : 'accountant',
          status: $('#uStatus').checked ? 1 : 0,
          password: $('#uPwd').value,
          perms: perms,
          acts: actsArr
        };
        api('users.save', payload, function (d) {
          var uid = Number((d && d.id) || payload.id || 0);
          var file = $('#uAvatarFile') && $('#uAvatarFile').files && $('#uAvatarFile').files[0];
          if (file && uid) {
            uploadAvatar(uid, file, function (ok, err) {
              layer.close(index);
              if (ok) {
                layer.msg('已保存，头像已更新', { icon: 1 });
              } else {
                layer.msg('账号资料已保存，但头像未更新：' + (err || '未知原因'), { icon: 2, time: 6000 });
              }
              loadUsers(1);
            });
          } else {
            layer.close(index);
            layer.msg('已保存', { icon: 1 });
            loadUsers(1);
          }
        });
      }
    });
  }

  /* ---------------- 操作日志（v1.8） ---------------- */
  var LOG_CAT_TEXT = { auth: '登录', voucher: '凭证', account: '科目', opening: '期初', period: '期末', setting: '设置', user: '账号', attach: '附件', backup: '备份' };
  var LOG_ACT_TEXT = {
    'login': '登录', 'login.fail': '登录失败', 'logout': '退出', 'unlock': '解锁',
    'voucher.create': '新增凭证', 'voucher.update': '修改凭证', 'voucher.post': '记账',
    'voucher.unpost': '反记账', 'voucher.void': '作废凭证', 'voucher.delete': '删除草稿',
    'voucher.approve': '审批通过', 'voucher.reject': '审批驳回', 'voucher.unapprove': '撤销审批流程',
    'voucher.submit': '提交审批', 'voucher.withdraw': '撤回审批',
    'account.create': '新增科目', 'account.update': '修改科目', 'account.delete': '删除科目',
    'opening.save': '保存期初', 'period.create': '新增会计期间', 'period.close': '期末结账', 'period.reopen': '反结账',
    'setting.save': '修改设置', 'user.create': '新增账号', 'user.update': '修改账号',
    'user.delete': '删除账号', 'user.avatar': '更换头像', 'users.resetpwd': '重置密码',
    'password.change': '修改密码', 'attach.upload': '上传附件', 'attach.delete': '删除附件',
    'backup.create': '手动备份', 'backup.download': '下载备份', 'backup.delete': '删除备份',
    'backup.config': '保存备份计划', 'backup.fail': '备份失败'
  };
  function logLabel(map, k) { return map[k] || k; }

  function fillLogUsers(users) {
    var sel = $('#logUser');
    if (!sel) return;
    var cur = sel.value;
    var html = '<option value="">全部账号</option>';
    (users || []).forEach(function (u) {
      html += '<option value="' + esc(u.username) + '">' + esc(u.username) + (u.real_name ? '（' + esc(u.real_name) + '）' : '') + '</option>';
    });
    sel.innerHTML = html;
    if (cur) sel.value = cur;
  }

  // 操作日志排序状态（v3.2.5）：默认按时间倒序，最新操作在最上
  S.logSort = { key: 'created_at', order: 'desc' };

  function loadLogs() {
    if (!canMenu('logs')) return;
    var payload = {
      page: S.logPage || 1,
      limit: S.logLimit || 20,
      user: $('#logUser').value,
      category: $('#logCat').value,
      from: $('#logFrom').value,
      to: $('#logTo').value,
      q: ($('#logQ').value || '').trim(),
      sort: S.logSort.key,
      order: S.logSort.order
    };
    api('log.list', payload, function (d) {
      S.logPage = d.page || 1;
      S.logLimit = d.limit || S.logLimit || 20;
      fillLogUsers(d.users);
      var rows = d.rows || [];
      var html = '<table class="ll-table"><thead><tr>' +
        sortHead(S.logSort, 'created_at', '时间', '150px') +
        sortHead(S.logSort, 'username', '账号', '120px') +
        sortHead(S.logSort, 'category', '类型', '70px', null, true) +
        sortHead(S.logSort, 'action', '操作', '100px') +
        sortHead(S.logSort, 'target', '对象', '190px') +
        sortHead(S.logSort, 'detail', '详情', '') +
        sortHead(S.logSort, 'ip', 'IP', '120px') +
        '</tr></thead><tbody>';
      if (!rows.length) {
        html += '<tr><td colspan="7" class="center ll-muted" style="padding:30px">没有符合条件的操作记录</td></tr>';
      }
      rows.forEach(function (r) {
        var bad = r.action === 'login.fail';
        html += '<tr>' +
          '<td class="ll-nowrap">' + esc(r.created_at) + '</td>' +
          '<td><span class="ll-log-user">' + esc(r.username || '—') + '</span>' +
            (r.real_name ? '<br><span class="ll-muted ll-fs12">' + esc(r.real_name) + '</span>' : '') + '</td>' +
          '<td class="center"><span class="ll-log-cat">' + esc(logLabel(LOG_CAT_TEXT, r.category)) + '</span></td>' +
          '<td' + (bad ? ' class="ll-log-bad"' : '') + '>' + esc(logLabel(LOG_ACT_TEXT, r.action)) + '</td>' +
          '<td class="ll-wrap">' + esc(r.target || '—') + '</td>' +
          '<td class="ll-wrap ll-log-detail" title="' + esc(r.detail || '') + '">' + esc(r.detail || '—') + '</td>' +
          '<td class="ll-nowrap ll-muted">' + esc(r.ip || '—') + '</td></tr>';
      });
      html += '</tbody></table>';
      $('#logTable').innerHTML = html;

      var pages = d.pages || 1;
      $('#logPager').innerHTML = pagerHtml(d.page, pages, d.total || 0, '条日志', S.logLimit);
      bindPager($('#logPager'), pages, function (p) {
        S.logPage = p;
        loadLogs();
      });
      bindSortHeads($('#logTable'), S.logSort, function () {
        S.logPage = 1;
        loadLogs();
      });
    });
  }

  /* ---------------- 数据库备份 ---------------- */
  function backupSizeText(bytes) {
    bytes = Number(bytes) || 0;
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / 1024 / 1024).toFixed(1) + ' MB';
  }

  /* ---------------- 数据库恢复进度 ---------------- */
  function openRestoreProgress(fname) {
    var width = Math.max(360, Math.min(560, (window.innerWidth || 800) - 36));
    var html = '<div class="ll-restore-dialog">' +
      '<div class="ll-restore-head"><i class="layui-icon layui-icon-loading layui-anim layui-anim-rotate layui-anim-loop"></i>' +
      '<span>正在恢复数据库</span></div>' +
      '<div class="ll-restore-file">备份文件：<b>' + esc(fname) + '</b></div>' +
      '<div class="ll-restore-track"><div class="ll-restore-fill" id="llRestoreFill"></div></div>' +
      '<div class="ll-restore-meta"><span id="llRestorePct">0%</span><span id="llRestoreStage">正在连接服务器…</span></div>' +
      '<div class="ll-restore-detail" id="llRestoreDetail">恢复完成前请不要关闭或刷新页面。</div>' +
      '<div class="ll-restore-elapsed" id="llRestoreElapsed">已用时 0 秒</div>' +
      '</div>';
    var idx = layer.open({
      type: 1,
      title: false,
      content: html,
      area: [width + 'px', 'auto'],
      shade: 0.55,
      shadeClose: false,
      closeBtn: 0,
      resize: false,
      move: false
    });
    var started = Date.now();
    var timer = setInterval(function () {
      var el = document.getElementById('llRestoreElapsed');
      if (el) el.textContent = '已用时 ' + Math.floor((Date.now() - started) / 1000) + ' 秒';
    }, 1000);
    var lastPct = 0;
    return {
      set: function (percent, stage, detail) {
        var p = Math.max(lastPct, Math.min(100, Number(percent) || 0));
        lastPct = p;
        var fill = document.getElementById('llRestoreFill');
        var pct = document.getElementById('llRestorePct');
        var stageEl = document.getElementById('llRestoreStage');
        var detailEl = document.getElementById('llRestoreDetail');
        if (fill) fill.style.width = p + '%';
        if (pct) pct.textContent = p + '%';
        if (stageEl && stage) stageEl.textContent = stage;
        if (detailEl && detail) detailEl.textContent = detail;
      },
      close: function () {
        clearInterval(timer);
        if (idx !== undefined && idx !== null) layer.close(idx);
      }
    };
  }

  function startBackupRestore(id, fname) {
    if (S.restoring) return;
    S.restoring = true;
    var dlg = openRestoreProgress(fname);
    var finished = false;
    var timeoutTimer = null;

    function finish() {
      if (finished) return false;
      finished = true;
      if (timeoutTimer) clearTimeout(timeoutTimer);
      dlg.close();
      S.restoring = false;
      return true;
    }

    function showError(msg) {
      if (!finish()) return;
      layer.alert('<div style="line-height:1.8">' + esc(msg || '恢复失败') +
        '<br><br>建议刷新页面后检查数据；恢复前数据已尽量保留在备份列表中。</div>',
        { icon: 2, title: '恢复失败', btn: ['刷新页面'], area: ['560px', 'auto'],
          end: function () { location.reload(); } },
        function (i) { layer.close(i); location.reload(); });
    }

    function showDone(d) {
      if (!finish()) return;
      d = d || {};
      layer.alert(
        '<div style="line-height:1.8">已从备份「<b>' + esc(d.filename || fname) + '</b>」恢复完成。<br>' +
        '共执行 ' + (Number(d.statements) || 0) + ' 条 SQL。<br>' +
        '恢复前数据已自动备份为：<br><code>' + esc(d.safety_filename || '') + '</code><br><br>' +
        '页面即将刷新，请检查科目、期初余额和凭证是否正常。</div>',
        { icon: 1, title: '恢复完成', btn: ['刷新页面'], area: ['560px', 'auto'],
          end: function () { location.reload(); } },
        function (i) { layer.close(i); location.reload(); }
      );
    }

    function handleJson(r) {
      if (!r) return showError('服务器没有返回有效结果');
      if (r.code === 0) return showDone(r.data);
      if (r.code === 401) {
        if (finish()) showLogin();
        return;
      }
      if (r.code === 423) {
        if (finish()) showLock();
        return;
      }
      showError(r.msg || '恢复失败');
    }

    function handleLine(line) {
      line = String(line || '').trim();
      if (!line || line.charAt(0) !== '{') return;
      var ev;
      try { ev = JSON.parse(line); } catch (e) { return; }
      if (!ev || finished) return;
      if (ev.type === 'progress') {
        var stageText = {
          verify: '正在校验备份',
          safety: '正在自动备份',
          restore: '正在准备恢复',
          sql: '正在恢复数据',
          rollback: '正在自动回滚',
          records: '正在整理记录',
          done: '恢复完成'
        };
        dlg.set(ev.percent, stageText[ev.stage] || '正在恢复', ev.detail);
      } else if (ev.type === 'result') {
        showDone(ev.data);
      } else if (ev.type === 'error') {
        showError(ev.msg || '恢复失败');
      }
    }

    // 老浏览器没有流式读取能力时，退回普通 JSON 请求；进度弹窗仍会一直显示。
    if (!window.fetch || !window.ReadableStream) {
      api('backup.restore', { id: id }, showDone, showError, 900000);
      return;
    }

    var controller = window.AbortController ? new AbortController() : null;
    timeoutTimer = setTimeout(function () {
      if (controller) {
        try { controller.abort(); } catch (e) {}
      }
      showError('恢复请求超时（15 分钟）。如果服务器仍在执行，请稍后刷新页面检查数据，不要重复恢复。');
    }, 900000);

    fetch(API + '?act=backup.restore_stream', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json; charset=utf-8' },
      body: JSON.stringify({ id: id }),
      signal: controller ? controller.signal : undefined
    }).then(function (resp) {
      var ct = String(resp.headers.get('Content-Type') || '').toLowerCase();
      if (ct.indexOf('application/x-ndjson') !== -1 && resp.body && resp.body.getReader) {
        var reader = resp.body.getReader();
        var decoder = new TextDecoder('utf-8');
        var buffer = '';
        var pump = function () {
          return reader.read().then(function (chunk) {
            if (finished) return;
            if (chunk.done) {
              if (buffer.trim()) handleLine(buffer);
              if (!finished) showError('恢复连接提前结束，未能收到完整结果。请刷新页面检查数据。');
              return;
            }
            buffer += decoder.decode(chunk.value, { stream: true });
            var pos;
            while ((pos = buffer.indexOf('\n')) >= 0) {
              var line = buffer.slice(0, pos);
              buffer = buffer.slice(pos + 1);
              handleLine(line);
              if (finished) return;
            }
            return pump();
          });
        };
        return pump();
      }
      return resp.text().then(function (text) {
        var r;
        try { r = JSON.parse(text); } catch (e) { throw new Error('服务器返回格式不正确'); }
        handleJson(r);
      });
    }).catch(function (err) {
      if (err && err.name === 'AbortError') {
        showError('恢复请求已中断。如果服务器仍在执行，请稍后刷新页面检查数据，不要重复恢复。');
      } else {
        showError((err && err.message) ? err.message : '无法连接服务器');
      }
    });
  }

  // 备份列表排序状态：默认备份时间倒序（最新在最上）
  S.backupSort = { key: 'time', order: 'desc' };

  function loadBackups(page) {
    if (page) S.backupPage = page;
    api('backup.list', {
      page: S.backupPage || 1,
      limit: S.backupLimit || 20,
      order: S.backupSort.order
    }, function (rows, res) {
      S.backupPage = res.page || 1;
      var pages = res.pages || 1;
      var schedule = res.schedule || {};
      $('#backupEnabled').checked = !!schedule.enabled;
      $('#backupTime').value = schedule.time || '02:00';
      $('#backupLastAuto').textContent = res.last_auto
        ? ('上次自动备份：' + res.last_auto)
        : '尚未执行自动备份';

      var html = '<table class="ll-table"><thead><tr>' +
        sortHead(S.backupSort, 'time', '备份时间', '150px', null, true) +
        '<th style="width:82px" class="center">类型</th>' +
        '<th>文件名</th><th style="width:90px" class="num">大小</th>' +
        '<th style="width:80px" class="center">状态</th>' +
        '<th style="width:90px" class="center">操作人</th>' +
        '<th style="width:165px" class="center">操作</th></tr></thead><tbody>';
      (rows || []).forEach(function (r) {
        var statusCls = r.status === 'success' ? 'backup-success' : 'backup-failed';
        var typeCls = r.type === 'auto' ? 'backup-auto' : (r.type === 'pre' ? 'backup-pre' : 'backup-manual');
        var tip = r.error ? ' title="' + esc(r.error) + '"' : '';
        var ops = '';
        if (r.status === 'success' && r.exists) {
          ops += '<a class="ll-link" data-dl="' + r.id + '">下载</a>' +
            '<a class="ll-link warn" data-restore="' + r.id + '">恢复</a>';
        } else if (r.status === 'success' && !r.exists) {
          ops += '<span class="ll-sub">文件丢失</span>';
        }
        ops += '<a class="ll-link danger" data-del="' + r.id + '">删除</a>';
        html += '<tr>' +
          '<td class="center ll-nowrap">' + esc(r.created_at) + '</td>' +
          '<td class="center"><span class="ll-badge ' + typeCls + '">' + esc(r.type_text) + '</span></td>' +
          '<td class="ll-wrap">' + esc(r.filename || '—') + '</td>' +
          '<td class="num">' + esc(r.status === 'success' ? backupSizeText(r.size) : '—') + '</td>' +
          '<td class="center"' + tip + '><span class="ll-badge ' + statusCls + '">' + esc(r.status_text) + '</span></td>' +
          '<td class="center">' + esc(r.creator || '系统') + '</td>' +
          '<td class="center">' + ops + '</td></tr>';
      });
      if (!rows || !rows.length) {
        html += '<tr><td colspan="7" class="ll-empty">还没有备份记录，点右上角「立即备份」生成第一份</td></tr>';
      }
      html += '</tbody></table>';
      $('#backupTable').innerHTML = html;
      bindSortHeads($('#backupTable'), S.backupSort, function () { loadBackups(1); });
      $('#backupPager').innerHTML = pagerHtml(S.backupPage, pages, res.total || 0, '个备份', S.backupLimit);
      bindPager($('#backupPager'), pages, function (p) { loadBackups(p); });

      $('#backupTable').querySelectorAll('[data-dl]').forEach(function (el) {
        el.addEventListener('click', function () {
          window.location.href = 'api.php?act=backup.download&id=' + encodeURIComponent(el.getAttribute('data-dl'));
        });
      });
      $('#backupTable').querySelectorAll('[data-restore]').forEach(function (el) {
        el.addEventListener('click', function () {
          var id = Number(el.getAttribute('data-restore'));
          var row = (rows || []).filter(function (x) { return Number(x.id) === id; })[0] || {};
          var fname = row.filename || ('#' + id);
          layer.confirm(
            '<div style="line-height:1.8">恢复会用备份「<b>' + esc(fname) + '</b>」覆盖当前数据库中的全部数据（账号、科目、期初、凭证、设置等）。<br><br>' +
            '<b style="color:#d97706">执行前系统会先自动备份当前数据；恢复过程中请不要关闭页面。</b><br>确定继续恢复吗？</div>',
            { icon: 0, title: '恢复数据库', btn: ['确认恢复', '取消'], area: ['520px', 'auto'] },
            function (idx) {
              layer.close(idx);
              startBackupRestore(id, fname);
            }
          );
        });
      });
      $('#backupTable').querySelectorAll('[data-del]').forEach(function (el) {
        el.addEventListener('click', function () {
          var id = Number(el.getAttribute('data-del'));
          layer.confirm('删除这条备份记录和对应 SQL 文件？删除后不可恢复。', { icon: 0, title: '删除备份' }, function (idx) {
            layer.close(idx);
            api('backup.delete', { id: id }, function () {
              layer.msg('已删除', { icon: 1 });
              loadBackups(S.backupPage);
            });
          });
        });
      });
    }, function (msg) {
      layer.msg('加载备份列表失败：' + msg, { icon: 2, time: 5000 });
    });
  }

  $('#btnBackupNow').addEventListener('click', function () {
    var btn = this;
    if (btn.disabled) return;
    btn.disabled = true;
    var load = layer.load(1, { shade: .15 });
    api('backup.create', {}, function (b) {
      layer.close(load);
      btn.disabled = false;
      layer.msg('备份完成：' + b.filename + '（' + b.size_text + '）', { icon: 1, time: 4500 });
      S.backupPage = 1;
      loadBackups(1);
    }, function (msg) {
      layer.close(load);
      btn.disabled = false;
      layer.msg(msg, { icon: 2, time: 6000 });
      loadBackups(1);
    }, 300000);
  });

  $('#btnBackupSave').addEventListener('click', function () {
    var time = $('#backupTime').value;
    if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(time)) {
      layer.msg('备份时间格式应为 HH:MM，例如 02:30', { icon: 2 });
      return;
    }
    api('backup.config', { enabled: $('#backupEnabled').checked ? 1 : 0, time: time }, function (d) {
      layer.msg('备份计划已保存', { icon: 1 });
      $('#backupEnabled').checked = !!d.enabled;
      $('#backupTime').value = d.time || '02:00';
    });
  });

  $('#btnAddUser').addEventListener('click', function () { openUserDlg(null); });
  $('#btnAddRole').addEventListener('click', function () { openRoleDlg(null); });
  $('#btnAddPeriod').addEventListener('click', function () { openPeriodDlg(); });

  /* ---------------- 启动 ---------------- */
  function boot() {
    api('me', {}, function (d) {
      S.user = d.user;
      loadTheme(d.theme || '');
      S.role = d.user.role;
      S.readonly = !!d.readonly;
      S.perms = d.perms || [];
      S.acts = d.acts || [];
      S.approval = d.approval || S.approval;
      S.pageSizes = d.page_sizes || S.pageSizes;
      S.tabMax = Math.max(3, Math.min(20, parseInt(d.tab_max, 10) || 8));
      S.accountLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.account, 10) || 20));
      S.openingLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.opening, 10) || 20));
      S.vLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.voucher, 10) || 20));
      S.detailLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.detail, 10) || 20));
      S.periodLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.period, 10) || 20));
      S.logLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.log, 10) || 20));
      S.backupLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.backup, 10) || 20));
      S.userLimit = Math.max(5, Math.min(100, parseInt(S.pageSizes.user, 10) || 20));
      S.periods = d.periods || [];
      S.period = d.current_period || (S.periods[0] ? S.periods[0].period : '');

      var uname = d.user.real_name || d.user.username;
      $('#topUser').textContent = uname;
      renderTopAvatar(d.user);
      $('#popUser').textContent = uname + '（' + d.user.username + '）';
      $('#popRole').textContent = '权限：' + roleText(d.user.role);

      applyLoginCaptcha(d.login_captcha !== 0);
      applyBranding(d);
      S.lockSeconds = (parseInt(d.lock_minutes, 10) || 10) * 60;
      startIdle();
      tickHome();
      setInterval(tickHome, 1000);

      buildMenu();
      fillAllPeriodSelects();
      showApp();

      if (d.locked) {
        showLock();
      } else {
        openTab(canMenu('home') ? 'home' : (S.perms[0] || 'dashboard'));
        refreshNotice();
        loadAccountsIntoState(function () {
          if (S.tab === 'voucher' && $('#entryBody').children.length === 0) newVoucher();
        });
      }
    }, function (msg) {
      showLogin();
      if (msg && msg.indexOf('登录') === -1) layer.msg(msg, { icon: 2 });
    });
  }

  function roleText(r) {
    return { admin: '管理员', accountant: '会计', viewer: '只读' }[r] || r;
  }

  /* ---------------- 顶栏按钮 ---------------- */
  function doLogout() {
    layer.confirm('确定退出登录？', { icon: 3, title: '提示' }, function (idx) {
      layer.close(idx);
      api('logout', {}, function () { location.reload(); });
    });
  }

  function showAbout() {
    layer.open({
      type: 1,
      title: '关于 LayLedger',
      area: ['420px', '260px'],
      shadeClose: true,
      content: '<div style="padding:20px 22px;line-height:1.9;font-size:13px;color:#5a616b">' +
        '<div style="font-size:18px;font-weight:700;color:#24272e;margin-bottom:6px">LayLedger 莱账 <span style="font-size:12px;font-weight:400;color:#8a9099">v3.2.6</span></div>' +
        '<div>纯 PHP + MySQL + layui 的复式记账系统，零框架、零 Composer 依赖。</div>' +
        '<div>记账凭证 · 科目余额表 · 明细账 · 资产负债表 · 利润表 · 月结</div>' +
        '<div style="margin-top:10px;color:#8a9099">Copyright © 2026 · All rights reserved.</div>' +
        '</div>'
    });
  }

  function refreshNotice(cb) {
    api('dashboard', { period: S.period }, function (d) {
      var st = d.voucher_stat || {};
      var dot = $('#noticeDot');
      if (dot) dot.style.display = ((st.draft || 0) > 0 || (d.approval_mine || 0) > 0) ? 'block' : 'none';
      S.notice = d;
      if (cb) cb(d);
    });
  }

  function showNotice() {
    refreshNotice(renderNotice);
  }

  function renderNotice(d) {
    var st = d.voucher_stat || {};
    var rows = [];
    if ((st.draft || 0) > 0) {
      rows.push({ t: '有 ' + st.draft + ' 张草稿凭证待记账', s: '草稿不占凭证号，记账后才按规则生成号', go: 'vouchers', btn: '去处理', bad: true });
    }
    if ((d.approval_mine || 0) > 0) {
      rows.push({ t: '有 ' + d.approval_mine + ' 张凭证待你审批', s: '当前节点轮到你了，可在凭证查询里审核或驳回', go: 'vouchers', btn: '去审批', bad: true, filter: 'mine' });
    } else if ((d.approval_pending || 0) > 0) {
      rows.push({ t: '有 ' + d.approval_pending + ' 张凭证审批中', s: '按「财务审核 → 单位领导终审」顺序流转，轮到你时会在这里提醒', go: 'vouchers', btn: '查看审批', bad: true, filter: 'pending' });
    }
    if (d.period_status === 'closed') {
      rows.push({ t: '本期已结账', s: '如需调整请先反结账（需要「反结账」操作权限）', go: 'period', btn: '查看期间', bad: true });
    }
    rows.push({ t: '当前会计期间 ' + d.period, s: '已记账 ' + (st.posted || 0) + ' 张 · 草稿 ' + (st.draft || 0) + ' 张 · 作废 ' + (st.void || 0) + ' 张', go: 'dashboard', btn: '工作台' });
    if (!rows.length) {
      rows.push({ t: '本期没有待处理事项', s: '可以做下一张凭证了', go: 'voucher', btn: '去录入' });
    }
    var html = '<div class="ll-notice">' + rows.map(function (r, i) {
      return '<div class="ll-notice-item' + (r.bad ? ' bad' : '') + '">' +
        '<div class="ll-notice-body"><b>' + esc(r.t) + '</b><span>' + esc(r.s) + '</span></div>' +
        '<a class="ll-link" data-nogo="' + r.go + '" data-filter="' + esc(r.filter || '') + '" data-idx="' + i + '">' + esc(r.btn) + '</a>' +
        '</div>';
    }).join('') + '</div>';
    var idx = layer.open({
      type: 1, title: '本期提醒', area: ['460px', 'auto'], content: html,
      success: function () {
        document.querySelectorAll('[data-nogo]').forEach(function (a) {
          a.addEventListener('click', function () {
            var k = a.getAttribute('data-nogo');
            var filter = a.getAttribute('data-filter') || '';
            layer.close(idx);
            openTab(k);
            if (k === 'vouchers' && filter) {
              $('#qPeriod').value = 'all';
              $('#qApproval').value = filter;
              S.vPage = 1;
              loadVoucherList();
            }
          });
        });
      }
    });
  }

  function refreshCurrent() {
    if (loaders[S.tab]) loaders[S.tab]();
    layer.msg('已刷新', { icon: 1, time: 700 });
  }

  function isNarrow() { return window.matchMedia('(max-width: 1024px)').matches; }
  $('#btnToggleSide').addEventListener('click', function () {
    var app = $('#ll-app');
    if (isNarrow()) {
      app.classList.toggle('side-open');
      return;
    }
    app.classList.toggle('collapsed');
  });
  $('#sideMask').addEventListener('click', function () {
    $('#ll-app').classList.remove('side-open');
  });
  window.addEventListener('resize', function () {
    if (!isNarrow()) $('#ll-app').classList.remove('side-open');
  });
  $('#btnRefresh').addEventListener('click', refreshCurrent);
  $('#btnHome').addEventListener('click', function () { openTab('home'); });
  $('#btnBack').addEventListener('click', function () { goHist(-1); });
  $('#btnForward').addEventListener('click', function () { goHist(1); });
  $('#btnHelp').addEventListener('click', showAbout);
  $('#btnNotice').addEventListener('click', showNotice);

  $('#btnFullscreen').addEventListener('click', function () {
    var el = document.documentElement;
    var isFull = document.fullscreenElement || document.webkitFullscreenElement;
    if (!isFull) {
      (el.requestFullscreen || el.webkitRequestFullscreen || function () {}).call(el);
    } else {
      (document.exitFullscreen || document.webkitExitFullscreen || function () {}).call(document);
    }
  });

  var userMenu = $('#userMenu');
  userMenu.addEventListener('click', function (e) {
    if (e.target.closest('a[data-act]')) return;
    userMenu.classList.toggle('show');
  });
  userMenu.querySelectorAll('a[data-act]').forEach(function (a) {
    a.addEventListener('click', function () {
      userMenu.classList.remove('show');
      var act = a.getAttribute('data-act');
      if (act === 'logout') doLogout();
      else if (act === 'about') showAbout();
      else if (act === 'avatar') { $('#topAvatarFile').click(); }
      else if (act === 'password') { openTab('password'); }
    });
  });

  var topAvatarFile = $('#topAvatarFile');
  if (topAvatarFile) {
    topAvatarFile.addEventListener('change', function () {
      var f = this.files && this.files[0];
      this.value = '';
      if (!f) return;
      if (!/^image\//i.test(f.type || '')) {
        layer.msg('请选择 JPG / PNG / GIF / WebP 图片', { icon: 2, time: 4000 });
        return;
      }
      if (f.size > 2 * 1024 * 1024) {
        layer.msg('头像图片不能超过 2MB，请压缩后再传', { icon: 2, time: 4000 });
        return;
      }
      if (!S.user || !S.user.id) { layer.msg('登录状态已失效，请刷新页面后重试', { icon: 2 }); return; }
      uploadAvatar(S.user.id, f);
    });
  }

  var tabMore = $('#btnTabMore');
  tabMore.addEventListener('click', function (e) {
    // 点菜单项时不要触发父级的展开/收起，否则动作执行完菜单又被重新打开
    if (e.target.closest('.ll-tab-more-pop')) return;
    e.stopPropagation();
    tabMore.classList.toggle('show');
  });
  tabMore.querySelectorAll('a[data-act]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      tabMore.classList.remove('show');
      var act = a.getAttribute('data-act');
      if (act === 'refresh') refreshCurrent();
      else if (act === 'closeOther') { S.tabs = S.tab ? [S.tab] : []; renderTabs(); }
      else if (act === 'closeAll') { S.tabs = []; openTab('dashboard'); }
    });
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest('#userMenu')) userMenu.classList.remove('show');
    if (!e.target.closest('#btnTabMore')) tabMore.classList.remove('show');
  });

  /* ---------------- 品牌信息（标题前缀 / 页脚 / 备案号） ---------------- */
  function applyBranding(d) {
    var prefix = (d.title_prefix || '').trim() || 'LayLedger 莱账';
    document.title = prefix + ' · 复式记账系统';
    $('#topCompany').textContent = d.company_name || '';
    $('#footCopyright').textContent = (d.copyright_text || '').trim() || 'All rights reserved.';

    var icp = (d.icp_no || '').trim();
    var police = (d.police_no || '').trim();
    var icpEl = $('#footIcp');
    var polEl = $('#footPolice');
    var wrap = $('#footBeian');
    if (icp) {
      icpEl.textContent = icp;
      icpEl.href = 'https://beian.miit.gov.cn/';
      icpEl.title = '在工信部备案系统查询：' + icp;
      icpEl.style.display = 'inline';
    } else { icpEl.style.display = 'none'; }
    if (police) {
      var code = (police.match(/\d{8,}/) || [''])[0];
      polEl.textContent = police;
      polEl.href = 'https://beian.mps.gov.cn/#/query/webSearch' + (code ? '?code=' + code : '');
      polEl.title = '在公安部备案查询平台查看：' + police;
      polEl.style.display = 'inline';
    } else { polEl.style.display = 'none'; }
    wrap.style.display = (icp || police) ? 'flex' : 'none';

    /* 登录页页脚同步（v3.2.6）：退出登录后回到登录页不刷页面，这里保证备案号/公司名是最新的 */
    var lgWrap = $('#lgBeian'), lgIcp = $('#lgIcp'), lgPol = $('#lgPolice'), lgSep = $('#lgSep');
    if (lgWrap && lgIcp && lgPol) {
      if (icp) {
        lgIcp.textContent = icp;
        lgIcp.href = 'https://beian.miit.gov.cn/';
        lgIcp.title = '在工信部备案系统查询：' + icp;
        lgIcp.style.display = 'inline';
      } else { lgIcp.style.display = 'none'; }
      if (police) {
        var lgCode = (police.match(/\d{8,}/) || [''])[0];
        lgPol.textContent = police;
        lgPol.href = 'https://beian.mps.gov.cn/#/query/webSearch' + (lgCode ? '?code=' + lgCode : '');
        lgPol.title = '在公安部备案查询平台查看：' + police;
        lgPol.style.display = 'inline';
      } else { lgPol.style.display = 'none'; }
      if (lgSep) lgSep.style.display = (icp && police) ? 'inline' : 'none';
      lgWrap.style.display = (icp || police) ? 'flex' : 'none';
      if ($('#lgCompany')) $('#lgCompany').textContent = d.company_name || '示例有限公司';
      if ($('#lgCopyright')) $('#lgCopyright').textContent = (d.copyright_text || '').trim() || 'All rights reserved.';
    }

    S.branding = {
      title_prefix: prefix,
      company_name: d.company_name || '',
      copyright_text: d.copyright_text || '',
      icp_no: icp,
      police_no: police
    };
  }

  /* ---------------- 主题样式（按账号保存，互不影响） ---------------- */
  var THEME_KEY_PREFIX = 'll_theme_user_';
  var THEME_DEFAULT = { preset: 'blue-light', side: 'light', color: '#4d8bfd', footer: true, tabs: true, nav: 'default' };
  var THEME_PRESETS = [
    { id: 'blue-light', name: '亮蓝', side: 'light', color: '#4d8bfd' },
    { id: 'purple-light', name: '雅紫', side: 'light', color: '#7b6cf6' },
    { id: 'red-light', name: '朱红', side: 'light', color: '#ef4444' },
    { id: 'cyan-light', name: '青绿', side: 'light', color: '#16b8a4' },
    { id: 'blue-dark', name: '经典蓝', side: 'dark', color: '#4d8bfd' },
    { id: 'cyan-dark', name: '深色青', side: 'dark', color: '#20c4c4' },
    { id: 'green-dark', name: '墨绿', side: 'dark', color: '#38a169' },
    { id: 'orange-dark', name: '暖橙', side: 'dark', color: '#f0a020' }
  ];
  var theme = JSON.parse(JSON.stringify(THEME_DEFAULT));
  var themeSaveTimer = null;

  function shade(hex, percent) {
    var c = String(hex).replace('#', '');
    if (c.length === 3) c = c[0] + c[0] + c[1] + c[1] + c[2] + c[2];
    var r = parseInt(c.substr(0, 2), 16), g = parseInt(c.substr(2, 2), 16), b = parseInt(c.substr(4, 2), 16);
    var f = function (v) {
      v = Math.round(v * (100 + percent) / 100);
      return Math.max(0, Math.min(255, v));
    };
    return '#' + [f(r), f(g), f(b)].map(function (v) { return ('0' + v.toString(16)).slice(-2); }).join('');
  }

  function hexRgb(hex) {
    var c = String(hex).replace('#', '');
    if (c.length === 3) c = c[0] + c[0] + c[1] + c[1] + c[2] + c[2];
    return [parseInt(c.substr(0, 2), 16), parseInt(c.substr(2, 2), 16), parseInt(c.substr(4, 2), 16)];
  }
  // 把 color2 按 percent 混进 color1；percent=5 表示 5% 的 color2
  function mix(hex1, hex2, percent) {
    var a = hexRgb(hex1), b = hexRgb(hex2), p = Math.max(0, Math.min(100, percent)) / 100;
    return '#' + a.map(function (v, i) {
      var x = Math.round(v * (1 - p) + b[i] * p);
      return ('0' + Math.max(0, Math.min(255, x)).toString(16)).slice(-2);
    }).join('');
  }
  function rgba(hex, alpha) {
    var c = hexRgb(hex);
    return 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + alpha + ')';
  }

  function themeCacheKey() {
    return (S.user && S.user.id) ? (THEME_KEY_PREFIX + S.user.id) : '';
  }

  function normalizeTheme(t) {
    var d = JSON.parse(JSON.stringify(THEME_DEFAULT));
    if (t && typeof t === 'object') {
      d.preset = t.preset || THEME_DEFAULT.preset;
      d.side = t.side === 'dark' ? 'dark' : 'light';
      d.color = /^#[0-9a-fA-F]{6}$/.test(t.color || '') ? t.color : THEME_DEFAULT.color;
      d.footer = t.footer !== false;
      d.tabs = t.tabs !== false;
      d.nav = (t.nav === 'arrow' || t.nav === 'plus') ? t.nav : 'default';
    }
    return d;
  }

  function saveTheme() {
    var key = themeCacheKey();
    if (key) {
      try { localStorage.setItem(key, JSON.stringify(theme)); } catch (e) {}
    }
    if (!S.user || !S.user.id) return;
    clearTimeout(themeSaveTimer);
    themeSaveTimer = setTimeout(function () {
      api('theme.save', { theme: theme });
    }, 250);
  }

  function applyTheme() {
    var root = document.documentElement;
    var dark = theme.side === 'dark';
    var p = theme.color;
    root.style.setProperty('--ll-primary', p);
    root.style.setProperty('--ll-primary-dark', shade(p, -14));
    root.style.setProperty('--ll-primary-shadow', rgba(p, .35));

    // 整页背景：主题色做两团很淡的光，顶部再压一层冷色渐变
    root.style.setProperty('--ll-bg', dark ? mix('#2b3746', p, 5) : mix('#f4f6f9', p, 3));
    root.style.setProperty('--ll-bg-top', dark ? mix('#33404f', p, 6) : mix('#f9fbfe', p, 2));
    root.style.setProperty('--ll-bg-glow', rgba(p, dark ? .15 : .10));
    root.style.setProperty('--ll-bg-glow2', rgba(p, dark ? .06 : .045));

    // 顶部标题栏：浅色预设是带主题淡淡的白色，深色预设是柔和的石墨蓝
    root.style.setProperty('--ll-top-bg', dark ? '#3a4758' : '#ffffff');
    root.style.setProperty('--ll-top-bg2', dark ? '#303c4b' : mix('#ffffff', p, 5));
    root.style.setProperty('--ll-top-border', dark ? rgba(p, .32) : rgba(p, .16));
    root.style.setProperty('--ll-top-text', dark ? '#f0f4fa' : '#24272e');
    root.style.setProperty('--ll-top-muted', dark ? '#c8d2df' : '#6b7280');
    root.style.setProperty('--ll-top-hover', dark ? 'rgba(255,255,255,.10)' : rgba(p, .08));

    // 标签栏 / 页脚跟随顶栏，形成完整的一条“壳”
    root.style.setProperty('--ll-tabs-bg', dark ? '#354252' : 'rgba(255,255,255,.82)');
    root.style.setProperty('--ll-tabs-border', dark ? 'rgba(255,255,255,.10)' : rgba(p, .12));
    root.style.setProperty('--ll-tab-bg', dark ? '#414f61' : '#f3f6fb');
    root.style.setProperty('--ll-tab-text', dark ? '#c6d0dd' : '#5f6673');
    root.style.setProperty('--ll-tab-hover-bg', dark ? rgba(p, .22) : rgba(p, .08));
    root.style.setProperty('--ll-tab-active-bg', dark ? rgba(p, .32) : rgba(p, .13));
    root.style.setProperty('--ll-tab-active-text', dark ? mix('#ffffff', p, 30) : p);
    root.style.setProperty('--ll-tab-close', dark ? '#95a2b3' : '#c3c8d0');
    root.style.setProperty('--ll-tab-close-hover', dark ? 'rgba(255,255,255,.14)' : '#d8dfe9');
    root.style.setProperty('--ll-tabs-icon', dark ? '#a1aebe' : '#9aa1ab');
    root.style.setProperty('--ll-footer-bg', dark ? '#303c4b' : 'rgba(255,255,255,.86)');
    root.style.setProperty('--ll-footer-text', dark ? '#9caabb' : '#9aa1ab');

    root.style.setProperty('--ll-card-border', dark ? '#dbe5f2' : '#e8edf5');
    root.style.setProperty('--ll-card-head-tint', rgba(p, dark ? .06 : .035));
    root.style.setProperty('--ll-home-tint', dark ? mix('#ffffff', p, 4) : mix('#ffffff', p, 2));

    var app = $('#ll-app');
    if (!app) return;
    app.classList.toggle('ll-side-dark', dark);
    app.classList.toggle('ll-nofooter', !theme.footer);
    app.classList.toggle('ll-notabs', !theme.tabs);
    app.classList.toggle('ll-nav-arrow', theme.nav === 'arrow');
    app.classList.toggle('ll-nav-plus', theme.nav === 'plus');
    if (S.user) {
      buildMenu();
      highlightMenu(S.tab);
    }
  }

  function loadTheme(raw) {
    var t = null;
    if (raw) {
      try { t = (typeof raw === 'string') ? JSON.parse(raw) : raw; } catch (e) { t = null; }
    }
    if (!t) {
      var key = themeCacheKey();
      if (key) {
        try { t = JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { t = null; }
      }
    }
    theme = normalizeTheme(t);
    applyTheme();
  }

  function presetHtml(p) {
    var on = p.id === theme.preset ? ' on' : '';
    var dark = p.side === 'dark';
    var sideBg = dark ? '#232a34' : '#ffffff';
    var topBg = dark ? '#232a34' : '#ffffff';
    var mainBg = dark ? '#eaf0f7' : '#f7f9fd';
    return '<div class="ll-preset' + on + '" data-preset="' + p.id + '" title="' + esc(p.name) + '">' +
      '<div class="ll-preset-inner" style="background:' + mainBg + '">' +
        '<div class="ll-preset-side" style="background:' + sideBg + '"></div>' +
        '<div class="ll-preset-main">' +
          '<div class="ll-preset-top" style="background:' + topBg + ';border-bottom-color:' + p.color + '"></div>' +
          '<div class="ll-preset-line" style="background:' + p.color + ';width:52%"></div>' +
          '<div class="ll-preset-line"></div>' +
          '<div class="ll-preset-line w60"></div>' +
        '</div>' +
      '</div></div>';
  }

  function renderThemeUI() {
    var box = $('#themePresets');
    if (!box) return;
    box.innerHTML = THEME_PRESETS.map(presetHtml).join('');
    box.querySelectorAll('[data-preset]').forEach(function (el) {
      el.addEventListener('click', function () {
        var p = THEME_PRESETS.filter(function (x) { return x.id === el.getAttribute('data-preset'); })[0];
        if (!p) return;
        theme.preset = p.id;
        theme.side = p.side;
        theme.color = p.color;
        saveTheme();
        applyTheme();
        renderThemeUI();
      });
    });

    syncSwitch('#swFooter', theme.footer);
    syncSwitch('#swTabs', theme.tabs);
    document.querySelectorAll('input[name="navStyle"]').forEach(function (r) {
      r.checked = (r.value === theme.nav);
    });
  }

  function syncSwitch(sel, on) {
    var el = $(sel);
    if (!el) return;
    el.classList.toggle('on', !!on);
    el.setAttribute('data-on', on ? '1' : '0');
    var em = el.querySelector('em');
    if (em) em.textContent = on ? '开启' : '关闭';
  }

  function openTheme() {
    $('#themeDrawer').style.display = 'block';
    renderThemeUI();
  }
  function closeTheme() {
    $('#themeDrawer').style.display = 'none';
  }

  function initTheme() {
    loadTheme();

    $('#btnTheme').addEventListener('click', openTheme);
    $('#themeClose').addEventListener('click', closeTheme);
    $('#themeDone').addEventListener('click', closeTheme);
    $('#themeMask').addEventListener('click', closeTheme);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && $('#themeDrawer') && $('#themeDrawer').style.display === 'block') closeTheme();
    });

    $('#swFooter').addEventListener('click', function () {
      theme.footer = !theme.footer;
      saveTheme(); applyTheme(); syncSwitch('#swFooter', theme.footer);
    });
    $('#swTabs').addEventListener('click', function () {
      theme.tabs = !theme.tabs;
      saveTheme(); applyTheme(); syncSwitch('#swTabs', theme.tabs);
    });
    document.querySelectorAll('input[name="navStyle"]').forEach(function (r) {
      r.addEventListener('change', function () {
        theme.nav = r.value;
        saveTheme(); applyTheme();
      });
    });
    $('#themeReset').addEventListener('click', function () {
      theme = JSON.parse(JSON.stringify(THEME_DEFAULT));
      saveTheme(); applyTheme(); renderThemeUI();
      layer.msg('已恢复默认样式', { icon: 1, time: 900 });
    });
  }

  /* ---------------- 空闲锁屏 ---------------- */
  var IDLE_WARN = 30;          // 锁屏前 30 秒提示
  var lastActive = Date.now();
  var idleTimer = null;
  var idleTipEl = null;
  var lockClockTimer = null;

  function startIdle() {
    if (!idleTimer) {
      idleTimer = setInterval(idleTick, 1000);
    }
    lastActive = Date.now();
    ['mousemove', 'mousedown', 'keydown', 'wheel', 'touchstart'].forEach(function (ev) {
      document.addEventListener(ev, function () { lastActive = Date.now(); }, { passive: true });
    });
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) idleTick();
    });
  }

  function idleTick() {
    if (!S.user || S.locked) return;
    var total = S.lockSeconds || 0;
    if (total <= 0) return;
    var idle = Math.floor((Date.now() - lastActive) / 1000);
    var left = total - idle;
    if (left <= 0) {
      lockNow();
      return;
    }
    if (left <= IDLE_WARN) showIdleTip(left);
    else hideIdleTip();
  }

  function showIdleTip(left) {
    if (!idleTipEl) {
      idleTipEl = document.createElement('div');
      idleTipEl.className = 'll-idle-tip';
      idleTipEl.innerHTML = '<div>长时间没有操作，<b><span id="idleLeft">' + left + '</span> 秒后自动锁屏</b></div>' +
        '<div class="ll-idle-acts"><button class="primary" data-act="stay">继续使用</button>' +
        '<button data-act="lock">立即锁屏</button></div>';
      idleTipEl.addEventListener('click', function (e) {
        var act = e.target.getAttribute('data-act');
        if (act === 'stay') {
          lastActive = Date.now();
          hideIdleTip();
        } else if (act === 'lock') {
          lockNow(true);
        }
      });
      document.body.appendChild(idleTipEl);
    }
    var num = idleTipEl.querySelector('#idleLeft');
    if (num) num.textContent = left;
  }

  function hideIdleTip() {
    if (idleTipEl && idleTipEl.parentNode) idleTipEl.parentNode.removeChild(idleTipEl);
    idleTipEl = null;
  }

  function lockNow() {
    hideIdleTip();
    if (S.locked) return;
    api('lock', {}, function () { showLock(); }, function () { showLock(); });
    showLock();
  }

  function showLock() {
    if (!S.user) { showLogin(); return; }
    if (S.locked) {
      $('#ll-lock').style.display = 'flex';
      return;
    }
    S.locked = true;
    hideIdleTip();
    var el = $('#ll-lock');
    el.style.display = 'flex';
    var uname = S.user.real_name || S.user.username;
    $('#lockUser').textContent = uname;
    $('#lockRole').textContent = roleText(S.user.role) + ' · ' + S.user.username;
    $('#lockAvatar').textContent = String(uname || 'L').slice(0, 1).toUpperCase();
    var b = S.branding || {};
    $('#lockBrand').textContent = (b.title_prefix || 'LayLedger 莱账') + (b.company_name ? ' · ' + b.company_name : '');
    $('#lockPass').value = '';
    $('#lockTip').className = 'll-lock-tip';
    $('#lockTip').textContent = '锁屏期间数据不会提交，输入当前账号密码即可回到刚才的页面';
    tickLockClock();
    if (!lockClockTimer) lockClockTimer = setInterval(tickLockClock, 1000);
    setTimeout(function () { var p = $('#lockPass'); if (p) p.focus(); }, 80);
  }

  function tickLockClock() {
    var d = new Date();
    var hh = String(d.getHours()).padStart(2, '0');
    var mm = String(d.getMinutes()).padStart(2, '0');
    var clock = $('#lockClock');
    var ss = String(d.getSeconds()).padStart(2, '0');
    if (clock) clock.textContent = hh + ':' + mm + ':' + ss;
    var wk = ['星期日', '星期一', '星期二', '星期三', '星期四', '星期五', '星期六'][d.getDay()];
    var dateEl = $('#lockDate');
    if (dateEl) dateEl.textContent = (d.getMonth() + 1) + '月' + d.getDate() + '日，' + wk;
  }

  function lockTip(msg) {
    var tip = $('#lockTip');
    tip.textContent = msg;
    tip.className = 'll-lock-tip bad';
  }

  function doUnlock() {
    var pwd = $('#lockPass').value;
    if (!pwd) { lockTip('请输入登录密码'); $('#lockPass').focus(); return; }
    api('unlock', { password: pwd }, function () {
      S.locked = false;
      $('#ll-lock').style.display = 'none';
      if (lockClockTimer) { clearInterval(lockClockTimer); lockClockTimer = null; }
      lastActive = Date.now();
      if (!S.tab) {
        // 刷新页面时若正处锁屏，解锁后回到工作台
        openTab('dashboard');
      } else if (loaders[S.tab]) {
        loaders[S.tab]();
      }
      layer.msg('已解锁', { icon: 1, time: 900 });
    }, function (msg) {
      lockTip(msg || '密码不正确');
      $('#lockPass').value = '';
      $('#lockPass').focus();
    });
  }

  document.querySelectorAll('#p-home [data-go]').forEach(function (b) {
    b.addEventListener('click', function () { openTab(b.getAttribute('data-go')); });
  });

  $('#btnLock').addEventListener('click', function () { lockNow(); });
  $('#lockBtn').addEventListener('click', doUnlock);
  $('#lockPass').addEventListener('keydown', function (e) { if (e.key === 'Enter') doUnlock(); });
  if ($('#lockLogout')) {
    $('#lockLogout').addEventListener('click', function () {
      layer.confirm('退出账号会结束当前登录，未保存的录入将丢失，确定退出？', { icon: 3, title: '退出账号' }, function (idx) {
        layer.close(idx);
        api('logout', {}, function () { location.reload(); });
      });
    });
  }
  $('#lockSwitch').addEventListener('click', function () {
    layer.confirm('切换账号会退出当前登录，未保存的录入将丢失，确定继续？', { icon: 3, title: '提示' }, function (idx) {
      layer.close(idx);
      api('logout', {}, function () { location.reload(); });
    });
  });

  /* ---------------- 菜单与页签 ---------------- */
  var MENU = [
    { k: 'home', t: '首页', icon: 'layui-icon-home', color: '#4d8bfd' },
    { k: 'dashboard', t: '工作台', icon: 'layui-icon-console', color: '#f0a020' },
    {
      t: '基础档案', icon: 'layui-icon-app', color: '#3b9eff', items: [
        { k: 'accounts', t: '会计科目', icon: 'layui-icon-list' },
        { k: 'opening', t: '期初余额', icon: 'layui-icon-rmb' }
      ]
    },
    {
      t: '账务处理', icon: 'layui-icon-form', color: '#5fb878', items: [
        { k: 'voucher', t: '凭证录入', icon: 'layui-icon-edit' },
        { k: 'vouchers', t: '凭证查询', icon: 'layui-icon-search' },
        { k: 'detail', t: '明细账', icon: 'layui-icon-file' }
      ]
    },
    {
      t: '报表统计', icon: 'layui-icon-survey', color: '#7b6cf6', items: [
        { k: 'trial', t: '科目余额表', icon: 'layui-icon-table' },
        { k: 'balance', t: '资产负债表', icon: 'layui-icon-chart-screen' },
        { k: 'profit', t: '利润表', icon: 'layui-icon-chart' }
      ]
    },
    {
      t: '系统管理', icon: 'layui-icon-set', color: '#4dc9c9', items: [
        { k: 'period', t: '期末处理', icon: 'layui-icon-date' },
        { k: 'password', t: '修改密码', icon: 'layui-icon-password' },
        { k: 'setting', t: '系统设置', icon: 'layui-icon-set-sm' },
        { k: 'users', t: '账号权限', icon: 'layui-icon-group' },
        { k: 'roles', t: '角色管理', icon: 'layui-icon-user' },
        { k: 'logs', t: '操作日志', icon: 'layui-icon-log' },
        { k: 'backup', t: '数据库备份', icon: 'layui-icon-download-circle' }
      ]
    }
  ];

  var openGroups = {};

  function buildMenu() {
    var html = '';
    var marker = (theme && theme.nav === 'plus') ? 'layui-icon-add-1' : 'layui-icon-down';
    MENU.forEach(function (m, gi) {
      var icon = '<span class="ll-micon" style="background:' + m.color + '"><i class="layui-icon ' + m.icon + '"></i></span>';
      if (m.items) {
        var items = m.items.filter(function (it) { return canMenu(it.k); });
        if (!items.length) return;
        html += '<div class="ll-menu-group' + (openGroups[gi] ? ' open' : '') + '" data-gi="' + gi + '">' +
          '<div class="ll-menu-head" data-gi="' + gi + '" title="' + esc(m.t) + '">' + icon +
          '<span class="ll-mtext">' + esc(m.t) + '</span>' +
          '<i class="layui-icon ' + marker + ' ll-marrow"></i></div>' +
          '<div class="ll-sub">' + items.map(function (it) {
            return '<a data-k="' + it.k + '"><i class="layui-icon ' + it.icon + '"></i><span>' + esc(it.t) + '</span></a>';
          }).join('') + '</div>' +
          '</div>';
      } else {
        if (!canMenu(m.k)) return;
        html += '<div class="ll-menu-group" data-gi="' + gi + '">' +
          '<div class="ll-menu-head" data-k="' + m.k + '" data-gi="' + gi + '" title="' + esc(m.t) + '">' + icon +
          '<span class="ll-mtext">' + esc(m.t) + '</span></div>' +
          '</div>';
      }
    });

    var side = $('#side');
    side.innerHTML = html;

    side.querySelectorAll('.ll-menu-head').forEach(function (el) {
      el.addEventListener('click', function () {
        var k = el.getAttribute('data-k');
        if (k) { openTab(k); return; }
        var app = $('#ll-app');
        if (app.classList.contains('collapsed')) { app.classList.remove('collapsed'); return; }
        el.parentNode.classList.toggle('open');
        openGroups[el.getAttribute('data-gi')] = el.parentNode.classList.contains('open') ? 1 : 0;
      });
    });
    side.querySelectorAll('.ll-sub a').forEach(function (el) {
      el.addEventListener('click', function () { openTab(el.getAttribute('data-k')); });
    });
  }

  function menuInfo(k) {
    for (var i = 0; i < MENU.length; i++) {
      var m = MENU[i];
      if (m.k === k) return { t: m.t, icon: m.icon, gi: i, group: '' };
      if (m.items) {
        for (var j = 0; j < m.items.length; j++) {
          if (m.items[j].k === k) return { t: m.items[j].t, icon: m.items[j].icon, gi: i, group: m.t };
        }
      }
    }
    return { t: k, icon: 'layui-icon-circle', gi: -1, group: '' };
  }

  function menuTitle(k) { return menuInfo(k).t; }

  function highlightMenu(k) {
    var info = menuInfo(k);
    document.querySelectorAll('.ll-sub a').forEach(function (a) {
      a.classList.toggle('active', a.getAttribute('data-k') === k);
    });
    document.querySelectorAll('.ll-menu-head').forEach(function (h) {
      h.classList.toggle('active', h.getAttribute('data-k') === k);
    });
    var group = document.querySelector('.ll-menu-group[data-gi="' + info.gi + '"]');
    if (group && info.group) group.classList.add('open');
  }

  var loaders = {
    home: loadHome,
    dashboard: loadDashboard,
    voucher: function () {
      $('#btnNewVoucher').disabled = !canAct('voucher.edit');
      $('#btnNewVoucher').title = canAct('voucher.edit') ? '' : '当前账号没有「录入/保存凭证」权限';
      if (!S.accounts.length) {
        loadAccountsIntoState(function (n) {
          if (n === 0) { noAccountHint(); return; }
          if (n < 0) { layer.msg('会计科目加载失败，请点右上角刷新后重试', { icon: 2, time: 5000 }); return; }
          loaders.voucher();
        });
        return;
      }
      if (!hasUsableAccount()) { noAccountHint(); return; }
      if ($('#entryBody').children.length === 0) newVoucher(); else refreshEntryAccounts();
    },
    vouchers: function () { $('#qPeriod').value = $('#qPeriod').value || S.period; loadVoucherList(); },
    accounts: loadAccounts,
    opening: function () {
      if (!S.accounts.length) {
        loadAccountsIntoState(function (n) {
          if (n === 0) { noAccountHint(); return; }
          if (n < 0) { layer.msg('会计科目加载失败，请点右上角刷新后重试', { icon: 2, time: 5000 }); return; }
          loadOpening();
        });
        return;
      }
      loadOpening();
    },
    trial: function () { $('#rTrialPeriod').value = $('#rTrialPeriod').value || S.period; loadTrial(); },
    detail: function () {
      if (!S.accounts.length) {
        loadAccountsIntoState(function (n) {
          if (n === 0) { noAccountHint(); return; }
          if (n < 0) { layer.msg('会计科目加载失败，请点右上角刷新后重试', { icon: 2, time: 5000 }); return; }
          fillDetailAccounts(); loadDetail();
        });
        return;
      }
      fillDetailAccounts(); loadDetail();
    },
    balance: function () { $('#rBalancePeriod').value = $('#rBalancePeriod').value || S.period; loadBalance(); },
    profit: function () { $('#rProfitPeriod').value = $('#rProfitPeriod').value || S.period; loadProfit(); },
    period: loadPeriods,
    password: function () {
      var who = S.user ? ((S.user.real_name || S.user.username) + '（' + S.user.username + '）') : '';
      if ($('#pwdUser')) $('#pwdUser').textContent = who;
      ['#pwdOld', '#pwdNew', '#pwdConfirm'].forEach(function (q) { if ($(q)) $(q).value = ''; });
      setTimeout(function () { if ($('#pwdOld')) $('#pwdOld').focus(); }, 60);
    },
    setting: loadSetting,
    users: loadUsers,
    roles: loadRoles,
    logs: loadLogs,
    backup: loadBackups
  };

  function openTab(k, fromHistory) {
    if (!k) return;
    if (!canMenu(k)) {
      layer.msg('当前账号没有该菜单的访问权限', { icon: 2 });
      return;
    }
    if (document.body.clientWidth <= 1024) {
      $('#ll-app').classList.remove('side-open');
    }
    if (S.tabs.indexOf(k) === -1 && S.tabs.length >= S.tabMax) {
      layer.msg('当前已打开 ' + S.tabs.length + ' 个标签页，上限为 ' + S.tabMax + ' 个，请先关闭不需要的标签页再打开', { icon: 2, time: 4000 });
      return;
    }
    S.tab = k;
    if (S.tabs.indexOf(k) === -1) S.tabs.push(k);
    if (!fromHistory) pushHistory(k);
    highlightMenu(k);
    renderTabs();
    document.querySelectorAll('.ll-panel').forEach(function (p) {
      p.style.display = (p.id === 'p-' + k) ? 'block' : 'none';
    });
    if (loaders[k]) loaders[k]();
  }

  /* 前进 / 后退 */
  function pushHistory(k) {
    if (S.hist[S.histIdx] === k) return;
    S.hist = S.hist.slice(0, S.histIdx + 1);
    S.hist.push(k);
    S.histIdx = S.hist.length - 1;
    updateNavBtns();
  }
  function goHist(d) {
    var i = S.histIdx + d;
    if (i < 0 || i >= S.hist.length) return;
    S.histIdx = i;
    openTab(S.hist[i], true);
    updateNavBtns();
  }
  function updateNavBtns() {
    var b = $('#btnBack'), f = $('#btnForward');
    if (b) b.classList.toggle('disabled', S.histIdx <= 0);
    if (f) f.classList.toggle('disabled', S.histIdx >= S.hist.length - 1);
  }

  function renderTabs() {
    var box = $('#tabs');
    box.innerHTML = S.tabs.map(function (k) {
      var info = menuInfo(k);
      return '<div class="ll-tab' + (k === S.tab ? ' active' : '') + '" data-k="' + k + '">' +
        '<i class="layui-icon ' + info.icon + ' ll-tab-icon"></i>' +
        '<span>' + esc(info.t) + '</span>' +
        '<span class="ll-tab-close" data-c="' + k + '" title="关闭标签" aria-label="关闭标签">×</span></div>';
    }).join('');
    var act = box.querySelector('.ll-tab.active');
    if (act) act.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    updateNavBtns();
  }

  function closeTab(k) {
    if (!k) return;
    var idx = S.tabs.indexOf(k);
    S.tabs = S.tabs.filter(function (x) { return x !== k; });
    if (S.tab === k) {
      S.tab = '';
      // 关闭当前标签后优先切到左边相邻的标签；关的是第一个则切到新的第一个
      var next = S.tabs[Math.min(Math.max(idx - 1, 0), S.tabs.length - 1)] || 'dashboard';
      openTab(next);
    } else {
      renderTabs();
    }
  }

  // 标签栏只绑一次事件，避免每次 renderTabs 重复绑定；关闭按钮整块可点
  $('#tabs').addEventListener('click', function (e) {
    var close = e.target.closest('.ll-tab-close');
    if (close) {
      e.preventDefault();
      e.stopPropagation();
      closeTab(close.getAttribute('data-c'));
      return;
    }
    var tab = e.target.closest('.ll-tab');
    if (tab) openTab(tab.getAttribute('data-k'));
  });

  /* ---------------- 期间下拉 ---------------- */
  function periodOptions(selected) {
    return S.periods.map(function (p) {
      var label = p.period + (p.status === 'closed' ? '（已结账）' : '');
      return '<option value="' + p.period + '"' + (p.period === selected ? ' selected' : '') + '>' + label + '</option>';
    }).join('');
  }

  function fillAllPeriodSelects() {
    ['#vPeriod', '#qPeriod', '#rTrialPeriod', '#rDetailPeriod', '#rBalancePeriod', '#rProfitPeriod'].forEach(function (sel) {
      var el = document.querySelector(sel);
      if (!el) return;
      el.innerHTML = periodOptions(S.period) + (sel === '#qPeriod' ? '<option value="all">全部期间（跨期查询）</option>' : '');
    });
  }

  function refreshPeriods(cb) {
    api('me', {}, function (d) {
      S.periods = d.periods || [];
      fillAllPeriodSelects();
      if (cb) cb();
    });
  }

  /* ---------------- 科目缓存 ---------------- */
  var accountsLoading = false;
  var accountsWaiters = [];

  function hasUsableAccount() {
    return (S.accounts || []).some(function (a) {
      return Number(a.is_leaf) === 1 && Number(a.status) === 1;
    });
  }

  function noAccountHint() {
    layer.msg('还没有可用的明细科目，请先到「基础档案 → 会计科目」新增一个启用状态的明细科目', { icon: 2, time: 5000 });
  }

  function flushAccountWaiters(n) {
    var list = accountsWaiters;
    accountsWaiters = [];
    list.forEach(function (fn) {
      try { fn(n); } catch (e) {}
    });
  }

  function loadAccountsIntoState(cb) {
    if (accountsLoading) {
      if (cb) accountsWaiters.push(cb);
      return;
    }
    accountsLoading = true;
    api('account.list', {}, function (rows) {
      accountsLoading = false;
      S.accounts = rows || [];
      S.accMap = {};
      S.accounts.forEach(function (a) { S.accMap[a.id] = a; });
      var n = S.accounts.length;
      if (cb) cb(n);
      flushAccountWaiters(n);
    }, function (msg) {
      accountsLoading = false;
      layer.msg('加载会计科目失败：' + msg, { icon: 2, time: 5000 });
      if (cb) cb(-1);
      flushAccountWaiters(-1);
    });
  }

  function accountOptions(selected) {
    var html = '<option value="">请选择科目</option>';

    // 已被引用、但现在已经不能用的科目（如后来加了明细，上级变汇总；或被停用）：保留原值并标注，提醒用户改选
    var selAcc = null;
    if (selected) {
      var sid = Number(selected);
      selAcc = (S.accounts || []).filter(function (a) { return Number(a.id) === sid; })[0] || null;
      if (selAcc && !(Number(selAcc.status) === 1 && Number(selAcc.is_leaf) === 1)) {
        var reason = Number(selAcc.status) !== 1 ? '已停用' : '已是汇总科目';
        html += '<option value="' + selAcc.id + '" selected>' + esc(selAcc.code + ' ' + selAcc.name + '（' + reason + '，请改选明细）') + '</option>';
      }
    }

    ['asset', 'liability', 'equity', 'income', 'expense'].forEach(function (t) {
      var list = S.accounts.filter(function (a) { return a.type === t && a.status === 1 && a.is_leaf === 1; });
      if (!list.length) return;
      html += '<optgroup label="' + TYPE_TEXT[t] + '">';
      list.forEach(function (a) {
        html += '<option value="' + a.id + '"' + (Number(selected) === a.id ? ' selected' : '') + '>' +
          esc(a.code + ' ' + a.name) + '</option>';
      });
      html += '</optgroup>';
    });
    return html;
  }

  /* ---------------- 工作台 ---------------- */
  /* ---------------- 首页（大字时钟） ---------------- */
  var WEEK_CN = ['星期日', '星期一', '星期二', '星期三', '星期四', '星期五', '星期六'];

  function greetText() {
    var h = new Date().getHours();
    if (h < 6) return '夜深了';
    if (h < 9) return '早上好';
    if (h < 12) return '上午好';
    if (h < 14) return '中午好';
    if (h < 18) return '下午好';
    if (h < 23) return '晚上好';
    return '夜深了';
  }

  function tickHome() {
    var d = new Date();
    var clock = $('#homeClock');
    if (clock) clock.textContent = pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    var dateEl = $('#homeDate');
    if (dateEl) dateEl.textContent = '今天是' + d.getFullYear() + '年' + (d.getMonth() + 1) + '月' + d.getDate() + '日，' + WEEK_CN[d.getDay()];
  }

  function loadHome() {
    document.querySelectorAll('.ll-home-acts [data-go]').forEach(function (btn) {
      var k = btn.getAttribute('data-go');
      var visible = canMenu(k) && (k !== 'voucher' || canAct('voucher.edit'));
      btn.style.display = visible ? '' : 'none';
    });
    tickHome();
    var uname = (S.user && (S.user.real_name || S.user.username)) || '';
    $('#homeGreet').textContent = greetText() + '，' + uname;
    api('dashboard', { period: S.period, page: 1 }, function (d) {
      var st = d.voucher_stat || {};
      var b = S.branding || {};
      $('#homeMeta').innerHTML =
        esc((b.title_prefix || 'LayLedger 莱账') + ' v3.2.6') + ' · ' + esc(b.company_name || '') +
        '<br>当前会计期间 ' + esc(d.period) + ' · 本月已记账 ' + (st.posted || 0) + ' 张' +
        ' · 草稿 ' + (st.draft || 0) + ' 张 · 资产总额 ' + money(d.asset_total);
    });
  }

  function loadDashboard(page) {
    if (page) S.dashPage = page;
    api('dashboard', { period: S.period, page: S.dashPage }, function (d) {
      var st = d.voucher_stat || {};
      S.dashPage = d.recent_page || 1;
      S.dashPages = d.recent_pages || 1;
      S.dashTotal = d.recent_total || 0;
      S.dash = { stats: { draft: st.draft, void: st.void, posted: st.posted }, period_status: d.period_status };
      var dot = $('#noticeDot');
      if (dot) dot.style.display = ((st.draft || 0) > 0 || (d.approval_mine || 0) > 0) ? 'block' : 'none';
      var cards = [
        { label: '会计期间', value: d.period, extra: '本月已记账 ' + (st.posted || 0) + ' 张' },
        { label: '本期借方发生额', value: d.debit_total, extra: '贷方 ' + d.credit_total },
        { label: '资产总额', value: d.asset_total, extra: '按期末余额汇总' },
        { label: '本年利润', value: d.profit, extra: '收入 - 费用（未结转）' },
        { label: '草稿凭证', value: String(st.draft || 0) + ' 张', extra: '待记账，点击「凭证查询」处理' },
        { label: '作废凭证', value: String(st.void || 0) + ' 张', extra: '不参与报表统计' }
      ];
      $('#dashCards').innerHTML = cards.map(function (c) {
        return '<div class="ll-card"><div class="ll-card-label">' + esc(c.label) + '</div>' +
          '<div class="ll-card-value">' + esc(c.value) + '</div>' +
          '<div class="ll-card-extra">' + esc(c.extra) + '</div></div>';
      }).join('');

      // 待我审批：工作台直接列出跨期间的待办，不再只给一个数字
      var apBox = $('#dashApproval');
      var apCard = $('#dashApprovalCard');
      var apList = $('#dashApprovalList');
      var todos = d.approval_todos || [];
      S.approvalTodos = todos;
      function openMyApproval() {
        openTab('vouchers');
        $('#qPeriod').value = 'all';
        $('#qApproval').value = 'mine';
        S.vPage = 1;
        loadVoucherList();
      }
      var allBtn = $('#dashApprovalAll');
      if (allBtn) allBtn.onclick = openMyApproval;
      if ((d.approval_mine || 0) > 0) {
        if (apBox) {
          apBox.style.display = 'flex';
          apBox.innerHTML = '<span><b>有 ' + d.approval_mine + ' 张凭证待你审批</b>　已按全部会计期间汇总，当前节点轮到你的账号；审核或驳回后流程才会继续。</span>' +
            '<a class="ll-link" id="dashApprovalGo">去审批</a>';
          apBox.querySelector('#dashApprovalGo').addEventListener('click', openMyApproval);
        }
        if (apCard && apList) {
          apCard.style.display = 'block';
          var dashApOn = approvalOn();
          var todoRows = todos.map(function (t) {
            return '<tr>' + (dashApOn ? '<td class="center"><input type="checkbox" class="ll-row-check" value="' + t.id + '" title="勾选后可批量通过"></td>' : '') +
              '<td class="center">' + esc(t.period) + '</td>' +
              '<td class="center">' + (t.voucher_no === '' ? '—' : esc(t.voucher_no)) + '</td>' +
              '<td class="center">' + esc(t.voucher_date) + '</td>' +
              '<td>' + esc(t.summary) + '</td>' +
              '<td class="num">' + money(t.amount) + '</td>' +
              '<td class="center">' + esc(t.maker) + '</td>' +
              '<td class="center"><span class="ll-badge approval pending">' + esc(t.step_label) + '</span></td>' +
              '<td class="center"><a class="ll-link" data-todo="' + t.id + '">处理</a></td></tr>';
          }).join('');
          apList.innerHTML = '<table class="ll-table"><thead><tr>' +
            (dashApOn ? '<th class="center" style="width:36px"><input type="checkbox" id="dashAllCheck" title="全选"></th>' : '') +
            '<th class="center" style="width:82px">期间</th><th class="center" style="width:80px">凭证号</th>' +
            '<th class="center" style="width:100px">日期</th><th>摘要</th><th class="num" style="width:110px">金额</th>' +
            '<th class="center" style="width:90px">录入人</th><th class="center" style="width:110px">当前节点</th>' +
            '<th class="center" style="width:70px">操作</th></tr></thead><tbody>' +
            (todoRows || '<tr><td colspan="' + (dashApOn ? 9 : 8) + '" class="ll-empty">待办明细加载中，点「查看全部」进入列表处理</td></tr>') +
            '</tbody></table>';
          apList.querySelectorAll('[data-todo]').forEach(function (el) {
            el.addEventListener('click', function () { openVoucher(Number(el.getAttribute('data-todo'))); });
          });
          var dashBatch = $('#dashBatchBtn');
          var dashAll = $('#dashAllCheck');
          function dashCount() {
            var n = checkedIds('#dashApprovalList').length;
            if (dashBatch) {
              dashBatch.style.display = dashApOn ? '' : 'none';
              dashBatch.textContent = n ? ('批量通过（' + n + '）') : '批量通过';
            }
          }
          if (dashBatch && !dashBatch.dataset.bound) {
            dashBatch.dataset.bound = '1';
            dashBatch.addEventListener('click', function () {
              var ids = checkedIds('#dashApprovalList');
              var jump = function () {
                openTab('vouchers');
                $('#qPeriod').value = 'all';
                $('#qApproval').value = 'mine';
                S.vPage = 1;
                loadVoucherList();
              };
              batchApprove(ids, jump);
            });
          }
          if (dashAll) {
            dashAll.addEventListener('change', function () {
              document.querySelectorAll('#dashApprovalList .ll-row-check').forEach(function (el) { el.checked = dashAll.checked; });
              dashCount();
            });
          }
          document.querySelectorAll('#dashApprovalList .ll-row-check').forEach(function (el) {
            el.addEventListener('change', dashCount);
          });
          dashCount();
        }
      } else {
        if (apBox) { apBox.style.display = 'none'; apBox.innerHTML = ''; }
        if (apCard) apCard.style.display = 'none';
        if (apList) apList.innerHTML = '';
      }

      var rows = (d.recent || []).map(function (r) {
        return '<tr><td class="center">' + (r.voucher_no || '—') + '</td>' +
          '<td class="center">' + esc(r.voucher_date) + '</td>' +
          '<td>' + esc(r.summary) + '</td>' +
          '<td class="num">' + money(r.amount) + '</td>' +
          '<td class="center"><span class="ll-badge ' + r.status + '">' + (STATUS_TEXT[r.status] || '') + '</span></td>' +
          '<td class="center"><a class="ll-link" data-open="' + r.id + '">查看</a></td></tr>';
      }).join('');

      $('#dashRecent').innerHTML = '<table class="ll-table"><thead><tr>' +
        '<th class="ll-col-no center">凭证号</th><th style="width:110px" class="center">日期</th>' +
        '<th>摘要</th><th style="width:120px" class="num">金额</th>' +
        '<th style="width:80px" class="center">状态</th><th style="width:70px" class="center">操作</th>' +
        '</tr></thead><tbody>' + (rows || '<tr><td colspan="6" class="ll-empty">本期还没有凭证</td></tr>') + '</tbody></table>';

      $('#dashRecent').querySelectorAll('[data-open]').forEach(function (el) {
        el.addEventListener('click', function () { openVoucher(Number(el.getAttribute('data-open'))); });
      });

      renderDashPager();
    });
  }

  function renderDashPager() {
    var box = $('#dashPager');
    if (!box) return;
    var total = S.dashTotal || 0;
    var pages = S.dashPages || 1;
    var cur = S.dashPage || 1;
    box.innerHTML = pagerHtml(cur, pages, total, '张凭证', 8);
    bindPager(box, pages, function (p) { loadDashboard(p); });
  }

  /* ---------------- 凭证录入 ---------------- */
  function todayStr() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  function defaultDate(period) {
    var t = todayStr();
    return t.slice(0, 7) === period ? t : period + '-01';
  }

  /* v3.2.2：删除「没选科目、没填金额、也没写摘要」的空行（至少保留 2 行），
     避免复制/新建时默认 4 行模板里的空行被误认为"多带出来的分录" */
  function rowIsBlank(tr) {
    var sel = tr.querySelector('[data-f="account_id"]');
    var sum = tr.querySelector('[data-f="summary"]');
    var d = tr.querySelector('[data-f="debit"]');
    var c = tr.querySelector('[data-f="credit"]');
    return !sel.value && !sum.value.trim() && n(d.value) === 0 && n(c.value) === 0;
  }

  function dropBlankRows(silent) {
    var rows = Array.prototype.slice.call(document.querySelectorAll('#entryBody tr'));
    var removed = 0;
    rows.forEach(function (tr) {
      if (document.querySelectorAll('#entryBody tr').length <= 2) return;
      if (!rowIsBlank(tr)) return;
      tr.parentNode.removeChild(tr);
      removed++;
    });
    while (document.querySelectorAll('#entryBody tr').length < 2) addEntryRow({});
    recalc();
    warnStaleAccounts(false);
    if (!silent) {
      layer.msg(removed ? ('已删除 ' + removed + ' 行空行') : '没有空行需要清理', { icon: removed ? 1 : 0, time: 2600 });
    }
    return removed;
  }

  function addEntryRow(data) {
    data = data || {};
    var tr = document.createElement('tr');
    tr.innerHTML =
      '<td><input class="layui-input" data-f="summary" placeholder="摘要" value="' + esc(data.summary || '') + '"></td>' +
      '<td><select class="layui-input" data-f="account_id">' + accountOptions(data.account_id) + '</select></td>' +
      '<td><input class="layui-input ll-num" data-f="debit" inputmode="decimal" value="' + (data.debit || '') + '"></td>' +
      '<td><input class="layui-input ll-num" data-f="credit" inputmode="decimal" value="' + (data.credit || '') + '"></td>' +
      '<td class="center"><button type="button" class="layui-btn layui-btn-xs layui-btn-danger" data-del="1">删</button></td>';
    $('#entryBody').appendChild(tr);
  }

  function refreshEntryAccounts() {
    var rows = document.querySelectorAll('#entryBody tr');
    rows.forEach(function (tr) {
      var sel = tr.querySelector('[data-f="account_id"]');
      var cur = sel.value;
      sel.innerHTML = accountOptions(cur);
    });
    warnStaleAccounts(false);
  }

  /* 已录入的凭证里，如果科目后来被改成汇总科目（新加了明细）或被停用，这里把行标红并提示改选 */
  function staleAccountRows() {
    var bad = [];
    document.querySelectorAll('#entryBody tr').forEach(function (tr, i) {
      var sel = tr.querySelector('[data-f="account_id"]');
      if (!sel || !sel.value) return;
      var a = (S.accMap || {})[Number(sel.value)];
      if (!a) return;
      if (Number(a.status) !== 1) {
        bad.push({ no: i + 1, sel: sel, txt: a.code + ' ' + a.name + '（已停用）' });
      } else if (Number(a.is_leaf) !== 1) {
        bad.push({ no: i + 1, sel: sel, txt: a.code + ' ' + a.name + '（已是汇总科目）' });
      }
    });
    return bad;
  }

  function warnStaleAccounts(showTip) {
    var bad = staleAccountRows();
    document.querySelectorAll('#entryBody [data-f="account_id"]').forEach(function (sel) {
      sel.style.borderColor = '';
      sel.style.borderWidth = '';
    });
    var bar = $('#staleBar');
    var text = $('#staleText');
    if (!bad.length) {
      if (bar) {
        bar.style.display = 'none';
        if (text) text.textContent = '';
      }
      return;
    }
    bad.forEach(function (b) {
      b.sel.style.borderColor = '#ff5722';
      b.sel.style.borderWidth = '1px';
    });
    if (bar && text) {
      bar.style.display = '';
      text.textContent = '第 ' + bad.map(function (b) { return b.no; }).join('、') + ' 行的科目（'
        + bad.map(function (b) { return b.txt.replace(/（.*?）/, ''); }).join('、')
        + '）不能用于记账，请改选明细科目后保存';
      bar.dataset.count = bad.length;
    }
    if (showTip === false) return;
    var msg = bad.map(function (b) { return '第 ' + b.no + ' 行 ' + b.txt; }).join('；');
    layer.msg('科目需要改选：' + msg + '。可点分录区上方的「批量改选明细」一次改好', { icon: 0, time: 6000 });
  }

  /* 批量把“已是汇总/已停用”的科目改选为明细科目 */
  function openStaleFixer() {
    var bad = staleAccountRows();
    if (!bad.length) {
      layer.msg('当前没有需要改选的科目', { icon: 1, time: 2000 });
      return;
    }
    var rows = [];
    var html = '<div class="ll-stalefix">';
    bad.forEach(function (b, idx) {
      var a = (S.accMap || {})[Number(b.sel.value)] || { id: 0, code: '', name: '' };
      var kids = (S.accounts || []).filter(function (k) {
        return Number(k.parent_id) === Number(a.id) && Number(k.status) === 1 && Number(k.is_leaf) === 1;
      });
      html += '<div class="ll-stalefix-row">';
      html += '<div class="ll-stalefix-head">第 ' + b.no + ' 行 · 原科目 ' + esc(a.code + ' ' + a.name) + '</div>';
      if (kids.length) {
        html += '<select class="layui-input" data-idx="' + idx + '">';
        kids.forEach(function (k) {
          html += '<option value="' + k.id + '">' + esc(k.code + ' ' + k.name) + '</option>';
        });
        html += '</select>';
      } else {
        html += '<div class="ll-stalefix-empty">该科目下没有启用中的明细科目，请先到「基础档案 → 会计科目」新增明细</div>';
      }
      html += '</div>';
      rows.push({ no: b.no, sel: b.sel, hasKids: kids.length > 0 });
    });
    html += '<div class="ll-stalefix-tip">改选后记得点「保存并记账」，科目变红会自动清除。</div></div>';

    layer.open({
      type: 1,
      title: '批量改选明细科目',
      area: ['560px', 'auto'],
      shadeClose: false,
      content: html,
      btn: ['确定改选', '取消'],
      yes: function (idx) {
        var fixed = 0;
        document.querySelectorAll('.ll-stalefix select[data-idx]').forEach(function (s) {
          var r = rows[Number(s.getAttribute('data-idx'))];
          if (!r || !s.value) return;
          r.sel.value = s.value;
          r.sel.style.borderColor = '';
          r.sel.style.borderWidth = '';
          fixed++;
        });
        layer.close(idx);
        recalc();
        warnStaleAccounts(false);
        if (fixed) {
          layer.msg('已改选 ' + fixed + ' 行，请核对摘要和金额后保存并记账', { icon: 1, time: 3500 });
        } else {
          layer.msg('没有可改选的科目，请到会计科目里先新增明细', { icon: 0, time: 4000 });
        }
      }
    });
  }

  function recalc() {
    var d = 0, c = 0;
    document.querySelectorAll('#entryBody tr').forEach(function (tr) {
      d += n(tr.querySelector('[data-f="debit"]').value);
      c += n(tr.querySelector('[data-f="credit"]').value);
    });
    $('#sumDebit').textContent = money(d);
    $('#sumCredit').textContent = money(c);
    var hint = $('#sumHint');
    if (Math.round(d * 100) === 0 && Math.round(c * 100) === 0) {
      hint.textContent = '';
      hint.className = 'll-sum-hint';
    } else if (Math.round(d * 100) === Math.round(c * 100)) {
      hint.textContent = '借贷平衡';
      hint.className = 'll-sum-hint ok';
    } else {
      hint.textContent = '差额 ' + money(d - c);
      hint.className = 'll-sum-hint bad';
    }
  }

  /* ===== v1.7 凭证电子附件 ===== */
  function fmtKb(kb) {
    kb = Number(kb) || 0;
    return kb >= 1024 ? (kb / 1024).toFixed(1) + ' MB' : kb + ' KB';
  }

  function attachEditable() {
    return S.v.id > 0 && S.v.status === 'draft' && !S.readonly
      && S.v.canEdit !== false && canAct('voucher.edit');
  }

  function renderAttachBar() {
    var btn = $('#btnAttachPick'), hint = $('#attachHint');
    if (!btn || !hint) return;
    btn.style.display = attachEditable() ? '' : 'none';
    if (!S.v.id) {
      hint.textContent = '保存草稿后即可上传单据影像（PDF/图片/OFD/Office/压缩包，单个 ≤10MB）';
    } else if (S.v.status === 'draft') {
      hint.textContent = S.readonly ? '只读账号不能上传附件'
        : (S.v.canEdit === false ? '这张凭证由 ' + (S.v.maker || '他人') + ' 录入，只有本人能上传/删除附件'
        : (canAct('voucher.edit') ? '支持 PDF/图片/OFD/Office/压缩包，单个 ≤10MB，可多选' : '当前角色无凭证编辑权限，不能上传'));
    } else {
      hint.textContent = '已记账 / 已作废凭证的附件只可查看和下载';
    }
  }

  function renderAttachList(rows) {
    var box = $('#attachList');
    if (!box) return;
    if (!rows || !rows.length) {
      box.innerHTML = '<li class="ll-attach-empty">' + (S.v.id ? '暂无附件，可点右上角上传单据影像' : '暂无附件') + '</li>';
      return;
    }
    box.innerHTML = rows.map(function (r) {
      var canDel = attachEditable();
      return '<li class="ll-attach-item">'
        + '<i class="layui-icon layui-icon-file"></i>'
        + '<span class="ll-attach-name" title="' + esc(r.file_name) + '">' + esc(r.file_name) + '</span>'
        + '<span class="ll-attach-meta">' + fmtKb(r.size_kb) + ' · ' + esc(r.uploader || '') + ' · ' + esc((r.created_at || '').slice(0, 16)) + '</span>'
        + '<span class="ll-attach-ops">'
        + '<a href="api.php?act=attach.download&id=' + r.id + '" target="_blank" class="ll-attach-op"><i class="layui-icon layui-icon-eye"></i>查看</a>'
        + '<a href="api.php?act=attach.download&id=' + r.id + '&dl=1" class="ll-attach-op"><i class="layui-icon layui-icon-download-circle"></i>下载</a>'
        + (canDel ? '<a href="javascript:;" class="ll-attach-op ll-danger" data-attach-del="' + r.id + '"><i class="layui-icon layui-icon-delete"></i>删除</a>' : '')
        + '</span></li>';
    }).join('');
  }

  function loadAttach(vid) {
    renderAttachBar();
    if (!vid) { renderAttachList([]); return; }
    api('attach.list', { voucher_id: vid }, function (rows) {
      if (S.v.id !== vid) return;
      renderAttachList(rows || []);
      renderAttachBar();
      // 附件数与「附单据数」保持一致：附件更多时自动补齐，避免账表与影像对不上
      if (attachEditable() && (rows || []).length > Number($('#vAttach').value || 0)) {
        $('#vAttach').value = rows.length;
      }
    });
  }

  function uploadAttach(files) {
    if (!attachEditable()) { layer.msg('请先保存草稿，且当前账号需有凭证编辑权限', { icon: 2 }); return; }
    if (!files || !files.length) return;
    var list = Array.prototype.slice.call(files);
    var bad = list.filter(function (f) { return f.size > 10 * 1024 * 1024; });
    if (bad.length) {
      layer.alert('以下文件超过 10MB，未上传：<br>' + bad.map(function (f) { return esc(f.name); }).join('<br>'), { icon: 2, title: '文件过大' });
      list = list.filter(function (f) { return f.size <= 10 * 1024 * 1024; });
    }
    if (!list.length) return;
    var idx = 0, done = 0;
    var loading = layer.load(1, { shade: 0.1 });
    function next() {
      if (idx >= list.length) {
        layer.close(loading);
        layer.msg('已上传 ' + done + ' 个附件', { icon: 1 });
        loadAttach(S.v.id);
        return;
      }
      var f = list[idx++];
      var fd = new FormData();
      fd.append('voucher_id', S.v.id);
      fd.append('file', f);
      fetch('api.php?act=attach.upload', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.code === 0) { done++; }
          else { layer.msg(f.name + '：' + (res.msg || '上传失败'), { icon: 2, time: 3000 }); }
          next();
        })
        .catch(function () { layer.msg(f.name + '：网络错误，上传失败', { icon: 2 }); next(); });
    }
    next();
  }

  // ---------------- 批量审批 ----------------
  function checkedIds(scope) {
    var ids = [];
    document.querySelectorAll(scope + ' .ll-row-check').forEach(function (el) {
      if (el.checked) ids.push(Number(el.value));
    });
    return ids;
  }

  function applyBatchResult(res, done) {
    var failed = (res && res.failed) || [];
    if (!failed.length) {
      layer.msg('批量审批完成：' + ((res && res.approved) || 0) + ' 张已通过', { icon: 1, time: 3500 });
      if (done) done();
      return;
    }
    var html = '<div class="ll-batch-result"><div class="ll-batch-ok">已通过 ' + ((res && res.approved) || 0) + ' 张</div>' +
      '<div class="ll-batch-fail">未处理 ' + failed.length + ' 张，原因如下：</div><ul>';
    failed.forEach(function (f) {
      html += '<li><b>' + esc(f.no) + '</b>：' + esc(f.msg) + '</li>';
    });
    html += '</ul><div class="ll-hint">可取消勾选这些凭证后重新批量通过，或逐张打开处理。</div></div>';
    layer.open({ type: 1, title: '批量审批结果', area: ['620px', 'auto'], content: html, btn: ['知道了'] });
    if (done) done();
  }

  function batchApprove(ids, done) {
    if (!ids || !ids.length) {
      layer.msg('请先勾选要审批的凭证', { icon: 0 });
      return;
    }
    layer.confirm('确认通过勾选的 ' + ids.length + ' 张凭证的当前审批节点？单位审批模式下金额达阈值的凭证会转领导终审。',
      { icon: 3, title: '批量审批' }, function (idx) {
        layer.close(idx);
        var btn = $('#qBatchApprove');
        if (btn) { btn.disabled = true; btn.textContent = '审批中…'; }
        api('voucher.approve_batch', { ids: ids }, function (res) {
          applyBatchResult(res, done);
        }, function () {
          if (btn) { btn.disabled = false; btn.textContent = '批量审批'; }
          if (done) done();
        });
      });
  }

  function bindBatchChecks() {
    var all = $('#vAllCheck');
    var btn = $('#qBatchApprove');
    function sync() {
      var n = checkedIds('#voucherList').length;
      // 没有任何可勾选行（审批关闭或本页都不可批）时按钮直接不出现
      var hasCheck = document.querySelectorAll('#voucherList .ll-row-check').length > 0;
      if (btn) {
        btn.style.display = (approvalOn() && hasCheck) ? '' : 'none';
        btn.disabled = !n;
        btn.textContent = n ? ('批量审批（' + n + '）') : '批量审批';
      }
    }
    if (all) {
      all.addEventListener('change', function () {
        document.querySelectorAll('#voucherList .ll-row-check').forEach(function (el) { el.checked = all.checked; });
        sync();
      });
    }
    document.querySelectorAll('#voucherList .ll-row-check').forEach(function (el) {
      el.addEventListener('change', sync);
    });
    if (btn && !btn.dataset.bound) {
      btn.dataset.bound = '1';
      btn.addEventListener('click', function () {
        batchApprove(checkedIds('#voucherList'), function () {
          loadVoucherList();
          refreshNotice();
          if (S.tab === 'dashboard') loadDashboard();
        });
      });
    }
    sync();
  }

  /** 审批是否启用（系统设置里的审批方式不是「不需要审批」） */
  function approvalOn() {
    return !!(S.approval && S.approval.enabled);
  }

  function renderApprovalBox() {
    var box = $('#approvalBox');
    if (!box) return;
    var status = S.v.status || 'draft';
    var ap = S.v.approval || 'none';
    if (status !== 'posted' || (ap === 'none' && !S.v.canSubmit)) {
      box.style.display = 'none';
      return;
    }
    box.style.display = '';
    var route = S.v.approvalRoute || '';
    if (!route && ap === 'approved' && S.v.approver) {
      route = '历史审批：' + S.v.approver;
    }
    var title = route ? ('审批路线：' + route) : '尚未提交审批';
    if (ap === 'pending' && S.v.approvalStep) {
      title += '　当前：' + S.v.approvalStep.step_label + '：' + S.v.approvalStep.approver_name;
    } else if (ap === 'approved') {
      title += '　已完成';
    } else if (ap === 'rejected') {
      title += '　已驳回';
    }
    $('#approvalRouteText').textContent = title;

    var steps = S.v.approvalSteps || [];
    if (!steps.length && ap === 'approved') {
      steps = [{ step_label: '历史审批', approver_name: S.v.approver || '—', status: 'approved', note: '', acted_at: '' }];
    }
    var html = '';
    steps.forEach(function (st) {
      var cls = st.status || 'waiting';
      html += '<div class="ll-ap-step ' + cls + '">' +
        '<div class="ll-ap-line"><span class="ll-ap-name"><i class="ll-ap-dot"></i>' + esc(st.step_label) +
          ' · ' + esc(st.approver_name) + '</span><span class="ll-ap-type">' + esc(APPROVAL_STEP_TEXT[cls] || cls) + '</span></div>' +
        (st.acted_at ? '<div class="ll-ap-note">' + esc(String(st.acted_at).slice(0, 16)) + '</div>' : '') +
        (st.note ? '<div class="ll-ap-note">意见：' + esc(st.note) + '</div>' : '') +
        '</div>';
    });
    if (!steps.length) {
      html = '<div class="ll-ap-step waiting"><div class="ll-ap-line"><span class="ll-ap-name">尚未生成审批节点</span>' +
        '<span class="ll-ap-type">待提交</span></div><div class="ll-ap-note">记账后按金额和系统设置生成审批路线</div></div>';
    }
    $('#approvalSteps').innerHTML = html;

    var acts = '';
    if (!approvalOn()) {
      // 审批已关闭：历史记录只作只读展示，不出任何审批按钮
      $('#approvalActions').innerHTML = '';
      return;
    }
    if (S.v.canApprove) {
      var label = (S.v.approvalStep && S.v.approvalStep.step_type === 'leader') ? '终审通过' : '财务审核通过';
      acts += '<button type="button" class="layui-btn layui-btn-xs ll-btn-main" data-ap-act="approve">' + label + '</button>';
    }
    if (S.v.canApprove) {
      acts += '<button type="button" class="layui-btn layui-btn-xs layui-btn-danger" data-ap-act="reject">驳回</button>';
    }
    if (S.v.canWithdraw) {
      acts += '<button type="button" class="layui-btn layui-btn-xs layui-btn-primary" data-ap-act="withdraw">撤回审批</button>';
    }
    if (S.v.canSubmit) {
      acts += '<button type="button" class="layui-btn layui-btn-xs layui-btn-normal" data-ap-act="submit">提交审批</button>';
    }
    if (S.v.canUnapprove && !S.v.canWithdraw) {
      acts += '<button type="button" class="layui-btn layui-btn-xs layui-btn-primary" data-ap-act="unapprove">撤销审批流程</button>';
    }
    $('#approvalActions').innerHTML = acts;

    document.querySelectorAll('#approvalActions [data-ap-act]').forEach(function (btn) {
      btn.addEventListener('click', function () { approvalAction(btn.getAttribute('data-ap-act')); });
    });
  }

  function refreshAfterApproval(id) {
    var fromList = S.tab === 'vouchers';
    openVoucher(id);
    if (fromList) loadVoucherList();
    refreshNotice();
  }

  function approvalAction(act) {
    var id = S.v.id;
    var step = S.v.approvalStep || {};
    if (!id) return;
    if (act === 'approve') {
      var label = step.step_type === 'leader' ? '单位领导终审' : '财务审核';
      var nextTip = step.step_type === 'leader'
        ? '终审通过后凭证锁定，录入人不能再修改。'
        : ((S.approval && S.approval.family) ? '家庭审批只有这一级，通过后凭证即锁定。' : '通过后将转单位领导终审。');
      layer.confirm('确认「' + label + '」通过？' + nextTip, { icon: 3, title: label + '通过' }, function (idx) {
        layer.close(idx);
        api('voucher.approve', { id: id, step_id: step.id || 0 }, function (res) {
          layer.msg(res && res.approved
            ? ((S.approval && S.approval.family) ? '审批通过，凭证已锁定（家庭一级审批）' : '审批通过（含终审），凭证已锁定')
            : '财务审核通过，已转单位领导终审', { icon: 1, time: 3000 });
          refreshAfterApproval(id);
        });
      });
      return;
    }
    if (act === 'reject') {
      layer.prompt({ title: '请填写驳回原因（必填）', formType: 0 }, function (val, idx) {
        if (!val.trim()) { layer.msg('驳回原因不能为空', { icon: 2 }); return; }
        layer.close(idx);
        api('voucher.reject', { id: id, step_id: step.id || 0, reason: val.trim() }, function () {
          layer.msg('已驳回，录入人可反记账修改', { icon: 1 });
          refreshAfterApproval(id);
        });
      });
      return;
    }
    if (act === 'withdraw') {
      layer.confirm('撤回后凭证回到「未提交」状态，可反记账修改或重新提交。确定撤回？', { icon: 3, title: '撤回审批' }, function (idx) {
        layer.close(idx);
        api('voucher.withdraw', { id: id }, function () {
          layer.msg('已撤回审批', { icon: 1 });
          refreshAfterApproval(id);
        });
      });
      return;
    }
    if (act === 'submit') {
      api('voucher.submit', { id: id }, function (res) {
        layer.msg('已提交审批：' + (res.route || ''), { icon: 1, time: 4000 });
        refreshAfterApproval(id);
      });
      return;
    }
    if (act === 'unapprove') {
      layer.confirm('撤销整个审批流程后，凭证回到「未提交」，录入人可继续修改。仅管理员可操作，确定继续？', { icon: 0, title: '撤销审批流程' }, function (idx) {
        layer.close(idx);
        api('voucher.unapprove', { id: id }, function () {
          layer.msg('已撤销审批流程', { icon: 1 });
          refreshAfterApproval(id);
        });
      });
    }
  }

  function setVoucherMode(status, no) {
    S.v.status = status;
    var badge = $('#voucherStatus');
    badge.textContent = STATUS_TEXT[status] || '';
    badge.className = 'll-badge ' + status;
    var ab = $('#voucherApproval');
    if (ab) {
      if (status === 'posted') {
        var ap = S.v.approval || 'none';
        // 没有审批记录且当前不允许提交（例如已关闭审批）时，不显示「未提交」徽标
        if ((ap === 'none' || ap === '') && !S.v.canSubmit) {
          ab.style.display = 'none';
          ab.textContent = '';
        } else {
          ab.style.display = '';
          ab.textContent = APPROVAL_TEXT[ap] || APPROVAL_TEXT.none;
          ab.className = 'll-badge approval ' + ap;
          ab.title = S.v.approvalRoute ? ('审批路线：' + S.v.approvalRoute) : (S.v.approver ? ('审批人：' + S.v.approver) : '');
        }
      } else {
        ab.style.display = 'none';
      }
    }
    renderApprovalBox();
    $('#voucherNoLabel').textContent = no ? '凭证号 ' + no : (S.v.id ? '（未编号）' : '');

    var editable = (status === 'draft') && !S.readonly
      && S.v.canEdit !== false && canAct('voucher.edit');
    document.querySelectorAll('#p-voucher input, #p-voucher select, #p-voucher button[data-del]').forEach(function (el) {
      el.disabled = !editable;
    });
    document.querySelectorAll('#entryBody [data-del]').forEach(function (el) {
      el.style.display = editable ? '' : 'none';
    });
    $('#btnAddRow').style.display = editable ? '' : 'none';
    var dbb = $('#btnDropBlank');
    if (dbb) dbb.style.display = editable ? '' : 'none';
    $('#btnSaveDraft').style.display = editable ? '' : 'none';
    $('#btnSavePost').style.display = editable ? '' : 'none';
    $('#btnCopyVoucher').style.display = (S.v.id > 0 && canAct('voucher.edit')) ? '' : 'none';
    $('#btnPrintVoucher').style.display = S.v.id > 0 ? '' : 'none';
    $('#btnNewVoucher').style.display = '';
    renderAttachBar();
  }

  function newVoucher() {
    if (!hasUsableAccount()) { noAccountHint(); return; }
    S.v.id = 0;
    S.v.maker = '';
    S.v.approval = 'none';
    S.v.approver = '';
    S.v.approvalRoute = '';
    S.v.approvalSteps = [];
    S.v.approvalStep = null;
    S.v.canApprove = false;
    S.v.canWithdraw = false;
    S.v.canSubmit = false;
    S.v.canUnapprove = false;
    S.v.mine = false;
    S.v.canEdit = !S.readonly && canAct('voucher.edit');
    var ownerHint = $('#vOwnerHint');
    if (ownerHint) ownerHint.textContent = '';
    $('#entryBody').innerHTML = '';
    loadAttach(0);
    $('#vDate').value = defaultDate(S.period);
    $('#vPeriod').value = S.period;
    $('#vAttach').value = 0;
    $('#vRemark').value = '';
    addEntryRow({});
    addEntryRow({});
    addEntryRow({});
    addEntryRow({});
    setVoucherMode('draft', null);
    recalc();
  }

  function copyVoucher(id) {
    if (!canAct('voucher.edit')) {
      layer.msg('当前账号没有「录入/保存凭证」权限', { icon: 2, time: 3000 });
      return;
    }
    if (!S.accounts.length) {
      loadAccountsIntoState(function (n) {
        if (n === 0) { noAccountHint(); return; }
        if (n < 0) { layer.msg('会计科目加载失败，请点右上角刷新后重试', { icon: 2, time: 5000 }); return; }
        copyVoucher(id);
      });
      return;
    }
    // v3.2.2：先取回原凭证，再让用户确认要带入哪几行（默认全选），最后才切页填充，
    // 避免「先切页生成 4 行空模板」的残留，也避免把原凭证里不需要的行照抄进来
    api('voucher.get', { id: id }, function (v) {
      var all = (v.lines || []);
      var usable = all.filter(function (ln) {
        return Number(ln.account_id) > 0 && (n(ln.debit) > 0 || n(ln.credit) > 0);
      });
      // 只有两行（一借一贷）的凭证没什么可挑的，直接带入；三行及以上先让用户勾选
      if (usable.length <= 2) {
        applyCopy(v, usable, all.length);
        return;
      }
      chooseCopyLines(v, usable, all.length);
    });
  }

  /* 复制确认：列出原凭证每一行，勾选要带入的行（默认全选），实时显示借贷合计 */
  function chooseCopyLines(v, lines, totalLines) {
    var rows = lines.map(function (ln, i) {
      return '<tr>' +
        '<td class="center"><input type="checkbox" class="ll-copy-check" checked data-i="' + i + '"></td>' +
        '<td class="center">' + (i + 1) + '</td>' +
        '<td>' + esc(ln.summary || '') + '</td>' +
        '<td>' + esc(ln.account || '') + '</td>' +
        '<td class="num">' + (n(ln.debit) ? money(n(ln.debit)) : '') + '</td>' +
        '<td class="num">' + (n(ln.credit) ? money(n(ln.credit)) : '') + '</td>' +
        '</tr>';
    }).join('');

    var html = '<div class="ll-copy-pick">' +
      '<div class="ll-copy-pick-tip">原凭证共 ' + totalLines + ' 行。勾选需要带入新凭证的分录，不需要的行取消勾选即可——' +
      '系统不会自己替你判断哪几行多余。</div>' +
      '<div class="ll-copy-pick-tools">' +
      '<a class="ll-link" data-all="1">全选</a><a class="ll-link" data-all="0">全不选</a>' +
      '<span class="ll-copy-sum" id="copyPickSum"></span></div>' +
      '<table class="ll-table ll-copy-table"><thead><tr>' +
      '<th style="width:44px" class="center"><input type="checkbox" id="copyPickAll" checked></th>' +
      '<th style="width:44px" class="center">行</th><th>摘要</th><th style="width:180px">会计科目</th>' +
      '<th style="width:110px" class="num">借方金额</th><th style="width:110px" class="num">贷方金额</th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table></div>';

    function refreshSum() {
      var d = 0, c = 0, cnt = 0;
      document.querySelectorAll('.ll-copy-check').forEach(function (cb) {
        if (!cb.checked) return;
        cnt++;
        var ln = lines[Number(cb.getAttribute('data-i'))];
        d += n(ln.debit);
        c += n(ln.credit);
      });
      var diff = Math.round((d - c) * 100) / 100;
      var sumEl = $('#copyPickSum');
      if (sumEl) {
        sumEl.innerHTML = '已选 <b>' + cnt + '</b> 行，借方 <b>' + money(d) + '</b>，贷方 <b>' + money(c) + '</b>' +
          (cnt === 0 ? '' : (Math.abs(diff) < 0.005 ? '（<span class="ok">借贷平衡</span>）' : '（<span class="bad">差额 ' + money(diff) + '</span>，带入后可手工补行）'));
      }
      var allCb = $('#copyPickAll');
      if (allCb) {
        var total = document.querySelectorAll('.ll-copy-check').length;
        var checked = document.querySelectorAll('.ll-copy-check:checked').length;
        allCb.checked = total > 0 && checked === total;
        allCb.indeterminate = checked > 0 && checked < total;
      }
    }

    layer.open({
      type: 1,
      title: '复制凭证 · 选择要带入的分录',
      area: ['720px', 'auto'],
      shadeClose: false,
      content: html,
      btn: ['带入选中行', '取消'],
      success: function () {
        document.querySelectorAll('.ll-copy-check').forEach(function (cb) {
          cb.addEventListener('change', refreshSum);
        });
        var allCb = $('#copyPickAll');
        if (allCb) {
          allCb.addEventListener('change', function () {
            document.querySelectorAll('.ll-copy-check').forEach(function (cb) { cb.checked = allCb.checked; });
            refreshSum();
          });
        }
        document.querySelectorAll('.ll-copy-pick-tools [data-all]').forEach(function (a) {
          a.addEventListener('click', function () {
            var on = a.getAttribute('data-all') === '1';
            document.querySelectorAll('.ll-copy-check').forEach(function (cb) { cb.checked = on; });
            refreshSum();
          });
        });
        refreshSum();
      },
      yes: function (idx) {
        var picked = [];
        document.querySelectorAll('.ll-copy-check').forEach(function (cb) {
          if (cb.checked) picked.push(lines[Number(cb.getAttribute('data-i'))]);
        });
        if (!picked.length) {
          layer.msg('至少勾选一行再带入', { icon: 2, time: 2500 });
          return;
        }
        layer.close(idx);
        applyCopy(v, picked, totalLines);
      }
    });
  }

  /* 把选中的分录行填进新的草稿凭证 */
  function applyCopy(v, srcLines, totalLines) {
    var skipped = Math.max(0, totalLines - srcLines.length);

    S.v.id = 0;
    S.v.maker = '';
    S.v.status = 'draft';
    S.v.approval = 'none';
    S.v.approver = '';
    S.v.approvalRoute = '';
    S.v.approvalSteps = [];
    S.v.approvalStep = null;
    S.v.canApprove = false;
    S.v.canWithdraw = false;
    S.v.canSubmit = false;
    S.v.canUnapprove = false;
    S.v.mine = false;
    S.v.canEdit = !S.readonly && canAct('voucher.edit');
    var period = S.period || v.period;
    var samePeriod = String(period) === String(v.period);

    openTab('voucher');
    $('#entryBody').innerHTML = '';
    srcLines.forEach(function (ln) {
      addEntryRow({
        summary: ln.summary,
        account_id: Number(ln.account_id),
        debit: n(ln.debit) ? ln.debit : '',
        credit: n(ln.credit) ? ln.credit : ''
      });
    });
    while (document.querySelectorAll('#entryBody tr').length < 2) addEntryRow({});

    $('#vPeriod').value = period;
    $('#vDate').value = samePeriod && v.voucher_date ? v.voucher_date : defaultDate(period);
    $('#vAttach').value = v.attachment || 0;
    $('#vRemark').value = v.remark || '';
    var ownerHint = $('#vOwnerHint');
    if (ownerHint) {
      ownerHint.textContent = '已从凭证 ' + (v.voucher_no || ('#' + v.id)) + ' 复制（原凭证 ' + totalLines +
        ' 行 → 已带入 ' + srcLines.length + ' 行' +
        (skipped > 0 ? '，' + skipped + ' 行按你的勾选未带入' : '') + '）；保存后生成新凭证，原凭证不变';
      ownerHint.className = 'll-owner-hint';
    }
    loadAttach(0);
    setVoucherMode('draft', null);
    recalc();
    warnStaleAccounts(false);
    layer.msg('已带入 ' + srcLines.length + ' 行分录' + (skipped > 0 ? '（未带入 ' + skipped + ' 行）' : '') + '，请核对后保存', { icon: 1, time: 2800 });
  }

  function openVoucher(id) {
    if (!S.accounts.length) {
      loadAccountsIntoState(function (n) {
        if (n === 0) { noAccountHint(); return; }
        if (n < 0) { layer.msg('会计科目加载失败，请点右上角刷新后重试', { icon: 2, time: 5000 }); return; }
        openVoucher(id);
      });
      return;
    }
    openTab('voucher');
    api('voucher.get', { id: id }, function (v) {
      S.v.id = v.id;
      S.v.maker = v.maker || '';
      S.v.canEdit = !!v.can_edit;
      S.v.approval = v.approval_status || 'none';
      S.v.approver = v.approver || '';
      S.v.approvalRoute = v.approval_route || '';
      S.v.approvalSteps = v.approval_steps || [];
      S.v.approvalStep = v.approval_step || null;
      S.v.canApprove = !!v.can_approve;
      S.v.canWithdraw = !!v.can_withdraw;
      S.v.canSubmit = !!v.can_submit;
      S.v.canUnapprove = !!v.can_unapprove;
      S.v.mine = !!v.mine;
      var ownerHint = $('#vOwnerHint');
      if (ownerHint) {
        if (v.status === 'posted' && v.approval_status === 'approved') {
          ownerHint.textContent = '已审批通过' + (v.approver ? '（最终审批人：' + v.approver + '）' : '') + '，录入人不能再编辑、反记账或作废';
          ownerHint.className = 'll-owner-hint other';
        } else if (v.status === 'posted' && v.approval_status === 'pending') {
          ownerHint.textContent = '审批中' + (v.approval_current ? '：' + v.approval_current : '') + '；审批完成前不能反记账或作废';
          ownerHint.className = 'll-owner-hint other';
        } else if (v.status === 'posted' && v.approval_status === 'rejected') {
          ownerHint.textContent = '审批已驳回' + (v.approval_note ? '：' + v.approval_note : '') + '；可反记账修改后重新提交';
          ownerHint.className = 'll-owner-hint other';
        } else if (v.mine) {
          ownerHint.textContent = '';
          ownerHint.className = 'll-owner-hint';
        } else {
          ownerHint.textContent = '录入人：' + (v.maker || '') + '（仅本人可修改，你只能查看）';
          ownerHint.className = 'll-owner-hint other';
        }
      }
      $('#entryBody').innerHTML = '';
      (v.lines || []).forEach(function (ln) {
        addEntryRow({ summary: ln.summary, account_id: ln.account_id, debit: n(ln.debit) ? ln.debit : '', credit: n(ln.credit) ? ln.credit : '' });
      });
      if (!v.lines || !v.lines.length) { addEntryRow({}); }
      $('#vPeriod').value = v.period;
      $('#vDate').value = v.voucher_date;
      $('#vAttach').value = v.attachment || 0;
      $('#vRemark').value = v.remark || '';
      setVoucherMode(v.status, v.voucher_no);
      loadAttach(v.id);
      recalc();
      warnStaleAccounts(v.status === 'draft');
    });
  }

  function collectVoucher() {
    // v3.2.2：丢掉尾部的全空行（无科目/无金额/无摘要），避免默认模板残留行导致
    // "第 N 行还没有选择会计科目" 这类跟业务无关的报错；行号仍与界面前面各行保持一致
    var trs = Array.prototype.slice.call(document.querySelectorAll('#entryBody tr'));
    var dropped = 0;
    while (trs.length > 2 && rowIsBlank(trs[trs.length - 1])) {
      var lastTr = trs.pop();
      if (lastTr.parentNode) lastTr.parentNode.removeChild(lastTr);
      dropped++;
    }
    if (dropped) recalc();
    var lines = [];
    trs.forEach(function (tr) {
      lines.push({
        account_id: Number(tr.querySelector('[data-f="account_id"]').value || 0),
        summary: tr.querySelector('[data-f="summary"]').value.trim(),
        debit: tr.querySelector('[data-f="debit"]').value,
        credit: tr.querySelector('[data-f="credit"]').value
      });
    });
    return {
      id: S.v.id,
      period: $('#vPeriod').value,
      voucher_date: $('#vDate').value,
      attachment: Number($('#vAttach').value || 0),
      remark: $('#vRemark').value.trim(),
      lines: lines
    };
  }

  var voucherSaving = false;

  function saveVoucher(thenPost) {
    if (S.readonly) { layer.msg('只读账号不能录入凭证', { icon: 2 }); return; }
    if (voucherSaving) return;
    var payload = collectVoucher();
    if (!payload.voucher_date) { layer.msg('请选择凭证日期', { icon: 2 }); return; }
    voucherSaving = true;
    var loading = layer.load(1, { shade: 0.1 });
    function finish() {
      layer.close(loading);
      voucherSaving = false;
    }
    api('voucher.save', payload, function (d) {
      S.v.id = d.id;
      S.v.canEdit = true;
      if (!thenPost) {
        finish();
        layer.msg('草稿已保存，可上传单据附件', { icon: 1 });
        setVoucherMode('draft', null);
        loadAttach(d.id);
        return;
      }
      api('voucher.post', { id: d.id }, function (res) {
        finish();
        var msg = '记账成功，凭证号 ' + res.voucher_no;
        if (res.approval && res.approval.route) {
          msg += '；已提交审批：' + res.approval.route;
        }
        layer.msg(msg, { icon: 1, time: res.approval ? 5000 : 3000 });
        S.v.id = 0;
        newVoucher();
        if (S.tab === 'vouchers') loadVoucherList();
        refreshNotice();
      }, function (msg) {
        finish();
        layer.msg('凭证已保存为草稿，但记账失败：' + msg, { icon: 2, time: 6000 });
      });
    }, function (msg) {
      finish();
      layer.msg('保存失败：' + msg, { icon: 2, time: 6000 });
    });
  }

  function confirmPostVoucher() {
    var d = 0, c = 0;
    document.querySelectorAll('#entryBody tr').forEach(function (tr) {
      d += n(tr.querySelector('[data-f="debit"]').value);
      c += n(tr.querySelector('[data-f="credit"]').value);
    });
    if (Math.round(d * 100) !== Math.round(c * 100)) {
      layer.alert('借贷不平，不能记账：借方 ' + money(d) + '，贷方 ' + money(c) + '。请先调整分录。', { icon: 2, title: '提示' });
      return;
    }
    if (!S.approval || !S.approval.enabled) {
      layer.confirm('记账后凭证号会自动生成；当前未启用分级审批，可直接记账。确定继续？', { icon: 3, title: '记账确认' }, function (idx) {
        layer.close(idx);
        saveVoucher(true);
      });
      return;
    }
    api('voucher.route.preview', { amount: money(d) }, function (route) {
      var tips = '本凭证金额 ' + money(d) + ' 元。<br>审批路线：<b>' + esc(route.route) + '</b><br>' +
        (route.need_leader ? '金额达到终审阈值 ' + route.threshold + ' 元，财务审核后还需单位领导终审。' : '金额低于终审阈值 ' + route.threshold + ' 元，财务审核通过后即完成。') +
        '<br>提交后审批完成前，录入人不能反记账或作废。';
      layer.confirm(tips, { icon: 3, title: '保存并提交审批', area: '520px' }, function (idx) {
        layer.close(idx);
        saveVoucher(true);
      });
    }, function (msg) {
      layer.alert('还不能提交审批：' + msg, { icon: 2, title: '审批设置不完整' });
    });
  }

  // 凭证面板事件（委托）
  $('#entryBody').addEventListener('input', function (e) {
    var f = e.target.getAttribute('data-f');
    if (f === 'debit' || f === 'credit') {
      recalc();
    }
  });
  $('#entryBody').addEventListener('change', function (e) {
    var f = e.target.getAttribute('data-f');
    if (f === 'account_id') {
      e.target.style.borderColor = '';
      e.target.style.borderWidth = '';
      warnStaleAccounts(false);
    }
  });
  $('#entryBody').addEventListener('click', function (e) {
    if (e.target.getAttribute('data-del')) {
      var tr = e.target.closest('tr');
      if (document.querySelectorAll('#entryBody tr').length <= 1) { layer.msg('至少保留一行', { icon: 2 }); return; }
      tr.parentNode.removeChild(tr);
      recalc();
    }
  });
  $('#btnAttachPick').addEventListener('click', function () { $('#attachFile').click(); });
  $('#attachFile').addEventListener('change', function () {
    uploadAttach(this.files); this.value = '';
  });
  $('#attachList').addEventListener('click', function (e) {
    var a = e.target.closest('[data-attach-del]');
    if (!a) return;
    var id = Number(a.getAttribute('data-attach-del'));
    layer.confirm('确定删除这个附件吗？删除后文件不可恢复。', { icon: 3, title: '删除附件' }, function (i) {
      layer.close(i);
      api('attach.delete', { id: id }, function () {
        layer.msg('附件已删除', { icon: 1 });
        loadAttach(S.v.id);
      });
    });
  });
  $('#attachList').addEventListener('dragover', function (e) { if (attachEditable()) { e.preventDefault(); this.classList.add('ll-dragover'); } });
  $('#attachList').addEventListener('dragleave', function () { this.classList.remove('ll-dragover'); });
  $('#attachList').addEventListener('drop', function (e) {
    this.classList.remove('ll-dragover');
    if (!attachEditable()) return;
    e.preventDefault();
    uploadAttach(e.dataTransfer.files);
  });
  $('#btnAddRow').addEventListener('click', function () { addEntryRow({}); recalc(); });
  var dropBlankBtn = $('#btnDropBlank');
  if (dropBlankBtn) dropBlankBtn.addEventListener('click', function () { dropBlankRows(false); });
  var fixStaleBtn = $('#btnFixStale');
  if (fixStaleBtn) fixStaleBtn.addEventListener('click', openStaleFixer);
  $('#btnSaveDraft').addEventListener('click', function () { saveVoucher(false); });
  $('#btnSavePost').addEventListener('click', function () { confirmPostVoucher(); });
  $('#btnNewVoucher').addEventListener('click', newVoucher);
  $('#btnCopyVoucher').addEventListener('click', function () {
    if (S.v.id > 0) copyVoucher(S.v.id);
  });
  $('#btnPrintVoucher').addEventListener('click', function () {
    if (S.v.id > 0) window.open('api.php?act=voucher.print&id=' + S.v.id, '_blank');
  });
  $('#vPeriod').addEventListener('change', function () { $('#vDate').value = defaultDate(this.value); });

  /* ---------------- 凭证查询 ---------------- */
  function fillVoucherUsers(users) {
    var sel = $('#qMaker');
    if (!sel) return;
    var cur = sel.value;
    var html = '<option value="">全部录入人</option><option value="me">只看我的</option>';
    (users || []).forEach(function (u) {
      html += '<option value="' + u.id + '">' + esc(u.name) + '（' + u.count + '）</option>';
    });
    sel.innerHTML = html;
    var keep = Array.prototype.some.call(sel.options, function (o) { return o.value === cur; });
    sel.value = keep ? cur : '';
  }

  // 凭证查询列排序状态：默认凭证号倒序（刚录入/号最大在最上）
  S.vSort = { key: 'voucher_no', order: 'desc' };

  function loadVoucherList() {
    var period = $('#qPeriod').value || S.period;
    api('voucher.list', {
      period: period,
      status: $('#qStatus').value,
      approval: $('#qApproval').value,
      user: $('#qMaker').value,
      keyword: $('#qKeyword').value.trim(),
      sort: S.vSort.key,
      order: S.vSort.order,
      page: S.vPage,
      limit: S.vLimit
    }, function (data, res) {
      fillVoucherUsers(res.users || []);
      if (res.page) S.vPage = res.page;
      var count = res.count || 0;
      var apOn = approvalOn();
      // v3.2.2：勾选列只在「待我审批」筛选下出现，普通查询/审批关闭时凭证号前面不放勾选框
      var showChk = apOn && $('#qApproval').value === 'mine';
      var rows = (data || []).map(function (r) {
        var ops = '<a class="ll-link" data-act="view" data-id="' + r.id + '">查看</a>'
          + (canAct('voucher.edit') ? '<a class="ll-link" data-act="copy" data-id="' + r.id + '">复制</a>' : '')
          + '<a class="ll-link" data-act="print" data-id="' + r.id + '">打印</a>';
        var ap = r.approval_status || 'none';
        var step = r.current_step || {};
        if (r.status === 'draft') {
          if (r.mine) {
            if (canAct('voucher.edit')) ops += '<a class="ll-link" data-act="edit" data-id="' + r.id + '">编辑</a>';
            if (canAct('voucher.post')) ops += '<a class="ll-link" data-act="post" data-id="' + r.id + '">记账</a>';
            if (canAct('voucher.delete')) ops += '<a class="ll-link danger" data-act="del" data-id="' + r.id + '">删除</a>';
          } else {
            ops += '<span class="ll-sub">只能查看</span>';
          }
        } else if (r.status === 'posted') {
          if (ap === 'pending') {
            if (r.can_approve && apOn) {
              var apLabel = step.step_type === 'leader' ? '终审' : '审核';
              ops += '<a class="ll-link" data-act="approve" data-id="' + r.id + '" data-step-id="' + (step.id || 0) + '" data-step-type="' + esc(step.step_type || 'finance') + '" data-summary="' + esc(r.summary || '') + '" data-maker="' + esc(r.maker || '') + '">' + apLabel + '</a>';
              ops += '<a class="ll-link danger" data-act="reject" data-id="' + r.id + '" data-step-id="' + (step.id || 0) + '">驳回</a>';
            }
            if (r.can_withdraw && apOn) {
              ops += '<a class="ll-link" data-act="withdraw" data-id="' + r.id + '">撤回</a>';
            }
            if (apOn && r.can_unapprove && !r.can_withdraw) {
              ops += '<a class="ll-link danger" data-act="unapprove" data-id="' + r.id + '">撤销流程</a>';
            }
            if (!r.can_approve && !r.can_withdraw && !r.can_unapprove && !r.mine) ops += '<span class="ll-sub">只能查看</span>';
          } else if (ap === 'approved') {
            if (apOn && r.can_unapprove) {
              ops += '<a class="ll-link danger" data-act="unapprove" data-id="' + r.id + '">撤销流程</a>';
            } else {
              ops += '<span class="ll-sub">已通过锁定</span>';
            }
          } else if (ap === 'rejected') {
            if (apOn && r.can_unapprove) ops += '<a class="ll-link danger" data-act="unapprove" data-id="' + r.id + '">撤销流程</a>';
            if (r.mine) {
              if (canAct('voucher.unpost')) ops += '<a class="ll-link" data-act="unpost" data-id="' + r.id + '">反记账</a>';
              if (canAct('voucher.void')) ops += '<a class="ll-link danger" data-act="void" data-id="' + r.id + '">作废</a>';
            }
          } else {
            if (r.can_submit) {
              ops += '<a class="ll-link" data-act="submit" data-id="' + r.id + '">提交审批</a>';
            }
            if (r.mine) {
              if (canAct('voucher.unpost')) ops += '<a class="ll-link" data-act="unpost" data-id="' + r.id + '">反记账</a>';
              if (canAct('voucher.void')) ops += '<a class="ll-link danger" data-act="void" data-id="' + r.id + '">作废</a>';
            }
            if (!r.can_submit && !r.mine) ops += '<span class="ll-sub">只能查看</span>';
          }
        } else if (r.status === 'void') {
          ops += '<span class="ll-sub">' + esc(r.void_reason) + '</span>';
        }
        var apHtml = '<span class="ll-sub">—</span>';
        if (r.status === 'posted') {
          var tip = r.approval_route ? ('审批路线：' + r.approval_route) : '';
          if (r.approver) tip += (tip ? '；' : '') + '最终审批人：' + r.approver;
          if (r.approval_note) tip += (tip ? '；' : '') + '意见：' + r.approval_note;
          apHtml = '<span class="ll-badge approval ' + ap + '"' + (tip ? ' title="' + esc(tip) + '"' : '') + '>'
            + esc(r.approval_text || APPROVAL_TEXT[ap] || APPROVAL_TEXT.none) + '</span>';
          if (ap === 'pending' && r.approval_current) {
            apHtml += '<div class="ll-sub ll-nowrap" style="margin-top:3px">' + esc(r.approval_current) + '</div>';
          } else if (ap === 'approved' && r.approver) {
            apHtml += '<div class="ll-sub ll-nowrap" style="margin-top:3px">' + esc(r.approver) + '</div>';
          }
        }
        var chk = '';
        if (showChk) {
          if (r.status === 'posted' && ap === 'pending') {
            chk = '<td class="center">' + (r.can_approve
              ? '<input type="checkbox" class="ll-row-check" value="' + r.id + '" title="勾选后可批量审批">'
              : '<span class="ll-sub" title="当前节点不是你审批">—</span>') + '</td>';
          } else {
            chk = '<td class="center"></td>';
          }
        }
        return '<tr>' + chk + '<td class="center">' + (r.voucher_no === '' ? '—' : r.voucher_no) + '</td>' +
          '<td class="center">' + esc(r.voucher_date) + '</td>' +
          '<td>' + esc(r.summary) + '</td>' +
          '<td class="num">' + money(r.amount) + '</td>' +
          '<td class="center">' + (r.line_count || 0) + '</td>' +
          '<td class="center">' + r.attachment + (r.attach_count ? ' <span class="ll-attach-badge" title="电子附件 ' + r.attach_count + ' 个"><i class="layui-icon layui-icon-file"></i></span>' : '') + '</td>' +
          '<td class="center"><span class="ll-badge ' + r.status + '">' + esc(r.status_text) + '</span></td>' +
          '<td class="center">' + apHtml + '</td>' +
          '<td class="center">' + esc(r.maker) + (r.mine ? ' <span class="ll-sub">我</span>' : '') + '</td>' +
          '<td>' + ops + '</td></tr>';
      }).join('');

      var st = S.vSort;
      $('#voucherList').innerHTML = '<table class="ll-table"><thead><tr>' +
        (showChk ? '<th style="width:36px" class="center"><input type="checkbox" id="vAllCheck" title="全选本页可批"></th>' : '') +
        sortHead(st, 'voucher_no', '凭证号', '80px', null, true) +
        sortHead(st, 'date', '日期', '100px', null, true) +
        sortHead(st, 'summary', '摘要', null, null, false) +
        sortHead(st, 'amount', '金额', '110px', 'num', false) +
        sortHead(st, 'lines', '行数', '56px', null, true) +
        sortHead(st, 'attachment', '附单', '60px', null, true) +
        sortHead(st, 'status', '状态', '74px', null, true) +
        sortHead(st, 'approval', '审批', '150px', null, true) +
        sortHead(st, 'maker', '录入人', '90px', null, true) +
        '<th style="width:250px" class="center">操作</th></tr></thead><tbody>' +
        (rows || '<tr><td colspan="' + (showChk ? 11 : 10) + '" class="ll-empty">没有符合条件的凭证</td></tr>') + '</tbody></table>';

      bindSortHeads($('#voucherList'), S.vSort, function () {
        S.vPage = 1;
        loadVoucherList();
      });
      bindBatchChecks();

      var pages = Math.max(1, Math.ceil(count / S.vLimit));
      $('#voucherPager').innerHTML = pagerHtml(S.vPage, pages, count, '张凭证', S.vLimit);
      bindPager($('#voucherPager'), pages, function (p) {
        S.vPage = p;
        loadVoucherList();
      });

      $('#voucherList').querySelectorAll('[data-act]').forEach(function (el) {
        el.addEventListener('click', function () {
          var id = Number(el.getAttribute('data-id'));
          var act = el.getAttribute('data-act');
          if (act === 'copy') { copyVoucher(id); return; }
          if (act === 'print') { window.open('api.php?act=voucher.print&id=' + id, '_blank'); return; }
          if (act === 'view') { openVoucher(id); return; }
          if (act === 'edit') { openVoucher(id); return; }
          if (act === 'post') {
            var postTip = (S.approval && S.approval.enabled)
              ? '记账后凭证号会自动生成，并按当前设置提交审批。'
              : '记账后凭证号会自动生成；当前未启用分级审批。';
            layer.confirm(postTip, { icon: 3, title: '记账确认' }, function (idx) {
              layer.close(idx);
              api('voucher.post', { id: id }, function (res) {
                var msg = '记账成功，凭证号 ' + res.voucher_no;
                if (res.approval && res.approval.route) msg += '；已提交：' + res.approval.route;
                layer.msg(msg, { icon: 1, time: 4500 });
                loadVoucherList();
                refreshNotice();
              });
            });
            return;
          }
          if (act === 'approve') {
            var rsum = el.getAttribute('data-summary') || '该凭证';
            var rmaker = el.getAttribute('data-maker') || '';
            var stepId = Number(el.getAttribute('data-step-id') || 0);
            var stepType = el.getAttribute('data-step-type') || 'finance';
            var stepLabel = stepType === 'leader' ? '单位领导终审' : '财务审核';
            var tip = stepType === 'leader'
              ? '确认单位领导终审通过「' + rsum + '」？终审通过后录入人 ' + rmaker + ' 不能再编辑、反记账或作废。'
              : ((S.approval && S.approval.family)
                ? '确认审核通过「' + rsum + '」？家庭审批只有这一级，通过后录入人 ' + rmaker + ' 不能再编辑、反记账或作废。'
                : '确认财务审核通过「' + rsum + '」？通过后将转单位领导终审。');
            layer.confirm(tip, { icon: 3, title: stepLabel + '通过' }, function (idx) {
              layer.close(idx);
              api('voucher.approve', { id: id, step_id: stepId }, function (res) {
                layer.msg(res && res.approved
                  ? ((S.approval && S.approval.family) ? '审批通过，凭证已锁定（家庭一级审批）' : '审批通过（含终审），凭证已锁定')
                  : '财务审核通过，已转单位领导终审', { icon: 1, time: 3500 });
                loadVoucherList();
                refreshNotice();
              });
            });
            return;
          }
          if (act === 'reject') {
            var rejectStep = Number(el.getAttribute('data-step-id') || 0);
            askReason('驳回凭证', '请填写驳回原因，例如：附件不齐、科目使用错误、金额需复核', function (val) {
              api('voucher.reject', { id: id, step_id: rejectStep, reason: val }, function () {
                layer.msg('已驳回，录入人可反记账修改', { icon: 1 });
                loadVoucherList();
                refreshNotice();
              });
            });
            return;
          }
          if (act === 'withdraw') {
            layer.confirm('撤回后凭证回到未提交状态，可反记账修改或重新提交。确定撤回？', { icon: 3, title: '撤回审批' }, function (idx) {
              layer.close(idx);
              api('voucher.withdraw', { id: id }, function () {
                layer.msg('已撤回审批', { icon: 1 });
                loadVoucherList();
                refreshNotice();
              });
            });
            return;
          }
          if (act === 'submit') {
            api('voucher.submit', { id: id }, function (res) {
              layer.msg('已提交审批：' + (res.route || ''), { icon: 1, time: 4500 });
              loadVoucherList();
              refreshNotice();
            });
            return;
          }
          if (act === 'unapprove') {
            layer.confirm('撤销整个审批流程后，凭证回到未提交状态，录入人可继续修改。仅管理员可操作，确定继续？', { icon: 0, title: '撤销审批流程' }, function (idx) {
              layer.close(idx);
              api('voucher.unapprove', { id: id }, function () {
                layer.msg('已撤销审批流程', { icon: 1 });
                loadVoucherList();
                refreshNotice();
              });
            });
            return;
          }
          if (act === 'unpost') {
            layer.confirm('反记账后该凭证回到草稿状态，凭证号会释放，确定继续？', { icon: 3, title: '反记账' }, function (idx) {
              layer.close(idx);
              api('voucher.unpost', { id: id }, function () { layer.msg('已反记账', { icon: 1 }); loadVoucherList(); refreshNotice(); });
            });
            return;
          }
          if (act === 'del') {
            layer.confirm('删除这张草稿凭证？删除后不可恢复。', { icon: 3, title: '删除确认' }, function (idx) {
              layer.close(idx);
              api('voucher.delete', { id: id }, function () { layer.msg('已删除', { icon: 1 }); loadVoucherList(); refreshNotice(); });
            });
            return;
          }
          if (act === 'void') {
            askReason('作废凭证', '请填写作废原因，例如：重复录入、金额错误、业务取消', function (val) {
              api('voucher.void', { id: id, reason: val }, function () {
                layer.msg('已作废', { icon: 1 });
                loadVoucherList();
                refreshNotice();
              });
            });
            return;
          }
        });
      });
    });
  }

  $('#qSearch').addEventListener('click', function () { S.vPage = 1; loadVoucherList(); });
  $('#qKeyword').addEventListener('keydown', function (e) { if (e.key === 'Enter') { S.vPage = 1; loadVoucherList(); } });
  $('#qPeriod').addEventListener('change', function () { S.vPage = 1; loadVoucherList(); });
  $('#qStatus').addEventListener('change', function () { S.vPage = 1; loadVoucherList(); });
  $('#qApproval').addEventListener('change', function () { S.vPage = 1; loadVoucherList(); });
  $('#qMaker').addEventListener('change', function () { S.vPage = 1; loadVoucherList(); });
  $('#qNew').addEventListener('click', function () { openTab('voucher'); newVoucher(); });

  /* 操作日志筛选 */
  $('#btnLogSearch').addEventListener('click', function () { S.logPage = 1; loadLogs(); });
  $('#logQ').addEventListener('keydown', function (e) { if (e.key === 'Enter') { S.logPage = 1; loadLogs(); } });
  $('#logUser').addEventListener('change', function () { S.logPage = 1; loadLogs(); });
  $('#logCat').addEventListener('change', function () { S.logPage = 1; loadLogs(); });
  $('#btnLogReset').addEventListener('click', function () {
    $('#logUser').value = ''; $('#logCat').value = '';
    $('#logFrom').value = ''; $('#logTo').value = ''; $('#logQ').value = '';
    S.logPage = 1; loadLogs();
  });
  $('#btnLogRefresh').addEventListener('click', function () { loadLogs(); });
  if (window.layui && layui.use) {
    layui.use('laydate', function () {
      layui.laydate.render({ elem: '#logFrom', trigger: 'click' });
      layui.laydate.render({ elem: '#logTo', trigger: 'click' });
    });
  }

  /* ---------------- 会计科目 ---------------- */
  function loadAccounts(cb) {
    api('account.list', {}, function (rows) {
      S.accounts = rows || [];
      S.accMap = {};
      S.accounts.forEach(function (a) { S.accMap[a.id] = a; });
      renderAccounts();
      if (cb) cb();
    });
  }

  function accDepth(a) {
    var d = 0, p = a && a.parent_id, guard = 0;
    while (p && guard < 12) {
      var pa = (S.accMap || {})[p];
      if (!pa) break;
      d++; p = pa.parent_id; guard++;
    }
    return d;
  }

  function accNameCell(a) {
    var depth = accDepth(a);
    var pad = Math.min(depth, 4) * 16;
    var html = '<span style="display:inline-block;padding-left:' + pad + 'px">';
    if (depth > 0) html += '<span class="ll-tree-mark">↳</span> ';
    html += esc(a.name);
    html += '</span>';
    if (Number(a.is_leaf) !== 1) html += ' <span class="ll-badge draft">汇总</span>';
    return html;
  }

  function renderAccounts() {
    var total = S.accounts.length;
    var pages = Math.max(1, Math.ceil(total / S.accountLimit));
    S.accountPage = Math.max(1, Math.min(S.accountPage, pages));
    var from = (S.accountPage - 1) * S.accountLimit;
    var pageRows = S.accounts.slice(from, from + S.accountLimit);
    var rows = pageRows.map(function (a) {
      return '<tr><td>' + esc(a.code) + '</td><td>' + accNameCell(a) + '</td>' +
        '<td class="center">' + esc(a.type_text) + '</td>' +
        '<td class="center">' + esc(a.direction_text) + '</td>' +
        '<td class="num">' + money(a.opening) + '</td>' +
        '<td class="center">' + (a.status === 1 ? '<span class="ll-badge posted">启用</span>' : '<span class="ll-badge void">停用</span>') + '</td>' +
        '<td class="center"><a class="ll-link" data-edit="' + a.id + '">编辑</a>' +
        '<a class="ll-link danger" data-delacc="' + a.id + '">删除</a></td></tr>';
    }).join('');
    if (!rows) rows = '<tr><td colspan="7" class="ll-empty">还没有会计科目，点右上角「新增科目」开始</td></tr>';

    $('#accountList').innerHTML = '<table class="ll-table"><thead><tr>' +
      '<th style="width:110px">科目编码</th><th>科目名称</th><th style="width:100px" class="center">类型</th>' +
      '<th style="width:70px" class="center">方向</th><th style="width:130px" class="num">期初余额</th>' +
      '<th style="width:80px" class="center">状态</th><th style="width:120px" class="center">操作</th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table>';

    $('#accountPager').innerHTML = pagerHtml(S.accountPage, pages, total, '个科目', S.accountLimit);
    bindPager($('#accountPager'), pages, function (p) { S.accountPage = p; renderAccounts(); });

    $('#accountList').querySelectorAll('[data-edit]').forEach(function (el) {
      el.addEventListener('click', function () { accountDialog(Number(el.getAttribute('data-edit'))); });
    });
    $('#accountList').querySelectorAll('[data-delacc]').forEach(function (el) {
      el.addEventListener('click', function () {
        var id = Number(el.getAttribute('data-delacc'));
        layer.confirm('删除科目「' + esc(S.accMap[id].code + ' ' + S.accMap[id].name) + '」？有发生额或子科目的科目不能删除。', { icon: 3, title: '删除科目' }, function (idx) {
          layer.close(idx);
          api('account.delete', { id: id }, function () { layer.msg('已删除', { icon: 1 }); loadAccounts(); });
        });
      });
    });
  }

  /* ---------------- 期初余额 ---------------- */
  function loadOpening(page) {
    if (page) S.openingPage = page;
    $('#btnSaveOpening').disabled = !canAct('opening.edit');
    $('#btnSaveOpening').title = canAct('opening.edit') ? '' : '当前账号没有「编辑期初」权限';
    api('opening.list', { page: S.openingPage, limit: S.openingLimit }, function (d) {
      S.openingPage = Math.max(1, parseInt(d.page, 10) || 1);
      S.openingLimit = Math.max(5, Math.min(100, parseInt(d.limit, 10) || S.openingLimit));
      S.openingTotals = { debit: n(d.open_debit), credit: n(d.open_credit) };
      S.openingBase = {};
      (d.accounts || []).forEach(function (a) {
        S.openingBase[a.id] = {
          dir: Number(a.direction) === 2 ? 'credit' : 'debit',
          value: n(a.opening)
        };
      });

      var rows = (d.accounts || []).map(function (a) {
        return '<tr data-id="' + a.id + '">' +
          '<td>' + esc(a.code) + '</td>' +
          '<td>' + esc(a.name) + (a.parent_name ? ' <span class="ll-sub">（' + esc(a.parent_name) + ' 下级）</span>' : '') + '</td>' +
          '<td class="center">' + esc(a.type_text || a.type) + '</td>' +
          '<td class="center">' + (Number(a.direction) === 2 ? '贷' : '借') + '</td>' +
          '<td class="num"><input class="layui-input ll-open-input" data-id="' + a.id + '" data-dir="' + (Number(a.direction) === 2 ? 'credit' : 'debit') + '" value="' + money(a.opening) + '"></td>' +
          '<td class="num">' + money(a.ytd_debit) + '</td>' +
          '<td class="num">' + money(a.ytd_credit) + '</td>' +
          '</tr>';
      }).join('');
      if (!rows) rows = '<tr><td colspan="7" class="ll-empty">还没有会计科目，请先到「基础档案 → 会计科目」新增</td></tr>';

      $('#openingTable').innerHTML = '<table class="ll-table"><thead><tr>' +
        '<th style="width:110px">科目编码</th><th>科目名称</th><th style="width:100px" class="center">类型</th>' +
        '<th style="width:60px" class="center">方向</th><th style="width:150px" class="num">期初余额</th>' +
        '<th style="width:130px" class="num">本年累计借方</th><th style="width:130px" class="num">本年累计贷方</th>' +
        '</tr></thead><tbody>' + rows + '</tbody><tfoot id="openingFoot"></tfoot></table>';

      var pages = Math.max(1, parseInt(d.pages, 10) || 1);
      $('#openingPager').innerHTML = pagerHtml(S.openingPage, pages, d.total, '个科目', S.openingLimit);
      bindPager($('#openingPager'), pages, function (p) { loadOpening(p); });

      $('#openingTable').querySelectorAll('.ll-open-input').forEach(function (el) {
        el.addEventListener('input', recalcOpening);
        el.addEventListener('blur', function () { el.value = money(el.value); recalcOpening(); });
      });
      recalcOpening();
    });
  }

  function recalcOpening() {
    // 分页后页面上只显示当前页，但合计必须是全部科目的合计：
    // 以服务端返回的全量合计为基准，再加上当前页的修改差额。
    var dr = S.openingTotals.debit, cr = S.openingTotals.credit;
    document.querySelectorAll('#openingTable .ll-open-input').forEach(function (el) {
      var id = Number(el.getAttribute('data-id'));
      var b = S.openingBase[id];
      if (!b) return;
      var v = Math.round(n(el.value) * 100) / 100;
      var delta = Math.round((v - b.value) * 100) / 100;
      if (b.dir === 'credit') { cr += delta; } else { dr += delta; }
    });
    dr = Math.round(dr * 100) / 100;
    cr = Math.round(cr * 100) / 100;
    var diff = Math.round((dr - cr) * 100) / 100;
    var ok = Math.abs(diff) < 0.005;

    $('#openingHint').innerHTML = '填好后点「保存期初」。当前合计（全部科目）：借方 <b>' + money(dr) + '</b>，贷方 <b>' + money(cr) + '</b>，' +
      (ok ? '<span class="ok">借贷平衡</span>' : '<span class="bad">账不平，差额 ' + money(diff) + '</span>');

    var foot = $('#openingFoot');
    if (foot) {
      foot.innerHTML = '<tr class="total"><td colspan="4">全部科目合计</td>' +
        '<td class="num">' + money(dr) + ' / ' + money(cr) + '</td>' +
        '<td colspan="2" class="num">' + (ok ? '借贷平衡' : '差额 ' + money(diff)) + '</td></tr>';
    }
  }

  function saveOpening() {
    var items = [];
    document.querySelectorAll('#openingTable .ll-open-input').forEach(function (el) {
      items.push({ id: Number(el.getAttribute('data-id')), opening: n(el.value) });
    });
    if (!items.length) { layer.msg('请先加载科目', { icon: 2 }); return; }
    api('opening.save', { items: items }, function (d) {
      layer.msg('期初余额已保存（当前页）', { icon: 1 });
      loadAccountsIntoState(function () { loadOpening(S.openingPage); });
    });
  }

  $('#btnSaveOpening').addEventListener('click', saveOpening);

  function accountDialog(id) {
    var a = id ? S.accMap[id] : null;
    var parents = S.accounts.filter(function (x) { return !a || x.id !== a.id; });
    var parentOptions = '<option value="0">（无，作为一级科目）</option>' + parents.map(function (x) {
      var mark = accDepth(x) > 0 ? '　↳ ' : '';
      return '<option value="' + x.id + '"' + (a && a.parent_id === x.id ? ' selected' : '') + '>' + esc(x.code + ' ' + mark + x.name) + '</option>';
    }).join('');

    var typeOptions = Object.keys(TYPE_TEXT).map(function (t) {
      return '<option value="' + t + '"' + (a && a.type === t ? ' selected' : '') + '>' + TYPE_TEXT[t] + '</option>';
    }).join('');

    var dir = a ? a.direction : 1;
    var dirOptions = '<option value="1"' + (dir === 1 ? ' selected' : '') + '>借（借方余额）</option>' +
      '<option value="2"' + (dir === 2 ? ' selected' : '') + '>贷（贷方余额）</option>';

    var html = '<div class="ll-dlg">' +
      '<div class="ll-form-row"><label>科目编码</label><input id="dlgCode" class="layui-input" value="' + esc(a ? a.code : '') + '" placeholder="如 1001"></div>' +
      '<div class="ll-form-row"><label>科目名称</label><input id="dlgName" class="layui-input" value="' + esc(a ? a.name : '') + '" placeholder="如 库存现金"></div>' +
      '<div class="ll-form-row"><label>科目类型</label><select id="dlgType" class="layui-input">' + typeOptions + '</select></div>' +
      '<div class="ll-form-row"><label>余额方向</label><select id="dlgDirection" class="layui-input">' + dirOptions + '</select></div>' +
      '<div class="ll-form-row"><label>上级科目</label><div><select id="dlgParent" class="layui-input">' + parentOptions + '</select>' +
      '<div class="ll-form-tip">选了上级科目，它就是二级（或更深）明细科目；上级会自动变成「汇总」科目，凭证只能选明细科目记账。</div></div></div>' +
      '<div class="ll-form-row"><label>期初余额</label><input id="dlgOpening" class="layui-input" value="' + (a ? money(a.opening) : '0.00') + '"></div>' +
      '<div class="ll-form-row"><label>状态</label><select id="dlgStatus" class="layui-input">' +
      '<option value="1"' + (!a || a.status === 1 ? ' selected' : '') + '>启用</option>' +
      '<option value="0"' + (a && a.status === 0 ? ' selected' : '') + '>停用</option></select></div>' +
      '<div class="ll-hint">期初余额按科目方向填写正数（负债、权益、收入类填贷方余额）。</div>' +
      '</div>';

    layer.open({
      type: 1,
      title: (a ? '编辑科目' : '新增科目'),
      area: ['440px', '520px'],
      content: html,
      success: function () {
        // 切换科目类型时，按会计惯例给一个默认方向（可再手工改，供累计折旧等备抵科目使用）
        $('#dlgType').addEventListener('change', function () {
          var t = this.value;
          $('#dlgDirection').value = (t === 'asset' || t === 'expense') ? '1' : '2';
        });
      },
      btn: ['保存', '取消'],
      yes: function (idx) {
        var payload = {
          id: a ? a.id : 0,
          code: $('#dlgCode').value.trim(),
          name: $('#dlgName').value.trim(),
          type: $('#dlgType').value,
          direction: Number($('#dlgDirection').value || 1),
          parent_id: Number($('#dlgParent').value || 0),
          opening: $('#dlgOpening').value,
          status: Number($('#dlgStatus').value)
        };
        api('account.save', payload, function () {
          layer.close(idx);
          layer.msg('保存成功', { icon: 1 });
          loadAccounts(function () {
            if (S.tab === 'voucher') refreshEntryAccounts();
            if (S.tab === 'detail') fillDetailAccounts();
          });
        });
      }
    });
  }

  $('#btnAddAccount').addEventListener('click', function () {
    if (S.readonly) { layer.msg('只读账号不能维护科目', { icon: 2 }); return; }
    accountDialog(0);
  });

  /* ---------------- 科目余额表 ---------------- */
  function loadTrial() {
    var period = $('#rTrialPeriod').value || S.period;
    api('report.trial', { period: period }, function (d) {
      var rows = (d.rows || []).map(function (r) {
        return '<tr><td>' + esc(r.code) + '</td><td>' + esc(r.name) + '</td>' +
          '<td class="center ll-sub">' + esc(r.type_text) + '</td>' +
          '<td class="num">' + (n(r.open_d) ? money(r.open_d) : '') + '</td>' +
          '<td class="num">' + (n(r.open_c) ? money(r.open_c) : '') + '</td>' +
          '<td class="num">' + (n(r.debit) ? money(r.debit) : '') + '</td>' +
          '<td class="num">' + (n(r.credit) ? money(r.credit) : '') + '</td>' +
          '<td class="num">' + (n(r.end_d) ? money(r.end_d) : '') + '</td>' +
          '<td class="num">' + (n(r.end_c) ? money(r.end_c) : '') + '</td></tr>';
      }).join('');
      var t = d.total || {};
      $('#trialTable').innerHTML = '<table class="ll-table"><thead><tr>' +
        '<th style="width:100px">科目编码</th><th>科目名称</th><th style="width:90px" class="center">类型</th>' +
        '<th style="width:110px" class="num">期初借方</th><th style="width:110px" class="num">期初贷方</th>' +
        '<th style="width:120px" class="num">本期借方</th><th style="width:120px" class="num">本期贷方</th>' +
        '<th style="width:110px" class="num">期末借方</th><th style="width:110px" class="num">期末贷方</th>' +
        '</tr></thead><tbody>' + (rows || '<tr><td colspan="9" class="ll-empty">本期没有发生额</td></tr>') +
        '<tr class="total"><td colspan="3">合计</td>' +
        '<td class="num">' + money(t.open_d) + '</td><td class="num">' + money(t.open_c) + '</td>' +
        '<td class="num">' + money(t.debit) + '</td><td class="num">' + money(t.credit) + '</td>' +
        '<td class="num">' + money(t.end_d) + '</td><td class="num">' + money(t.end_c) + '</td></tr>' +
        '</tbody></table>';

      $('#trialHint').innerHTML = '会计期间 ' + esc(d.period) +
        (d.balanced
          ? ' <span class="ok">✔ 借贷平衡：本期借方合计 = 贷方合计 ' + money(t.debit) + '</span>'
          : ' <span class="bad">✘ 借贷不平衡，请检查凭证数据</span>');
    });
  }
  $('#rTrialPeriod').addEventListener('change', loadTrial);

  /* ---------------- 明细账 ---------------- */
  function fillDetailAccounts() {
    var sel = $('#rDetailAccount');
    var cur = sel.value;
    var leaves = S.accounts.filter(function (a) { return a.is_leaf === 1; });
    sel.innerHTML = '<option value="">选择科目</option>' + leaves.map(function (a) {
      return '<option value="' + a.id + '">' + esc(a.code + ' ' + a.name) + '</option>';
    }).join('');
    if (cur) sel.value = cur;
    else if (leaves.length) {
      var cash = leaves.filter(function (a) { return a.code === '1001'; })[0];
      sel.value = cash ? cash.id : leaves[0].id;
    }
  }

  // 明细账排序状态（v3.2.5）：默认按日期正序（老账页习惯），点表头可切换
  S.detailSort = { key: 'date', order: 'asc' };
  var DETAIL_SORT_LABEL = { date: '日期', no: '凭证号', summary: '摘要', debit: '借方金额', credit: '贷方金额' };

  function loadDetail(page) {
    var accId = Number($('#rDetailAccount').value || 0);
    var period = $('#rDetailPeriod').value || S.period;
    if (page) S.detailPage = page;
    if (!accId) {
      $('#detailTable').innerHTML = '<div class="ll-empty">请选择要查看的会计科目</div>';
      $('#detailInfo').textContent = '';
      $('#detailPager').innerHTML = '';
      return;
    }
    api('report.detail', {
      account_id: accId, period: period, page: S.detailPage, limit: S.detailLimit,
      sort: S.detailSort.key, order: S.detailSort.order
    }, function (d) {
      S.detailPage = d.page || 1;
      var rows = (d.rows || []).map(function (r) {
        return '<tr><td class="center">' + esc(r.voucher_date) + '</td>' +
          '<td class="center">' + (r.voucher_no === '' ? '—' : r.voucher_no) + '</td>' +
          '<td>' + esc(r.summary) + '</td>' +
          '<td class="num">' + (n(r.debit) ? money(r.debit) : '') + '</td>' +
          '<td class="num">' + (n(r.credit) ? money(r.credit) : '') + '</td>' +
          '<td class="center">' + esc(r.direction) + '</td>' +
          '<td class="num">' + money(r.balance) + '</td></tr>';
      }).join('');

      $('#detailInfo').innerHTML = '科目：' + esc(d.account) + ' ｜ 期间：' + esc(d.period) +
        ' ｜ 期初余额：' + esc(d.open_dir) + ' ' + money(d.opening) +
        ' ｜ 期末余额：' + esc(d.end_dir) + ' ' + money(d.ending) +
        (S.detailSort.key !== 'date'
          ? ' ｜ <span class="ll-muted">当前按「' + DETAIL_SORT_LABEL[S.detailSort.key] + '」'
            + (S.detailSort.order === 'asc' ? '正序' : '倒序') + '排列，余额列按该行序累计，期末余额不变</span>'
          : '');

      $('#detailTable').innerHTML = '<table class="ll-table"><thead><tr>' +
        sortHead(S.detailSort, 'date', '日期', '110px', null, true) +
        sortHead(S.detailSort, 'no', '凭证号', '80px', null, true) +
        sortHead(S.detailSort, 'summary', '摘要', '') +
        sortHead(S.detailSort, 'debit', '借方', '120px', 'num') +
        sortHead(S.detailSort, 'credit', '贷方', '120px', 'num') +
        '<th style="width:60px" class="center">方向</th><th style="width:130px" class="num">余额</th>' +
        '</tr></thead><tbody>' +
        '<tr class="section"><td colspan="6">' + ((d.page || 1) > 1 ? '承前页' : '期初余额') + '</td><td class="num">' + esc(((d.page || 1) > 1 && d.page_open_dir) ? d.page_open_dir : d.open_dir) + ' ' + money(((d.page || 1) > 1 && d.page_opening !== undefined) ? d.page_opening : d.opening) + '</td></tr>' +
        (rows || '<tr><td colspan="7" class="ll-empty">本期该科目没有发生额</td></tr>') +
        '<tr class="total"><td colspan="3">本期合计</td>' +
        '<td class="num">' + money(d.total_debit) + '</td><td class="num">' + money(d.total_credit) + '</td>' +
        '<td class="center">' + esc(d.end_dir) + '</td><td class="num">' + money(d.ending) + '</td></tr>' +
        '</tbody></table>';

      var pages = d.pages || 1;
      var cur = d.page || 1;
      var total = d.total || 0;
      $('#detailPager').innerHTML = pagerHtml(cur, pages, total, '行发生额', S.detailLimit);
      bindPager($('#detailPager'), pages, function (p) { loadDetail(p); });
      bindSortHeads($('#detailTable'), S.detailSort, function () { loadDetail(1); });
    });
  }
  $('#rDetailAccount').addEventListener('change', function () { S.detailPage = 1; loadDetail(); });
  $('#rDetailPeriod').addEventListener('change', function () { S.detailPage = 1; loadDetail(); });

  /* ---------------- 资产负债表 ---------------- */
  function loadBalance() {
    var period = $('#rBalancePeriod').value || S.period;
    api('report.balance', { period: period }, function (d) {
      function line(label, amount, cls) {
        return '<tr' + (cls ? ' class="' + cls + '"' : '') + '><td>' + esc(label) + '</td><td class="num">' + money(amount) + '</td></tr>';
      }
      var assets = (d.assets || []).map(function (r) { return line(r.code + ' ' + r.name, r.amount); }).join('');
      var liabs = (d.liabilities || []).map(function (r) { return line(r.code + ' ' + r.name, r.amount); }).join('');
      var eq = (d.equity || []).map(function (r) { return line(r.code + ' ' + r.name, r.amount); }).join('');

      $('#balanceTable').innerHTML = '<table class="ll-table"><thead><tr>' +
        '<th>项目</th><th style="width:180px" class="num">期末余额</th></tr></thead><tbody>' +
        '<tr class="section"><td colspan="2">资产</td></tr>' + (assets || '<tr><td class="ll-sub">无余额</td><td></td></tr>') +
        '<tr class="total"><td>资产合计</td><td class="num">' + money(d.asset_total) + '</td></tr>' +
        '<tr class="section"><td colspan="2">负债</td></tr>' + (liabs || '<tr><td class="ll-sub">无余额</td><td></td></tr>') +
        '<tr class="total"><td>负债合计</td><td class="num">' + money(d.liab_total) + '</td></tr>' +
        '<tr class="section"><td colspan="2">所有者权益</td></tr>' + (eq || '<tr><td class="ll-sub">无余额</td><td></td></tr>') +
        '<tr class="total"><td>所有者权益合计</td><td class="num">' + money(d.equity_total) + '</td></tr>' +
        '<tr class="total"><td>负债和所有者权益总计</td><td class="num">' + money(d.liab_equity_total) + '</td></tr>' +
        '</tbody></table>';

      $('#balanceHint').innerHTML = '会计期间 ' + esc(d.period) +
        (d.balanced
          ? ' <span class="ok">✔ 资产负债表平衡：资产 ' + money(d.asset_total) + ' = 负债和所有者权益 ' + money(d.liab_equity_total) + '</span>'
          : ' <span class="bad">✘ 不平衡，差额 ' + money(d.diff) + '，通常是期初余额未按借贷平衡录入</span>');
    });
  }
  $('#rBalancePeriod').addEventListener('change', loadBalance);

  /* ---------------- 利润表 ---------------- */
  function loadProfit() {
    var period = $('#rProfitPeriod').value || S.period;
    api('report.profit', { period: period }, function (d) {
      function rows(list) {
        return (list || []).map(function (r) {
          return '<tr><td>' + esc(r.code + ' ' + r.name) + '</td><td class="num">' + money(r.cur) + '</td><td class="num">' + money(r.ytd) + '</td></tr>';
        }).join('');
      }
      $('#profitTable').innerHTML = '<table class="ll-table"><thead><tr>' +
        '<th>项目</th><th style="width:160px" class="num">本期金额</th><th style="width:160px" class="num">本年累计</th>' +
        '</tr></thead><tbody>' +
        '<tr class="section"><td colspan="3">一、收入</td></tr>' + (rows(d.incomes) || '<tr><td class="ll-sub">本期无收入</td><td></td><td></td></tr>') +
        '<tr class="total"><td>收入合计</td><td class="num">' + money(d.income_cur) + '</td><td class="num">' + money(d.income_ytd) + '</td></tr>' +
        '<tr class="section"><td colspan="3">二、费用</td></tr>' + (rows(d.expenses) || '<tr><td class="ll-sub">本期无费用</td><td></td><td></td></tr>') +
        '<tr class="total"><td>费用合计</td><td class="num">' + money(d.expense_cur) + '</td><td class="num">' + money(d.expense_ytd) + '</td></tr>' +
        '<tr class="total"><td>三、利润（收入 - 费用）</td><td class="num">' + money(d.profit_cur) + '</td><td class="num">' + money(d.profit_ytd) + '</td></tr>' +
        '</tbody></table>';
      $('#profitHint').textContent = '会计期间 ' + d.period + ' ｜ 收入、费用按本期发生额与本年累计发生额列示（未做年末结转时即为本年利润）。';
    });
  }
  $('#rProfitPeriod').addEventListener('change', loadProfit);

  /* ---------------- 期末处理 ---------------- */
  function loadPeriods(page) {
    if (page) S.periodPage = page;
    var canAdd = canAct('period.close');
    $('#btnAddPeriod').disabled = !canAdd;
    $('#btnAddPeriod').title = canAdd ? '' : '当前账号没有「期末结账」操作权限';

    api('period.list', { page: S.periodPage || 1, limit: S.periodLimit || 20 }, function (d) {
      S.periodPage = d.page || 1;
      S.periodLimit = d.limit || S.periodLimit || 20;
      var html = (d.rows || []).map(function (r) {
        var ops = '';
        if (r.status === 'open' && canAct('period.close')) {
          ops = '<a class="ll-link" data-close="' + r.period + '">结账</a>';
        } else if (r.status === 'closed' && canAct('period.reopen')) {
          ops = '<a class="ll-link danger" data-reopen="' + r.period + '">反结账</a>';
        }
        var type = r.period_type || 'current';
        var typeText = r.type_text || { past: '历史月份', current: '本月', future: '未来月份' }[type];
        var typeCls = { past: 'past', current: 'posted', future: 'draft' }[type] || '';
        return '<tr><td class="center">' + esc(r.period) + '</td>' +
          '<td class="center"><span class="ll-badge ' + typeCls + '">' + esc(typeText) + '</span></td>' +
          '<td class="center">' + r.voucher_count + '</td>' +
          '<td class="center">' + (r.status === 'closed' ? '<span class="ll-badge void">已结账</span>' : '<span class="ll-badge posted">未结账</span>') + '</td>' +
          '<td class="center ll-sub">' + esc(r.closed_at || '') + '</td>' +
          '<td class="center">' + ops + '</td></tr>';
      }).join('');
      if (!html) {
        html = '<tr><td colspan="6" class="center ll-sub">还没有会计期间，点右上角「新增会计期间」建立第一个期间。</td></tr>';
      }

      $('#periodList').innerHTML = '<table class="ll-table"><thead><tr>' +
        '<th style="width:120px" class="center">会计期间</th><th style="width:110px" class="center">月份类型</th>' +
        '<th style="width:90px" class="center">凭证数</th><th style="width:100px" class="center">状态</th>' +
        '<th style="width:180px" class="center">结账时间</th><th style="width:100px" class="center">操作</th>' +
        '</tr></thead><tbody>' + html + '</tbody></table>';

      var pages = d.pages || 1;
      $('#periodPager').innerHTML = pagerHtml(d.page, pages, d.total || 0, '个会计期间', S.periodLimit);
      bindPager($('#periodPager'), pages, function (p) {
        S.periodPage = p;
        loadPeriods();
      });

      $('#periodList').querySelectorAll('[data-close]').forEach(function (el) {
        el.addEventListener('click', function () {
          var p = el.getAttribute('data-close');
          layer.confirm('确定对 ' + p + ' 期间结账？结账后该期间凭证不能再修改，并自动生成下一个期间。', { icon: 3, title: '结账确认' }, function (idx) {
            layer.close(idx);
            api('period.close', { period: p }, function (d) {
              layer.msg('结账完成，下一期间 ' + d.next, { icon: 1 });
              refreshPeriods(function () { loadPeriods(); });
            });
          });
        });
      });
      $('#periodList').querySelectorAll('[data-reopen]').forEach(function (el) {
        el.addEventListener('click', function () {
          var p = el.getAttribute('data-reopen');
          layer.confirm('反结账会把 ' + p + ' 期间恢复为未结账，只有管理员可以操作。继续？', { icon: 3, title: '反结账' }, function (idx) {
            layer.close(idx);
            api('period.reopen', { period: p }, function () {
              layer.msg('已反结账', { icon: 1 });
              refreshPeriods(function () { loadPeriods(); });
            });
          });
        });
      });
    });
  }

  function monthAdd(p, n) {
    var y = parseInt(p.slice(0, 4), 10), m = parseInt(p.slice(5, 7), 10) + n;
    while (m > 12) { y++; m -= 12; }
    while (m < 1) { y--; m += 12; }
    return y + '-' + ('0' + m).slice(-2);
  }

  function openPeriodDlg() {
    var latest = (S.periods && S.periods[0]) ? S.periods[0].period : (new Date().getFullYear() + '-' + ('0' + (new Date().getMonth() + 1)).slice(-2));
    var def = monthAdd(latest, 1);
    var html = '<div class="ll-dlg">' +
      '<div class="ll-form-row"><label>会计年月</label>' +
        '<input type="text" id="newPeriodMonth" class="layui-input ll-w240" value="' + esc(def) + '" placeholder="YYYY-MM" autocomplete="off"></div>' +
      '<div class="ll-rule-hint" style="line-height:1.8">' +
        '新期间默认为「未结账」，可直接录入凭证。可以补建历史月份，也可以提前预建未来月份；已存在的期间不会重复创建。<br>' +
        '创建后到「凭证录入」或「凭证查询」的会计期间下拉里选择它即可。' +
      '</div></div>';

    layer.open({
      type: 1,
      title: '新增会计期间',
      area: ['460px', 'auto'],
      content: html,
      btn: ['创建', '取消'],
      success: function (layero) {
        layui.use('laydate', function () {
          layui.laydate.render({
            elem: '#newPeriodMonth', type: 'month', format: 'yyyy-MM', value: def, trigger: 'click'
          });
        });
        setTimeout(function () {
          var input = layero.find('#newPeriodMonth')[0];
          if (input && input.focus) input.focus();
        }, 80);
      },
      yes: function (index, layero) {
        var p = ($('#newPeriodMonth') && $('#newPeriodMonth').value || '').trim();
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(p)) {
          layer.msg('请选择正确的会计年月（YYYY-MM）', { icon: 2 });
          return;
        }
        api('period.create', { period: p }, function (d) {
          layer.close(index);
          if (d.created) {
            layer.msg('已创建会计期间 ' + d.period + '（未结账）', { icon: 1, time: 3000 });
          } else {
            layer.msg('会计期间 ' + d.period + ' 已存在（' + (d.status === 'closed' ? '已结账' : '未结账') + '），未重复创建', { icon: 1, time: 3000 });
          }
          S.periodPage = 1;
          refreshPeriods(function () { loadPeriods(); });
        });
      }
    });
  }

  /* ---------------- 系统设置 ---------------- */
  function fillApprovalUserSelect(sel, users, selected) {
    var html = '<option value="0">请选择</option>';
    var found = false;
    (users || []).forEach(function (u) {
      if (u.status !== 1 || (u.role !== 'admin' && u.role !== 'accountant')) return;
      var label = (u.real_name || u.username) + '（' + u.username + ' · ' + (ROLE_TEXT[u.role] || u.role) + '）';
      html += '<option value="' + u.id + '">' + esc(label) + '</option>';
      if (Number(u.id) === Number(selected)) found = true;
    });
    if (selected && !found) {
      html += '<option value="' + selected + '">账号 #' + selected + '（已停用或不存在，请重新选择）</option>';
    }
    sel.innerHTML = html;
    sel.value = selected ? String(selected) : '0';
  }

  // ---------------- 审批方式（三选一） ----------------
  function currentApprovalMode() {
    var el = document.querySelector('input[name="approvalMode"]:checked');
    return el ? el.value : 'off';
  }

  function setApprovalModeUI(mode, allowSelf, enabled) {
    if (!/^(off|family|unit)$/.test(mode)) mode = enabled ? 'unit' : 'off';
    document.querySelectorAll('input[name="approvalMode"]').forEach(function (el) {
      el.checked = (el.value === mode);
    });
    $('#setApprovalAllowSelf').checked = (allowSelf !== false);
    S.approvalAllowSelfTouched = false;
    refreshApprovalModeRows();
  }

  function refreshApprovalModeRows() {
    var mode = currentApprovalMode();
    var rowFinance = $('#rowApprovalFinance');
    var rowSelf = $('#rowApprovalSelf');
    var rowLeader = $('#rowApprovalLeader');
    var rowThr = $('#rowApprovalThreshold');
    var hint = $('#approvalModeHint');
    var rule = $('#approvalRuleHint');
    if (rowFinance) rowFinance.style.display = (mode === 'off') ? 'none' : '';
    if (rowSelf) rowSelf.style.display = (mode === 'off') ? 'none' : '';
    if (rowLeader) rowLeader.style.display = (mode === 'unit') ? '' : 'none';
    if (rowThr) rowThr.style.display = (mode === 'unit') ? '' : 'none';
    if (hint) {
      hint.className = 'll-approval-hint ' + mode;
      hint.innerHTML = mode === 'off'
        ? '<b>不需要审批</b>：记账即定稿，凭证查询、凭证详情、工作台都不再出现「提交审批 / 审核 / 驳回 / 批量审批」等按钮，审批筛选也能正常看历史记录。'
        : (mode === 'family'
          ? '<b>家庭审批</b>：记账后自动进入一级「财务审核」，审核通过即定稿，不设领导终审、不看金额阈值；适合家庭/小团队。'
          : '<b>单位审批</b>：财务审核 → 金额达到阈值时再加单位领导终审；财务与领导必须分别指定且不能是同一人。');
    }
    if (rule) {
      rule.textContent = mode === 'off'
        ? '保存为「不需要审批」时，系统会自动结束在途审批（相关凭证回到未提交状态）；已通过/已驳回的凭证保留审批痕迹，只作只读展示。'
        : (mode === 'family'
          ? '审批顺序：财务审核（一级，审核通过即定稿）。驳回后录入人可反记账修改，重新提交会生成新一轮审批。'
          : '审批顺序：财务审核 →（金额≥阈值时）单位领导终审。财务审核人与单位领导不能是同一人；驳回后录入人可反记账修改。');
    }
  }

  function loadSetting() {
    api('me', {}, function (d) {
      $('#setCompany').value = d.company_name || '';
      $('#setTitlePrefix').value = d.title_prefix || '';
      $('#setCopyright').value = d.copyright_text || '';
      $('#setIcp').value = d.icp_no || '';
      $('#setPolice').value = d.police_no || '';
      $('#setLockMinutes').value = d.lock_minutes || 10;
      $('#setTabMax').value = d.tab_max || 8;
      var ps = d.page_sizes || {};
      $('#setPageSizeAccount').value = ps.account || 20;
      $('#setPageSizeOpening').value = ps.opening || 20;
      $('#setPageSizeVoucher').value = ps.voucher || 20;
      $('#setPageSizeDetail').value = ps.detail || 20;
      $('#setPageSizePeriod').value = ps.period || 20;
      $('#setPageSizeLog').value = ps.log || 20;
      $('#setPageSizeBackup').value = ps.backup || 20;
      if ($('#setPageSizeUser')) $('#setPageSizeUser').value = ps.user || 20;
      S.userLimit = ps.user || 20;
      $('#setCaptcha').checked = (d.login_captcha !== 0);
      $('#setNoRule').value = d.voucher_no_rule || '{SEQ}';
      var ap = d.approval || {};
      setApprovalModeUI(ap.mode || (ap.enabled ? 'unit' : 'off'), ap.allow_self !== false, !!ap.enabled);
      $('#setApprovalThreshold').value = ap.threshold || '5000.00';
      api('users.list', { all: 1 }, function (rows) {
        fillApprovalUserSelect($('#setApprovalFinance'), rows, ap.finance_uid || 0);
        fillApprovalUserSelect($('#setApprovalLeader'), rows, ap.leader_uid || 0);
      }, function () {
        fillApprovalUserSelect($('#setApprovalFinance'), [], ap.finance_uid || 0);
        fillApprovalUserSelect($('#setApprovalLeader'), [], ap.leader_uid || 0);
      });
      rulePreview();
      var canSetting = canAct('setting.save');
      $('#btnSaveCompany').disabled = !canSetting;
      $('#btnSaveCompany').title = canSetting ? '' : '当前账号没有「保存系统设置」权限';
    });
  }
  document.querySelectorAll('input[name="approvalMode"]').forEach(function (el) {
    el.addEventListener('change', function () {
      refreshApprovalModeRows();
      // 未手动改过「本人审核」时，按模式给默认值：家庭默认允许自审，单位默认不允许
      if (!S.approvalAllowSelfTouched) {
        $('#setApprovalAllowSelf').checked = (currentApprovalMode() === 'family');
      }
    });
  });
  $('#setApprovalAllowSelf').addEventListener('change', function () {
    S.approvalAllowSelfTouched = true;
  });

  $('#btnSaveCompany').addEventListener('click', function () {
    var p = {
      company_name: $('#setCompany').value.trim(),
      title_prefix: $('#setTitlePrefix').value.trim(),
      copyright_text: $('#setCopyright').value.trim(),
      icp_no: $('#setIcp').value.trim(),
      police_no: $('#setPolice').value.trim(),
      lock_minutes: $('#setLockMinutes').value,
      tab_max: $('#setTabMax').value,
      page_size_account: $('#setPageSizeAccount').value,
      page_size_opening: $('#setPageSizeOpening').value,
      page_size_voucher: $('#setPageSizeVoucher').value,
      page_size_detail: $('#setPageSizeDetail').value,
      page_size_period: $('#setPageSizePeriod').value,
      page_size_log: $('#setPageSizeLog').value,
      page_size_backup: $('#setPageSizeBackup').value,
      page_size_user: $('#setPageSizeUser').value,
      login_captcha: $('#setCaptcha').checked ? 1 : 0,
      voucher_no_rule: $('#setNoRule').value.trim(),
      approval_mode: currentApprovalMode(),
      approval_allow_self: $('#setApprovalAllowSelf').checked ? 1 : 0,
      approval_finance_uid: Number($('#setApprovalFinance').value || 0),
      approval_leader_uid: Number($('#setApprovalLeader').value || 0),
      approval_leader_threshold: $('#setApprovalThreshold').value
    };
    if (!p.company_name) { layer.msg('公司名称不能为空', { icon: 2 }); return; }
    var m = parseInt(p.lock_minutes, 10);
    if (!(m >= 1 && m <= 120)) { layer.msg('锁屏空闲分钟数应在 1 ～ 120 之间', { icon: 2 }); return; }
    var tm = parseInt(p.tab_max, 10);
    if (!(tm >= 3 && tm <= 20)) { layer.msg('标签页数量上限应在 3 ～ 20 个之间', { icon: 2 }); return; }
    var pa = parseInt(p.page_size_account, 10);
    var po = parseInt(p.page_size_opening, 10);
    var pv = parseInt(p.page_size_voucher, 10);
    var pd = parseInt(p.page_size_detail, 10);
    var pp = parseInt(p.page_size_period, 10);
    var pl = parseInt(p.page_size_log, 10);
    var pb = parseInt(p.page_size_backup, 10);
    var pu = parseInt(p.page_size_user, 10);
    if (!(pa >= 5 && pa <= 100)) { layer.msg('会计科目每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(po >= 5 && po <= 100)) { layer.msg('期初余额每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(pv >= 5 && pv <= 100)) { layer.msg('凭证每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(pd >= 5 && pd <= 100)) { layer.msg('明细账每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(pp >= 5 && pp <= 100)) { layer.msg('期末处理每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(pl >= 5 && pl <= 100)) { layer.msg('操作日志每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(pb >= 5 && pb <= 100)) { layer.msg('备份列表每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!(pu >= 5 && pu <= 100)) { layer.msg('账号列表每页条数应在 5 ～ 100 之间', { icon: 2 }); return; }
    if (!p.voucher_no_rule) { layer.msg('凭证号规则不能为空', { icon: 2 }); return; }
    if (p.voucher_no_rule.indexOf('{SEQ') === -1) { layer.msg('凭证号规则里必须包含流水段 {SEQ}', { icon: 2 }); return; }
    var th = Number(p.approval_leader_threshold);
    if (!isFinite(th) || th < 0) { layer.msg('终审金额阈值必须是 0 或正数', { icon: 2 }); return; }
    var mode = p.approval_mode || 'off';
    if (mode !== 'off' && !p.approval_finance_uid) { layer.msg('请选择财务审核人', { icon: 2 }); return; }
    if (mode === 'unit') {
      if (!p.approval_leader_uid) { layer.msg('请选择单位领导终审人', { icon: 2 }); return; }
      if (p.approval_finance_uid === p.approval_leader_uid) { layer.msg('财务审核人与单位领导不能是同一人', { icon: 2 }); return; }
    }
    api('option.save', p, function (res, raw) {
      layer.msg((raw && raw.msg) || '已保存', { icon: 1, time: 3000 });
      S.approval = {
        enabled: mode !== 'off',
        mode: mode,
        family: mode === 'family',
        unit: mode === 'unit',
        allow_self: !!p.approval_allow_self,
        finance_uid: p.approval_finance_uid,
        leader_uid: p.approval_leader_uid,
        threshold: money(th)
      };
      if (S.tab === 'vouchers') loadVoucherList();
      if (S.tab === 'dashboard') loadDashboard();
      refreshNotice();
      applyLoginCaptcha(p.login_captcha === 1);
      applyBranding(p);
      S.lockSeconds = m * 60;
      S.tabMax = tm;
      S.pageSizes = { account: pa, opening: po, voucher: pv, detail: pd, period: pp, log: pl, backup: pb, user: pu };
      S.accountLimit = pa;
      S.openingLimit = po;
      S.vLimit = pv;
      S.detailLimit = pd;
      S.periodLimit = pp;
      S.logLimit = pl;
      S.backupLimit = pb;
      S.userLimit = pu;
      if (S.tab === 'users') loadUsers(1);
      if (S.tab === 'accounts' && S.accounts.length) renderAccounts();
      if (S.tab === 'opening') loadOpening(1);
      lastActive = Date.now();
    });
  });
  /* ---------------- 修改密码（独立于系统设置，所有登录账号可用） ---------------- */
  $('#btnChangePwd').addEventListener('click', function () {
    var oldPwd = $('#pwdOld').value;
    var newPwd = $('#pwdNew').value;
    var confirmPwd = $('#pwdConfirm').value;
    if (!oldPwd) { layer.msg('请输入原密码', { icon: 2 }); $('#pwdOld').focus(); return; }
    if (!newPwd) { layer.msg('请输入新密码', { icon: 2 }); $('#pwdNew').focus(); return; }
    if (newPwd !== confirmPwd) { layer.msg('两次输入的新密码不一致', { icon: 2 }); $('#pwdConfirm').focus(); return; }
    if (newPwd === oldPwd) { layer.msg('新密码不能与原密码相同', { icon: 2 }); $('#pwdNew').focus(); return; }
    api('password.change', { old_password: oldPwd, new_password: newPwd }, function () {
      layer.msg('密码已修改，请牢记新密码', { icon: 1, time: 3000 });
      $('#pwdOld').value = '';
      $('#pwdNew').value = '';
      $('#pwdConfirm').value = '';
      $('#pwdOld').focus();
    });
  });

  /* ---------------- 启动 ---------------- */
  initTheme();
  bindNoRuleUI();
  if ($('#ll-login').style.display !== 'none') initLoginForm();
  boot();
});
