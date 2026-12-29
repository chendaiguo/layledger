<?php
/**
 * LayLedger（莱账）入口页面
 */
require __DIR__ . '/lib/bootstrap.php';

$localLayui = is_file(__DIR__ . '/static/layui/layui.js');
$layuiJs    = $localLayui ? 'static/layui/layui.js' : 'https://cdn.jsdelivr.net/npm/layui@2.13.9/dist/layui.js';
$layuiCss   = $localLayui ? 'static/layui/css/layui.css' : 'https://cdn.jsdelivr.net/npm/layui@2.13.9/dist/css/layui.css';
$brand      = cfg()['brand'] ?? 'LayLedger';
// 标题前缀优先取系统设置，取不到再退回 config 里的品牌名
$titlePrefix = $brand;
try {
    $tp = opt_get('title_prefix', '');
    if ($tp !== '') {
        $titlePrefix = $tp;
    }
} catch (Throwable $e) {
    // 未安装数据库时保持默认
}
$me         = current_user();
// 登录验证码开关：关闭后登录页直接隐藏验证码输入，不只是后端跳过校验
$loginCaptcha = true;
try {
    $loginCaptcha = opt_get('login_captcha', '1') === '1';
} catch (Throwable $e) {
    // 未安装数据库时保持默认开启
}
// 登录页页脚：备案号、公司名、版权文案（登录前就要能看到，所以这里直接取系统设置渲染）
$icpNo       = '';
$policeNo    = '';
$companyName = '';
$copyrightTx = '';
try {
    $icpNo       = trim(opt_get('icp_no', ''));
    $policeNo    = trim(opt_get('police_no', ''));
    $companyName = trim(opt_get('company_name', ''));
    $copyrightTx = trim(opt_get('copyright_text', ''));
} catch (Throwable $e) {
    // 未安装数据库时留空，页脚只显示版权行
}
$policeCode  = preg_match('/\d{8,}/', $policeNo, $m) ? $m[0] : '';
$policeHref  = 'https://beian.mps.gov.cn/#/query/webSearch' . ($policeCode !== '' ? '?code=' . $policeCode : '');
$hasBeian    = ($icpNo !== '' || $policeNo !== '');
$companyShow = $companyName !== '' ? $companyName : '示例有限公司';
$icpTip      = '在工信部备案系统查询：' . $icpNo;
$policeTip   = '在公安部备案查询平台查看：' . $policeNo;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars($titlePrefix, ENT_QUOTES, 'UTF-8') ?> · 复式记账系统</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="<?= $layuiCss ?>">
<link rel="stylesheet" href="static/theme.css?v=39">
</head>
<body>

<!-- 登录 -->
<div class="ll-login" id="ll-login" data-captcha="<?= $loginCaptcha ? '1' : '0' ?>"<?= $me ? ' style="display:none"' : '' ?>>
  <div class="ll-login-stage">
  <div class="ll-login-box">
    <div class="ll-login-brand">
      <b>LayLedger</b><span>莱账 · 复式记账</span>
    </div>
    <div class="ll-form">
      <input id="loginUser" class="layui-input" placeholder="账号" autocomplete="username">
      <input id="loginPass" type="password" class="layui-input" placeholder="密码" autocomplete="new-password">
      <div class="ll-captcha-row" id="loginCaptchaRow"<?= $loginCaptcha ? '' : ' style="display:none"' ?>>
        <input id="loginCaptcha" class="layui-input" placeholder="图形验证码（4 位）" maxlength="4" autocomplete="off">
        <img id="loginCaptchaImg"<?= $loginCaptcha ? ' src="api.php?act=captcha"' : '' ?> alt="验证码" title="看不清？点击换一张">
      </div>
      <label class="ll-remember"><input type="checkbox" id="loginRemember" checked><span>记住账号（只记账号，密码每次都要输入）</span></label>
      <button class="layui-btn layui-btn-fluid ll-btn-main" id="loginBtn">登 录</button>
      <div class="ll-tip">默认账号 admin / admin123<br>首次登录请改密，密码需 8 位以上且含三类字符</div>
    </div>
  </div>
  </div>

  <!-- 登录页页脚：备案信息（备案号留空时整行不显示），可在「系统设置」里改 -->
  <div class="ll-login-foot" id="loginFoot">
    <div class="ll-login-foot-line" id="lgBeian"<?= $hasBeian ? '' : ' style="display:none"' ?>>
      <a id="lgIcp" href="https://beian.miit.gov.cn/" target="_blank" rel="noopener" title="<?= htmlspecialchars($icpTip, ENT_QUOTES, 'UTF-8') ?>"<?= $icpNo !== '' ? '' : ' style="display:none"' ?>><?= htmlspecialchars($icpNo, ENT_QUOTES, 'UTF-8') ?></a>
      <span class="ll-login-foot-dot" id="lgSep"<?= ($icpNo !== '' && $policeNo !== '') ? '' : ' style="display:none"' ?>>·</span>
      <a id="lgPolice" href="<?= htmlspecialchars($policeHref, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" title="<?= htmlspecialchars($policeTip, ENT_QUOTES, 'UTF-8') ?>"<?= $policeNo !== '' ? '' : ' style="display:none"' ?>><?= htmlspecialchars($policeNo, ENT_QUOTES, 'UTF-8') ?></a>
    </div>
    <div class="ll-login-foot-line">
      <span>Copyright © 2026 <b id="lgCompany"><?= htmlspecialchars($companyShow, ENT_QUOTES, 'UTF-8') ?></b></span>
      <span class="ll-login-foot-dot">·</span>
      <span id="lgCopyright"><?= htmlspecialchars($copyrightTx !== '' ? $copyrightTx : 'All rights reserved.', ENT_QUOTES, 'UTF-8') ?></span>
      <span class="ll-login-foot-dot">·</span>
      <span>Powered by LayLedger 莱账 v3.2.6</span>
    </div>
  </div>
</div>

<!-- 主体 -->
<div class="ll-app" id="ll-app"<?= $me ? ' style="display:flex"' : ' style="display:none"' ?>>

  <!-- 顶栏 -->
  <header class="ll-top">
    <div class="ll-logo">
      <span class="ll-logo-mark">L</span>
      <span class="ll-logo-text">LayLedger<em>莱账</em></span>
    </div>

    <div class="ll-top-tools">
      <a class="ll-top-btn" id="btnToggleSide" title="收起 / 展开菜单"><i class="layui-icon layui-icon-spread-left"></i></a>
      <a class="ll-top-btn" id="btnRefresh" title="刷新当前页面"><i class="layui-icon layui-icon-refresh-3"></i></a>
    </div>

    <div class="ll-top-right">
      <a class="ll-top-btn" id="btnLock" title="锁屏"><i class="layui-icon layui-icon-lock"></i></a>
      <a class="ll-top-btn" id="btnFullscreen" title="全屏"><i class="layui-icon layui-icon-screen-full"></i></a>
      <a class="ll-top-btn" id="btnNotice" title="本期提醒"><i class="layui-icon layui-icon-notice"></i><i class="ll-dot" id="noticeDot" style="display:none"></i></a>
      <a class="ll-top-btn" id="btnHelp" title="关于"><i class="layui-icon layui-icon-help"></i></a>
      <a class="ll-top-btn" id="btnTheme" title="主题样式"><i class="layui-icon layui-icon-theme"></i></a>

      <div class="ll-user" id="userMenu">
        <span class="ll-avatar" id="topAvatar">A</span>
        <span class="ll-username" id="topUser">admin</span>
        <i class="layui-icon layui-icon-down ll-user-arrow"></i>
        <div class="ll-user-pop" id="userPop">
          <div class="ll-user-pop-head">
            <b id="popUser"></b>
            <span id="popRole"></span>
          </div>
          <a data-act="avatar"><i class="layui-icon layui-icon-picture"></i>更换头像</a>
          <a data-act="password"><i class="layui-icon layui-icon-password"></i>修改密码</a>
          <a data-act="about"><i class="layui-icon layui-icon-about"></i>关于 LayLedger</a>
          <a data-act="logout"><i class="layui-icon layui-icon-logout"></i>退出登录</a>
        </div>
      </div>
      <input type="file" id="topAvatarFile" accept="image/*" style="display:none">
    </div>
  </header>

  <div class="ll-main">
    <!-- 侧栏 -->
    <aside class="ll-side" id="side"></aside>
    <div class="ll-side-mask" id="sideMask"></div>

    <div class="ll-content">
      <!-- 标签栏 -->
      <div class="ll-tabs-bar">
        <div class="ll-tabs-nav">
          <a class="ll-tab-btn" id="btnBack" title="后退"><i class="layui-icon layui-icon-left"></i></a>
          <a class="ll-tab-btn" id="btnHome" title="工作台"><i class="layui-icon layui-icon-home"></i></a>
        </div>
        <div class="ll-tabs" id="tabs"></div>
        <div class="ll-tabs-nav ll-tabs-right">
          <a class="ll-tab-btn" id="btnForward" title="前进"><i class="layui-icon layui-icon-right"></i></a>
          <div class="ll-tab-more" id="btnTabMore" title="标签操作">
            <i class="layui-icon layui-icon-down"></i>
            <div class="ll-tab-more-pop" id="tabMorePop">
              <a data-act="refresh"><i class="layui-icon layui-icon-refresh-3"></i>刷新当前</a>
              <a data-act="closeOther"><i class="layui-icon layui-icon-close"></i>关闭其他</a>
              <a data-act="closeAll"><i class="layui-icon layui-icon-close-fill"></i>关闭全部</a>
            </div>
          </div>
        </div>
      </div>

      <!-- 内容 -->
      <div class="ll-panels">

        <!-- 首页（大字时钟） -->
        <div class="ll-panel" id="p-home" style="display:none">
          <div class="ll-home">
            <div class="ll-home-clock" id="homeClock">--:--:--</div>
            <div class="ll-home-date" id="homeDate"></div>
            <div class="ll-home-greet" id="homeGreet"></div>
            <div class="ll-home-acts">
              <button class="layui-btn ll-btn-main" data-go="voucher"><i class="layui-icon layui-icon-edit"></i> 录入凭证</button>
              <button class="layui-btn layui-btn-primary" data-go="vouchers"><i class="layui-icon layui-icon-search"></i> 凭证查询</button>
              <button class="layui-btn layui-btn-primary" data-go="trial"><i class="layui-icon layui-icon-table"></i> 科目余额表</button>
              <button class="layui-btn layui-btn-primary" data-go="dashboard"><i class="layui-icon layui-icon-console"></i> 工作台</button>
            </div>
            <div class="ll-home-meta" id="homeMeta"></div>
          </div>
        </div>

        <!-- 工作台 -->
        <div class="ll-panel" id="p-dashboard" style="display:none">
          <div class="ll-dash-alert" id="dashApproval" style="display:none"></div>
          <div class="layui-card" id="dashApprovalCard" style="display:none">
            <div class="layui-card-header">
              待我审批
              <span class="ll-right">
                <a class="ll-link" id="dashBatchBtn" style="display:none">批量通过</a>
                <a class="ll-link" id="dashApprovalAll">查看全部</a>
              </span>
            </div>
            <div class="layui-card-body">
              <div id="dashApprovalList" class="ll-table-wrap"></div>
            </div>
          </div>
          <div class="ll-cards" id="dashCards"></div>
          <div class="layui-card">
            <div class="layui-card-header">最近凭证</div>
            <div class="layui-card-body">
              <div id="dashRecent" class="ll-table-wrap"></div>
              <div class="ll-pager" id="dashPager"></div>
            </div>
          </div>
        </div>

        <!-- 凭证录入 -->
        <div class="ll-panel" id="p-voucher" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              记账凭证
              <span class="ll-badge" id="voucherStatus"></span>
              <span class="ll-badge approval" id="voucherApproval" style="display:none"></span>
              <span class="ll-owner-hint" id="vOwnerHint"></span>
              <span class="ll-right" id="voucherNoLabel"></span>
            </div>
            <div class="layui-card-body">
              <div class="ll-approval-box" id="approvalBox" style="display:none">
                <div class="ll-approval-head">
                  <span class="ll-approval-title"><i class="layui-icon layui-icon-ok-circle"></i> 审批流程</span>
                  <span class="ll-approval-route" id="approvalRouteText"></span>
                  <span class="ll-right" id="approvalActions"></span>
                </div>
                <div class="ll-approval-steps" id="approvalSteps"></div>
              </div>
              <div class="ll-vhead">
                <label>凭证日期<input type="date" id="vDate" class="layui-input"></label>
                <label>会计期间<select id="vPeriod" class="layui-input"></select></label>
                <label>附单据数<input type="number" min="0" id="vAttach" class="layui-input ll-w80" value="0"></label>
                <label class="ll-grow">备注<input id="vRemark" class="layui-input" placeholder="可选，如月份、经办事项"></label>
              </div>

              <!-- v1.6 单据电子附件 -->
              <div class="ll-attach">
                <div class="ll-attach-head">
                  <span class="ll-attach-title"><i class="layui-icon layui-icon-file"></i> 单据附件</span>
                  <span class="ll-attach-hint" id="attachHint">保存草稿后即可上传单据影像</span>
                  <span class="ll-right">
                    <button type="button" class="layui-btn layui-btn-xs layui-btn-normal" id="btnAttachPick" style="display:none">上传附件</button>
                    <input type="file" id="attachFile" multiple style="display:none"
                           accept=".pdf,.ofd,.jpg,.jpeg,.png,.gif,.bmp,.webp,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip,.rar,.7z">
                  </span>
                </div>
                <ul class="ll-attach-list" id="attachList">
                  <li class="ll-attach-empty">暂无附件</li>
                </ul>
              </div>

              <div class="ll-stale-bar" id="staleBar" style="display:none">
                <i class="layui-icon layui-icon-tips"></i>
                <span id="staleText"></span>
                <button type="button" class="layui-btn layui-btn-xs layui-btn-danger" id="btnFixStale">批量改选明细</button>
              </div>

              <table class="ll-entry-table">
                <thead>
                  <tr>
                    <th style="width:30%">摘要</th>
                    <th style="width:26%">会计科目</th>
                    <th style="width:15%">借方金额</th>
                    <th style="width:15%">贷方金额</th>
                    <th style="width:14%">操作</th>
                  </tr>
                </thead>
                <tbody id="entryBody"></tbody>
                <tfoot>
                  <tr>
                    <td colspan="2" class="ll-tfoot-label">合计 <span id="sumHint" class="ll-sum-hint"></span></td>
                    <td id="sumDebit" class="ll-sum">0.00</td>
                    <td id="sumCredit" class="ll-sum">0.00</td>
                    <td><button type="button" class="layui-btn layui-btn-xs" id="btnAddRow">加行</button>
                        <button type="button" class="layui-btn layui-btn-xs layui-btn-primary" id="btnDropBlank"
                                title="删除没有科目、没有金额、也没有摘要的空行">删空行</button></td>
                  </tr>
                </tfoot>
              </table>

              <div class="ll-vactions">
                <button class="layui-btn ll-btn-main" id="btnSaveDraft">保存草稿</button>
                <button class="layui-btn layui-btn-normal" id="btnSavePost">保存并记账</button>
                <button class="layui-btn layui-btn-primary" id="btnCopyVoucher" style="display:none"><i class="layui-icon layui-icon-file"></i> 复制为新凭证</button>
                <button class="layui-btn layui-btn-primary" id="btnPrintVoucher" style="display:none"><i class="layui-icon layui-icon-print"></i> 打印凭证</button>
                <button class="layui-btn layui-btn-primary" id="btnNewVoucher">新建凭证</button>
              </div>
            </div>
          </div>
        </div>

        <!-- 凭证查询 -->
        <div class="ll-panel" id="p-vouchers" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">凭证查询</div>
            <div class="layui-card-body">
              <div class="ll-filter">
                <select id="qPeriod" class="layui-input"></select>
                <select id="qStatus" class="layui-input">
                  <option value="">全部状态</option>
                  <option value="draft">草稿</option>
                  <option value="posted">已记账</option>
                  <option value="void">已作废</option>
                </select>
                <select id="qApproval" class="layui-input">
                  <option value="">全部审批</option>
                  <option value="mine">待我审批</option>
                  <option value="none">未提交</option>
                  <option value="pending">审批中</option>
                  <option value="approved">已通过</option>
                  <option value="rejected">已驳回</option>
                </select>
                <select id="qMaker" class="layui-input">
                  <option value="">全部录入人</option>
                  <option value="me">只看我的</option>
                </select>
                <input id="qKeyword" class="layui-input" placeholder="凭证号 / 摘要 / 金额">
                <button class="layui-btn layui-btn-normal" id="qSearch">查询</button>
                <button class="layui-btn layui-btn-primary" id="qBatchApprove" style="display:none" title="先在列表里勾选可审批的凭证">批量审批</button>
                <button class="layui-btn ll-btn-main" id="qNew">新增凭证</button>
              </div>
              <div id="voucherList" class="ll-table-wrap"></div>
              <div class="ll-pager" id="voucherPager"></div>
            </div>
          </div>
        </div>

        <!-- 会计科目 -->
        <div class="ll-panel" id="p-accounts" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              会计科目
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm layui-btn-normal" id="btnAddAccount">新增科目</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-hint">科目编码决定报表归类顺序；已发生业务的科目只能改名、改期初，不能改编码和类型。</div>
              <div id="accountList" class="ll-table-wrap"></div>
              <div class="ll-pager" id="accountPager"></div>
            </div>
          </div>
        </div>

        <!-- 期初余额 -->
        <div class="ll-panel" id="p-opening" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              期初余额
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm ll-btn-main" id="btnSaveOpening">保存期初</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-hint" id="openingHint">按科目方向填写正数（负债、权益、收入类填贷方余额）。合计借方与合计贷方相等时，资产负债表才会计平。</div>
              <div id="openingTable" class="ll-table-wrap"></div>
              <div class="ll-pager" id="openingPager"></div>
            </div>
          </div>
        </div>

        <!-- 科目余额表 -->
        <div class="ll-panel" id="p-trial" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              科目余额表
              <span class="ll-right"><select id="rTrialPeriod" class="layui-input ll-inline"></select></span>
            </div>
            <div class="layui-card-body">
              <div id="trialHint" class="ll-hint"></div>
              <div id="trialTable" class="ll-table-wrap"></div>
            </div>
          </div>
        </div>

        <!-- 明细账 -->
        <div class="ll-panel" id="p-detail" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              明细账
              <span class="ll-right">
                <select id="rDetailAccount" class="layui-input ll-inline ll-w220"></select>
                <select id="rDetailPeriod" class="layui-input ll-inline"></select>
              </span>
            </div>
            <div class="layui-card-body">
              <div id="detailInfo" class="ll-hint"></div>
              <div id="detailTable" class="ll-table-wrap"></div>
              <div class="ll-pager" id="detailPager"></div>
            </div>
          </div>
        </div>

        <!-- 资产负债表 -->
        <div class="ll-panel" id="p-balance" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              资产负债表
              <span class="ll-right"><select id="rBalancePeriod" class="layui-input ll-inline"></select></span>
            </div>
            <div class="layui-card-body">
              <div id="balanceHint" class="ll-hint"></div>
              <div id="balanceTable" class="ll-table-wrap"></div>
            </div>
          </div>
        </div>

        <!-- 利润表 -->
        <div class="ll-panel" id="p-profit" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              利润表
              <span class="ll-right"><select id="rProfitPeriod" class="layui-input ll-inline"></select></span>
            </div>
            <div class="layui-card-body">
              <div id="profitHint" class="ll-hint"></div>
              <div id="profitTable" class="ll-table-wrap"></div>
            </div>
          </div>
        </div>

        <!-- 期末处理 -->
        <div class="ll-panel" id="p-period" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">期末处理（月结）
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm ll-btn-main" id="btnAddPeriod"><i class="layui-icon layui-icon-add-1"></i> 新增会计期间</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-hint">结账前请确认本期凭证已全部记账；结账后本期凭证不能再录入或修改，系统会自动建立下一个会计期间。点「新增会计期间」可选择任意年月：补建以前月份，或提前建好未来月份，新期间默认未结账。</div>
              <div id="periodList" class="ll-table-wrap"></div>
              <div class="ll-pager" id="periodPager"></div>
            </div>
          </div>
        </div>

        <!-- 修改密码（所有账号可用，独立于系统设置） -->
        <div class="ll-panel" id="p-password" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">修改密码</div>
            <div class="layui-card-body">
              <div class="ll-hint">当前账号：<b id="pwdUser"></b>。这里只修改自己的登录密码，不涉及公司名称、备案、凭证号规则等系统设置。</div>
              <div class="ll-form-row">
                <label>原密码</label>
                <input id="pwdOld" type="password" class="layui-input ll-w240" autocomplete="current-password" placeholder="请输入当前登录密码">
              </div>
              <div class="ll-form-row">
                <label>新密码</label>
                <input id="pwdNew" type="password" class="layui-input ll-w240" autocomplete="new-password" placeholder="至少 8 位，含大小写/数字/符号三类">
                <button type="button" class="layui-btn layui-btn-primary layui-btn-sm" data-genpwd="pwdNew"><i class="layui-icon layui-icon-vercode"></i> 生成强密码</button>
              </div>
              <div class="ll-form-row">
                <label>确认新密码</label>
                <input id="pwdConfirm" type="password" class="layui-input ll-w240" autocomplete="new-password" placeholder="再输入一次新密码">
              </div>
              <div class="ll-form-row ll-form-act">
                <label></label>
                <button class="layui-btn ll-btn-main" id="btnChangePwd">保存新密码</button>
              </div>
              <div class="ll-rule-hint">密码至少 8 位，需包含大写字母、小写字母、数字、符号中的至少三类；修改成功后当前登录状态保留，下次登录请使用新密码。</div>
            </div>
          </div>
        </div>

        <!-- 账号与权限 -->
        <div class="ll-panel" id="p-users" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              账号与权限
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm ll-btn-main" id="btnAddUser"><i class="layui-icon layui-icon-add-1"></i> 新增账号</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-hint">角色只决定默认权限；勾选「自定义权限」后，可按账号单独控制能进哪些菜单、能做哪些操作。列表按「最新添加的账号」排在最前，每页条数可在「系统设置」里调整。</div>
              <div id="userTable" class="ll-table-wrap"></div>
              <div class="ll-pager" id="userPager"></div>
            </div>
          </div>
        </div>

        <!-- 角色管理 -->
        <div class="ll-panel" id="p-roles" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              角色管理
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm ll-btn-main" id="btnAddRole"><i class="layui-icon layui-icon-add-1"></i> 新增角色</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-hint">内置「管理员／会计／只读」三个角色权限固定、不可改名和删除，但可以「复制」出自定义角色再按需调整。自定义角色可自行勾选菜单与操作，账号在「账号权限」里可挂任意角色，也能在角色权限之上再做账号级微调。</div>
              <div id="roleTable" class="ll-table-wrap"></div>
            </div>
          </div>
        </div>

        <!-- 操作日志 -->
        <div class="ll-panel" id="p-logs" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              操作日志
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm layui-btn-normal" id="btnLogRefresh"><i class="layui-icon layui-icon-refresh"></i> 刷新</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-filter">
                <select id="logUser" class="layui-input"><option value="">全部账号</option></select>
                <select id="logCat" class="layui-input">
                  <option value="">全部类型</option>
                  <option value="auth">登录</option>
                  <option value="voucher">凭证</option>
                  <option value="account">科目</option>
                  <option value="opening">期初</option>
                  <option value="period">期末</option>
                  <option value="setting">设置</option>
                  <option value="user">账号</option>
                  <option value="attach">附件</option>
                  <option value="backup">备份</option>
                </select>
                <input type="text" id="logFrom" class="layui-input ll-date" placeholder="开始日期" readonly>
                <span class="ll-muted">至</span>
                <input type="text" id="logTo" class="layui-input ll-date" placeholder="结束日期" readonly>
                <input id="logQ" class="layui-input" placeholder="账号 / 对象 / 详情关键词">
                <button class="layui-btn layui-btn-normal" id="btnLogSearch">查询</button>
                <button class="layui-btn layui-btn-primary" id="btnLogReset">重置</button>
              </div>
              <div class="ll-hint">每个账号的登录、退出、凭证、科目、期初、结账、设置、账号与附件操作都会留痕；日志只增不改不删，可按账号、类型、日期和关键词查询。</div>
              <div id="logTable" class="ll-table-wrap"></div>
              <div class="ll-pager" id="logPager"></div>
            </div>
          </div>
        </div>

        <!-- 数据库备份 -->
        <div class="ll-panel" id="p-backup" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">
              数据库备份
              <span class="ll-right">
                <button class="layui-btn layui-btn-sm layui-btn-normal" id="btnBackupNow"><i class="layui-icon layui-icon-download-circle"></i> 立即备份</button>
              </span>
            </div>
            <div class="layui-card-body">
              <div class="ll-backup-bar">
                <label class="ll-check"><input type="checkbox" id="backupEnabled"><i></i>每天自动备份</label>
                <span class="ll-muted">备份时间</span>
                <input type="text" id="backupTime" class="layui-input ll-w120" value="02:00" placeholder="HH:MM" maxlength="5" inputmode="numeric" title="24 小时制，例如 02:30">
                <button class="layui-btn layui-btn-sm layui-btn-primary" id="btnBackupSave">保存计划</button>
                <span class="ll-muted" id="backupLastAuto">尚未执行自动备份</span>
              </div>
              <div class="ll-hint">网页没有常驻进程：到点后会在下一次登录或操作时补跑；要严格准点，用 Windows 任务计划程序或 Linux cron 调用站点根目录的 <code>backup_cron.php</code>。备份文件保存在 <code>uploads/backups/</code>，已通过 .htaccess 禁止直接下载，只能从本页走管理员接口下载。</div>
              <div class="ll-hint">「恢复」会用所选备份覆盖当前数据库中的全部数据；点击恢复后会弹出进度窗，显示自动备份、SQL 执行条数和百分比，完成后才显示恢复结果并刷新页面。执行前系统会先自动备份当前数据，恢复失败时会尽量自动回滚。</div>
              <div id="backupTable" class="ll-table-wrap"></div>
              <div class="ll-pager" id="backupPager"></div>
            </div>
          </div>
        </div>

        <!-- 系统设置 -->
        <div class="ll-panel" id="p-setting" style="display:none">
          <div class="layui-card">
            <div class="layui-card-header">系统设置</div>
            <div class="layui-card-body">
              <div class="ll-form-row">
                <label>公司名称</label>
                <input id="setCompany" class="layui-input ll-w320" placeholder="显示在页脚版权行">
              </div>
              <div class="ll-form-row">
                <label>标题前缀</label>
                <input id="setTitlePrefix" class="layui-input ll-w320" placeholder="如 示例有限公司 / LayLedger 莱账">
              </div>
              <div class="ll-form-row">
                <label>版权文案</label>
                <input id="setCopyright" class="layui-input ll-w320" placeholder="如 All rights reserved.">
              </div>
              <div class="ll-form-row">
                <label>ICP 备案</label>
                <input id="setIcp" class="layui-input ll-w320" placeholder="如 渝ICP备2026000000号-1，留空则页脚与登录页都不显示">
              </div>
              <div class="ll-form-row">
                <label>公安备案</label>
                <input id="setPolice" class="layui-input ll-w320" placeholder="如 渝公网安备50000000000000号，留空则页脚与登录页都不显示">
              </div>
              <div class="ll-form-row">
                <label>凭证号规则</label>
                <input id="setNoRule" class="layui-input ll-w320" placeholder="如 {CODE:4}-{YYYY}{MM}{DD}-{SEQ:3}">
              </div>
              <div class="ll-form-row ll-form-act">
                <div class="ll-rule-box">
                  <div class="ll-rule-tokens">
                    <span class="ll-rule-hint">插入占位符：</span>
                    <button type="button" class="ll-token" data-token="{CODE:4}">科目编码</button>
                    <button type="button" class="ll-token" data-token="{YYYY}">年</button>
                    <button type="button" class="ll-token" data-token="{MM}">月</button>
                    <button type="button" class="ll-token" data-token="{DD}">日</button>
                    <button type="button" class="ll-token" data-token="{SEQ:3}">流水</button>
                  </div>
                  <div class="ll-rule-presets">
                    <span class="ll-rule-hint">常用规则：</span>
                    <a class="ll-link" data-rule="{SEQ}">纯流水</a>
                    <a class="ll-link" data-rule="记{YY}{MM}-{SEQ:3}">记字按月</a>
                    <a class="ll-link" data-rule="{YYYY}{MM}{DD}-{SEQ:3}">年月日-流水</a>
                    <a class="ll-link" data-rule="{CODE:4}{YYYY}{MM}{DD}{SEQ:4}">科目+年月日+流水</a>
                  </div>
                  <div class="ll-rule-preview">示例：<b id="noRulePreview">1</b>　<span>流水按「会计期间 + 前缀」单独递增，反记账后重新记账会重新取号</span></div>
                </div>
              </div>
              <div class="ll-setting-divider"><span>凭证审批</span></div>
              <div class="ll-form-row ll-form-row-top">
                <label>审批方式</label>
                <div class="ll-radio-group">
                  <label class="ll-radio"><input type="radio" name="approvalMode" value="off"><i></i>不需要审批</label>
                  <label class="ll-radio"><input type="radio" name="approvalMode" value="family"><i></i>家庭审批（一级）</label>
                  <label class="ll-radio"><input type="radio" name="approvalMode" value="unit"><i></i>单位审批（分级）</label>
                </div>

              </div>
              <div class="ll-approval-hint" id="approvalModeHint"></div>
              <div class="ll-form-row" id="rowApprovalFinance">
                <label class="ll-label-wide">财务审核人</label>
                <select id="setApprovalFinance" class="layui-input ll-w240"></select>
                <span class="ll-hint-inline" id="hintApprovalFinance">已记账凭证先由该账号审核</span>
              </div>
              <div class="ll-form-row" id="rowApprovalSelf">
                <label class="ll-label-wide">本人审核</label>
                <label class="ll-check"><input type="checkbox" id="setApprovalAllowSelf"><i></i>允许审批人审核自己录入的凭证</label>
                <span class="ll-hint-inline">家庭场景默认开启：一个人记账 + 一个人（或本人）审核都能走完流程</span>
              </div>
              <div class="ll-form-row" id="rowApprovalLeader">
                <label class="ll-label-wide">单位领导终审</label>
                <select id="setApprovalLeader" class="layui-input ll-w240"></select>
                <span class="ll-hint-inline">金额达到阈值时，财务审核通过后再由该账号终审</span>
              </div>
              <div class="ll-form-row" id="rowApprovalThreshold">
                <label class="ll-label-wide">终审金额阈值</label>
                <input id="setApprovalThreshold" type="number" min="0" step="0.01" class="layui-input ll-w120" value="5000.00">
                <span class="ll-hint-inline">单位：元。低于阈值只走财务审核；达到或超过阈值再加单位领导终审</span>
              </div>
              <div class="ll-rule-hint" id="approvalRuleHint">家庭审批：记账后进入「财务审核」，审核通过即定稿（只有一级）；单位审批：财务审核 →（金额≥阈值时）单位领导终审。驳回后录入人可反记账修改，重新提交会生成新一轮审批。</div>
              <div class="ll-form-row">
                <label>锁屏空闲</label>
                <input id="setLockMinutes" type="number" min="1" max="120" class="layui-input ll-w80" value="10">
                <span class="ll-hint-inline">分钟无操作自动锁屏（1～120，默认 10）</span>
              </div>
              <div class="ll-form-row">
                <label>标签数量</label>
                <input id="setTabMax" type="number" min="3" max="20" step="1" class="layui-input ll-w80" value="8">
                <span class="ll-hint-inline">同时打开的标签页上限（3～20，默认 8）；超出时会提示先关闭不需要的标签页</span>
              </div>
              <div class="ll-setting-divider"><span>列表显示</span></div>
              <div class="ll-form-row">
                <label>科目每页</label>
                <input id="setPageSizeAccount" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">会计科目列表每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>期初每页</label>
                <input id="setPageSizeOpening" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">期初余额列表每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>凭证每页</label>
                <input id="setPageSizeVoucher" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">凭证查询每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>明细账每页</label>
                <input id="setPageSizeDetail" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">明细账每页显示发生额行数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>期末每页</label>
                <input id="setPageSizePeriod" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">期末处理会计期间列表每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>日志每页</label>
                <input id="setPageSizeLog" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">操作日志每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>备份每页</label>
                <input id="setPageSizeBackup" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">数据库备份列表每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>账号每页</label>
                <input id="setPageSizeUser" type="number" min="5" max="100" step="5" class="layui-input ll-w80" value="20">
                <span class="ll-hint-inline">账号与权限列表每页显示条数（5～100，默认 20）</span>
              </div>
              <div class="ll-form-row">
                <label>登录验证码</label>
                <label class="ll-check"><input type="checkbox" id="setCaptcha" checked><i></i>登录时必须输入图形验证码</label>
                <span class="ll-hint-inline">关闭后登录只需账号密码，建议对外网开放的站点保持开启</span>
              </div>
              <div class="ll-form-row ll-form-act">
                <button class="layui-btn layui-btn-normal" id="btnSaveCompany">保存设置</button>
              </div>
            </div>
          </div>
        </div>

      </div>
      <footer class="ll-footer">
      <div class="ll-foot-line">
      <span>Copyright © 2026 <b id="topCompany">示例有限公司</b></span>
      <span class="ll-foot-dot">·</span>
      <span id="footCopyright">All rights reserved.</span>
      <span class="ll-foot-dot">·</span>
      <span>Powered by LayLedger 莱账 v3.2.6</span>
      </div>
      <div class="ll-foot-line ll-foot-beian" id="footBeian" style="display:none">
      <a id="footIcp" href="https://beian.miit.gov.cn/" target="_blank" rel="noopener" style="display:none"></a>
      <a id="footPolice" href="https://beian.mps.gov.cn/" target="_blank" rel="noopener" style="display:none"></a>
      </div>
      </footer>

    </div>
  </div>

</div>

<!-- 主题设置抽屉 -->
<aside class="ll-theme" id="themeDrawer" style="display:none">
  <div class="ll-theme-mask" id="themeMask"></div>
  <div class="ll-theme-panel">
    <div class="ll-theme-head">
      <b>主题设置</b>
      <a class="ll-theme-close" id="themeClose" title="关闭"><i class="layui-icon layui-icon-close"></i></a>
    </div>
    <div class="ll-theme-body">
      <div class="ll-theme-label">主题预设</div>
      <div class="ll-theme-presets" id="themePresets"></div>

      <div class="ll-theme-label">界面元素</div>
      <div class="ll-theme-row">
        <span>页脚</span>
        <span class="ll-switch" id="swFooter" data-on="1"><i></i><em>开启</em></span>
        <span class="ll-theme-gap"></span>
        <span>多标签</span>
        <span class="ll-switch" id="swTabs" data-on="1"><i></i><em>开启</em></span>
      </div>

      <div class="ll-theme-row">
        <span>侧栏导航</span>
        <label class="ll-radio"><input type="radio" name="navStyle" value="default" checked><i></i>默认</label>
        <label class="ll-radio"><input type="radio" name="navStyle" value="arrow"><i></i>箭头</label>
        <label class="ll-radio"><input type="radio" name="navStyle" value="plus"><i></i>加号</label>
      </div>

      <div class="ll-theme-note">预设会同时作用于整体背景、顶部标题栏、标签栏与页脚；深色预设的整条顶部区域会一起变深。这里的设置仅对当前浏览器有效（保存在本地），换电脑或清缓存后会恢复默认。</div>
    </div>
    <div class="ll-theme-foot">
      <button class="layui-btn layui-btn-primary layui-btn-sm" id="themeReset">恢复默认</button>
      <button class="layui-btn layui-btn-sm ll-btn-main" id="themeDone">完成</button>
    </div>
  </div>
</aside>

<!-- 锁屏 -->
<div class="ll-lock" id="ll-lock" style="display:none">
  <div class="ll-lock-bg"></div>
  <div class="ll-lock-brand" id="lockBrand">LayLedger 莱账</div>
  <div class="ll-lock-clock" id="lockClock">--:--:--</div>
  <div class="ll-lock-date" id="lockDate"></div>
  <div class="ll-lock-card">
    <div class="ll-lock-user">
      <span class="ll-lock-avatar" id="lockAvatar">L</span>
      <div class="ll-lock-userinfo">
        <b id="lockUser">已锁定</b>
        <span id="lockRole"></span>
      </div>
      <i class="layui-icon layui-icon-lock ll-lock-icon"></i>
    </div>
    <input id="lockPass" type="password" class="layui-input" placeholder="输入登录密码解锁" autocomplete="current-password">
    <button class="layui-btn layui-btn-fluid ll-btn-main" id="lockBtn">解 锁</button>
    <div class="ll-lock-tip" id="lockTip">锁屏期间数据不会提交，输入当前账号密码即可回到刚才的页面</div>
    <div class="ll-lock-foot"><a id="lockSwitch">切换账号登录</a></div>
  </div>
  <button class="ll-lock-logout" id="lockLogout" title="退出当前账号"><i class="layui-icon layui-icon-logout"></i> 退出账号</button>
</div>

<script src="<?= $layuiJs ?>"></script>
<script src="static/app.js?v=39"></script>
</body>
</html>
