<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';

try {
    $currentUser = require_current_session_user($pdo);
} catch (HttpException) {
    header('Location: login.php');
    exit;
}

// ==========================================
// 服务器端绝对时间强制校验
// ==========================================
$timeout_minutes = $currentUser['timeout_minutes'] ?? 20;
if ($timeout_minutes > 0) {
    $timeout_seconds = $timeout_minutes * 60;
    $now = time();
    if (isset($_SESSION['last_active_time']) && ($now - $_SESSION['last_active_time'] > $timeout_seconds)) {
        session_unset();
        session_destroy();
        header('Location: login.php');
        exit;
    }
    $_SESSION['last_active_time'] = $now;
}
// ==========================================
clear_financial_unlock((int) $_SESSION['user_id']);
$freshLogin = !empty($_SESSION['fresh_login']);
unset($_SESSION['fresh_login']);

$perm_finance = $currentUser['perm_finance'] ?? 1;
$perm_edit = $currentUser['perm_edit'] ?? 1;
$perm_delete = $currentUser['perm_delete'] ?? 1;
$perm_download_tpl = $currentUser['perm_download_tpl'] ?? 1;
$perm_import = $currentUser['perm_import'] ?? 1;
$perm_add = $currentUser['perm_add'] ?? 1;
$perm_export = $currentUser['perm_export'] ?? 1;
$is_sub_account = ($currentUser['parent_id'] > 0) ? true : false;
$owner_id = $is_sub_account ? $currentUser['parent_id'] : $_SESSION['user_id'];

$stmt_owner = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt_owner->execute([$owner_id]);
$ownerData = $stmt_owner->fetch(PDO::FETCH_ASSOC);

$p_us = $currentUser['perm_tab_us'] ?? 1;
$p_transit = $currentUser['perm_tab_transit'] ?? 1;
$p_cn = $currentUser['perm_tab_cn'] ?? 1;
$p_sold = $currentUser['perm_tab_sold'] ?? 1;
$p_repair = $currentUser['perm_tab_repair'] ?? 1;
$p_repair_done = $currentUser['perm_tab_repair_done'] ?? 1;
$p_parts = $currentUser['perm_tab_parts'] ?? 1;
$p_parts_sold = $currentUser['perm_tab_parts_sold'] ?? 1;

if ($is_sub_account) {
    if (($ownerData['perm_tab_us'] ?? 1) == 0) $p_us = 0;
    if (($ownerData['perm_tab_transit'] ?? 1) == 0) $p_transit = 0;
    if (($ownerData['perm_tab_cn'] ?? 1) == 0) $p_cn = 0;
    if (($ownerData['perm_tab_sold'] ?? 1) == 0) $p_sold = 0;
    if (($ownerData['perm_tab_repair'] ?? 1) == 0) $p_repair = 0;
    if (($ownerData['perm_tab_repair_done'] ?? 1) == 0) $p_repair_done = 0;
    if (($ownerData['perm_tab_parts'] ?? 1) == 0) $p_parts = 0;
    if (($ownerData['perm_tab_parts_sold'] ?? 1) == 0) $p_parts_sold = 0;
}

$l_us = $ownerData['lock_tab_us'] ?? 0;
$l_transit = $ownerData['lock_tab_transit'] ?? 0;
$l_cn = $ownerData['lock_tab_cn'] ?? 0;
$l_sold = $ownerData['lock_tab_sold'] ?? 1;
$l_repair = $ownerData['lock_tab_repair'] ?? 0;
$l_repair_done = $ownerData['lock_tab_repair_done'] ?? 0;
$l_parts = $ownerData['lock_tab_parts'] ?? 0;
$l_parts_sold = $ownerData['lock_tab_parts_sold'] ?? 1;

// --- 修改：只有初始主账号 (role 为 admin) 才能看到系统人数统计 ---
$user_count = 0;
$is_initial_admin = (isset($currentUser['role']) && $currentUser['role'] === 'admin');
if ($is_initial_admin) {
    $stmt = $pdo->query("SELECT COUNT(*) FROM users");
    $user_count = $stmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>金牌卖家 Workstation</title>
    <script src="assets/theme.js?v=1"></script>
    <link rel="icon" type="image/svg+xml" href="assets/inventory-logo.svg?v=20261215.3">
    <script src="assets/tailwindcss.js"></script>
    <script src="assets/xlsx.full.min.js"></script>
    <style>
        html, body { -webkit-user-select: auto !important; -moz-user-select: auto !important; -ms-user-select: auto !important; user-select: auto !important; }
        table, th, td, tr, tbody, thead, span, p, div { -webkit-user-select: text !important; -moz-user-select: text !important; -ms-user-select: text !important; user-select: text !important; cursor: text; }
        button, a, input[type="checkbox"], label, .tab-btn, .cursor-pointer, [onclick], button *, a *, label *, .tab-btn *, .cursor-pointer *, [onclick] * { -webkit-user-select: none !important; -moz-user-select: none !important; -ms-user-select: none !important; user-select: none !important; cursor: pointer !important; }
        :root { --ws-edge:clamp(16px,2vw,32px); }
        body { background:var(--ws-canvas); overflow:hidden; height:100vh; height:100dvh; display:flex; flex-direction:column; font-family:Geist,system-ui,sans-serif; }
        .ws-head, .ws-main { color:var(--ws-ink); font-size:14px; line-height:20px; font-variant-numeric:tabular-nums; }
        .ws-head, .ws-head h1, .ws-account, .ws-user, .ws-head nav, .ws-head nav button, .ws-bar, .ws-tabs, .ws-tools, .ws-search, .ws-files, .ws-add, .ws-footer, #wsTotals { display:flex; align-items:center; gap:12px; }
        .ws-head { flex:none; gap:32px; padding:0 var(--ws-edge); background:var(--ws-surface); border-bottom:1px solid var(--ws-line); position:relative; z-index:20; }
        .ws-icon { width:18px; height:18px; flex:none; fill:none; stroke:currentColor; stroke-width:1.75; stroke-linecap:round; stroke-linejoin:round; }
        .ws-head h1 { font-size:20px; line-height:28px; font-weight:700; white-space:nowrap; }
        .ws-head h1::after { content:""; height:24px; border-right:1px solid var(--ws-line); margin-left:20px; }
        .ws-head nav { gap:32px; }
        .ws-head nav button { position:relative; gap:8px; height:68px; padding:0 4px; font-size:16px; line-height:24px; font-weight:500; color:var(--ws-text); white-space:nowrap; }
        .ws-head nav .ws-icon { width:20px; height:20px; }
        .ws-head nav button:hover, .ws-head nav [aria-pressed=true] { color:var(--ws-red); }
        .ws-head nav [aria-pressed=true] { font-weight:600; }
        .ws-head nav [aria-pressed=true]::after { position:absolute; content:""; inset:auto 0 0; height:3px; background:var(--ws-red); border-radius:4px 4px 0 0; }
        .ws-account { margin-left:auto; gap:24px; }
        .ws-user { gap:8px; padding:4px; border-radius:8px; }
        .ws-user span { max-width:12vw; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .ws-user:hover, .ws-files:hover { background:var(--ws-soft); }
        .ws-main { display:flex; flex:1; min-height:0; padding:24px var(--ws-edge) 16px; }
        .ws-panel { display:flex; flex-direction:column; min-width:0; width:100%; background:var(--ws-surface); border:1px solid var(--ws-line); border-radius:16px; overflow:hidden auto; }
        .ws-bar { flex:none; padding:16px; justify-content:space-between; gap:16px; }
        .ws-bar button, .ws-menu button { white-space:nowrap; font-weight:500; }
        .ws-tabs { background:var(--ws-canvas); padding:4px; border-radius:10px; gap:4px; }
        .ws-tabs:not(:has(button:not([hidden]))) { visibility:hidden; }
        .ws-tabs button { padding:8px 16px; border-radius:6px; color:var(--ws-text); }
        .ws-tabs button:hover { color:var(--ws-red); }
        .ws-tabs .active { background:var(--ws-surface); color:var(--ws-red); font-weight:600; box-shadow:0 1px 4px #1e293b1c; }
        .ws-search, .ws-files, .ws-add { border:1px solid var(--ws-line); height:40px; border-radius:8px; gap:8px; padding:0 12px; justify-content:center; color:var(--ws-text); }
        .ws-search { width:clamp(16rem,22vw,24rem); color:var(--ws-dim); }
        .ws-search:focus-within { border-color:var(--ws-red); box-shadow:0 0 0 3px var(--ws-ring); }
        .ws-search input { width:100%; min-width:0; outline:none; color:var(--ws-ink); }
        .ws-search input::placeholder { color:var(--ws-dim); }
        .ws-search kbd { border:1px solid var(--ws-line); font:12px/16px system-ui; padding:0 4px; border-radius:4px; }
        .ws-search:focus-within kbd, .ws-search:has(input:not(:placeholder-shown)) kbd { display:none; }
        .ws-files .ws-icon:last-child { width:16px; height:16px; }
        .ws-tools .ws-add { padding:0 16px; background:var(--ws-button); border-color:transparent; color:white; font-weight:600; }
        .ws-add:hover { background:var(--ws-button-hover); }
        .ws-menu { position:fixed; z-index:30; background:var(--ws-surface); border-radius:12px; border:1px solid var(--ws-line); box-shadow:0 8px 24px #1e293b1a; padding:4px; min-width:10rem; }
        .ws-menu button { display:flex; align-items:center; gap:12px; width:100%; padding:12px; border-radius:8px; background:var(--ws-surface); color:var(--ws-text); font:500 14px/20px system-ui; white-space:nowrap; }
        .ws-menu button:hover, .ws-menu .ws-delete { color:var(--ws-red); background:var(--ws-soft); }
        .ws-row { display:flex; justify-content:center; align-items:center; gap:4px; }
        .ws-scroll th { background:var(--ws-soft); font-weight:500; color:var(--ws-text); border-block:1px solid var(--ws-line); padding:12px; }
        .ws-scroll td:not([colspan]) { height:56px; padding:8px 12px; }
        .ws-scroll tbody tr:has(.ws-code):hover { background:var(--ws-soft); }
        .ws-scroll .ws-details { display:none; }
        .ws-empty { display:flex; align-items:center; flex-direction:column; gap:8px; padding:clamp(32px,14vh,160px) 16px; color:var(--ws-dim); font-weight:400; }
        .ws-empty svg { width:160px; fill:none; stroke-linejoin:round; stroke-linecap:round; }
        .ws-empty h2 { color:var(--ws-ink); font:600 18px/28px system-ui; margin-top:16px; }
        .ws-footer { justify-content:space-between; flex-wrap:wrap; color:var(--ws-dim); border-top:1px solid var(--ws-line); padding:16px 24px; }
        .ws-footer b { color:var(--ws-ink); font-weight:600; }
        #wsTotals { flex-wrap:wrap; gap:16px; }
        .periods small { grid-column:1/-1; color:var(--ws-dim); font-size:12px; }
        #returnFields { margin-top:16px; text-align:left; font-size:14px; }
        #returnFields label { display:flex; align-items:center; justify-content:space-between; gap:8px; margin:10px 0; }
        #returnFields label[hidden] { display:none; }
        #returnFields input { width:110px; padding:7px 10px; border-radius:8px; border:1px solid var(--ws-line); text-align:right; }
        #returnPreview { display:block; white-space:pre-line; font-weight:600; padding:10px; border-radius:8px; background:var(--ws-canvas); }
        #batchReturnRows, #sourceOptions { overflow-y:auto; max-height:34dvh; }
        #batchReturnRows label { padding:6px 0; border-bottom:1px solid var(--ws-line); }
        #batchReturnRows input { flex:none; }
        #batchReturnRows span, #sourceOptions span { white-space:pre-line; overflow-wrap:anywhere; }
        #sourceOptions label { display:flex; align-items:center; gap:10px; border:1px solid var(--ws-line); border-radius:10px; padding:10px; margin-top:8px; text-align:left; font-size:14px; cursor:pointer; }
        #sourceOptions label:has(:checked) { background:var(--ws-pink); border-color:var(--ws-red); }
        #sourceOptions input { accent-color:var(--ws-red); flex:none; }
        #sysConfirmBox { max-height:95dvh; overflow-y:auto; overflow-wrap:anywhere; }
        #statsSummaryPanel { max-height:30dvh; }
        .ws-main [hidden] { display:none !important; }
        .ws-head button:focus-visible,.ws-main button:focus-visible { outline:2px solid var(--ws-red); outline-offset:2px; }
        @media(max-width:82rem) {
            .ws-tabs button { padding-inline:12px; }
            .ws-tools { gap:8px; }
            .ws-search { width:15rem; }
            .ws-search kbd { display:none; }
            .ws-scroll th, .ws-scroll td:not([colspan]) { padding-inline:8px; }
            .ws-head nav { gap:16px; }
        }
        @media(max-width:62rem) {
            .ws-bar { flex-wrap:wrap; }
            .ws-tools { width:100%; }
            .ws-search { flex:1; }
            .ws-head { gap:16px; }
            .ws-head h1::after { margin-left:4px; }
        }
        @media(max-width:44rem) {
            .ws-head { display:grid; grid-template-columns:1fr auto; gap:0; padding-top:12px; }
            .ws-head h1::after { display:none; }
            .ws-head h1 { font-size:18px; gap:8px; }
            .ws-head h1 img { width:32px; height:32px; }
            .ws-head nav { grid-row:2; grid-column:1/-1; justify-content:space-between; gap:0; }
            .ws-head nav button { height:52px; font-size:14px; gap:4px; }
            .ws-head nav .ws-icon { width:18px; }
            .ws-main { padding:12px 8px; }
            .ws-bar { padding:12px; gap:12px; }
            .ws-tabs { width:100%; }
            .ws-tabs button { flex:1; padding-inline:4px; }
            .ws-tools { flex-wrap:wrap; }
            .ws-tools > * { flex:1; }
            .ws-tools .ws-search { flex-basis:100%; }
            .ws-files { width:100%; }
            .ws-footer { padding:8px 12px; gap:4px; }
            #wsTotals { gap:4px 12px; font-size:12px; }
            .ws-scroll table, .ws-scroll tbody, .ws-scroll thead, .ws-scroll thead tr { display:block; }
            .ws-scroll th:not(:has(input)) { display:none; }
            .ws-scroll th:has(input) { display:flex; align-items:center; gap:16px; width:100%; padding-inline:16px; }
            .ws-scroll th:has(input)::after { content:"全选"; }
            #tableBody tr:not(:has([colspan])) { display:grid; grid-template-columns:auto minmax(0,1fr) auto; align-items:center; gap:4px 12px; padding:12px; }
            #tableBody td { display:none; }
            #tableBody td[colspan] { display:block; }
            #tableBody td:not([colspan]) { padding:0; height:auto; width:auto; min-width:0; white-space:normal; overflow-wrap:anywhere; max-width:none; }
            #tableBody td:has(input) { display:flex; justify-content:center; grid-area:1/1; }
            #tableBody .ws-code { display:block; grid-area:1/2; }
            #tableBody .ws-date { display:block; grid-area:2/2; text-align:left; font-size:12px; }
            #tableBody .ws-value { display:grid; grid-area:1/3; }
            #tableBody .ws-value::before { content:attr(data-label); font-size:12px; font-weight:400; color:var(--ws-dim); }
            #tableBody .ws-operation { display:block; grid-area:2/3; }
            #tableBody .ws-row { justify-content:flex-end; }
            #tableBody .ws-index { display:block; grid-area:2/1; }
            .ws-index span { display:none; }
            .ws-index .ws-details { display:grid; place-items:center; }
            .ws-details[aria-expanded=true] svg { transform:rotate(180deg); }
            #tableBody tr:has([aria-expanded=true].ws-details) td[data-label]:not(.ws-value) { display:flex; grid-column:2/-1; gap:8px; justify-content:space-between; text-align:right; }
            #tableBody td[data-label]:not(.ws-value)::before { content:attr(data-label); white-space:nowrap; color:var(--ws-dim); }
            .ws-empty { padding:24px 8px; }
            .ws-empty svg { width:96px; }
            #paginationPanel { flex-wrap:wrap; gap:8px; }
        }
        @media(max-height:42rem) {
            body { overflow:auto; }
            .ws-main { flex:none; min-height:34rem; }
            .ws-scroll { max-height:70dvh; }
        }
        .modal-enter { opacity: 0; transform: scale(0.97); }
        .modal-enter-active { opacity: 1; transform: scale(1); transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1); }
        input[type=number]::-webkit-inner-spin-button, input[type=number]::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
        input[type=number] { -moz-appearance: textfield; }
        input::placeholder { color: #94a3b8; }
        .custom-checkbox { width: 1rem; height: 1rem; border-radius: 0.2rem; border: 1.5px solid #cbd5e1; cursor: pointer; accent-color: #8B0000; transition: all 0.2s; }
        .custom-checkbox:hover { border-color: #8B0000; }
        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
        .hide-scrollbar::-webkit-scrollbar { display: none; }
            .draft-status { grid-column:1/-1; font-size:13px; line-height:1.5; margin:0 0 8px }
        #draftConflict { margin:auto; width:min(440px,92vw); padding:24px; border:0; border-radius:14px; color:var(--ws-ink); font-size:14px }
        #draftConflict::backdrop { background:#0f172a66 }
        #draftConflict h3 { font-size:17px; font-weight:600; margin-bottom:10px }
        #draftConflict pre { margin:16px 0; padding:12px; background:var(--ws-soft); white-space:pre-wrap; overflow-wrap:anywhere; max-height:40vh; overflow:auto; font:inherit }
        #draftConflict form { display:flex; flex-wrap:wrap; gap:8px; justify-content:flex-end }
        #auditDetail { margin:auto; width:min(460px,94vw); max-height:90dvh; overflow:auto; border:0; border-radius:16px; padding:22px; color:var(--ws-ink); font-size:14px }
        #auditDetail::backdrop { background:#0f172a66 }
        #auditDetail h3 { font-size:17px; font-weight:600; overflow-wrap:anywhere }
        #auditDetail p { margin:6px 0 16px; color:var(--ws-dim) }
        #auditDetail dl div { display:flex; justify-content:space-between; gap:12px; padding:10px 0; border-top:1px solid var(--ws-line) }
        #auditDetail dd { font-variant-numeric:tabular-nums; text-align:right; overflow-wrap:anywhere }
    </style>
    <link rel="stylesheet" href="assets/workstation.css?v=20261215.9">
</head>
<body data-draft-owner="<?= (int) $owner_id ?>-<?= (int) $currentUser['id'] ?>" class="text-slate-800 antialiased selection:bg-[#8B0000] selection:text-white">
    <script>
        <?php if ($freshLogin): ?>
        sessionStorage.removeItem('sys_tab_locked');
        localStorage.removeItem('sys_global_locked');
        localStorage.removeItem('sys_shared_active_time');
        <?php endif; ?>
        const CSRF_TOKEN = <?php echo json_encode(csrf_token(), JSON_UNESCAPED_SLASHES); ?>;
        async function apiFetch(input, init = {}) {
            const options = {...init};
            const method = String(options.method || 'GET').toUpperCase();
            if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) {
                const headers = new Headers(options.headers || {});
                headers.set('X-CSRF-Token', CSRF_TOKEN);
                options.headers = headers;
            }
            return window.fetch(input, options);
        }

        function relockFinance() {
            const body = new FormData();
            body.append('action', 'relock');
            return apiFetch('api_inventory.php', {method:'POST', body, signal:globalThis.AbortSignal?.timeout?.(12000)});
        }

        const phpTag = '<' + '?php';
        const parsePHP = (str, def) => {
            if (str.trim().startsWith(phpTag) || str.includes(phpTag)) return def;
            const num = parseInt(str, 10);
            return isNaN(num) ? def : num;
        };

        const PERM_FINANCE = parsePHP("<?php echo $perm_finance; ?>", 1);
        const PERM_EDIT = parsePHP("<?php echo $perm_edit; ?>", 1);
        const PERM_DELETE = parsePHP("<?php echo $perm_delete; ?>", 1);
        const PERM_DOWNLOAD_TPL = parsePHP("<?php echo $perm_download_tpl; ?>", 1);
        const PERM_IMPORT = parsePHP("<?php echo $perm_import; ?>", 1);
        const PERM_ADD = parsePHP("<?php echo $perm_add; ?>", 1);
        const PERM_EXPORT = parsePHP("<?php echo $perm_export; ?>", 1);
        const rawSubAcc = "<?php echo $is_sub_account ? 'true' : 'false'; ?>";
        const IS_SUB_ACCOUNT = (rawSubAcc.trim().startsWith(phpTag) || rawSubAcc.includes(phpTag)) ? false : (rawSubAcc === 'true');

        let TIMEOUT_MINUTES = parsePHP("<?php echo $timeout_minutes; ?>", 20);
        const LOCK_TABS = {
            'US': parsePHP("<?php echo $l_us; ?>", 0),
            'TRANSIT': parsePHP("<?php echo $l_transit; ?>", 0),
            'CN_WH': parsePHP("<?php echo $l_cn; ?>", 0),
            'SOLD': parsePHP("<?php echo $l_sold; ?>", 1),
            'REPAIR': parsePHP("<?php echo $l_repair; ?>", 0),
            'REPAIR_DONE': parsePHP("<?php echo $l_repair_done; ?>", 0),
            'PARTS': parsePHP("<?php echo $l_parts; ?>", 0),
            'PARTS_SOLD': parsePHP("<?php echo $l_parts_sold; ?>", 1)
        };

        let isFinanceUnlocked = false;
        let currentTab = '';

        const p_cn = parsePHP("<?php echo $p_cn; ?>", 1);
        const p_us = parsePHP("<?php echo $p_us; ?>", 1);
        const p_transit = parsePHP("<?php echo $p_transit; ?>", 1);
        const p_sold = parsePHP("<?php echo $p_sold; ?>", 1);
        const p_repair = parsePHP("<?php echo $p_repair; ?>", 1);
        const p_repair_done = parsePHP("<?php echo $p_repair_done; ?>", 1);
        const p_parts = parsePHP("<?php echo $p_parts; ?>", 1);
        const p_parts_sold = parsePHP("<?php echo $p_parts_sold; ?>", 1);

        if(p_cn === 1) currentTab = 'CN_WH';
        if (!currentTab) {
            const availableTabs = [];
            if(p_us === 1) availableTabs.push('US');
            if(p_transit === 1) availableTabs.push('TRANSIT');
            if(p_sold === 1) availableTabs.push('SOLD');
            if(p_parts === 1) availableTabs.push('PARTS');
            if(p_parts_sold === 1) availableTabs.push('PARTS_SOLD');
            if(p_repair === 1) availableTabs.push('REPAIR');
            if(p_repair_done === 1) availableTabs.push('REPAIR_DONE');
            if(availableTabs.length > 0) currentTab = availableTabs[0];
        }
        if (!currentTab) currentTab = 'NONE';

        // === 🌟 1. 全局活跃度共享（带防卡顿优化） ===
        let tabLastActive = Date.now();
        function updateTabActivity() {
            let now = Date.now();
            if (now - tabLastActive > 1000) { // 每秒最多记录一次，防止鼠标滑动导致浏览器卡顿
                tabLastActive = now;
                localStorage.setItem('sys_shared_active_time', tabLastActive.toString());
            }
        }
        ['mousemove', 'mousedown', 'keypress', 'touchmove', 'scroll', 'click'].forEach(evt => {
            document.addEventListener(evt, updateTabActivity, { passive: true });
        });

        // === 🎨 渲染锁屏画面 ===
        const unlockAccount = <?= json_encode(['id'=>(int) $currentUser['id'], 'username'=>$currentUser['username']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS) ?>;
        let lockRequest = null;
        function renderTabLockScreen() {
            window.inventoryDrafts?.flush();
            document.body.innerHTML = `
                <div class="ws-locked" style="display:flex; height:100vh; width:100vw; background:var(--ws-soft); align-items:center; justify-content:center; flex-direction:column; font-family:sans-serif;">
                    <svg style="width:64px; height:64px; margin-bottom:16px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                    <h2 style="color:var(--ws-ink);margin-bottom:10px;font-size:20px">工作台已锁定</h2>
                    <p id="unlock_note" role="status" style="font-size:14px;margin-bottom:20px">请输入当前账号的登录密码继续。</p>
                    <form id="unlock_form" onsubmit="event.preventDefault(); unlockTab()" style="width:280px;max-width:100%">
                        <input type="password" id="unlock_pwd" autocomplete="current-password" aria-label="登录密码" aria-describedby="unlock_note" required placeholder="登录密码" style="width:100%;margin-bottom:12px">
                        <button type="submit" id="unlock_submit" style="width:100%;color:white;padding:10px;border-radius:8px;font-size:14px;font-weight:600">验证密码并解锁</button>
                    </form>
                    <a id="unlock_login" href="login.php" style="padding:12px;color:var(--ws-text);font-size:14px;text-decoration:underline;text-underline-offset:4px">切换账号</a>
                </div>
            `;
            document.getElementById('unlock_pwd').focus();
        }

        async function lockIdleTab() {
            renderTabLockScreen();
            // Finish relocking before preparing a new login, even if the old login already expired.
            lockRequest = relockFinance().catch(() => null);
            await lockRequest;
        }

        async function readyToResume() {
            if (await window.inventoryDrafts?.syncAfterUnlock() !== false) return true;
            document.getElementById('unlock_note').textContent = '最新修改尚未暂存，请保留此标签页，确认网络和账号后重试。';
            return false;
        }

        window.unlockTab = async function() {
            const field = document.getElementById('unlock_pwd');
            const button = document.getElementById('unlock_submit');
            const note = document.getElementById('unlock_note');
            if (button.disabled || !field.value) return;
            field.disabled = button.disabled = true;
            button.textContent = '验证中…';
            const body = new FormData();
            body.set('username', unlockAccount.username);
            body.set('user_id', unlockAccount.id);
            body.set('password', field.value);
            field.value = '';
            try {
                await lockRequest;
                // The original page's form may have expired. Authenticate once with the login form.
                const url = 'login.php?unlock=1';
                const prepare = await fetch(url, {cache:'no-store', redirect:'error', signal:globalThis.AbortSignal?.timeout?.(12000)});
                const form = await prepare.json();
                if (!prepare.ok || !form.csrf) throw new Error('Login form unavailable');
                body.set('_csrf_token', form.csrf);
                const response = await fetch(url, {method:'POST', body, redirect:'error', signal:globalThis.AbortSignal?.timeout?.(12000)});
                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    // Only the freshly authenticated workbench clears the shared lock.
                    if (await readyToResume()) return window.location.replace('index.php');
                } else {
                    note.textContent = result.message || '解锁失败，请重试。';
                }
            } catch {
                note.textContent = '暂时无法验证，请检查网络后重试。';
            }
            field.disabled = button.disabled = false;
            button.textContent = '验证密码并解锁';
            field.focus();
        };

        // === 🚨 2. 跨标签页状态同步（双向联动） ===
        window.addEventListener('storage', async (e) => {
            if (e.key === 'sys_global_locked') {
                if (e.newValue === '1') {
                    sessionStorage.setItem('sys_tab_locked', '1');
                    renderTabLockScreen();
                } else if (e.newValue === null) {
                    // 如果别的页面解开了密码，当前页面也自动解开并刷新
                    if (sessionStorage.getItem('sys_tab_locked') === '1') {
                        if (!await readyToResume() || localStorage.getItem('sys_global_locked') === '1') return;
                        sessionStorage.removeItem('sys_tab_locked');
                        window.location.reload();
                    }
                }
            }
        });

        // === 🛡️ 3. 初始加载防御 ===
        if (sessionStorage.getItem('sys_tab_locked') === '1' || localStorage.getItem('sys_global_locked') === '1') {
            sessionStorage.setItem('sys_tab_locked', '1');
            document.documentElement.style.visibility = 'hidden';
            window.addEventListener('DOMContentLoaded', () => {
                document.documentElement.style.visibility = 'visible';
                renderTabLockScreen();
            });
        } else {
            // === ⏱️ 4. 核心心跳与智能超时控制 ===
            setInterval(() => {
                let isLocked = sessionStorage.getItem('sys_tab_locked') === '1' || localStorage.getItem('sys_global_locked') === '1';
                let now = Date.now();

                // 读取全局最高活跃时间，防止后台页面被误杀
                let sharedActive = parseInt(localStorage.getItem('sys_shared_active_time') || '0');
                if (sharedActive > tabLastActive) {
                    tabLastActive = sharedActive;
                }

                if (TIMEOUT_MINUTES > 0) {
                    let elapsed = now - tabLastActive;
                    if (elapsed > TIMEOUT_MINUTES * 60 * 1000) {
                        if (!isLocked) {
                            sessionStorage.setItem('sys_tab_locked', '1');
                            localStorage.setItem('sys_global_locked', '1'); // 触发全网锁定
                            isLocked = true;
                            lockIdleTab();
                        }
                    }
                }

                // 阻断幽灵心跳：离开座位 35 秒后彻底闭嘴，让后端的 PHP 会话自然死亡
                if (!isLocked && (now - tabLastActive < 35000)) {
                    apiFetch('api_inventory.php?action=heartbeat').catch(()=>'');
                }
            }, 30000);
        }
        // ----------------------------------------------------
    </script>

    <svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" class="absolute" aria-hidden="true">
        <path id="ws-lock" d="M6 10h12a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2zm1 0V7a5 5 0 0 1 10 0v3m-5 4v3"/>
        <path id="ws-unlock" d="M6 10h12a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2zm1 0V7a5 5 0 0 1 10 0m-5 7v3"/>
        <path id="ws-shield" d="M12 2 3 6v5c0 5 4 9 9 11 5-2 9-6 9-11V6zM8 12l3 3 5-6"/>
        <path id="ws-warehouse" d="M2 9l10-6 10 6M4 8v13h16V8M8 21V11h8v10M8 15h8"/>
        <path id="ws-users" d="M15 21v-2a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v2M12.5 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0ZM16 3a4 4 0 0 1 0 8m1 3a5 5 0 0 1 5 5v2"/>
        <path id="ws-audit" d="M8 5H4v16h16V5h-4M8 3h8v4H8zM8 12h8m-8 4h6"/>
        <path id="ws-register" d="M15 21a6 6 0 0 0-6-6H8a6 6 0 0 0-6 6M12.5 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0ZM19 6v6m-3-3h6"/>
        <path id="ws-setting" d="M4 6h6m5 0h5M4 18h3m5 0h8M10 4h5v4h-5zM7 16h5v4H7z"/>
        <path id="ws-logout" d="M10 3H4v18h6M9 12h12m-5-5 5 5-5 5"/>
        <path id="ws-edit" d="m15 5 4 4M4 16 16.5 3.5a2.8 2.8 0 0 1 4 4L8 20l-5 1z"/>
        <path id="ws-move" d="M4 12h16m-6-6 6 6-6 6"/>
        <path id="ws-back" d="M4 9h11a6 6 0 0 1 0 12h-3M9 4 4 9l5 5"/>
        <path id="ws-trash" d="M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/>
        <path id="ws-plus" d="M12 4v16M4 12h16"/>
        <path id="ws-close" d="M6 6l12 12M18 6 6 18"/>
        <path id="ws-check" d="M4 12l5 5L20 6"/>
        <path id="ws-money" d="M8 4l4 6 4-6M6 10h12m-12 5h12m-6-5v10"/>
    </svg>
    <header class="ws-head">
        <h1><img width="36" height="36" src="assets/inventory-logo.svg?v=20261215.3" alt="">金牌卖家</h1>
        <nav aria-label="业务分类">
            <?php if ($p_us == 1 || $p_transit == 1 || $p_cn == 1 || $p_sold == 1): ?>
            <button data-section="devices" onclick="switchSection(this)"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 17V5h16v12M2 17h20v2H2zM10 8h4"/></svg>整机库存</button>
            <?php endif; ?>
            <?php if ($p_parts == 1 || $p_parts_sold == 1): ?>
            <button data-section="parts" onclick="switchSection(this)"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 5h14v14H5zM9 9h6v6H9zM9 2v3m6-3v3M9 19v3m6-3v3M2 9h3m-3 6h3m14-6h3m-3 6h3"/></svg>零配件</button>
            <?php endif; ?>
            <?php if ($p_repair == 1 || $p_repair_done == 1): ?>
            <button data-section="repair" onclick="switchSection(this)"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M14.2 4.4a5.5 5.5 0 0 0-6.9 7L2.9 16a3.1 3.1 0 1 0 4.4 4.4l4.6-4.6a5.6 5.6 0 0 0 7-7l-3.7 3.5-3-1-1-3.2z"/></svg>售后维修</button>
            <?php endif; ?>
        </nav>
        <div class="ws-account">
            <div class="hidden lg:flex items-center gap-2 text-slate-500"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5h16v16H4zM4 10h16M8 3v4m8-4v4"/></svg><time id="widget_datetime"></time></div>
            <div class="theme-picker"></div>
            <div class="relative" id="userMenuContainer">
                <button type="button" class="ws-user" aria-label="账号菜单" onclick="document.getElementById('userMenu').classList.toggle('hidden')">
                    <?php if($is_sub_account): ?>
                        <div class="w-7 h-7 rounded-full bg-orange-500 text-white flex items-center justify-center text-xs font-bold">员工</div>
                    <?php else: ?>
                        <div class="w-7 h-7 rounded-full bg-red-50 text-[#b51624] flex items-center justify-center text-[13px] font-bold"><?php echo e(first_character((string) ($_SESSION['username'] ?? '用'))); ?></div>
                    <?php endif; ?>
                    <span class="text-[14px] font-bold tracking-wide"><?php echo htmlspecialchars($_SESSION['username'] ?? '预览用户'); ?></span>
                    <svg class="w-4 h-4 opacity-70" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                </button>
                <div id="userMenu" class="absolute right-0 top-full mt-1.5 w-48 bg-white rounded-xl shadow-xl border border-slate-100 hidden flex-col py-1.5 text-slate-700 z-50">
                    <?php if(!empty($is_initial_admin) && $is_initial_admin): ?>
                    <div class="px-4 py-2 bg-slate-50 text-[11px] font-bold text-slate-400 border-b border-slate-100 mb-1">
                        系统当前有 <?php echo $user_count; ?> 位用户注册
                    </div>
                    <?php endif; ?>
                    <button class="w-full flex items-center gap-2 px-4 py-2 hover:bg-slate-50" onclick="document.getElementById('userMenu').classList.add('hidden'); openSettingsModal();"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-setting"/></svg>系统设置</button>
                    <div class="border-t border-slate-100 my-1"></div>
                    <form method="POST" action="logout.php">
                        <input type="hidden" name="_csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <button type="submit" class="w-full px-4 py-2.5 hover:bg-red-50 hover:text-red-600 cursor-pointer flex items-center gap-2 font-bold text-[13px] transition-colors"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-logout"/></svg>退出登录</button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    <main class="ws-main">
        <div class="ws-panel">
            <div class="ws-bar">
                <div class="ws-tabs" role="group" aria-label="仓库和状态">
                    <?php if ($p_us == 1): ?><button data-section="devices" onclick="switchTab('US')" id="tab_US" class="tab-btn" hidden>美国仓</button><?php endif; ?>
                    <?php if ($p_transit == 1): ?><button data-section="devices" onclick="switchTab('TRANSIT')" id="tab_TRANSIT" class="tab-btn" hidden>国外途中</button><?php endif; ?>
                    <?php if ($p_cn == 1): ?><button data-section="devices" onclick="switchTab('CN_WH')" id="tab_CN_WH" class="tab-btn" hidden>国内仓</button><?php endif; ?>
                    <?php if ($p_sold == 1): ?><button data-section="devices" onclick="switchTab('SOLD')" id="tab_SOLD" class="tab-btn" hidden>已售出</button><?php endif; ?>
                    <?php if ($p_parts == 1): ?><button data-section="parts" onclick="switchTab('PARTS')" id="tab_PARTS" class="tab-btn" hidden>零配件仓</button><?php endif; ?>
                    <?php if ($p_parts_sold == 1): ?><button data-section="parts" onclick="switchTab('PARTS_SOLD')" id="tab_PARTS_SOLD" class="tab-btn" hidden>已售配件</button><?php endif; ?>
                    <?php if ($p_repair == 1): ?><button data-section="repair" onclick="switchTab('REPAIR')" id="tab_REPAIR" class="tab-btn" hidden>维修中</button><?php endif; ?>
                    <?php if ($p_repair_done == 1): ?><button data-section="repair" onclick="switchTab('REPAIR_DONE')" id="tab_REPAIR_DONE" class="tab-btn" hidden>维修完毕</button><?php endif; ?>
                </div>
                <div class="ws-tools">
                    <button id="resumeDraft" class="ws-files" hidden>恢复草稿</button>
                    <button id="wsLock" class="ws-files" hidden onclick="toggleFinanceLock()"></button>
                    <div class="ws-search">
                        <svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0Zm-2 5 6 6"/></svg>
                        <input type="search" id="searchInput" aria-label="搜索当前列表" maxlength="100" autocomplete="off" placeholder="搜索当前列表">
                        <kbd>/</kbd>
                    </div>
                    <?php if ($perm_import || $perm_download_tpl || $perm_export): ?>
                    <div>
                        <button class="ws-files" onclick="toggleActions(this)" aria-expanded="false"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h17l-4-4m5 14H4l4 4"/></svg>导入导出<svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></button>
                        <div class="ws-menu" hidden>
                            <?php if ($perm_import): ?>
                            <button onclick="document.getElementById('excelUpload').click()"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 16V3m-5 5 5-5 5 5M4 15v5h16v-5"/></svg>批量导入</button>
                            <?php endif; ?>
                            <?php if ($perm_download_tpl): ?><button onclick="downloadTemplate()"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M14 3H5v18h14V8l-5-5v5h5M9 12h6m-6 4h6"/></svg>下载模板</button><?php endif; ?>
                            <?php if ($perm_export): ?><button onclick="exportToExcel()"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3v13m-5-5 5 5 5-5M4 15v5h16v-5"/></svg>导出当前页</button><?php endif; ?>
                        </div>
                        <?php if ($perm_import): ?><input type="file" id="excelUpload" accept=".xlsx, .xls" hidden onchange="handleExcelUpload(event)"><?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if ($perm_add): ?><button class="ws-add" onclick="openModal()"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 4v16M4 12h16"/></svg>新增记录</button><?php endif; ?>
                </div>
            </div>
            <?php if($perm_edit == 1 || $perm_delete == 1): ?>
            <div id="batchActionPanel" class="hidden" role="group" aria-label="批量操作">
                <span class="batch-selection" role="status">已选 <span id="selectedCount">0</span> 项</span>
                <?php if($perm_edit == 1): ?>
                <button onclick="openBatchEditModal()" class="ws-action"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="#ws-edit"/></svg>批量编辑</button>
                <div class="batch-flow">
                    <button onclick="executeBatchMove()" id="batchMoveBtn" class="ws-action ws-primary" hidden><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="#ws-move"/></svg><span aria-live="polite"></span></button>
                    <button onclick="executeBatchMove(true)" id="batchBackBtn" class="ws-action" hidden><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="#ws-back"/></svg><span></span></button>
                </div>
                <?php endif; ?>
                <?php if($perm_delete == 1): ?>
                <button onclick="executeBatchDelete()" class="ws-action ws-danger"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="#ws-trash"/></svg>删除</button>
                <?php endif; ?>
                <?php if ($perm_edit): ?><div id="batchSaleGaps"></div><?php endif; ?>
            </div>
            <?php endif; ?>

            <div id="statsSummaryPanel" class="hidden flex-none bg-white border-b border-slate-100 p-3 overflow-y-auto"></div>

            <div class="ws-scroll flex-1 overflow-auto">
                <table class="w-full text-left text-sm border-collapse select-text">
                    <thead id="tableHead" class="bg-[#F8F9FA] text-slate-500 sticky top-0 z-10 shadow-sm"></thead>
                    <tbody id="tableBody" class="divide-y divide-slate-100 bg-white select-text"><tr><td colspan="14" class="text-center py-20 text-slate-400">数据加载中...</td></tr></tbody>
                </table>
            </div>

            <div class="ws-footer"><span id="wsCount" aria-live="polite"></span><div id="wsTotals"></div></div>
            <div id="paginationPanel" class="flex-none p-2.5 bg-[#F8F9FA] border-t border-slate-200 flex justify-between items-center hidden text-sm">
                <div class="text-slate-500 font-medium ml-2" id="pageInfo"></div>
                <div class="flex gap-2 mr-2" id="pageControls"></div>
            </div>
        </div>
    </main>

    <div id="dispatchModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[70] hidden flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-sm rounded-xl shadow-2xl overflow-hidden modal-enter border border-slate-100" id="dispatchContent">
            <div class="px-6 py-4 bg-indigo-50 border-b border-indigo-100 flex justify-between items-center">
                <h3 class="font-black text-base text-indigo-900" id="dispatchTitle">拆分出库</h3>
                <button type="button" aria-label="关闭" onclick="closeDispatchModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="p-6">
                <form id="dispatchForm" onsubmit="submitDispatch(event)" class="space-y-4">
                    <input type="hidden" id="dispatch_id">
                    <input type="hidden" id="dispatch_row_version">

                    <div>
                        <label class="block text-sm font-bold text-slate-700 mb-1">出库数量 <span class="text-xs text-indigo-600 font-normal ml-1" id="dispatch_max_label"></span></label>
                        <input type="number" id="dispatch_qty" min="1" required class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-all">
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-slate-700 mb-1">单件收款 (¥)</label>
                        <input type="number" step="0.01" id="dispatch_unit_collected" placeholder="输入单件收款金额" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-all">
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-slate-700 mb-1">收货人*</label>
                        <input type="text" id="dispatch_receiver" required autocomplete="off" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-all">
                    </div>

                    <div class="mt-6 pt-4 border-t border-slate-100 flex justify-end gap-2">
                        <button type="button" onclick="closeDispatchModal()" class="px-5 py-2 text-sm bg-slate-100 text-slate-600 font-bold rounded-lg hover:bg-slate-200 transition-all">取消</button>
                        <button type="submit" class="px-5 py-2 text-sm font-bold text-white bg-indigo-600 rounded-lg shadow-sm hover:bg-indigo-700 transition-all">确认出库</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div id="batchEditModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[60] hidden flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-lg rounded-xl shadow-2xl overflow-hidden modal-enter border border-slate-100" id="batchEditContent">
            <div class="px-6 py-4 bg-slate-50 border-b border-slate-100 flex justify-between items-center">
                <h3 class="font-black text-base text-slate-800">批量编辑</h3>
                <button type="button" aria-label="关闭" onclick="closeBatchEditModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="p-6">
                <form id="batchEditForm" onsubmit="submitBatchEdit(event)" class="space-y-4">
                    <div class="flex items-center gap-3">
                        <input type="checkbox" name="update_batch_no" id="chk_batch_no" onchange="document.getElementById('batch_batch_no').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_no" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">批次</label>
                        <input type="text" name="batch_no" id="batch_batch_no" disabled class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <div class="flex items-center gap-3">
                        <input type="checkbox" name="update_config" id="chk_batch_config" onchange="document.getElementById('batch_config').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_config" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">配置</label>
                        <input type="text" name="config_desc" id="batch_config" disabled class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <?php if($perm_finance == 1): ?>
                    <div id="batch_cost_container" class="flex items-center gap-3">
                        <input type="checkbox" name="update_cost" id="chk_batch_cost" onchange="document.getElementById('batch_cost').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_cost" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">单件成本(¥)</label>
                        <input type="number" step="0.01" name="unit_cost" id="batch_cost" disabled required min="0" placeholder="清零请输入 0" class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 text-right outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <?php endif; ?>
                    <div id="batch_freight_container" class="flex items-center gap-3">
                        <input type="checkbox" name="update_freight" id="chk_batch_freight" onchange="document.getElementById('batch_freight').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_freight" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">单件运费(¥)</label>
                        <input type="number" step="0.01" name="unit_freight" id="batch_freight" disabled required min="0" placeholder="清零请输入 0" class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 text-right outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <div class="flex items-center gap-3">
                        <input type="checkbox" name="update_receiver" id="chk_batch_receiver" onchange="document.getElementById('batch_receiver').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_receiver" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">收货人</label>
                        <input type="text" name="receiver" id="batch_receiver" autocomplete="off" disabled class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <div class="flex items-center gap-3">
                        <input type="checkbox" name="update_remarks" id="chk_batch_remarks" onchange="document.getElementById('batch_remarks').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_remarks" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">备注</label>
                        <input type="text" name="remarks" id="batch_remarks" autocomplete="off" disabled class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <div class="flex items-center gap-3">
                        <input type="checkbox" name="update_collected_amount" id="chk_batch_collected_amount" onchange="document.getElementById('batch_collected_amount').disabled = !this.checked" class="custom-checkbox flex-none">
                        <label for="chk_batch_collected_amount" class="text-sm font-bold w-16 text-slate-700 cursor-pointer">单件收款(¥)</label>
                        <input type="number" step="0.01" name="unit_collected" id="batch_collected_amount" disabled required min="0" placeholder="清零请输入 0" class="flex-1 text-sm border border-slate-200 rounded-lg px-3 py-2 disabled:bg-slate-50 text-right outline-none focus:ring-1 focus:ring-[#8B0000] focus:border-[#8B0000] transition-all">
                    </div>
                    <div class="mt-6 pt-4 border-t border-slate-100 flex justify-end gap-3">
                        <button type="button" onclick="closeBatchEditModal()" class="px-5 py-2 text-sm bg-slate-100 text-slate-600 font-bold rounded-lg hover:bg-slate-200 transition-all">取消</button>
                        <button type="submit" class="px-5 py-2 text-sm font-bold text-white bg-[#8B0000] rounded-lg shadow-sm hover:bg-[#600000] transition-all">确认覆盖</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div id="settingsModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[110] hidden flex items-center justify-center p-4">
        <div class="bg-slate-50 w-full max-w-4xl h-[650px] rounded-xl shadow-2xl overflow-hidden modal-enter flex flex-col border border-slate-200" id="settingsContent">
            <div class="px-6 py-4 bg-white border-b border-slate-200 flex justify-between items-center shadow-sm z-10">
                <h3 class="font-black text-base text-slate-800 flex items-center gap-2"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-setting"/></svg>系统设置</h3>
                <button type="button" aria-label="关闭" onclick="closeSettingsModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="flex flex-1 overflow-hidden">
                <div class="settings-nav" role="group" aria-label="设置分类">
                    <button onclick="switchSetTab('pwd')" id="setTab_pwd" class="set-tab-btn"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-shield"/></svg>账号安全</button>
                    <?php if(!$is_sub_account): ?>
                    <button onclick="switchSetTab('tabs')" id="setTab_tabs" class="set-tab-btn"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-warehouse"/></svg>仓库配置</button>
                    <button onclick="switchSetTab('sub')" id="setTab_sub" class="set-tab-btn"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-users"/></svg>员工管理</button>
                    <button onclick="switchSetTab('audit')" id="setTab_audit" class="set-tab-btn"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-audit"/></svg>操作日志</button>
                    <?php endif; ?>
                    <?php if($is_initial_admin): ?>
                    <button onclick="switchSetTab('registration')" id="setTab_registration" class="set-tab-btn"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-register"/></svg>注册管理</button>
                    <?php endif; ?>
                </div>

                <div class="settings-body">
                    <div id="setPanel_pwd" class="space-y-6">

                        <?php if(!$is_sub_account && empty($currentUser['sec_q1'])): ?>
                        <div class="settings-section">
                            <h4 class="font-black text-[15px] text-slate-800 mb-4 pb-3 border-b border-slate-100">设置密保问题</h4>
                            <div class="space-y-3 mb-4">
                                <div>
                                    <select id="my_q1" class="w-full text-sm border border-slate-200 rounded-t-lg px-4 py-2.5 bg-slate-50 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                        <option value="您出生的城市是哪里？">问题1：您出生的城市是哪里？</option>
                                        <option value="您小学班主任的名字是？">问题1：您小学班主任的名字是？</option>
                                        <option value="您的初恋名字是？">问题1：您的初恋名字是？</option>
                                        <option value="您第一份工作的公司名是？">问题1：您第一份工作的公司名是？</option>
                                    </select>
                                    <input type="text" id="my_a1" placeholder="输入答案" class="w-full text-sm border-x border-b border-slate-200 rounded-b-lg px-4 py-2.5 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                </div>
                                <div>
                                    <select id="my_q2" class="w-full text-sm border border-slate-200 rounded-t-lg px-4 py-2.5 bg-slate-50 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                        <option value="您父亲的姓名是？">问题2：您父亲的姓名是？</option>
                                        <option value="您人生中第一辆车的品牌是？">问题2：您人生中第一辆车的品牌是？</option>
                                        <option value="您母亲的姓名是？">问题2：您母亲的姓名是？</option>
                                        <option value="您最喜欢的宠物名字是？">问题2：您最喜欢的宠物名字是？</option>
                                    </select>
                                    <input type="text" id="my_a2" placeholder="输入答案" class="w-full text-sm border-x border-b border-slate-200 rounded-b-lg px-4 py-2.5 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                </div>
                                <div>
                                    <select id="my_q3" class="w-full text-sm border border-slate-200 rounded-t-lg px-4 py-2.5 bg-slate-50 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                        <option value="您最好朋友的名字是？">问题3：您最好朋友的名字是？</option>
                                        <option value="您最喜欢的一部电影是？">问题3：您最喜欢的一部电影是？</option>
                                        <option value="您最喜欢的食物是？">问题3：您最喜欢的食物是？</option>
                                        <option value="您的大学室友名字是？">问题3：您的大学室友名字是？</option>
                                    </select>
                                    <input type="text" id="my_a3" placeholder="输入答案" class="w-full text-sm border-x border-b border-slate-200 rounded-b-lg px-4 py-2.5 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                </div>
                            </div>
                            <div class="flex gap-3">
                                <input type="password" id="my_sec_pwd" placeholder="输入当前登录密码验证身份" class="flex-1 bg-slate-50 border border-slate-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                <button onclick="saveSecQuestions()" class="bg-slate-800 hover:bg-slate-700 text-white font-bold px-5 py-2.5 rounded-lg text-sm shadow-sm transition-all">绑定密保</button>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="settings-section">
                            <h4 class="font-black text-[15px] text-slate-800 mb-4 pb-3 border-b border-slate-100 flex justify-between items-center">
                                <span>财务保险箱密码</span>
                                <?php if(!$is_sub_account): ?>
                                    <button onclick="openLockRecModal()" class="text-xs font-bold text-slate-500 hover:text-red-600 bg-slate-50 px-3 py-1 rounded border border-slate-200 transition-all">找回密码</button>
                                <?php else: ?>
                                    <button onclick="openSubLockRecModal()" class="text-xs font-bold text-slate-500 hover:text-red-600 bg-slate-50 px-3 py-1 rounded border border-slate-200 transition-all">重置密码</button>
                                <?php endif; ?>
                            </h4>
                            <div class="flex flex-col gap-3">
                                <label class="settings-field"><span>原保险箱密码</span><input type="password" id="my_old_lock" placeholder="未设置可留空" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all"></label>
                                <label class="settings-field"><span>新保险箱密码</span><input type="password" id="my_lock_pwd" placeholder="留空将关闭保险箱密码" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all"></label>
                                <button onclick="saveLockPwd()" class="w-full bg-[#8B0000] hover:bg-[#600000] text-white font-bold px-4 py-2.5 rounded-lg text-sm shadow-sm transition-all mt-1">保存密码</button>
                            </div>
                        </div>

                        <div class="settings-section">
                            <h4 class="font-black text-[15px] text-slate-800 mb-4 pb-3 border-b border-slate-100">修改登录密码</h4>
                            <div class="flex flex-col gap-3">
                                <label class="settings-field"><span>原登录密码</span><input type="password" id="my_old_pwd" placeholder="请输入当前密码" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:bg-white focus:ring-1 focus:ring-slate-400 transition-all"></label>
                                <label class="settings-field"><span>新登录密码</span><input type="password" id="my_new_pwd" autocomplete="new-password" minlength="<?= LOGIN_PASSWORD_MIN_LENGTH ?>" maxlength="128" placeholder="至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:bg-white focus:ring-1 focus:ring-slate-400 transition-all"></label>
                                <label class="settings-field"><span>确认新密码</span><input type="password" id="my_new_pwd_confirm" placeholder="请再次输入新密码" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:bg-white focus:ring-1 focus:ring-slate-400 transition-all"></label>
                                <button onclick="changeMyPwd()" class="w-full bg-slate-800 hover:bg-slate-700 text-white font-bold px-4 py-2.5 rounded-lg text-sm shadow-sm transition-all mt-1">修改密码</button>
                            </div>
                        </div>

                        <div class="settings-section">
                            <h4 class="font-black text-[15px] text-slate-800 mb-4 pb-3 border-b border-slate-100">无操作自动锁定</h4>
                            <div class="flex gap-3">
                                <select id="my_timeout" class="flex-1 border border-slate-200 bg-slate-50 rounded-lg px-4 py-2.5 text-sm font-bold text-slate-700 outline-none focus:ring-1 focus:ring-slate-400 focus:bg-white transition-all">
                                    <option value="1" <?php if($timeout_minutes==1) echo 'selected'; ?>>1 分钟</option>
                                    <option value="3" <?php if($timeout_minutes==3) echo 'selected'; ?>>3 分钟</option>
                                    <option value="5" <?php if($timeout_minutes==5) echo 'selected'; ?>>5 分钟</option>
                                    <option value="10" <?php if($timeout_minutes==10) echo 'selected'; ?>>10 分钟</option>
                                    <option value="20" <?php if($timeout_minutes==20) echo 'selected'; ?>>20 分钟</option>
                                </select>
                                <button onclick="saveTimeout()" class="bg-slate-800 hover:bg-slate-700 text-white font-bold px-6 py-2.5 rounded-lg text-sm shadow-sm transition-all">保存</button>
                            </div>
                        </div>

                        <?php if(!$is_sub_account && !$is_initial_admin): ?>
                        <div class="settings-section danger">
                            <h4 class="font-black text-[15px] text-red-600 mb-4 pb-3 border-b border-red-100">注销账号</h4>
                            <div class="flex gap-3">
                                <input type="password" id="my_delete_pwd" placeholder="输入登录密码验证身份" class="flex-1 bg-red-50/50 border border-red-200 rounded-lg px-4 py-2.5 text-sm outline-none focus:bg-white focus:ring-1 focus:ring-red-400 transition-all">
                                <button onclick="deleteMyAccount()" class="bg-red-600 hover:bg-red-700 text-white font-bold px-5 py-2.5 rounded-lg text-sm shadow-sm transition-all">永久注销账号</button>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if(!$is_sub_account): ?>
                    <div id="setPanel_tabs" class="hidden">
                        <section class="settings-section">
                            <h4>仓库显示与财务保护</h4>
                            <p class="settings-note">锁定后隐藏采购成本、总成本和利润。运费、收款与库存流转仍按员工权限开放。</p>
                            <table class="warehouse-settings">
                                <thead><tr><th>仓库 / 状态</th><th>显示</th><th>锁定成本与利润</th></tr></thead>
                                <tbody>
                                <?php
                                $warehouses = [
                                    'us'=>['美国仓',$p_us,$l_us], 'transit'=>['国外途中',$p_transit,$l_transit],
                                    'cn'=>['国内仓',$p_cn,$l_cn], 'sold'=>['已售出',$p_sold,$l_sold],
                                    'parts'=>['零配件仓',$p_parts,$l_parts], 'parts_sold'=>['已售配件',$p_parts_sold,$l_parts_sold],
                                    'repair'=>['维修中',$p_repair,$l_repair], 'repair_done'=>['维修完毕',$p_repair_done,$l_repair_done],
                                ];
                                foreach ($warehouses as $key => [$name,$visible,$locked]): ?>
                                    <tr>
                                        <th scope="row"><?= $name ?></th>
                                        <td><label><input type="checkbox" id="master_tab_<?= $key ?>" aria-label="显示<?= $name ?>" class="custom-checkbox" <?= $visible ? 'checked' : '' ?>></label></td>
                                        <td><label><input type="checkbox" id="master_lock_<?= $key ?>" aria-label="锁定<?= $name ?>成本与利润" class="custom-checkbox" <?= $locked ? 'checked' : '' ?>></label></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <div class="settings-actions"><button onclick="saveMasterTabs()" class="ui-primary">保存配置</button></div>
                        </section>
                    </div>

                    <div id="setPanel_sub" class="hidden">
                        <div class="settings-section">
                            <div class="flex justify-between items-center mb-4 pb-3 border-b border-slate-100">
                                <h4 class="font-black text-[15px] text-slate-800">员工账号</h4>
                                <button onclick="openSubModal()" class="bg-slate-800 hover:bg-slate-700 text-white font-bold px-4 py-2 rounded-lg text-sm shadow-sm transition-all"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-plus"/></svg>添加员工</button>
                            </div>
                            <div class="border border-slate-200 rounded-lg overflow-hidden">
                                <table class="w-full text-left text-sm">
                                    <thead class="bg-slate-50 text-slate-500 font-bold border-b border-slate-200">
                                        <tr>
                                            <th class="p-3">用户名</th>
                                            <th class="p-3 text-center">成本与利润</th>
                                            <th class="p-3 text-center">历史范围</th>
                                            <th class="p-3 text-center">操作</th>
                                        </tr>
                                    </thead>
                                    <tbody id="subAccTable" class="divide-y divide-slate-100 bg-white"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div id="setPanel_audit" class="hidden">
                        <div class="settings-section">
                            <h4 class="font-black text-[15px] text-slate-800 mb-4 pb-3 border-b border-slate-100">操作日志</h4>
                            <div class="border border-slate-200 rounded-lg overflow-hidden">
                                <table class="w-full text-left text-sm">
                                    <thead class="bg-slate-50 text-slate-500 font-bold"><tr><th class="p-3">时间</th><th class="p-3">操作人</th><th class="p-3">操作</th><th class="p-3">编号 / 账号</th><th class="p-3 text-center">明细</th></tr></thead>
                                    <tbody id="auditEventTable"></tbody>
                                </table>
                            </div>
                            <div class="flex justify-end gap-2 mt-4"><button id="auditPrev" onclick="changeAuditPage(-1)" class="ws-action">上一页</button><button id="auditNext" onclick="changeAuditPage(1)" class="ws-action">下一页</button></div>
                        </div>
                    </div>
                    <?php if($is_initial_admin): ?>
                    <div id="setPanel_registration" class="hidden space-y-6">
                        <div class="settings-section">
                            <h4 class="font-black text-[15px] text-slate-800 mb-4 pb-3 border-b border-slate-100">主账号注册</h4>
                            <div class="flex gap-3">
                                <select id="registrationMode" class="flex-1 border border-slate-200 bg-slate-50 rounded-lg px-4 py-2.5 text-sm font-bold text-slate-700 outline-none focus:ring-1 focus:ring-slate-400">
                                    <option value="closed">关闭注册（仅管理员添加）</option>
                                    <option value="invite">邀请码注册（推荐）</option>
                                    <option value="open">开放注册</option>
                                </select>
                                <button onclick="saveRegistrationMode()" class="bg-slate-800 hover:bg-slate-700 text-white font-bold px-5 py-2.5 rounded-lg text-sm">保存模式</button>
                            </div>
                            <p class="mt-3 text-xs text-slate-500 leading-relaxed">仅影响新主账号的注册方式。添加员工不受影响。</p>
                        </div>
                        <div class="settings-section">
                            <div class="flex justify-between items-center mb-4 pb-3 border-b border-slate-100">
                                <h4 class="font-black text-[15px] text-slate-800">邀请码</h4>
                                <div class="flex gap-2">
                                    <select id="inviteExpiresDays" class="border border-slate-200 rounded-lg px-3 py-2 text-sm">
                                        <option value="1">1 天有效</option>
                                        <option value="7" selected>7 天有效</option>
                                        <option value="30">30 天有效</option>
                                        <option value="90">90 天有效</option>
                                    </select>
                                    <button onclick="createRegistrationInvite()" class="bg-[#8B0000] hover:bg-[#600000] text-white font-bold px-4 py-2 rounded-lg text-sm">生成邀请码</button>
                                </div>
                            </div>
                            <div id="newInviteCode" class="hidden mb-4 p-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 font-mono text-sm break-all"></div>
                            <div class="border border-slate-200 rounded-lg overflow-hidden">
                                <table class="w-full text-left text-sm">
                                    <thead class="bg-slate-50 text-slate-500 font-bold"><tr><th class="p-3">编号</th><th class="p-3">状态</th><th class="p-3">到期时间</th><th class="p-3 text-center">操作</th></tr></thead>
                                    <tbody id="registrationInviteTable"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div id="lockRecModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[150] hidden flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-md rounded-xl shadow-2xl overflow-hidden modal-enter border border-slate-100" id="lockRecContent">
            <div class="px-6 py-4 bg-orange-50 border-b border-orange-100 flex justify-between items-center">
                <h3 class="font-black text-base text-orange-900">重置保险箱密码</h3>
                <button type="button" aria-label="关闭" onclick="closeLockRecModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="p-6">
                <div class="space-y-3 mb-5 bg-slate-50 p-4 rounded-lg border border-slate-200">
                    <div><div class="text-xs font-bold text-slate-600 mb-1" id="lr_q1"></div><input type="text" id="lr_a1" class="w-full text-sm bg-white border border-slate-200 rounded px-3 py-1.5 outline-none focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                    <div><div class="text-xs font-bold text-slate-600 mb-1" id="lr_q2"></div><input type="text" id="lr_a2" class="w-full text-sm bg-white border border-slate-200 rounded px-3 py-1.5 outline-none focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                    <div><div class="text-xs font-bold text-slate-600 mb-1" id="lr_q3"></div><input type="text" id="lr_a3" class="w-full text-sm bg-white border border-slate-200 rounded px-3 py-1.5 outline-none focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                </div>
                <div class="space-y-3">
                    <div><label class="block text-sm font-bold text-slate-700 mb-1">主账号登录密码验证 <span class="text-red-500">*</span></label><input type="password" id="lr_login_pwd" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                    <div><label class="block text-sm font-bold text-slate-700 mb-1">新保险箱密码 <span class="text-xs text-slate-400 font-normal">(留空即关闭)</span></label><input type="password" id="lr_new_lock" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                </div>
                <div class="mt-6 pt-4 border-t border-slate-100 flex justify-end gap-2">
                    <button type="button" onclick="closeLockRecModal()" class="px-5 py-2 text-sm bg-slate-100 text-slate-600 font-bold rounded-lg hover:bg-slate-200 transition-all">取消</button>
                    <button onclick="submitLockRec()" class="px-5 py-2 text-sm font-bold text-white bg-orange-600 rounded-lg shadow-sm hover:bg-orange-700 transition-all">确认重置</button>
                </div>
            </div>
        </div>
    </div>

    <div id="subLockRecModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[150] hidden flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-sm rounded-xl shadow-2xl overflow-hidden modal-enter border border-slate-100" id="subLockRecContent">
            <div class="px-6 py-4 bg-orange-50 border-b border-orange-100 flex justify-between items-center">
                <h3 class="font-black text-base text-orange-900">重置保险箱密码</h3>
                <button type="button" aria-label="关闭" onclick="closeSubLockRecModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="p-6">
                <div class="space-y-3">
                    <div><label class="block text-sm font-bold text-slate-700 mb-1">登录密码验证 <span class="text-red-500">*</span></label><input type="password" id="sub_lr_login_pwd" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                    <div><label class="block text-sm font-bold text-slate-700 mb-1">新保险箱密码 <span class="text-xs text-slate-400 font-normal">(留空即关闭)</span></label><input type="password" id="sub_lr_new_lock" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-1 focus:ring-orange-500 focus:border-orange-500 transition-all"></div>
                </div>
                <div class="mt-6 pt-4 border-t border-slate-100 flex justify-end gap-2">
                    <button type="button" onclick="closeSubLockRecModal()" class="px-5 py-2 text-sm bg-slate-100 text-slate-600 font-bold rounded-lg hover:bg-slate-200 transition-all">取消</button>
                    <button onclick="submitSubLockRec()" class="px-5 py-2 text-sm font-bold text-white bg-orange-600 rounded-lg shadow-sm hover:bg-orange-700 transition-all">确认重置</button>
                </div>
            </div>
        </div>
    </div>

    <div id="verifyLockModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[200] hidden flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-sm rounded-xl shadow-2xl overflow-hidden modal-enter" id="verifyLockContent">
            <div class="px-6 py-4 bg-slate-800 flex justify-between items-center">
                <h3 class="font-black text-base text-white flex items-center gap-2"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-lock"/></svg>验证保险箱密码</h3>
                <button type="button" aria-label="关闭" onclick="closeVerifyLockModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="p-6">
                <form id="verifyLockForm" onsubmit="submitVerifyLock(event)">
                    <p id="draftVerifyNote" class="draft-status" hidden>草稿涉及受保护的成本或历史记录，验证后继续编辑。</p>
                    <p class="text-sm font-bold text-slate-700 mb-1">请输入保险箱密码</p>
                    <input type="password" id="verify_lock_input" class="w-full bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:border-[#8B0000] focus:ring-1 transition-all mb-5" placeholder="未设置密码可留空">
                    <div class="flex justify-end gap-2">
                        <button type="submit" class="px-5 py-2 text-sm font-bold text-white bg-[#8B0000] rounded-lg shadow-sm hover:bg-[#600000] transition-all">确定</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div id="subModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[120] hidden flex items-center justify-center p-4">
        <div class="modal-enter" id="subContent">
            <div class="dialog-heading">
                <h3 id="subModalTitle">员工账号</h3>
                <button type="button" aria-label="关闭" onclick="closeSubModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <form id="employeeForm" onsubmit="saveSubAcc(event)">
                <input type="hidden" id="sub_id">
                <div class="employee-body">
                    <div class="employee-fields">
                        <label>用户名<input type="text" id="sub_user" autocomplete="off" placeholder="输入用户名" required></label>
                        <label>登录密码<input type="password" id="sub_pass" maxlength="128" minlength="<?= LOGIN_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password"></label>
                    </div>
                    <fieldset>
                        <legend>操作权限</legend>
                        <div class="permission-grid">
                            <?php foreach (['add'=>'新增记录','edt'=>'编辑与流转','imp'=>'批量导入','exp'=>'导出当前页','dl'=>'下载模板','del'=>'删除记录','fin'=>'查看及编辑成本、查看利润'] as $key=>$label): ?>
                                <label><input type="checkbox" id="sub_perm_<?= $key ?>" class="custom-checkbox"><?= $label ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>可见仓库</legend>
                        <div class="permission-grid warehouse-grid">
                            <?php foreach ($warehouses ?? [] as $key=>$warehouse): ?>
                                <label><input type="checkbox" id="sub_perm_<?= $key ?>" class="custom-checkbox"><?= $warehouse[0] ?></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <label class="history-field">已售记录查询范围
                        <select id="sub_perm_hist">
                            <option value="999">全部历史记录</option>
                            <option value="6">最近 6 个月</option>
                            <option value="3">最近 3 个月</option>
                        </select>
                    </label>
                </div>
                <div class="employee-footer">
                    <button type="button" onclick="closeSubModal()">取消</button>
                    <button type="submit" class="ui-primary">保存配置</button>
                </div>
            </form>
        </div>
    </div>

    <div id="itemModal" role="dialog" aria-modal="true" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white w-full max-w-2xl rounded-xl shadow-2xl overflow-hidden modal-enter max-h-[95vh] flex flex-col border border-slate-100" id="modalContent">
            <div class="px-6 py-4 bg-slate-50 border-b border-slate-100 flex justify-between items-center">
                <h3 class="font-black text-base text-slate-800" id="modalTitle">新增记录</h3>
                <button type="button" aria-label="关闭" onclick="closeModal()"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-close"/></svg></button>
            </div>
            <div class="overflow-y-auto p-6">
                <form id="itemForm" onsubmit="saveItem(event)">
                    <input type="hidden" id="form_id" name="id">
                    <input type="text" hidden id="form_return_expense" autocomplete="off">
                    <input type="hidden" id="form_row_version" name="row_version">
                    <div class="grid grid-cols-2 gap-4">
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1">服务编号 / 配件型号 *</label>
                            <input type="text" id="form_service_no" name="service_no" required class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all">
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1">状态</label>
                            <select id="form_status" name="status" onchange="toggleModalFields()" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all">
                                <?php if($p_us == 1): ?><option value="US">美国仓</option><?php endif; ?>
                                <?php if($p_transit == 1): ?><option value="TRANSIT">国外途中</option><?php endif; ?>
                                <?php if($p_cn == 1): ?><option value="CN_WH">国内仓</option><?php endif; ?>
                                <?php if($p_sold == 1): ?><option value="SOLD">已售</option><?php endif; ?>
                                <?php if($p_parts == 1): ?><option value="PARTS">零配件仓</option><?php endif; ?>
                                <?php if($p_parts_sold == 1): ?><option value="PARTS_SOLD">已售配件</option><?php endif; ?>
                                <?php if($p_repair == 1): ?><option value="REPAIR">售后维修</option><?php endif; ?>
                                <?php if($p_repair_done == 1): ?><option value="REPAIR_DONE">维修完毕</option><?php endif; ?>
                            </select>
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1">批次</label>
                            <input type="text" id="form_batch_no" name="batch_no" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all">
                        </div>
                        <div class="col-span-2 sm:col-span-1" id="modal_qty_container" style="display:none;">
                            <label class="block text-sm font-bold text-slate-700 mb-1">数量</label>
                            <input type="number" id="form_quantity" name="quantity" value="1" min="1" oninput="updateModalTotals()" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all font-bold text-indigo-700">
                        </div>

                        <div class="col-span-2">
                            <label class="block text-sm font-bold text-slate-700 mb-1">配置 / 规格</label>
                            <input type="text" id="form_config_desc" name="config_desc" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all">
                        </div>
                        <div class="col-span-2">
                            <label class="block text-sm font-bold text-slate-700 mb-1">备注信息</label>
                            <input type="text" id="form_remarks" name="remarks" autocomplete="off" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all">
                        </div>
                        <div class="col-span-2"><hr class="border-slate-100"></div>
                        <?php if($perm_finance == 1): ?>
                        <div id="modal_cost_container" class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1" id="lbl_cost">成本 (¥)</label>
                            <input type="number" step="0.01" id="form_unit_cost" name="unit_cost" oninput="updateModalTotals()" placeholder="0" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all text-right">
                            <div class="text-[11px] text-slate-400 mt-1 font-medium text-right pr-1" id="modal_cost_total" style="display:none;">总成本计: ¥0.00</div>
                        </div>
                        <?php endif; ?>
                        <div id="modal_freight_container" class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1" id="lbl_freight">运费 (¥)</label>
                            <input type="number" step="0.01" id="form_unit_freight" name="unit_freight" oninput="updateModalTotals()" placeholder="0" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all text-right">
                            <div class="text-[11px] text-slate-400 mt-1 font-medium text-right pr-1" id="modal_freight_total" style="display:none;">总运费计: ¥0.00</div>
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1">收货人</label>
                            <input type="text" id="form_receiver" name="receiver" autocomplete="off" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all">
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <label class="block text-sm font-bold text-slate-700 mb-1" id="lbl_collected">收款金额 (¥)</label>
                            <input type="number" step="0.01" id="form_unit_collected" name="unit_collected" oninput="updateModalTotals()" placeholder="0" class="w-full text-sm bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 outline-none focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] transition-all text-right">
                            <div class="text-[11px] text-slate-400 mt-1 font-medium text-right pr-1" id="modal_collected_total" style="display:none;">总收款计: ¥0.00</div>
                        </div>
                    </div>
                    <div class="mt-4 pt-4 border-t border-slate-100 flex justify-end gap-2">
                        <button type="button" onclick="closeModal()" class="px-5 py-2 text-sm font-bold text-slate-600 bg-slate-100 rounded-lg hover:bg-slate-200 transition-all duration-200">取消</button>
                        <button type="submit" class="px-5 py-2 text-sm font-bold text-white bg-[#8B0000] rounded-lg shadow-sm hover:bg-[#600000] transition-all duration-200">保存记录</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<script>
    function toggleModalFields() {
        const status = document.getElementById('form_status').value;
        const isParts = ['PARTS', 'PARTS_SOLD'].includes(status);

        const quantity = document.getElementById('form_quantity');
        quantity.min = status === 'PARTS_SOLD' && document.getElementById('form_id').value ? 0 : 1;
        quantity.max = isParts ? 100000 : 1;
        const qtyContainer = document.getElementById('modal_qty_container');
        if (qtyContainer) qtyContainer.style.display = isParts || Number(quantity.value) > 1 ? 'block' : 'none';

        const lblCost = document.getElementById('lbl_cost');
        if(lblCost) lblCost.innerText = isParts ? '单件成本 (¥)' : '成本 (¥)';

        const lblFreight = document.getElementById('lbl_freight');
        if(lblFreight) lblFreight.innerText = isParts ? '单件运费 (¥)' : '运费 (¥)';

        const lblCollected = document.getElementById('lbl_collected');
        if(lblCollected) lblCollected.innerText = isParts ? '单件收款 (¥)' : '收款金额 (¥)';

        const totCost = document.getElementById('modal_cost_total');
        if(totCost) totCost.style.display = isParts ? 'block' : 'none';

        const totFreight = document.getElementById('modal_freight_total');
        if(totFreight) totFreight.style.display = isParts ? 'block' : 'none';

        const totCol = document.getElementById('modal_collected_total');
        if(totCol) totCol.style.display = isParts ? 'block' : 'none';

        updateModalTotals();
    }

    document.addEventListener('click', function(e) {
        const container = document.getElementById('userMenuContainer');
        if(container && !container.contains(e.target)) {
            const menu = document.getElementById('userMenu');
            if(menu && !menu.classList.contains('hidden')) {
                menu.classList.add('hidden');
            }
        }
    });

    const escapeHTML = (str) => {
        if (str === null || str === undefined) return '';
        return String(str).replace(/[&<>'"]/g, tag => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;'
        }[tag]));
    };

    const INVENTORY_API_URL = 'api_inventory.php';
    let currentData = [];
    let totalFilteredItems = 0;
    let summaryData = null;
    let currentSearchTerm = '';
    let currentDateFilter = null;
    let currentPage = 1;
    const ITEMS_PER_PAGE = 50;

    let subAccountsData = []; // 全局存储员工数据，防止 HTML 解析错误

    // ⚡ 性能提升：新增全局变量，记录最后一次数据库的数据时间戳
    let lastKnownUpdate = null;
    let inventoryLoadGeneration = 0;
    let inventoryManualLoading = false;
    let inventoryListReady = false;
    let silentRefreshRunning = false;
    let financialMutationInFlight = false;

    function inventoryViewKey() {
        return JSON.stringify([currentTab, currentSearchTerm, currentDateFilter, currentPage, isFinanceUnlocked]);
    }

    function inventoryScreenLocked() {
        return sessionStorage.getItem('sys_tab_locked') === '1' || localStorage.getItem('sys_global_locked') === '1';
    }

    function applyFinancialRevocation(response) {
        if (response.finance_unlocked !== false || !isFinanceUnlocked) return false;
        isFinanceUnlocked = false;
        const detail = document.getElementById('auditDetail');
        if (detail?.open) detail.close();
        lastKnownUpdate = null;
        // Remove protected costs and profits even if refreshing the list fails.
        const mask = value => {
            if (!value || typeof value !== 'object') return;
            Object.keys(value).forEach(key => {
                if (['cost_rmb','profit','tc','tp'].includes(key)) value[key] = '***';
                else mask(value[key]);
            });
        };
        mask(currentData);
        mask(summaryData);
        // Keep non-financial drafts intact, but stop displaying/submitting money
        // that was copied into an editor before the grant was revoked.
        if (LOCK_TABS[currentTab] === 1) {
            document.getElementById('modal_cost_container')?.classList.add('hidden');
            document.getElementById('batch_cost_container')?.classList.add('hidden');
            const costCheck = document.getElementById('chk_batch_cost');
            if (costCheck) {
                costCheck.checked = false;
                costCheck.disabled = true;
            }
            ['form_unit_cost', 'batch_cost'].forEach(id => {
                const field = document.getElementById(id);
                if (field) { field.value = ''; field.disabled = true; }
            });
            ['modal_cost_total'].forEach(id => {
                const label = document.getElementById(id);
                if (label) label.innerText = '';
            });
        }
        renderSummaryPanels();
        renderTable(Array.from(document.querySelectorAll('.row-checkbox:checked'), row => row.value));
        return true;
    }

    function rowVersionFor(id) {
        const row = currentData.find(item => Number(item.id) === Number(id));
        return row ? Number(row.row_version) : 0;
    }

    function versionMapFor(ids) {
        const versions = {};
        ids.forEach(id => { versions[String(id)] = rowVersionFor(id); });
        return JSON.stringify(versions);
    }

    function checkedVersions() {
        const versions = {};
        for (const cb of document.querySelectorAll('.row-checkbox:checked')) versions[cb.value] = rowVersionFor(cb.value);
        return versions;
    }

    function versionsMatch(versions) {
        return Object.entries(versions).every(([id, version]) => version > 0 && rowVersionFor(id) === version);
    }

    function reloadAfterEdit(selection, savedIds) {
        // Each successful edit increments only its own rows once. Never adopt unrelated changes.
        for (const id of savedIds) {
            if (Object.hasOwn(selection, id)) selection[id]++;
        }
        return loadData(selection);
    }

    window.onload = async () => {
        if (inventoryScreenLocked() || await window.inventoryDrafts?.restore()) return;
        if(currentTab !== 'NONE') switchTab(currentTab);
        else {
            searchBox.disabled = true;
            document.getElementById('tableBody').innerHTML = '<tr><td class="text-center py-16 text-slate-500" colspan="14">暂无可见仓库，请联系管理员分配权限。</td></tr>';
        }
    };

    const fmtMoney = (num) => {
        return (parseFloat(num) || 0).toLocaleString('zh-CN', {minimumFractionDigits:2, maximumFractionDigits:2});
    };

    const statusFlow = {
        'US': { next: 'TRANSIT', nextLabel: '转为国外途中' },
        'TRANSIT': { next: 'CN_WH', nextLabel: '到达国内仓', previous: 'US' },
        'CN_WH': { next: 'SOLD', nextLabel: '标记已售', previous: 'TRANSIT' },
        'SOLD': { next: 'CN_WH', nextLabel: '退回国内仓' },
        'PARTS': { next: 'PARTS_SOLD', nextLabel: '配件已售' },
        'PARTS_SOLD': { next: 'PARTS', nextLabel: '退回配件仓' },
        'REPAIR': { next: 'REPAIR_DONE', nextLabel: '维修完毕' },
        'REPAIR_DONE': { next: 'REPAIR', nextLabel: '重新维修' }
    };

    let actionButton = null;
    function closeActions() {
        if (!actionButton) return;
        actionButton.nextElementSibling.hidden = true;
        actionButton.setAttribute('aria-expanded', 'false');
        actionButton = null;
    }
    function toggleActions(button) {
        const wasOpen = actionButton === button;
        closeActions();
        if (wasOpen) return;
        actionButton = button;
        const menu = button.nextElementSibling;
        button.setAttribute('aria-expanded', 'true');
        menu.hidden = false;
        const box = button.getBoundingClientRect();
        menu.style.left = Math.max(8, box.right - menu.offsetWidth) + 'px';
        menu.style.top = (box.bottom + menu.offsetHeight + 16 > innerHeight
            ? Math.max(8, box.top - menu.offsetHeight - 8) : box.bottom + 8) + 'px';
        menu.querySelector('button')?.focus({preventScroll:true});
    }
    document.addEventListener('click', event => {
        if (actionButton && !actionButton.contains(event.target)) closeActions();
    });
    document.addEventListener('focusin', event => {
        if (actionButton && !actionButton.contains(event.target) && !actionButton.nextElementSibling.contains(event.target)) closeActions();
    });
    window.addEventListener('resize', closeActions);
    document.addEventListener('scroll', closeActions, true);
    const searchBox = document.getElementById('searchInput');
    let searchTimer;
    function scheduleSearch() {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(handleSearch, 300);
    }
    searchBox.addEventListener('input', event => {
        clearTimeout(searchTimer);
        if (!event.isComposing) scheduleSearch();
    });
    searchBox.addEventListener('compositionend', scheduleSearch);
    searchBox.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) handleSearch();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && actionButton) {
            actionButton.focus();
            closeActions();
        }
        if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey &&
            !event.target.closest('input, textarea, select, [contenteditable]') &&
            !document.querySelector('body > .fixed:not(.hidden):not(#sysToast)') && !inventoryScreenLocked()) {
            event.preventDefault();
            searchBox.focus();
        }
    });
    function switchSection(button) {
        if (button.getAttribute('aria-pressed') === 'true') return;
        const first = document.querySelector('.tab-btn[data-section="' + button.dataset.section + '"]');
        if (first) switchTab(button.dataset.lastTab || first.id.slice(4));
    }
    function switchTab(status, draft = null, verified = false) {
        const activeBtn = document.getElementById('tab_' + status);
        if (!activeBtn) return;
        clearTimeout(searchTimer);
        closeActions();
        const section = activeBtn.dataset.section;
        document.querySelectorAll('.ws-head nav button').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.section === section));
            if (button.dataset.section === section) button.dataset.lastTab = status;
        });
        document.querySelectorAll('.tab-btn').forEach(button => {
            button.hidden = button.dataset.section !== section;
            button.classList.toggle('active', button === activeBtn);
            button.setAttribute('aria-pressed', String(button === activeBtn));
        });
        searchBox.placeholder = '搜索编号、收货人、备注等';
        document.getElementById('wsLock').hidden = true;
        searchBox.setAttribute('aria-label', activeBtn.textContent + ' · ' + searchBox.placeholder);
        document.getElementById('statsSummaryPanel').classList.add('hidden');
        document.getElementById('statsSummaryPanel').replaceChildren();
        document.getElementById('wsTotals').replaceChildren();
        document.querySelector('.ws-scroll').scrollLeft = 0;

        currentTab = status;
        if (isFinanceUnlocked && !verified) {
            relockFinance().catch(()=>'');
        }
        isFinanceUnlocked = verified;
        currentDateFilter = draft?.date || null;
        currentSearchTerm = draft?.query || '';
        currentPage = draft?.page || 1;
        searchBox.value = currentSearchTerm;

        if(document.getElementById('tableHead')) document.getElementById('tableHead').innerHTML = '';
        if(document.getElementById('batchActionPanel')) document.getElementById('batchActionPanel').classList.add('hidden');

        return loadData();
    }

    function handleSearch() {
        clearTimeout(searchTimer);
        currentSearchTerm = document.getElementById('searchInput').value.trim().toLowerCase();
        currentPage = 1;
        loadData();
    }

    function clearInventoryFilters() {
        clearTimeout(searchTimer);
        searchBox.value = currentSearchTerm = '';
        setDateFilter(null);
    }

    function setDateFilter(val) {
        currentDateFilter = val;
        currentPage = 1;
        loadData();
    }

    function changePage(p) {
        currentPage = p;
        loadData();
        document.getElementById('tableHead') && document.getElementById('tableHead').scrollIntoView({behavior: 'smooth', block: 'start'});
    }

    let currentLockCallback = null;
    let currentLockFailCallback = null; // --- 新增：记录用户取消或验证失败的操作 ---

    function verifyLock(callback, failCallback = null) {
        if(PERM_FINANCE === 0 && !['SOLD', 'REPAIR', 'REPAIR_DONE', 'PARTS_SOLD'].includes(currentTab)) {
            return alert('您没有查看财务数据的权限！');
        }
        const draftNote = document.getElementById('draftVerifyNote');
        if (draftNote) draftNote.hidden = true;
        currentLockCallback = callback;
        currentLockFailCallback = failCallback;
        document.getElementById('verify_lock_input').value = '';
        document.getElementById('verifyLockModal').classList.remove('hidden');
        setTimeout(() => {
            document.getElementById('verifyLockContent').classList.add('modal-enter-active');
            document.getElementById('verify_lock_input').focus();
        }, 10);
    }

    // Inventory mutation unlock/retry
    async function submitInventoryMutation(input, init) {
        const response = await apiFetch(input, init);
        if (response.status !== 403) return response;
        const result = await response.clone().json();
        if (PERM_FINANCE !== 1 || result.code !== 'FINANCIAL_LOCKED') return response;
        if (financialMutationInFlight) return response;

        // Authorize this operation, without enabling financial display or weakening permissions.
        return new Promise((resolve, reject) => {
            financialMutationInFlight = true;
            verifyLock(async () => {
                let retryResponse = response;
                let retryError = null;
                try {
                    if (!inventoryScreenLocked()) retryResponse = await apiFetch(input, init);
                } catch (error) {
                    retryError = error;
                }
                try {
                    const relocked = await relockFinance();
                    const payload = await relocked.json();
                    if (!relocked.ok || payload.status !== 'success') throw new Error('财务锁恢复失败，请重新加载页面。');
                } catch (error) {
                    financialMutationInFlight = false;
                    window.location.reload();
                    reject(error);
                    return;
                }
                isFinanceUnlocked = false;
                financialMutationInFlight = false;
                if (retryError) reject(retryError);
                else resolve(retryResponse);
            }, () => {
                financialMutationInFlight = false;
                resolve(response);
            });
        });
    }
    // End inventory mutation unlock/retry

    function closeVerifyLockModal(isCancel = true) {
        document.getElementById('verifyLockContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('verifyLockModal').classList.add('hidden'), 200);

        // --- 新增：如果用户主动点击关闭（取消），触发失败回调恢复 UI ---
        if (isCancel === true && currentLockFailCallback) currentLockFailCallback();

        currentLockCallback = null;
        currentLockFailCallback = null;
    }

    async function submitVerifyLock(e) {
        e.preventDefault();
        if (!currentLockCallback) return;
        const p = document.getElementById('verify_lock_input').value;
        const callback = currentLockCallback;
        const failCallback = currentLockFailCallback;

        // 提交密码时关闭弹窗，传 false 表示这不是"取消关闭"
        closeVerifyLockModal(false);

        const fd = new FormData();
        fd.append('action', 'verify_lock');
        fd.append('pwd', p);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if(j.status === 'success') {
                callback();
            } else {
                alert(j.message || "保险箱密码错误！");
                if (failCallback) failCallback(); // --- 新增：密码错误时也触发 UI 恢复 ---
            }
        } catch (e) {
            alert("网络异常验证失败");
            if (failCallback) failCallback();
        }
    }

    function toggleFinanceLock() {
    if(isFinanceUnlocked) {
        isFinanceUnlocked = false;
        document.getElementById('wsTotals').replaceChildren();
        document.getElementById('statsSummaryPanel').replaceChildren();
        document.getElementById('statsSummaryPanel').classList.add('hidden');
        relockFinance().catch(()=>'');
        if (currentDateFilter) {
            currentDateFilter = null;
            currentPage = 1;
        }
        loadData(); // 修复：立即重新拉取带星号掩码的数据
    } else {
        verifyLock(() => {
            isFinanceUnlocked = true;
            loadData(); // 修复：立即向服务器拉取真实的财务明细，实现“秒出”
        });
    }
}

    function renderSummaryPanels() {
        const panel = document.getElementById('statsSummaryPanel');
        const totals = document.getElementById('wsTotals');
        const lock = document.getElementById('wsLock');
        const history = ['SOLD','REPAIR','REPAIR_DONE','PARTS_SOLD'].includes(currentTab);
        const locked = LOCK_TABS[currentTab] === 1 && !isFinanceUnlocked;
        const showFinance = PERM_FINANCE === 1 && !locked;
        lock.hidden = LOCK_TABS[currentTab] !== 1 || (!history && !PERM_FINANCE);
        lock.innerHTML = locked ? '<svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-lock"/></svg>' + (history ? '解锁看板' : '解锁成本') : '<svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-unlock"/></svg>重新锁定';
        lock.title = !locked ? '重新锁定' : history ? '验证保险箱密码，查看历史月份看板' : '验证保险箱密码，查看采购成本';
        panel.replaceChildren();
        panel.classList.add('hidden');
        totals.replaceChildren();
        if (!summaryData || (!summaryData.total_count && !currentDateFilter && !Object.keys(summaryData.years).length)) return;

        const filtered = Boolean(currentSearchTerm || currentDateFilter);
        if (!showFinance || (history && filtered)) {
            totals.textContent = (filtered ? '匹配运费合计 ¥ ' : '运费合计 ¥ ') + fmtMoney(summaryData.tf);
        } else if (!history) {
            const total = Number(summaryData.tc) + Number(summaryData.tf);
            totals.innerHTML = `<span>${filtered ? '匹配' : '全仓'}成本 ¥ ${fmtMoney(summaryData.tc)}</span>
                <span>运费 ¥ ${fmtMoney(summaryData.tf)}</span>
                <span>含运费合计 <b>¥ ${fmtMoney(total)}</b></span>`;
        }
        if (history && currentDateFilter && (locked || !summaryData.total_count)) {
            const clear = document.createElement('button');
            clear.className = 'ws-action';
            clear.textContent = currentDateFilter + ' ×';
            clear.setAttribute('aria-label', '取消时间筛选 ' + currentDateFilter);
            clear.onclick = () => setDateFilter(null);
            totals.append(clear);
        }
        if (!history || locked) return;

        const periods = document.createElement('div');
        periods.className = 'periods';
        periods.setAttribute('aria-label', '按年份或月份筛选');
        const sales = ['SOLD','PARTS_SOLD'].includes(currentTab);
        function period(label, {count, profit, returned}, filterable = true) {
            const button = document.createElement(filterable ? 'button' : 'div');
            if (filterable) {
                button.setAttribute('aria-pressed', String(currentDateFilter === label));
                button.addEventListener('click', () => setDateFilter(label));
            }
            const title = document.createElement('span');
            title.textContent = label || '全部时间';
            const quantity = document.createElement('span');
            quantity.textContent = (sales && returned ? '净售 ' : '') + count + ' 件';
            button.append(title, quantity);
            if (showFinance) {
                const value = document.createElement('strong');
                value.textContent = '利润 ¥ ' + fmtMoney(profit);
                value.className = profit < 0 ? 'text-emerald-700' : profit > 0 ? 'text-red-700' : '';
                button.append(value);
            }
            if (returned) {
                const detail = document.createElement('small');
                detail.textContent = '退回 ' + returned + ' 件';
                button.append(detail);
            }
            periods.append(button);
        }
        // Year cards cover the keyword across all dates, even when a single month is selected.
        const years = Object.values(summaryData.years);
        const sum = key => years.reduce((n, year) => n + (year[key] || 0), 0);
        period(null, {count:sum('count'), profit:showFinance ? sum('profit') : 0, returned:sum('returned')});
        for (const values of [summaryData.years, summaryData.months]) {
            for (const key of Object.keys(values || {}).sort().reverse()) {
                if (!key.startsWith('历史未知')) period(key, values[key]);
            }
        }
        // Both year and month aggregates include the same records without a date.
        const undated = summaryData.months?.['历史未知月'];
        if (undated) period('日期未记录', undated, false);
        panel.append(periods);
        if (sales && sum('returned')) {
            const note = document.createElement('p');
            note.className = 'text-xs text-slate-500 mt-1';
            note.textContent = '看板按成交和退回月份统计，下表仅列出当前仍在已售仓的记录。';
            panel.append(note);
        }
        panel.classList.remove('hidden');
        const chosen = periods.querySelector('[aria-pressed=true]');
        if (chosen) periods.scrollLeft = chosen.offsetLeft - periods.clientWidth / 2 + chosen.clientWidth / 2;
    }

    async function loadData(selection = {}) {
        if(currentTab === 'NONE') return;
        const generation = ++inventoryLoadGeneration;
        inventoryManualLoading = true;
        inventoryListReady = false;
        let viewKey = inventoryViewKey();
        lastKnownUpdate = null;
        const tb = document.getElementById('tableBody');
        document.getElementById('wsCount').innerHTML = '';
        document.getElementById('wsTotals').innerHTML = '';
        document.getElementById('statsSummaryPanel').classList.add('hidden');
        document.getElementById('batchActionPanel')?.classList.add('hidden');
        document.getElementById('paginationPanel').classList.add('hidden');
        tb.innerHTML = '<tr><td colspan="14" class="text-center py-16 text-slate-400 font-medium">正在与服务器同步检索...</td></tr>';

        try {
            // Probe before reading: a later commit must remain visible to the next poll.
            // A failed probe does not prevent manual loading, but keeps polling eligible.
            let loadedRevision = null;
            try {
                const checkRes = await apiFetch(`${INVENTORY_API_URL}?action=check_update`);
                const checkJson = await checkRes.json();
                if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || inventoryScreenLocked()) return;
                if (checkJson.status === 'success') {
                    loadedRevision = checkJson.last_update;
                    if (applyFinancialRevocation(checkJson)) viewKey = inventoryViewKey();
                }
            } catch (e) {}
            if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || inventoryScreenLocked()) return;
            const params = new URLSearchParams({
                action: 'list',
                status: currentTab,
                keyword: currentSearchTerm,
                dateFilter: currentDateFilter || '',
                page: currentPage,
                limit: ITEMS_PER_PAGE,
                unlocked: isFinanceUnlocked ? '1' : '0'
            });
            const r = await apiFetch(`${INVENTORY_API_URL}?${params.toString()}`);
            const j = await r.json();
            if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || inventoryScreenLocked()) return;

            if (j.status === 'success') {
                if (applyFinancialRevocation(j)) viewKey = inventoryViewKey();
                if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || inventoryScreenLocked()) return;
                currentData = j.data;
                inventoryListReady = true;
                totalFilteredItems = parseInt(j.total);
                summaryData = j.summary;
                renderSummaryPanels();
                const keepSelection = versionsMatch(selection);
                renderTable(keepSelection ? Object.keys(selection) : []);
                if (!keepSelection) alert('已保存。记录有变，请重新勾选。');
                if (generation === inventoryLoadGeneration && viewKey === inventoryViewKey()) lastKnownUpdate = loadedRevision;
            } else {
                tb.innerHTML = `<tr><td colspan="14" class="text-center py-16 text-red-500">${escapeHTML(j.message || '请求失败')}</td></tr>`;
            }
        } catch (e) {
            if (generation === inventoryLoadGeneration && viewKey === inventoryViewKey() && !inventoryScreenLocked()) {
                tb.innerHTML = `<tr><td colspan="14" class="text-center py-16 text-red-500">网络异常或环境配置错误，请求未能成功</td></tr>`;
            }
        } finally {
            if (generation === inventoryLoadGeneration) inventoryManualLoading = false;
        }
    }

    function renderTable(restoreIds = []) {
        const hd = document.getElementById('tableHead');
        const tb = document.getElementById('tableBody');
        const pg = document.getElementById('paginationPanel');

        let isTabLocked = (LOCK_TABS[currentTab] === 1 && !isFinanceUnlocked);
        let showF = (PERM_FINANCE === 1) && !isTabLocked;
        let isSoldView = ['SOLD', 'PARTS_SOLD', 'REPAIR_DONE'].includes(currentTab);
        let isPartsView = ['PARTS', 'PARTS_SOLD'].includes(currentTab);

        const dateLabel = inventoryDateLabel(currentTab);
        let ht = `<tr>`;
        if(PERM_EDIT === 1 || PERM_DELETE === 1) {
            ht += `<th class="px-3 py-2.5 w-10 text-center"><input type="checkbox" aria-label="全选当前页" id="selectAllCheckbox" onchange="toggleAllCheckboxes()" class="custom-checkbox"></th>`;
        }

        ht += `<th class="px-3 py-2.5 text-center whitespace-nowrap font-bold">序号</th>
               <th class="px-3 py-2.5 text-center whitespace-nowrap font-bold">${dateLabel}</th>
               <th class="px-3 py-2.5 text-center whitespace-nowrap font-bold">批次</th>
               <th class="px-3 py-2.5 whitespace-nowrap font-bold">编号 / 型号</th>
               <th class="px-3 py-2.5 whitespace-nowrap font-bold">配置 / 规格</th>`;

        if(isPartsView) {
            ht += `<th class="px-3 py-2.5 text-center whitespace-nowrap font-bold text-indigo-700">数量</th>`;
        }

        const unitLabel = isPartsView ? "单件" : "";
        if (showF) ht += `<th class="text-right whitespace-nowrap">${unitLabel}成本(¥)</th>`;
        ht += `<th class="text-right whitespace-nowrap">${unitLabel}运费(¥)</th>`;

        let collectedLabel = isPartsView ? "单件收款(¥)" : "收款(¥)";
        ht += `<th class="px-3 py-2.5 whitespace-nowrap font-bold">收货人</th>
               <th class="px-3 py-2.5 whitespace-nowrap font-bold">备注</th>
               <th class="px-5 py-2.5 text-right whitespace-nowrap font-bold">${collectedLabel}</th>`;

        if(showF) {
            ht += isSoldView
                ? `<th class="px-5 py-2.5 text-right whitespace-nowrap font-bold text-emerald-700">总利润 (¥)</th>`
                : `<th class="px-5 py-2.5 text-right whitespace-nowrap font-bold text-slate-500">沉没总成本(¥)</th>`;
        }
        if(PERM_EDIT === 1 || PERM_DELETE === 1) {
            ht += `<th class="ws-operation px-3 py-2.5 text-center whitespace-nowrap font-bold">操作</th>`;
        }
        ht += `</tr>`;
        hd.innerHTML = ht;

        closeActions();
        const ti = totalFilteredItems;
        const recentSales = isTabLocked && ['SOLD','PARTS_SOLD'].includes(currentTab);
        const range = recentSales ? '近 30 天 · ' : '';
        document.getElementById('wsCount').textContent = range + (currentSearchTerm ? '匹配到 ' : '共 ') + ti + ' 条记录';
        if (ti === 0) {
            const label = document.getElementById('tab_' + currentTab).textContent;
            const filtered = currentSearchTerm || currentDateFilter;
            const title = summaryData?.returned || summaryData?.net_count ? '当前范围内没有仍在已售仓的记录' :
                filtered ? '没有找到匹配的记录' : label + (recentSales ? '近 30 天暂无记录' : '暂无记录');
            const hint = filtered ? '请检查关键词，或清除筛选后查看当前列表。' :
                [PERM_ADD && '新增记录', PERM_IMPORT && '从 Excel 批量导入'].filter(Boolean).join('，或');
            const action = filtered ? '<button onclick="clearInventoryFilters()">清除筛选</button>' :
                (PERM_IMPORT ? '<button onclick="document.getElementById(&quot;excelUpload&quot;).click()">批量导入</button>' : '');
            tb.innerHTML = `<tr><td colspan="14" class="text-center"><div class="ws-empty">
                <svg viewBox="0 0 180 128" aria-hidden="true" stroke-width="1.4">
                <ellipse cx="90" cy="107" rx="71" ry="9" stroke="none" fill="#f1f5f9"/>
                <g stroke="#94a3b8"><path d="M37 51 88 30 143 49 90 72Z" fill="#cbd5e1"/><path d="M88 30 143 49 90 72Z" fill="#e2e8f0"/>
                <path d="M37 51 90 72V116L37 94Z" fill="#f8fafc"/><path d="M90 72 143 49V93L90 116Z" fill="var(--ws-line)"/>
                <path d="m37 51-15-17 52-20 14 16ZM88 30l17-16 53 18-15 17Z" fill="white"/>
                <path d="m37 51-17 15 52 23 18-17 18 16 52-23-17-16-53 23Z" fill="white"/>
                <path d="m47 87 14 6m-14-1 9 4" stroke-width="2"/>
                </g>
                <path d="m115 88 17-7v11l-17 7Z" fill="var(--ws-red)" stroke="none"/>
                <path d="M65 53C37 20 106 2 100 23c-6 16-28-8 11-16" stroke="var(--ws-red)" stroke-dasharray="3 5"/>
                <g stroke="#94a3b8"><path d="M14 45h8m-4-4v8m131 34h10m-5-5v10"/></g><circle cx="140" cy="13" r="2.5" fill="var(--ws-red)" stroke="none"/>
                </svg>
                <h2>${escapeHTML(title)}</h2>
                ${hint ? '<p>' + (filtered ? hint : '可以' + hint + '。') + '</p>' : ''}
                ${action}
            </div></td></tr>`;
            document.getElementById('batchActionPanel')?.classList.add('hidden');
            pg.classList.add('hidden');
            return;
        }

        const tp = Math.ceil(ti / ITEMS_PER_PAGE);
        if (currentPage > tp && tp > 0) {
            currentPage = tp;
            loadData();
            return;
        }

        let h = '';
        currentData.forEach((r, i) => {
            const sl = (currentPage - 1) * ITEMS_PER_PAGE + i + 1;
            const fi = statusFlow[r.status];
            const qty = parseInt(r.quantity) || 1;
            const rowBg = i % 2 === 0 ? 'bg-white' : 'even:bg-slate-50/40';

            let fb = '';
            if (fi && PERM_EDIT === 1 && document.getElementById('tab_' + fi.next)) {
                if (r.status === 'PARTS') {
                    fb = `<button onclick="openDispatchModalById(${r.id})"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-move"/></svg>拆分出库</button>`;
                } else if (r.status === 'CN_WH' && missingSaleFields(r).length) {
                    fb = `<button onclick="completeSale(${r.id})"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-audit"/></svg>补充售出资料</button>`;
                } else if (['SOLD','PARTS_SOLD'].includes(r.status)) {
                    fb = `<button onclick="returnInventory(${r.id})"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-back"/></svg>${fi.nextLabel}</button>`;
                } else {
                    fb = `<button onclick="updateStatus(${r.id}, '${fi.next}')"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-move"/></svg>${fi.nextLabel}</button>`;
                }
            }

            let qtyHtml = isPartsView ? `<td class="px-3 py-2 text-center font-black text-indigo-700 whitespace-nowrap">${qty}</td>` : '';

            const divisor = isPartsView ? qty : 1;
            const uc = showF ? inventoryScaledAmount(r.cost_rmb, divisor) : 0;
            const uf = inventoryScaledAmount(r.freight, divisor);
            const ucol = inventoryScaledAmount(r.collected_amount, divisor);

            let fc = showF ? `<td class="text-right text-slate-600 whitespace-nowrap">${fmtMoney(uc)}</td>` : '';
            fc += `<td class="text-right text-slate-500 whitespace-nowrap">${fmtMoney(uf)}</td>`;
            let ca = `<td class="px-5 py-2 text-right font-bold text-slate-800 whitespace-nowrap">${fmtMoney(ucol)}</td>`;

            let pco = '';
            if (showF) {
                if (isSoldView) {
                    let pv = parseFloat(r.profit) || 0;
                    let pc = pv > 0 ? 'text-red-600' : (pv < 0 ? 'text-emerald-500' : 'text-slate-500');
                    pco = `<td class="px-5 py-2 text-right font-bold ${pc} whitespace-nowrap">${fmtMoney(pv)}</td>`;
                } else {
                    let tot = parseFloat(r.cost_rmb) + parseFloat(r.freight);
                    pco = `<td class="px-5 py-2 text-right font-bold text-slate-500 whitespace-nowrap">${fmtMoney(tot)}</td>`;
                }
            }

            let ac = '';
            if (PERM_EDIT === 1 || PERM_DELETE === 1) {
                const edit = PERM_EDIT ? `<button onclick="editItemById(${r.id})">编辑</button>` : '';
                const remove = PERM_DELETE ? `<button class="ws-delete" onclick="deleteItem(${r.id})"><svg aria-hidden="true" class="ws-icon" viewBox="0 0 24 24"><use href="#ws-trash"/></svg>删除</button>` : '';
                const more = fb || remove ? `<button onclick="toggleActions(this)" aria-label="第 ${sl} 条记录的更多操作" aria-expanded="false"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 12a1 1 0 1 1 2 0 1 1 0 1 1-2 0M11 12a1 1 0 1 1 2 0 1 1 0 1 1-2 0M18 12a1 1 0 1 1 2 0 1 1 0 1 1-2 0"/></svg></button>
                    <div class="ws-menu" hidden>${fb}${remove}</div>` : '';
                ac = `<td class="ws-operation"><div class="ws-row">${edit}${more}</div></td>`;
            }

            let cb = '';
            if (PERM_EDIT === 1 || PERM_DELETE === 1) {
                cb = `<td class="px-3 py-2 text-center"><input type="checkbox" aria-label="选择第 ${sl} 条记录" class="row-checkbox custom-checkbox" value="${r.id}" onchange="checkSelection()"></td>`;
            }

            h += `<tr class="${rowBg} hover:bg-[#FDE8E8] transition-colors duration-200 border-b border-slate-100 select-text">
                ${cb}
                <td class="ws-index text-center text-slate-500"><span>${sl}</span><button class="ws-details" aria-label="展开或收起第 ${sl} 条记录" aria-expanded="false" onclick="this.setAttribute('aria-expanded',String(this.getAttribute('aria-expanded')!=='true'))"><svg class="ws-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></button></td>
                <td class="ws-date text-center text-slate-600 whitespace-nowrap">${escapeHTML(r.status_date)||'-'}</td>
                <td class="px-3 py-2 text-center text-slate-600 whitespace-nowrap">${escapeHTML(r.batch_no)||'-'}</td>
                <td class="ws-code font-semibold whitespace-nowrap">${escapeHTML(r.service_no)}</td>
                <td class="px-3 py-2 text-slate-600 break-words max-w-[180px]">${escapeHTML(r.config_desc)||'-'}</td>
                ${qtyHtml}
                ${fc}
                <td class="px-3 py-2 text-slate-700 font-medium whitespace-nowrap">${escapeHTML(r.receiver)||'-'}</td>
                <td class="px-3 py-2 text-slate-500 break-words max-w-[140px]">${escapeHTML(r.remarks)||'-'}</td>
                ${ca}
                ${pco}
                ${ac}
            </tr>`;
        });

        tb.innerHTML = h;
        const headings = Array.from(hd.rows[0].cells, cell => cell.textContent);
        for (const row of tb.rows) {
            for (const cell of row.cells) {
                const label = headings[cell.cellIndex];
                if (label && !cell.matches('.ws-date,.ws-code,.ws-index,.ws-operation')) {
                    cell.dataset.label = label;
                    if (/总利润|沉没总成本/.test(label) || (!showF && label.includes('收款'))) {
                        cell.classList.add('ws-value');
                    }
                }
            }
        }

        if (restoreIds.length > 0) {
            document.querySelectorAll('.row-checkbox').forEach(cb => {
                cb.checked = restoreIds.includes(cb.value);
            });
        }

        if (ti <= ITEMS_PER_PAGE) {
            pg.classList.add('hidden');
        } else {
            pg.classList.remove('hidden');
            let sc = (currentPage - 1) * ITEMS_PER_PAGE + 1;
            let ec = Math.min(currentPage * ITEMS_PER_PAGE, ti);
            document.getElementById('pageInfo').innerHTML = `显示 ${sc} 到 ${ec}，共 <span class="font-bold text-[#8B0000]">${ti}</span> 条`;
            document.getElementById('pageControls').innerHTML = `
                <button onclick="changePage(${currentPage - 1})" class="ws-action" ${currentPage === 1 ? 'disabled' : ''}>上一页</button>
                <span class="text-xs text-slate-500 font-bold px-3 flex items-center">${currentPage} / ${tp}</span>
                <button onclick="changePage(${currentPage + 1})" class="ws-action" ${currentPage === tp ? 'disabled' : ''}>下一页</button>`;
        }

        if(PERM_EDIT === 1 || PERM_DELETE === 1) checkSelection();
    }

    function toggleAllCheckboxes() {
        const a = document.getElementById('selectAllCheckbox');
        if(!a) return;
        const c = a.checked;
        document.querySelectorAll('.row-checkbox').forEach(b => b.checked = c);
        checkSelection();
    }

    function checkSelection() {
        if(PERM_EDIT === 0 && PERM_DELETE === 0) return;
        const b = document.querySelectorAll('.row-checkbox');
        const ids = Array.from(b).filter(x => x.checked).map(x => x.value);
        const c = ids.length;

        const sa = document.getElementById('selectAllCheckbox');
        if(sa) {
            sa.checked = c > 0 && c === b.length;
            sa.indeterminate = c > 0 && c < b.length;
        }

        const p = document.getElementById('batchActionPanel');
        const gapsPanel = document.getElementById('batchSaleGaps');
        gapsPanel?.replaceChildren();
        if (c > 0) {
            p.classList.remove('hidden');
            document.getElementById('selectedCount').innerText = c;
            const flow = statusFlow[currentTab];
            const back = document.getElementById('batchBackBtn');
            if (back) {
                const previousTab = flow?.previous && document.getElementById('tab_' + flow.previous);
                back.hidden = !previousTab;
                if (previousTab) back.querySelector('span').textContent = '批量退回' + previousTab.textContent;
            }
            const m = document.getElementById('batchMoveBtn');
            if (m) {
                m.hidden = !flow || currentTab === 'PARTS' || !document.getElementById('tab_' + flow.next);
                if (!m.hidden) {
                    const gaps = saleGaps(ids);
                    const returning = ['SOLD', 'PARTS_SOLD', 'REPAIR_DONE'].includes(currentTab);
                    m.querySelector('use').setAttribute('href', gaps.length ? '#ws-audit' : returning ? '#ws-back' : '#ws-move');
                    m.querySelector('span').textContent = gaps.length ? `补充售出资料（${gaps.length}）` : `批量${flow.nextLabel}`;
                    for (const gap of gaps) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'ws-action';
                        const code = document.createElement('span');
                        code.textContent = gap.row.service_no;
                        button.title = gap.row.service_no;
                        const detail = document.createElement('span');
                        detail.textContent = '· 缺' + gap.fields.join('、');
                        const action = document.createElement('span');
                        action.textContent = '去补填';
                        button.append(code, detail, action);
                        button.addEventListener('click', () => editSaleGap(gap));
                        gapsPanel.append(button);
                    }
                }
            }
        } else {
            p.classList.add('hidden');
        }
    }

    function openBatchEditModal() {
        const b = document.querySelectorAll('.row-checkbox');
        let c = 0;
        b.forEach(x => { if(x.checked) c++; });
        if(c === 0) return alert('请先勾选需要批量编辑的设备！');

        document.getElementById('batchEditForm').reset();
        document.getElementById('batch_batch_no').disabled = true;
        document.getElementById('batch_config').disabled = true;

        let isTabLocked = (LOCK_TABS[currentTab] === 1 && !isFinanceUnlocked);
        let sF = (PERM_FINANCE === 1) && !isTabLocked;

        if(document.getElementById('batch_cost_container')) {
            document.getElementById('batch_cost_container').classList.toggle('hidden', !sF);
            document.getElementById('chk_batch_cost').disabled = !sF;
            document.getElementById('batch_cost').disabled = true;
        }

        document.getElementById('batch_freight').disabled = true;
        document.getElementById('batch_receiver').disabled = true;
        document.getElementById('batch_remarks').disabled = true;
        document.getElementById('batch_collected_amount').disabled = true;
        document.getElementById('batchEditModal').classList.remove('hidden');
        setTimeout(() => document.getElementById('batchEditContent')?.classList.add('modal-enter-active'), 10);
    }

    function closeBatchEditModal() {
        window.inventoryDrafts?.close('batchEditForm');
        document.getElementById('batchEditContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('batchEditModal')?.classList.add('hidden'), 200);
    }

    async function submitBatchEdit(e) {
        e.preventDefault();
        const selection = checkedVersions();
        const ids = Object.keys(selection);

        const fd = new FormData(document.getElementById('batchEditForm'));
        fd.append('action', 'batch_edit');
        fd.append('ids', ids.join(','));
        fd.append('versions', JSON.stringify(selection));
        fd.append('unlocked', isFinanceUnlocked ? '1' : '0');

        let hu = false;
        ['chk_batch_no', 'chk_batch_config', 'chk_batch_receiver', 'chk_batch_remarks', 'chk_batch_cost', 'chk_batch_freight', 'chk_batch_collected_amount'].forEach(id => {
            const el = document.getElementById(id);
            if (el && el.checked) hu = true;
        });

        if(!hu) return alert("您没有勾选任何需要覆盖的字段！");
        if(!(await sysConfirm(`即将覆盖到选中的 ${ids.length} 个记录上。确认执行吗？`))) return;

        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if(j.status === 'success') {
                closeBatchEditModal();
                reloadAfterEdit(selection, ids);
            } else {
                alert(j.message);
            }
        } catch (er) {
            alert("批量编辑失败，网络异常");
        }
    }

    function missingSaleFields(row) {
        const fields = [];
        if (!String(row.receiver || '').trim()) fields.push('收货人');
        if (!(Number(row.collected_amount) > 0)) fields.push('收款金额');
        return fields;
    }

    function saleGaps(ids) {
        if (currentTab !== 'CN_WH') return [];
        return currentData.filter(row => ids.includes(String(row.id)))
            .map(row => ({row, fields: missingSaleFields(row)}))
            .filter(gap => gap.fields.length);
    }

    function editSaleGap({row, fields}) {
        editItem(row, fields.includes('收货人') ? 'form_receiver' : 'form_unit_collected');
        const title = document.getElementById('modalTitle');
        if (title) title.textContent = row.service_no + ' · 请补充' + fields.join('、');
    }

    function completeSale(id) {
        const row = currentData.find(r => Number(r.id) === id);
        closeActions();
        if (row) editSaleGap({row, fields:missingSaleFields(row)});
    }

    async function executeBatchMove(backward = false) {
        const flow = statusFlow[currentTab];
        if (!flow || currentTab === 'PARTS') return;
        const b = document.querySelectorAll('.row-checkbox');
        let ids = [];
        b.forEach(x => { if(x.checked) ids.push(x.value); });
        if(ids.length === 0) return;

        const ns = backward ? flow.previous : flow.next;
        if (ns === 'SOLD') {
            const gaps = saleGaps(ids);
            if (gaps.length) return editSaleGap(gaps[0]);
        }
        if (!ns || !document.getElementById('tab_' + ns)) return;
        const from = document.getElementById('tab_' + currentTab).textContent;
        const to = document.getElementById('tab_' + ns).textContent;
        const versions = versionMapFor(ids);
        const batch = ['SOLD','PARTS_SOLD'].includes(currentTab)
            ? currentData.filter(row => ids.includes(String(row.id))) : null;
        const decision = await sysConfirm(`${from} → ${to}\n确认${backward ? '退回' : '流转'}选中的 ${ids.length} 条记录吗？`, null, null, {batch});
        if (!decision) return;

        const fd = new FormData();
        fd.append('action', 'batch_update_status');
        fd.append('ids', ids.join(','));
        fd.append('versions', versions);
        fd.append('status', ns);
        if (batch) fd.append('return_expenses', JSON.stringify(decision.expenses));

        await submitStatusChange(fd);
    }

    async function executeBatchDelete(autoReload = true, skipConfirm = false) {
        const b = document.querySelectorAll('.row-checkbox');
        let ids = [];
        b.forEach(x => { if(x.checked) ids.push(x.value); });
        if(ids.length === 0) return;

        if (!skipConfirm) {
            if (!(await sysConfirm(`确认从库存中删除选中的 ${ids.length} 条记录？`))) return;
        }

        const fd = new FormData();
        fd.append('action', 'batch_delete');
        fd.append('ids', ids.join(','));
        fd.append('versions', versionMapFor(ids));

        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();

            if (j.status === 'success') {
                const sa = document.getElementById('selectAllCheckbox');
                if(sa) sa.checked = false;
                if (autoReload) loadData();
            } else {
                if (j.message && j.message.includes('锁定')) {
                    verifyLock(async () => {
                        await executeBatchDelete(false, true);
                        await relockFinance();
                        isFinanceUnlocked = false;
                        loadData();
                    });
                } else {
                    alert(j.message);
                }
            }
        } catch (e) {
            alert("批量删除失败，网络异常");
        }
    }

    async function returnInventory(id) {
        const row = currentData.find(item => Number(item.id) === id);
        if (!row) return;
        const flow = statusFlow[row.status];
        const result = await sysConfirm(`${row.service_no} · ${row.receiver || '未填收货人'}\n${flow.nextLabel}`, row);
        if (result) await updateStatus(id, flow.next, result);
    }

    async function updateStatus(id, ns, details = null) {
        const fd = new FormData();
        fd.append('action', 'update_status');
        fd.append('id', id);
        fd.append('row_version', rowVersionFor(id));
        fd.append('status', ns);
        if (details) {
            if (ns === 'PARTS') fd.append('return_qty', details.quantity);
            fd.append('return_expense', details.expense);
        }
        await submitStatusChange(fd);
    }

    async function submitStatusChange(fd) {
        try {
            const response = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const result = await response.json();
            if (result.status !== 'success') {
                window.inventoryDrafts?.deferReturn();
                return alert(result.message || '流转失败，请刷新后重试。');
            }
            window.inventoryDrafts?.close('returnFields');
            loadData();
        } catch {
            window.inventoryDrafts?.deferReturn();
            alert('未能确认流转结果，请刷新核对后再操作。');
        }
    }

    async function deleteItem(id, autoReload = true, skipConfirm = false) {
        if (!skipConfirm) {
            if(!(await sysConfirm("确认从库存中删除这条记录？"))) return;
        }

        const fd = new FormData();
        fd.append('action', 'delete');
        fd.append('id', id);
        fd.append('row_version', rowVersionFor(id));
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();

            if (j.status === 'success') {
                if (autoReload) loadData();
            } else {
                if (j.message && j.message.includes('锁定')) {
                    verifyLock(async () => {
                        await deleteItem(id, false, true);
                        await relockFinance();
                        isFinanceUnlocked = false;
                        loadData();
                    });
                } else {
                    alert(j.message);
                }
            }
        } catch (e) {
            alert("删除失败，网络异常");
        }
    }

    function updateModalTotals() {
        const qty = Number(document.getElementById('form_quantity').value || 1);
        const item = currentData.find(row => Number(row.id) === Number(document.getElementById('form_id').value));
        const cost = inventoryTotalFromUnit(document.getElementById('form_unit_cost')?.value, qty, item?.cost_rmb, item?.quantity);
        const freight = inventoryTotalFromUnit(document.getElementById('form_unit_freight')?.value, qty, item?.freight, item?.quantity);
        const collected = item?.status === 'PARTS_SOLD' && qty !== Number(item.quantity)
            ? saleReceipt(item, qty) : inventoryTotalFromUnit(document.getElementById('form_unit_collected').value, qty, item?.collected_amount, item?.quantity);

        if(document.getElementById('modal_cost_total')) document.getElementById('modal_cost_total').innerText = '总成本计: ¥' + cost.toFixed(2);
        if(document.getElementById('modal_freight_total')) document.getElementById('modal_freight_total').innerText = '总运费计: ¥' + freight.toFixed(2);
        if(document.getElementById('modal_collected_total')) document.getElementById('modal_collected_total').innerText = '总收款计: ¥' + collected.toFixed(2);
        const resizing = item?.status === 'PARTS_SOLD' && qty !== Number(item.quantity);
        for (const key of ['cost','freight','collected']) {
            const field = document.getElementById('form_unit_' + key);
            if (field) field.readOnly = resizing;
            const label = document.getElementById('modal_' + key + '_total');
            if (resizing && label && key !== 'collected') label.innerText = '按原批次自动分摊';
        }
    }

    // Match split_inventory_money: round once in cents, even when a unit is half a cent.
    function inventoryScaledAmount(total, fromQuantity, toQuantity = 1) {
        const cents = Math.round(Number(total) * 100);
        // Divide before multiplying to keep the intermediate values within safe integer range.
        const whole = Math.floor(cents / fromQuantity);
        const share = Math.round((cents % fromQuantity) * toQuantity / fromQuantity);
        return (whole * toQuantity + share) / 100;
    }

    function saleReceipt(row, quantity) {
        return inventoryScaledAmount(row.sale_basis_amount ?? row.collected_amount, Number(row.sale_basis_qty ?? row.quantity), quantity);
    }

    function inventoryTotalFromUnit(input, quantity, previousTotal, previousQuantity) {
        const unit = parseFloat(input);
        const total = Number(previousTotal);
        if (Number.isFinite(total) && previousQuantity > 0) {
            const displayedUnit = inventoryScaledAmount(total, previousQuantity);
            // An untouched rounded display value must not replace the exact total.
            if (displayedUnit === 0 ? input === '' : unit === displayedUnit) {
                return inventoryScaledAmount(total, previousQuantity, quantity);
            }
        }
        return inventoryScaledAmount(unit || 0, 1, quantity);
    }

    function setInventoryStatusOptions(status) {
        const select = document.getElementById('form_status');
        const options = Array.from(select.options);
        const source = options.some(option => option.value === status) ? status : options[0]?.value;
        const workflow = status => {
            if (['PARTS', 'PARTS_SOLD'].includes(status)) return 'parts';
            if (['REPAIR', 'REPAIR_DONE'].includes(status)) return 'repair';
            return 'computer';
        };
        const currentWorkflow = workflow(source);
        for (const option of options) {
            const allowed = currentWorkflow === 'parts' ? option.value === source : workflow(option.value) === currentWorkflow;
            option.hidden = !allowed;
            option.disabled = !allowed;
        }
        select.value = source ?? '';
    }

    function openModal() {
        if (PERM_ADD === 0) return alert('安全拦截：您没有新增记录的权限！');
        document.getElementById('itemForm').reset();
        document.getElementById('form_id').value = '';
        document.getElementById('form_row_version').value = '';
        document.getElementById('form_batch_no').value = '';
        document.getElementById('form_quantity').value = 1;
        setInventoryStatusOptions(currentTab);
        document.getElementById('form_remarks').value = '';
        document.getElementById('form_unit_collected').disabled = false;

        let isTabLocked = (LOCK_TABS[currentTab] === 1 && !isFinanceUnlocked);
        let sF = (PERM_FINANCE === 1) && !isTabLocked;

        if (document.getElementById('modal_cost_container')) {
            document.getElementById('modal_cost_container').classList.toggle('hidden', !sF);
            document.getElementById('form_unit_cost').disabled = !sF;
        }

        toggleModalFields();
        document.getElementById('modalTitle').innerText = '新增记录';
        document.getElementById('itemModal').classList.remove('hidden');
        setTimeout(() => {
            if (!document.getElementById('modalContent')) return;
            document.getElementById('modalContent').classList.add('modal-enter-active');
            document.getElementById('form_service_no').focus();
        }, 10);
    }
    function editItemById(id) {
        const row = currentData.find(x => x.id == id);
        if (row) editItem(row);
    }

    function openDispatchModalById(id) {
        const row = currentData.find(x => x.id == id);
        if (row) {
            const qty = parseInt(row.quantity) || 1;
            openDispatchModal(row.id, qty, row.service_no);
        }
    }
    function editItem(row, focusField = 'form_service_no') {
        document.getElementById('form_return_expense').value = '';
        document.getElementById('modalTitle').innerText = '编辑记录 - ' + row.service_no;
        document.getElementById('form_id').value = row.id;
        document.getElementById('form_row_version').value = row.row_version || '';
        document.getElementById('form_service_no').value = row.service_no;
        document.getElementById('form_batch_no').value = row.batch_no || '';
        setInventoryStatusOptions(row.status);
        document.getElementById('form_quantity').value = row.quantity || 1;
        document.getElementById('form_config_desc').value = row.config_desc;
        document.getElementById('form_remarks').value = row.remarks || '';
        document.getElementById('form_unit_collected').disabled = false;

        let isTabLocked = (LOCK_TABS[currentTab] === 1 && !isFinanceUnlocked);
        let sF = (PERM_FINANCE === 1) && !isTabLocked;
        const qty = ['PARTS', 'PARTS_SOLD'].includes(row.status) ? Number(row.quantity) || 1 : 1;

        if (document.getElementById('modal_cost_container')) {
            document.getElementById('modal_cost_container').classList.toggle('hidden', !sF);
            document.getElementById('form_unit_cost').disabled = !sF;

            if (sF) {
                let c_val = inventoryScaledAmount(row.cost_rmb, qty).toFixed(2).replace(/\.00$/, '');
                document.getElementById('form_unit_cost').value = (c_val === '0') ? '' : c_val;
            }
        }

        const freight = inventoryScaledAmount(row.freight, qty).toFixed(2).replace(/\.00$/, '');
        document.getElementById('form_unit_freight').value = freight === '0' ? '' : freight;
        document.getElementById('form_receiver').value = row.receiver;
        let a_val = inventoryScaledAmount(row.collected_amount, qty).toFixed(2).replace(/\.00$/, '');
        document.getElementById('form_unit_collected').value = (a_val === '0') ? '' : a_val;

        toggleModalFields();
        document.getElementById('itemModal').classList.remove('hidden');
        setTimeout(() => {
            if (!document.getElementById('modalContent')) return;
            document.getElementById('modalContent').classList.add('modal-enter-active');
            if (!document.getElementById('itemForm').contains(document.activeElement)) {
                document.getElementById(focusField).focus();
            }
        }, 10);
    }

    function closeModal() {
        window.inventoryDrafts?.close('itemForm');
        document.getElementById('modalContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('itemModal')?.classList.add('hidden'), 200);
    }

    async function saveItem(e) {
        e.preventDefault();

        const btn = e.target.querySelector('button[type="submit"]');
        if(btn) { btn.disabled = true; btn.innerText = '保存中...'; btn.classList.add('opacity-50', 'cursor-not-allowed'); }

        try {
            const fd = new FormData(document.getElementById('itemForm'));
            const existingItem = currentData.find(item => Number(item.id) === Number(fd.get('id')));
            const selection = existingItem ? checkedVersions() : {};
            const preserveCost = existingItem && !Number.isFinite(Number(existingItem.cost_rmb));
            fd.set('preserve_cost', preserveCost ? '1' : '0');
            const qty = ['PARTS', 'PARTS_SOLD'].includes(fd.get('status')) ? Number(fd.get('quantity') || 1) : 1;
            const previousQty = ['PARTS', 'PARTS_SOLD'].includes(existingItem?.status) ? existingItem.quantity : 1;
            if (existingItem?.status === 'PARTS_SOLD' && qty !== Number(previousQty)) {
                const delta = qty - previousQty;
                for (const [key, amount] of [['unit_cost','cost_rmb'],['unit_freight','freight'],['unit_collected','collected_amount']]) {
                    if (fd.has(key) && Number(fd.get(key)) !== inventoryScaledAmount(existingItem[amount], previousQty)) {
                        return alert('修改已售数量时金额自动分摊，请先恢复数量并单独保存金额。');
                    }
                }
                const message = `${existingItem.service_no} · 已售 ${previousQty} → ${qty} 件`;
                if (delta < 0) {
                    const details = await sysConfirm(message + (qty ? '\n差额将退回零配件仓' : '\n整笔退回，保留原资料，本次其他编辑不保存'), existingItem, -delta);
                    if (!details) return;
                    fd.set('return_expense', details.expense);
                    if (!qty) {
                        fd.set('action', 'update_status');
                        fd.set('status', 'PARTS');
                        fd.set('return_qty', previousQty);
                    }
                } else {
                    let sources = null;
                    if (!existingItem.part_origin_id) {
                        const params = new URLSearchParams({action:'part_sources', id:existingItem.id, row_version:existingItem.row_version});
                        const result = await (await apiFetch(INVENTORY_API_URL + '?' + params)).json();
                        if (result.status !== 'success') return alert(result.message || '来源库存读取失败');
                        sources = result.data;
                        if (!sources.length) return alert('没有匹配编号、批次和规格的可用库存。');
                    }
                    const stockNote = sources ? `请选择要扣减 ${delta} 件的库存行` : `将从原批次扣减 ${delta} 件库存`;
                    const result = await sysConfirm(message + '\n' + stockNote + '\n调整后收款 ¥ ' + fmtMoney(saleReceipt(existingItem, qty)),
                        null, null, {sources, delta});
                    if (!result) return;
                    if (sources) {
                        fd.set('source_id',result.id);
                        fd.set('source_version',result.row_version);
                    }
                }
            }

            fd.append('cost_rmb', inventoryTotalFromUnit(fd.get('unit_cost'), qty, existingItem?.cost_rmb, previousQty));
            fd.append('freight', inventoryTotalFromUnit(fd.get('unit_freight'), qty, existingItem?.freight, previousQty));
            fd.append('collected_amount', inventoryTotalFromUnit(fd.get('unit_collected'), qty, existingItem?.collected_amount, previousQty));
            if (!fd.has('action')) fd.set('action', 'save');
            fd.append('unlocked', isFinanceUnlocked ? '1' : '0');

            const r = await submitInventoryMutation(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();

            if (j.status === 'success') {
                closeModal();
                reloadAfterEdit(selection, [fd.get('id')]);
            } else {
                alert(j.message);
            }
        } catch (error) {
            alert('网络请求异常，保存失败');
        } finally {
            if(btn) { btn.disabled = false; btn.innerText = '保存记录'; btn.classList.remove('opacity-50', 'cursor-not-allowed'); }
        }
    }

    // --- 拆分出库模态框控制 ---
    function openDispatchModal(id, maxQty, name) {
        document.getElementById('dispatch_id').value = id;
        document.getElementById('dispatch_row_version').value = rowVersionFor(id);
        document.getElementById('dispatch_qty').value = 1;
        document.getElementById('dispatch_qty').max = maxQty;
        document.getElementById('dispatch_max_label').innerText = `(最多可出库: ${maxQty})`;
        document.getElementById('dispatch_unit_collected').value = '';
        document.getElementById('dispatch_receiver').value = '';
        document.getElementById('dispatchTitle').innerText = '配件出库 · ' + name;

        document.getElementById('dispatchModal').classList.remove('hidden');
        setTimeout(() => {
            if (!document.getElementById('dispatchContent')) return;
            document.getElementById('dispatchContent').classList.add('modal-enter-active');
            document.getElementById('dispatch_qty').focus();
        }, 10);
    }

    function closeDispatchModal() {
        window.inventoryDrafts?.close('dispatchForm');
        document.getElementById('dispatchContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('dispatchModal')?.classList.add('hidden'), 200);
    }

    async function submitDispatch(e) {
        e.preventDefault();

        const btn = e.target.querySelector('button[type="submit"]');
        if(btn) { btn.disabled = true; btn.innerText = '出库中...'; btn.classList.add('opacity-50', 'cursor-not-allowed'); }

        try {
            const fd = new FormData();
            fd.append('action', 'dispatch_part');
            fd.append('id', document.getElementById('dispatch_id').value);
            fd.append('row_version', document.getElementById('dispatch_row_version').value);
            fd.append('dispatch_qty', document.getElementById('dispatch_qty').value);
            fd.append('unit_collected', document.getElementById('dispatch_unit_collected').value);
            fd.append('receiver', document.getElementById('dispatch_receiver').value);

            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if(j.status === 'success') {
                closeDispatchModal();
                loadData();
            } else {
                alert(j.message);
            }
        } catch (error) {
            alert('网络请求异常，出库失败');
        } finally {
            if(btn) { btn.disabled = false; btn.innerText = '确认出库'; btn.classList.remove('opacity-50', 'cursor-not-allowed'); }
        }
    }

    function openSettingsModal() {
        // --- 新增：每次打开设置面板时，强制把复选框恢复到真实的全局变量状态 ---
        if (!IS_SUB_ACCOUNT) {
            // 1. 恢复可见性配置
            if(document.getElementById('master_tab_us')) document.getElementById('master_tab_us').checked = (p_us === 1);
            if(document.getElementById('master_tab_transit')) document.getElementById('master_tab_transit').checked = (p_transit === 1);
            if(document.getElementById('master_tab_cn')) document.getElementById('master_tab_cn').checked = (p_cn === 1);
            if(document.getElementById('master_tab_sold')) document.getElementById('master_tab_sold').checked = (p_sold === 1);
            if(document.getElementById('master_tab_parts')) document.getElementById('master_tab_parts').checked = (p_parts === 1);
            if(document.getElementById('master_tab_parts_sold')) document.getElementById('master_tab_parts_sold').checked = (p_parts_sold === 1);
            if(document.getElementById('master_tab_repair')) document.getElementById('master_tab_repair').checked = (p_repair === 1);
            if(document.getElementById('master_tab_repair_done')) document.getElementById('master_tab_repair_done').checked = (p_repair_done === 1);

            // 2. 恢复保险箱锁配置
            if(document.getElementById('master_lock_us')) document.getElementById('master_lock_us').checked = (LOCK_TABS['US'] === 1);
            if(document.getElementById('master_lock_transit')) document.getElementById('master_lock_transit').checked = (LOCK_TABS['TRANSIT'] === 1);
            if(document.getElementById('master_lock_cn')) document.getElementById('master_lock_cn').checked = (LOCK_TABS['CN_WH'] === 1);
            if(document.getElementById('master_lock_sold')) document.getElementById('master_lock_sold').checked = (LOCK_TABS['SOLD'] === 1);
            if(document.getElementById('master_lock_parts')) document.getElementById('master_lock_parts').checked = (LOCK_TABS['PARTS'] === 1);
            if(document.getElementById('master_lock_parts_sold')) document.getElementById('master_lock_parts_sold').checked = (LOCK_TABS['PARTS_SOLD'] === 1);
            if(document.getElementById('master_lock_repair')) document.getElementById('master_lock_repair').checked = (LOCK_TABS['REPAIR'] === 1);
            if(document.getElementById('master_lock_repair_done')) document.getElementById('master_lock_repair_done').checked = (LOCK_TABS['REPAIR_DONE'] === 1);
        }
        // -------------------------------------------------------------------

        document.getElementById('settingsModal').classList.remove('hidden');
        setTimeout(() => document.getElementById('settingsContent').classList.add('modal-enter-active'), 10);
        switchSetTab('pwd');
    }

    function closeSettingsModal() {
        document.getElementById('settingsContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('settingsModal').classList.add('hidden'), 200);
    }

    function switchSetTab(t) {
        document.querySelectorAll('.set-tab-btn').forEach(button => {
            const active = button.id === 'setTab_' + t;
            button.setAttribute('aria-pressed', String(active));
            document.getElementById(button.id.replace('setTab_', 'setPanel_')).classList.toggle('hidden', !active);
            if (active) button.scrollIntoView({block:'nearest', inline:'nearest'});
        });
        document.querySelector('.settings-body').scrollTop = 0;
        if (t === 'sub') loadSubAccounts();
        if (t === 'audit') { auditPage = 1; loadAuditEvents(); }
        if (t === 'registration') loadRegistrationSettings();
    }

    // Reuse the table headings as field labels on narrow screens.
    function labelSettingsRows(body) {
        const headings = body.closest('table').tHead.rows[0].cells;
        for (const row of body.rows) {
            for (const cell of row.cells) {
                if (cell.colSpan === 1) cell.dataset.label = headings[cell.cellIndex].textContent;
            }
        }
    }

    let auditPage = 1;
    let auditHasMore = false;
    function showAuditDetail(event, action) {
        const dialog = document.getElementById('auditDetail');
        const list = dialog.querySelector('dl');
        const before = event.before_json, after = event.after_json;
        dialog.querySelector('h3').textContent = action + ' · ' + event.service_no;
        dialog.querySelector('p').textContent = event.actor_username + ' · ' + event.created_at.split('.')[0];
        list.replaceChildren();
        const add = (label, value) => {
            const row = document.createElement('div');
            const title = document.createElement('dt'), data = document.createElement('dd');
            title.textContent = label;
            data.textContent = value;
            row.append(title, data);
            list.append(row);
        };
        const warehouse = status => document.getElementById('tab_' + status)?.textContent.trim() || '不可见仓库';
        const from = before?.status, to = after?.status;
        const allocated = ['inventory.allocate','inventory.dispatch'].includes(event.action_type);
        const partial = from === 'PARTS_SOLD' && to === from && event.return_expense != null;
        const destination = partial ? 'PARTS' : allocated ? 'PARTS_SOLD' : to;
        add('仓库', from && destination && from !== destination
            ? warehouse(from) + ' → ' + warehouse(destination) : warehouse(from || to));
        const remaining = allocated && (!after || to === 'PARTS');
        if (partial || remaining) {
            add(partial ? '退回数量' : '出库数量', (before.quantity - (after?.quantity ?? 0)) + ' 件');
        }
        const locked = !isFinanceUnlocked && (LOCK_TABS[from] || LOCK_TABS[to]);
        const value = (item, key) => {
            if (!item) return remaining ? '0' : '—';
            if (item[key] === '***' || (key === 'cost_rmb' && locked)) return '已隐藏';
            if (item[key] == null) return '—';
            return key === 'quantity' ? item[key] : '¥' + fmtMoney(item[key]);
        };
        for (const [key, label] of [['quantity',remaining ? '在库数量' : '数量'],['collected_amount','收款'],['freight','运费'],['cost_rmb','成本']]) {
            const left = value(before, key), right = value(after, key);
            add(label, left === right ? left : left + ' → ' + right);
        }
        dialog.onclose = () => list.replaceChildren();
        dialog.showModal();
    }

    async function loadAuditEvents() {
        const table = document.getElementById('auditEventTable');
        if (!table) return;
        const response = await apiFetch(`${INVENTORY_API_URL}?action=list_audit_events&page=${auditPage}&limit=20`);
        const result = await response.json();
        if (result.status !== 'success') return alert(result.message || '操作日志读取失败');
        auditHasMore = Boolean(result.data.has_more);
        table.replaceChildren();
        const labels = {'inventory.create':'新增库存','inventory.update':'编辑库存','inventory.status':'流转库存','inventory.delete':'删除库存','inventory.dispatch':'配件出库','inventory.allocate':'配件补扣','inventory.restock':'配件回仓','inventory.return':'部分退回','inventory.import':'导入库存','inventory.restore':'恢复库存','account.create':'添加员工','account.update':'修改员工','account.delete':'删除员工'};
        if (!result.data.events.length) {
            table.innerHTML = '<tr><td colspan="5">暂无操作记录</td></tr>';
        }
        result.data.events.forEach(event => {
            const row = document.createElement('tr');
            row.className = 'border-t border-slate-100';
            const target = event.entity_type === 'account'
                ? (event.after_json?.username || event.before_json?.username || '-')
                : (event.service_no || '-');
            [String(event.created_at || '').replace(/\.\d+$/, ''), event.actor_username, labels[event.action_type] || event.action_type, target].forEach(value => {
                const cell = document.createElement('td');
                cell.className = 'p-3 text-slate-600';
                cell.textContent = String(value || '-');
                row.appendChild(cell);
            });
            const actionCell = document.createElement('td');
            actionCell.className = 'p-3 text-center space-x-2';
            if (event.entity_type === 'inventory') {
                const detail = document.createElement('button');
                detail.className = 'ws-action';
                detail.textContent = '查看';
                detail.addEventListener('click', () => showAuditDetail(event, labels[event.action_type] || event.action_type));
                actionCell.appendChild(detail);
            }
            if (event.can_restore) {
                const button = document.createElement('button');
                button.className = 'ws-action';
                button.textContent = '恢复';
                button.addEventListener('click', () => restoreAuditEvent(Number(event.id)));
                actionCell.appendChild(button);
            } else if (!actionCell.childElementCount) {
                actionCell.textContent = '-';
            }
            row.appendChild(actionCell);
            table.appendChild(row);
        });
        labelSettingsRows(table);
        document.getElementById('auditPrev').disabled = auditPage <= 1;
        document.getElementById('auditNext').disabled = !auditHasMore;
    }

    function changeAuditPage(delta) {
        const next = auditPage + delta;
        if (next < 1 || (delta > 0 && !auditHasMore)) return;
        auditPage = next;
        loadAuditEvents();
    }

    async function restoreAuditEvent(eventId) {
        if (!(await sysConfirm('确定恢复这条已删除的库存记录吗？'))) return;
        const body = new FormData();
        body.append('action', 'restore_deleted_inventory');
        body.append('event_id', String(eventId));
        const response = await apiFetch(INVENTORY_API_URL, {method: 'POST', body});
        const result = await response.json();
        if (result.status !== 'success') return alert(result.message || '恢复失败');
        await loadAuditEvents();
        loadData();
    }

    async function loadRegistrationSettings() {
        const table = document.getElementById('registrationInviteTable');
        if (!table) return;
        const response = await apiFetch(INVENTORY_API_URL + '?action=get_registration_settings');
        const result = await response.json();
        if (result.status !== 'success') return alert(result.message || '无法读取注册设置');
        document.getElementById('registrationMode').value = result.data.mode;
        table.replaceChildren();
        if (!result.data.invitations.length) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 4;
            cell.className = 'p-5 text-center text-slate-400';
            cell.textContent = '暂无邀请码';
            row.appendChild(cell);
            table.appendChild(row);
            return;
        }
        const statusLabels = {available: '可使用', used: '已使用', revoked: '已撤销', expired: '已过期'};
        result.data.invitations.forEach(invite => {
            const row = document.createElement('tr');
            row.className = 'border-t border-slate-100';
            const values = [String(invite.id), statusLabels[invite.status] || '未知', invite.expires_at || '永不过期'];
            values.forEach(value => {
                const cell = document.createElement('td');
                cell.className = 'p-3 text-slate-600';
                cell.textContent = value;
                row.appendChild(cell);
            });
            const actionCell = document.createElement('td');
            actionCell.className = 'p-3 text-center';
            if (invite.status === 'available') {
                const button = document.createElement('button');
                button.className = 'ws-action ws-danger';
                button.textContent = '撤销';
                button.addEventListener('click', () => revokeRegistrationInvite(Number(invite.id)));
                actionCell.appendChild(button);
            } else {
                actionCell.textContent = '-';
            }
            row.appendChild(actionCell);
            table.appendChild(row);
        });
        labelSettingsRows(table);
    }

    async function saveRegistrationMode() {
        const body = new FormData();
        body.append('action', 'set_registration_mode');
        body.append('mode', document.getElementById('registrationMode').value);
        const response = await apiFetch(INVENTORY_API_URL, {method: 'POST', body});
        const result = await response.json();
        if (result.status === 'success') alert('注册模式已保存并立即生效');
        else alert(result.message || '保存失败');
    }

    async function createRegistrationInvite() {
        const body = new FormData();
        body.append('action', 'create_invitation');
        body.append('expires_days', document.getElementById('inviteExpiresDays').value);
        const response = await apiFetch(INVENTORY_API_URL, {method: 'POST', body});
        const result = await response.json();
        if (result.status !== 'success') return alert(result.message || '生成失败');
        const codeBox = document.getElementById('newInviteCode');
        codeBox.textContent = '请立即复制（系统不会再次显示）：' + result.data.code;
        codeBox.classList.remove('hidden');
        await loadRegistrationSettings();
    }

    async function revokeRegistrationInvite(inviteId) {
        if (!(await sysConfirm('确定撤销这个尚未使用的邀请码吗？'))) return;
        const body = new FormData();
        body.append('action', 'revoke_invitation');
        body.append('invite_id', String(inviteId));
        const response = await apiFetch(INVENTORY_API_URL, {method: 'POST', body});
        const result = await response.json();
        if (result.status === 'success') await loadRegistrationSettings();
        else alert(result.message || '撤销失败');
    }

    async function saveSecQuestions() {
        const fd = new FormData();
        fd.append('action', 'update_sec_questions');
        fd.append('pwd', document.getElementById('my_sec_pwd').value);
        fd.append('q1', document.getElementById('my_q1').value);
        fd.append('a1', document.getElementById('my_a1').value);
        fd.append('q2', document.getElementById('my_q2').value);
        fd.append('a2', document.getElementById('my_a2').value);
        fd.append('q3', document.getElementById('my_q3').value);
        fd.append('a3', document.getElementById('my_a3').value);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('密保问题绑定成功！页面将刷新。');
                window.location.reload();
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("提交绑定失败，网络异常");
        }
    }

    function saveMasterTabs() {
    verifyLock(async () => {
        const fd = new FormData();
        fd.append('action', 'update_master_tabs');
        ['us', 'transit', 'cn', 'sold', 'repair', 'repair_done', 'parts', 'parts_sold'].forEach(x => {
            if (document.getElementById('master_tab_' + x) && document.getElementById('master_tab_' + x).checked) fd.append('p_' + x, '1');
            if (document.getElementById('master_lock_' + x) && document.getElementById('master_lock_' + x).checked) fd.append('l_' + x, '1');
        });

        // 把输入的解锁密码传给后端
        const pwd = document.getElementById('verify_lock_input').value;
        fd.append('lock_pwd', pwd);

        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('系统全局配置已保存！将立即刷新生效。');
                window.location.reload();
            } else {
                alert(j.message);
                window.location.reload();
            }
        } catch (e) {
            alert("保存失败");
            window.location.reload();
        }
    }, () => {
        // --- 核心修复：当用户取消输入或密码错误时，立即刷新页面，把刚才乱改的复选框强行恢复到数据库里的真实状态！ ---
        window.location.reload();
    });
}

    async function saveTimeout() {
        const m = document.getElementById('my_timeout').value;
        const fd = new FormData();
        fd.append('action', 'set_timeout');
        fd.append('minutes', m);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('自动锁定时间设置成功！');
                TIMEOUT_MINUTES = parseInt(m);
                // 👇 核心修复：调用新的标签页活跃度函数，删掉旧的错误函数
                updateTabActivity();
            } else {
                alert(j.message || '设置失败');
            }
        } catch (e) {
            alert("网络异常，设置失败");
        }
    }

    async function changeMyPwd() {
        const o = document.getElementById('my_old_pwd').value;
        const n = document.getElementById('my_new_pwd').value;
        const c = document.getElementById('my_new_pwd_confirm').value;
        if (!o || !n || !c) return alert("密码框都不能为空！");
        if (Array.from(n).length < document.getElementById('my_new_pwd').minLength) return alert('新密码至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位。');
        if (n !== c) return alert("两次输入的新密码不一致，请重新输入！");
        const fd = new FormData();
        fd.append('action', 'change_my_password');
        fd.append('old_pwd', o);
        fd.append('new_pwd', n);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('登录密码修改成功！下次请使用新密码登录。');
                document.getElementById('my_old_pwd').value = '';
                document.getElementById('my_new_pwd').value = '';
                document.getElementById('my_new_pwd_confirm').value = '';
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("修改失败");
        }
    }

    async function saveLockPwd() {
        const o = document.getElementById('my_old_lock').value;
        const n = document.getElementById('my_lock_pwd').value;
        const fd = new FormData();
        fd.append('action', 'set_lock');
        fd.append('old_lock', o);
        fd.append('new_pwd', n);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('保险箱密码更新成功！');
                document.getElementById('my_old_lock').value = '';
                document.getElementById('my_lock_pwd').value = '';
                isFinanceUnlocked = false;
                renderSummaryPanels();
                renderTable();
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("保存失败");
        }
    }

    async function deleteMyAccount() {
        const p = document.getElementById('my_delete_pwd').value;
        if (!p) return alert("必须输入登录密码确认身份！");
        if (!confirm("确认要永久注销并清空所有数据吗？此操作无法撤销！")) return;
        if (!confirm("再次最后确认：数据一旦删除将永远丢失！真的要注销吗？")) return;
        const fd = new FormData();
        fd.append('action', 'delete_my_account');
        fd.append('pwd', p);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('账号已成功注销。再见。');
                window.location.href = 'login.php';
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("注销失败");
        }
    }

    async function openLockRecModal() {
        try {
            const fd = new FormData();
            fd.append('action', 'get_sec_questions');
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                document.getElementById('lr_q1').innerText = j.data.sec_q1;
                document.getElementById('lr_q2').innerText = j.data.sec_q2;
                document.getElementById('lr_q3').innerText = j.data.sec_q3;
                document.getElementById('lr_a1').value = '';
                document.getElementById('lr_a2').value = '';
                document.getElementById('lr_a3').value = '';
                document.getElementById('lr_login_pwd').value = '';
                document.getElementById('lr_new_lock').value = '';
                document.getElementById('lockRecModal').classList.remove('hidden');
                setTimeout(() => document.getElementById('lockRecContent').classList.add('modal-enter-active'), 10);
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("网络异常，无法获取密保问题");
        }
    }

    function closeLockRecModal() {
        document.getElementById('lockRecContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('lockRecModal').classList.add('hidden'), 200);
    }

    async function submitLockRec() {
        const a1 = document.getElementById('lr_a1').value.trim();
        const a2 = document.getElementById('lr_a2').value.trim();
        const a3 = document.getElementById('lr_a3').value.trim();
        if (!a1 || !a2 || !a3) return alert("必须回答全部三个密保问题！");
        const lp = document.getElementById('lr_login_pwd').value;
        if (!lp) return alert("必须验证您的登录密码！");
        const fd = new FormData();
        fd.append('action', 'reset_lock_with_sec');
        fd.append('a1', a1);
        fd.append('a2', a2);
        fd.append('a3', a3);
        fd.append('login_pwd', lp);
        fd.append('new_lock', document.getElementById('lr_new_lock').value);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('保险箱密码已强制重置成功！');
                closeLockRecModal();
                isFinanceUnlocked = false;
                renderSummaryPanels();
                renderTable();
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("重置失败，网络异常");
        }
    }

    function openSubLockRecModal() {
        document.getElementById('sub_lr_login_pwd').value = '';
        document.getElementById('sub_lr_new_lock').value = '';
        document.getElementById('subLockRecModal').classList.remove('hidden');
        setTimeout(() => document.getElementById('subLockRecContent').classList.add('modal-enter-active'), 10);
    }

    function closeSubLockRecModal() {
        document.getElementById('subLockRecContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('subLockRecModal').classList.add('hidden'), 200);
    }

    async function submitSubLockRec() {
        const lp = document.getElementById('sub_lr_login_pwd').value;
        if (!lp) return alert("必须输入您的登录密码！");
        const fd = new FormData();
        fd.append('action', 'reset_sub_lock');
        fd.append('login_pwd', lp);
        fd.append('new_lock', document.getElementById('sub_lr_new_lock').value);
        try {
            const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const j = await r.json();
            if (j.status === 'success') {
                alert('您的保险箱密码已重置成功！');
                closeSubLockRecModal();
                isFinanceUnlocked = false;
                renderSummaryPanels();
                renderTable();
            } else {
                alert(j.message);
            }
        } catch (e) {
            alert("重置失败，网络异常");
        }
    }

    async function loadSubAccounts() {
        const r = await apiFetch(INVENTORY_API_URL + '?action=list_sub_accounts');
        const j = await r.json();
        if (j.status !== 'success' || !Array.isArray(j.data)) return alert(j.message || '员工列表读取失败');
        let h = '';
        if (j.data.length === 0) {
            h = '<tr><td colspan="4" class="p-6 text-center text-slate-400 font-bold">暂无员工账号</td></tr>';
        } else {
            subAccountsData = j.data; // <--- 关键修复：把返回的员工数据存到全局，防止 HTML 解析时卡死
            j.data.forEach(u => {
                let histLabel = u.perm_history_view == 999 ? '全部' : (u.perm_history_view == 6 ? '半年' : '3个月');
                h += `<tr class="hover:bg-slate-50 transition-all">
                        <td class="p-3 font-bold text-slate-700">${escapeHTML(u.username)}</td>
                        <td class="p-3 text-center">${u.perm_finance == 1 ? '已授权' : '未授权'}</td>
                        <td class="p-3 text-center text-sm text-slate-500">${histLabel}</td>
                        <td class="p-3 text-center">
                            <button onclick="editSubAcc(${u.id})" class="ws-action">设置</button>
                            <button onclick="delSubAcc(${u.id})" class="ws-action ws-danger">删除</button>
                        </td>
                      </tr>`;
            });
        }
        const table = document.getElementById('subAccTable');
        table.innerHTML = h;
        labelSettingsRows(table);
    }

    function openSubModal() {
        document.getElementById('sub_id').value = '';
        document.getElementById('sub_user').value = '';
        document.getElementById('sub_pass').value = '';
        ['fin', 'edt', 'dl', 'imp', 'add', 'exp', 'us', 'transit', 'cn', 'sold', 'parts', 'parts_sold', 'repair', 'repair_done'].forEach(x => {
            const cb = document.getElementById('sub_perm_' + x);
            if(cb) cb.checked = true;
        });
        document.getElementById('sub_perm_del').checked = false;
        document.getElementById('sub_perm_hist').value = "999";
        document.getElementById('subModalTitle').innerText = '新增员工账号';
        document.getElementById('sub_pass').required = true;
        document.getElementById('sub_pass').placeholder = '至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位';
        document.querySelector('.employee-body').scrollTop = 0;
        document.getElementById('subModal').classList.remove('hidden');
        setTimeout(() => document.getElementById('subContent').classList.add('modal-enter-active'), 10);
    }

    function closeSubModal() {
        document.getElementById('subContent').classList.remove('modal-enter-active');
        setTimeout(() => document.getElementById('subModal').classList.add('hidden'), 200);
    }

    function editSubAcc(id) {
        const u = subAccountsData.find(x => x.id == id);
        if(!u) return;

        document.getElementById('sub_id').value = u.id;
        document.getElementById('sub_user').value = u.username;
        document.getElementById('sub_pass').value = '';
        document.getElementById('sub_perm_fin').checked = (u.perm_finance == 1);
        document.getElementById('sub_perm_edt').checked = (u.perm_edit == 1);
        document.getElementById('sub_perm_del').checked = (u.perm_delete == 1);
        if(document.getElementById('sub_perm_dl')) document.getElementById('sub_perm_dl').checked = (u.perm_download_tpl == 1);
        if(document.getElementById('sub_perm_imp')) document.getElementById('sub_perm_imp').checked = (u.perm_import == 1);
        if(document.getElementById('sub_perm_add')) document.getElementById('sub_perm_add').checked = (u.perm_add == 1);
        if(document.getElementById('sub_perm_exp')) document.getElementById('sub_perm_exp').checked = (u.perm_export == 1);
        document.getElementById('sub_perm_us').checked = (u.perm_tab_us == 1);
        document.getElementById('sub_perm_transit').checked = (u.perm_tab_transit == 1);
        document.getElementById('sub_perm_cn').checked = (u.perm_tab_cn == 1);
        document.getElementById('sub_perm_sold').checked = (u.perm_tab_sold == 1);

        if(document.getElementById('sub_perm_parts')) document.getElementById('sub_perm_parts').checked = (u.perm_tab_parts == 1);
        if(document.getElementById('sub_perm_parts_sold')) document.getElementById('sub_perm_parts_sold').checked = (u.perm_tab_parts_sold == 1);
        if(document.getElementById('sub_perm_repair')) document.getElementById('sub_perm_repair').checked = (u.perm_tab_repair == 1);
        if(document.getElementById('sub_perm_repair_done')) document.getElementById('sub_perm_repair_done').checked = (u.perm_tab_repair_done == 1);

        document.getElementById('sub_perm_hist').value = u.perm_history_view || "999";
        document.getElementById('subModalTitle').innerText = '编辑员工配置';
        document.getElementById('sub_pass').required = false;
        document.getElementById('sub_pass').placeholder = '留空不改，重设至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位';
        document.querySelector('.employee-body').scrollTop = 0;
        document.getElementById('subModal').classList.remove('hidden');
        setTimeout(() => document.getElementById('subContent').classList.add('modal-enter-active'), 10);
    }

    async function saveSubAcc(e) {
        e.preventDefault();

        const password = document.getElementById('sub_pass');
        if (password.value && Array.from(password.value).length < password.minLength) {
            password.focus();
            return alert('登录密码至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位。');
        }
        const doSave = async (lockPwd = '') => {
            const fd = new FormData();
            fd.append('action', 'save_sub_account');
            fd.append('sub_id', document.getElementById('sub_id').value);
            fd.append('sub_user', document.getElementById('sub_user').value);
            fd.append('sub_pass', document.getElementById('sub_pass').value);
            fd.append('p_hist', document.getElementById('sub_perm_hist').value);
            fd.append('lock_pwd', lockPwd); // 将输入的保险箱密码传给后端

            ['fin', 'edt', 'del', 'dl', 'imp', 'add', 'exp', 'us', 'transit', 'cn', 'sold', 'parts', 'parts_sold', 'repair', 'repair_done'].forEach(x => {
                const el = document.getElementById('sub_perm_' + x);
                if (el && el.checked) fd.append('p_' + x, '1');
            });
            try {
                const r = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
                const j = await r.json();
                if (j.status === 'success') {
                    closeSubModal();
                    loadSubAccounts();
                } else {
                    alert(j.message);
                }
            } catch (er) {
                alert("保存失败");
            }
        };

        // === 新增：检查是否勾选/保留了“查看财务”权限 ===
        const isFinChecked = document.getElementById('sub_perm_fin') && document.getElementById('sub_perm_fin').checked;
        if (isFinChecked) {
            // 如果要授权财务权限，必须强制调用系统的 verifyLock 弹窗进行密码验证
            verifyLock(() => {
                const pwd = document.getElementById('verify_lock_input').value;
                doSave(pwd);
            });
        } else {
            // 如果不涉及财务权限，则可以直接正常保存，不弹窗打扰
            doSave();
        }
    }

    async function delSubAcc(id) {
        if (!(await sysConfirm('确认删除该员工账号？该账号将无法再登录。'))) return;
        const fd = new FormData();
        fd.append('action', 'delete_sub_account');
        fd.append('sub_id', id);
        try {
            const response = await apiFetch(INVENTORY_API_URL, {method: 'POST', body: fd});
            const result = await response.json();
            if (result.status !== 'success') return alert(result.message || '删除员工失败。');
            await loadSubAccounts();
        } catch {
            alert('暂时无法确认员工列表，请刷新核对。');
        }
    }

    function downloadTemplate() {
        if (PERM_DOWNLOAD_TPL === 0) return alert('安全拦截：您没有下载模板的权限！');
        const header = ["批次", "服务编号", "配置", "数量", "状态", "单件成本", "单件运费", "收货人", "备注", "单件收款金额", "操作"];
        const sheet = XLSX.utils.aoa_to_sheet([header]);
        const notes = XLSX.utils.aoa_to_sheet([
            ["仅导入第一张表。请在「模板」页填写数据，保留表头。"],
            ["服务编号必填。带前导零的编号请按文本格式填写。新增和流转日期由系统自动记录。"],
            ["整机和维修记录每行 1 台。配件请填写实际数量及单件金额。已售记录需填写收货人和正数收款。"],
            ["修改现有记录请先导出当前页，并保留记录 ID 和版本。新增一轮维修时在「操作」列填写「新增维修」。"],
            [],
            ["填写示例（不会导入）"],
            header,
            ["第一批", "SV2026-001", "配置信息", 1, "美国仓", 20000, 500, "张三", "顺丰包邮", 0, ""]
        ]);
        sheet['!cols'] = notes['!cols'] = header.map(label => ({wch: ['服务编号', '配置', '备注'].includes(label) ? 24 : 16}));
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, sheet, "模板");
        XLSX.utils.book_append_sheet(wb, notes, "填写说明");
        XLSX.writeFile(wb, "进销存批量导入模板.xlsx");
    }

    function readInventoryImportRows(worksheet) {
        const rows = XLSX.utils.sheet_to_json(worksheet, {defval: ''});
        if (rows.length === 0) return rows;
        // Tab names and older spreadsheet names refer to the same statuses.
        for (const row of rows) {
            if (typeof row['状态'] !== 'string') continue;
            if (row['状态'].trim() === '已售出') row['状态'] = '已售';
            if (row['状态'].trim() === '维修中') row['状态'] = '售后维修';
        }

        const {s: start, e: end} = XLSX.utils.decode_range(worksheet['!ref']);
        for (let column = start.c; column <= end.c; column++) {
            const heading = worksheet[XLSX.utils.encode_cell({r: start.r, c: column})]?.v;
            if (!['服务编号', '编号'].includes(heading)) continue;
            for (const row of rows) {
                const cell = worksheet[XLSX.utils.encode_cell({r: row.__rowNum__, c: column})];
                if (cell?.t === 'n' && /^0[0-9]+$/.test(cell.w)) row[heading] = cell.w;
            }
        }
        return rows;
    }

    function handleExcelUpload(e) {
        const input = e.target;
        const file = input.files[0];
        if (!file || input.disabled) return;
        input.disabled = true;
        const resetInput = () => {
            input.value = '';
            input.disabled = false;
        };
        const rd = new FileReader();
        rd.onload = async function(ev) {
            let submitted = false;
            try {
                const workbook = XLSX.read(new Uint8Array(ev.target.result), {type: 'array'});
                const rows = readInventoryImportRows(workbook.Sheets[workbook.SheetNames[0]]);
                if (rows.length === 0) return alert('表格没有可导入的数据。');
                const missing = rows.find(row => !String(row['服务编号'] ?? '').trim() && !String(row['编号'] ?? '').trim()
                    && Object.values(row).some(value => String(value ?? '').trim() !== ''));
                if (missing) return alert(`第 ${missing.__rowNum__ + 1} 行缺少服务编号，未导入任何记录。请补全编号或删除该行。`);
                const retryKey = 'inventory-import:' + JSON.stringify([file.name, file.size, file.lastModified]);
                const requestId = sessionStorage.getItem(retryKey) ?? (Date.now() + '-' +
                    Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join(''));
                sessionStorage.setItem(retryKey, requestId);
                const url = `${INVENTORY_API_URL}?action=import&unlocked=${isFinanceUnlocked ? '1' : '0'}`;
                submitted = true;
                const response = await submitInventoryMutation(url, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-Inventory-Import-Id': requestId},
                    body: JSON.stringify(rows),
                });
                const result = await response.json();
                if (response.status >= 500 || !['success', 'error'].includes(result.status)) {
                    throw new Error('Import outcome unavailable');
                }
                alert(result.message);
                if (result.status === 'success') {
                    sessionStorage.removeItem(retryKey);
                    loadData();
                }
            } catch {
                alert(submitted ? '未能确认导入结果。请核对库存，或重试同一个文件。' : '无法读取导入文件。');
            } finally {
                resetInput();
            }
        };
        rd.onerror = () => {
            resetInput();
            alert('无法读取导入文件。');
        };
        rd.readAsArrayBuffer(file);
    }

    function exportToExcel() {
        if (PERM_EXPORT === 0) return alert('安全拦截：您没有导出数据的权限！');
        if (!inventoryListReady || searchBox.value.trim().toLowerCase() !== currentSearchTerm) {
            return alert('当前列表尚未加载完成，请等记录显示后再导出。');
        }
        if (currentData.length === 0) return alert('当前页没有可导出的记录。');
        const sm = {'US': '美国仓', 'TRANSIT': '国外途中', 'CN_WH': '国内仓', 'SOLD': '已售', 'PARTS': '零配件仓', 'PARTS_SOLD': '已售配件', 'REPAIR': '售后维修', 'REPAIR_DONE': '维修完毕'};
        let isTabLocked = (LOCK_TABS[currentTab] === 1 && !isFinanceUnlocked);
        let sF = (PERM_FINANCE === 1) && !isTabLocked;
        let isPartsView = ['PARTS', 'PARTS_SOLD'].includes(currentTab);

        const ed = currentData.map(r => {
            let qty = parseInt(r.quantity) || 1;
            let o = {
                [inventoryDateLabel(currentTab)]: r.status_date || '',
                "批次": r.batch_no || '',
                "编号": r.service_no,
                "配置": r.config_desc
            };

            if (isPartsView) {
                o["数量"] = qty;
            }
            o["状态"] = sm[r.status] || r.status;

            if (sF) o["成本"] = parseFloat(r.cost_rmb);
            o["运费"] = parseFloat(r.freight);
            o["收款金额"] = parseFloat(r.collected_amount);
            if (isPartsView) {
                if (sF) o["单件成本（参考）"] = inventoryScaledAmount(o["成本"], qty).toFixed(2);
                o["单件运费（参考）"] = inventoryScaledAmount(o["运费"], qty).toFixed(2);
                o["单件收款金额（参考）"] = inventoryScaledAmount(o["收款金额"], qty).toFixed(2);
            }
            o["收货人"] = r.receiver;
            o["备注"] = r.remarks;

            if (sF) {
                let isSoldView = ['SOLD', 'PARTS_SOLD', 'REPAIR_DONE'].includes(currentTab);
                o[isSoldView ? "总利润" : "沉没总成本"] = isSoldView ? parseFloat(r.profit) || 0 : parseFloat(r.cost_rmb) + parseFloat(r.freight);
            }
            o["记录ID"] = String(r.id);
            o["记录版本"] = String(r.row_version);
            return o;
        });

        const ws = XLSX.utils.json_to_sheet(ed);
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, "数据");
        XLSX.writeFile(wb, `数据导出_${new Date().getTime()}.xlsx`);
    }

    function inventoryDateLabel(status) {
        return {
            SOLD:'售出日期', PARTS_SOLD:'售出日期', TRANSIT:'发运日期',
            REPAIR:'送修日期', REPAIR_DONE:'完修日期'
        }[status] || '入库日期';
    }

    function updateDateTime() {
        const now = new Date();
        const days = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'];
        const month = now.getMonth() + 1;
        const date = String(now.getDate()).padStart(2, '0');
        const day = days[now.getDay()];
        const hours = String(now.getHours()).padStart(2, '0');
        const minutes = String(now.getMinutes()).padStart(2, '0');
        const elTime = document.getElementById('widget_datetime');
        if(elTime) {
            elTime.innerText = `${month}月${date}日 ${day} ${hours}:${minutes}`;
        }
    }

    setInterval(updateDateTime, 1000);
    if(document.readyState === 'complete') {
        updateDateTime();
    } else {
        window.addEventListener('DOMContentLoaded', updateDateTime);
    }

    // === ⚡ 性能版静默刷新 (极低服务器开销) ===
    function canSilentlyRefresh() {
        if(currentTab === 'NONE' || inventoryManualLoading || financialMutationInFlight) return false;

        // 🛡️ 核心防御：离开座位超过 60 秒，或屏幕已锁定，立刻停止偷偷刷新
        if (inventoryScreenLocked() || (Date.now() - tabLastActive > 60000)) return false;

        const itemModal = document.getElementById('itemModal');
        if (!itemModal) return false;

        const checkedCount = document.querySelectorAll('.row-checkbox:checked').length;
        const confirming = ['sysConfirm', 'verifyLockModal'].some(id => {
            const modal = document.getElementById(id);
            return modal && !modal.classList.contains('hidden');
        });
        if (confirming) return false;
        const isItemModalOpen = !itemModal.classList.contains('hidden');
        const isBatchModalOpen = !document.getElementById('batchEditModal').classList.contains('hidden');
        const isSetModalOpen = !document.getElementById('settingsModal').classList.contains('hidden');
        const dispatchModal = document.getElementById('dispatchModal');
        const isDispatchModalOpen = dispatchModal && !dispatchModal.classList.contains('hidden');

        return !(checkedCount > 0 || isItemModalOpen || isBatchModalOpen || isSetModalOpen || isDispatchModalOpen);
    }

    async function silentRefresh() {
        if (silentRefreshRunning || !canSilentlyRefresh()) return;
        silentRefreshRunning = true;
        const generation = inventoryLoadGeneration;
        let viewKey = inventoryViewKey();

        try {
            // ⚡ 性能核心：先用轻量级探针查询数据库有没有发生变动
            const checkRes = await apiFetch(`${INVENTORY_API_URL}?action=check_update`);
            const checkJson = await checkRes.json();
            if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || inventoryScreenLocked()) return;

            if (checkJson.status === 'success') {
                if (applyFinancialRevocation(checkJson)) viewKey = inventoryViewKey();
                if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || !canSilentlyRefresh()) return;
                // 如果是第一次运行，或者别人操作导致时间戳变了，才去拉取全量数据
                if (lastKnownUpdate === null || checkJson.last_update !== lastKnownUpdate) {
                    const params = new URLSearchParams({
                        action: 'list',
                        status: currentTab,
                        keyword: currentSearchTerm,
                        dateFilter: currentDateFilter || '',
                        page: currentPage,
                        limit: ITEMS_PER_PAGE,
                        unlocked: isFinanceUnlocked ? '1' : '0'
                    });

                    const r = await apiFetch(`${INVENTORY_API_URL}?${params.toString()}`);
                    const j = await r.json();
                    if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || inventoryScreenLocked()) return;

                    if (j.status === 'success') {
                        if (applyFinancialRevocation(j)) viewKey = inventoryViewKey();
                        if (generation !== inventoryLoadGeneration || viewKey !== inventoryViewKey() || !canSilentlyRefresh()) return;
                        currentData = j.data;
                        inventoryListReady = true;
                        totalFilteredItems = parseInt(j.total);
                        summaryData = j.summary;
                        renderSummaryPanels();
                        renderTable();
                        if (generation === inventoryLoadGeneration && viewKey === inventoryViewKey()) lastKnownUpdate = checkJson.last_update;
                    }
                }
            }
        } catch (e) {
            // Keep the previous revision so a failed request is retried on the next tick.
        } finally {
            silentRefreshRunning = false;
        }
    }

    setInterval(silentRefresh, 10000); // 这是原有的代码

    // === 🎨 注入高级 UI：Toast 弹窗、Confirm 模态框、数字框全局一键全选 ===
    document.body.insertAdjacentHTML('beforeend', `
        <div id="sysToast" class="fixed top-5 left-1/2 -translate-x-1/2 z-[9999] transition-all duration-300 opacity-0 -translate-y-full pointer-events-none flex items-center gap-2 px-5 py-3 rounded-2xl shadow-2xl font-bold text-sm tracking-wide backdrop-blur-md"></div>
        <div id="sysConfirm" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm z-[9999] hidden flex items-center justify-center p-4 opacity-0 transition-opacity duration-200">
            <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl overflow-hidden transform scale-95 transition-transform duration-200" id="sysConfirmBox">
                <div class="p-6 text-center">
                    <div class="w-14 h-14 rounded-full bg-red-100 text-red-600 flex items-center justify-center mx-auto mb-4"><svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg></div>
                    <h3 class="font-black text-lg text-slate-800 mb-2">操作确认</h3>
                    <p class="text-sm text-slate-500 font-medium leading-relaxed" id="sysConfirmMsg"></p>
                    <div id="sourceOptions" hidden></div>
                    <form id="returnFields" hidden onsubmit="return false">
                        <div id="singleReturn">
                        <label id="returnQtyLabel">退回数量<input type="number" id="returnQty" min="1" step="1" required></label>
                        <output id="returnPreview" aria-live="polite"></output>
                        <label>退货运费（¥）<input type="number" id="returnExpense" min="0" max="9999999999.99" step="0.01" placeholder="0.00"></label>
                        </div>
                        <div id="batchReturn" hidden>
                            <b>每条整笔退回 · 退货运费（¥）</b>
                            <div id="batchReturnRows"></div>
                        </div>
                    </form>
                </div>
                <div class="px-6 py-4 bg-slate-50 border-t border-slate-100 flex justify-end gap-3">
                    <button id="sysConfirmCancel" class="px-5 py-2.5 text-sm bg-white border border-slate-200 text-slate-600 font-bold rounded-xl hover:bg-slate-50 shadow-sm transition-all">取消</button>
                    <button id="sysConfirmOk" class="px-5 py-2.5 text-sm font-bold text-white bg-red-600 rounded-xl shadow-sm hover:bg-red-700 hover:shadow-md transition-all tracking-wider">确认执行</button>
                </div>
            </div>
        </div>
    `);

    // 核心 Toast 函数
    let toastTimer;
    window.sysToast = function(msg, type = 'error') {
        const t = document.getElementById('sysToast');
        if (!t) {
            const note = document.querySelector('.ws-locked p');
            if (note) note.textContent = msg;
            return;
        }
        if(type === 'success') {
            t.className = 'fixed top-5 left-1/2 -translate-x-1/2 z-[9999] transition-all duration-300 flex items-center gap-2 px-5 py-3 rounded-full shadow-lg font-bold text-sm tracking-wide bg-emerald-50 text-emerald-700 border border-emerald-200 translate-y-0 opacity-100';
            t.innerHTML = '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
        } else {
            t.className = 'fixed top-5 left-1/2 -translate-x-1/2 z-[9999] transition-all duration-300 flex items-center gap-2 px-5 py-3 rounded-full shadow-lg font-bold text-sm tracking-wide bg-red-50 text-red-600 border border-red-200 translate-y-0 opacity-100';
            t.innerHTML = '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>';
        }
        const message = document.createElement('span');
        message.textContent = String(msg);
        t.appendChild(message);
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            t.classList.add('opacity-0', '-translate-y-full', 'pointer-events-none');
            t.classList.remove('translate-y-0', 'opacity-100');
        }, 3000);
    };

    // 劫持系统的 alert，让全站所有原生警告秒变 Toast！
    window.alert = function(msg) {
        if(msg.includes('成功') || msg.includes('生效')) sysToast(msg, 'success');
        else sysToast(msg, 'error');
    };

    // 异步高颜值 Confirm 框
    function prepareSourceOptions(sources, delta) {
        const box = document.getElementById('sourceOptions');
        box.hidden = !sources;
        box.replaceChildren();
        for (const row of sources || []) {
            const label = document.createElement('label');
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'partSource';
            radio.value = row.id;
            radio.disabled = row.quantity < delta;
            const text = document.createElement('span');
            text.textContent = [`#${row.id} · ${row.status_date || '日期未记录'} · ${row.batch_no || '无批次'}`,
                `可用 ${row.quantity} 件` + (radio.disabled ? '（不足）' : ` → 扣后 ${row.quantity - delta} 件`),
                row.config_desc, row.remarks].filter(Boolean).join('\n');
            label.append(radio, text);
            box.append(label);
        }
    }

    function prepareBatchReturn(rows) {
        const list = document.getElementById('batchReturnRows');
        list.replaceChildren();
        for (const row of rows) {
            const label = document.createElement('label');
            const text = document.createElement('span');
            text.textContent = row.service_no + ' · ' + row.quantity + ' 件\n' + (row.receiver || '未填收货人') + ' · ¥ ' + fmtMoney(row.collected_amount);
            const input = document.getElementById('returnExpense').cloneNode();
            input.id = 'returnFee_' + row.id;
            input.value = '';
            input.setAttribute('aria-label', row.service_no + ' 退货运费');
            label.append(text, input);
            list.append(label);
        }
    }

    window.sysConfirm = function(msg, sale = null, fixedQty = null, {batch, sources, delta} = {}) {
        return new Promise(resolve => {
            const modal = document.getElementById('sysConfirm');
            const box = document.getElementById('sysConfirmBox');
            document.getElementById('sysConfirmMsg').innerText = msg;
            const qty = document.getElementById('returnQty');
            const expense = document.getElementById('returnExpense');
            const form = document.getElementById('returnFields');
            prepareSourceOptions(sources, delta);
            form.hidden = !sale && !batch;
            form.dataset.saleId = sale?.id || '';
            form.dataset.fixed = fixedQty === null ? '' : '1';
            document.getElementById('singleReturn').hidden = !sale;
            document.getElementById('batchReturn').hidden = !batch;
            if (batch) prepareBatchReturn(batch);
            if (sale) {
                document.getElementById('returnQtyLabel').hidden = sale.status !== 'PARTS_SOLD' || fixedQty !== null;
                qty.max = sale.quantity;
                qty.value = fixedQty ?? sale.quantity;
                expense.value = fixedQty === null ? '' : document.getElementById('form_return_expense').value;
                qty.oninput = () => {
                    const left = sale.quantity - Number(qty.value);
                    const amount = Number(sale.collected_amount) - saleReceipt(sale, left);
                    document.getElementById('returnPreview').textContent = qty.validity.valid ?
                        `退回 ${qty.value} 件 · 剩余已售 ${left} 件\n对应收款 ¥ ${fmtMoney(amount)}` : '请输入有效的退回数量';
                };
                qty.oninput();
            }
            modal.querySelector('h3').textContent = sources ? '选择扣减来源' : sale || batch ? '退回确认' : '操作确认';
            box.scrollTop = 0;
            modal.classList.remove('hidden');
            setTimeout(() => { modal.classList.add('opacity-100'); box.classList.remove('scale-95'); }, 10);

            const close = (val) => {
                modal.classList.remove('opacity-100'); box.classList.add('scale-95');
                setTimeout(() => modal.classList.add('hidden'), 200);
                btnOk.onclick = null; btnCancel.onclick = null;
                qty.oninput = null;
                if (!val && (batch || sale) && fixedQty === null) window.inventoryDrafts?.close('returnFields');
                if (!val && fixedQty !== null) {
                    const field = document.getElementById('form_return_expense');
                    field.value = '';
                    field.dispatchEvent(new Event('input', {bubbles:true}));
                }
                resolve(val);
            };
            const btnOk = document.getElementById('sysConfirmOk');
            const btnCancel = document.getElementById('sysConfirmCancel');
            btnOk.innerText = sale || batch ? '确认退回' : sources ? '确认扣减' : '确认执行';
            btnOk.disabled = false;
            if (sources) {
                btnOk.disabled = true;
                document.getElementById('sourceOptions').onchange = () => { btnOk.disabled = false; };
            }
            btnOk.onclick = () => {
                if (sources) {
                    const chosen = document.querySelector('#sourceOptions input:checked');
                    if (chosen) close(sources.find(row => String(row.id) === chosen.value));
                    return;
                }
                if (batch) {
                    const expenses = {};
                    for (const row of batch) {
                        const field = document.getElementById('returnFee_' + row.id);
                        if (!field.reportValidity()) return;
                        expenses[row.id] = field.value || '0';
                    }
                    return close({expenses});
                }
                if (!sale) return close(true);
                if (qty.reportValidity() && expense.reportValidity()) close({quantity:qty.value, expense:expense.value || '0'});
            };
            btnCancel.onclick = () => close(false);
        });
    };

    // 🔥 微交互：全局接管所有数字输入框，点击瞬间一键全选
    document.addEventListener('focusin', (e) => {
        if (e.target && e.target.type === 'number') e.target.select();
    });
</script>
<dialog id="auditDetail" aria-labelledby="auditDetailTitle">
    <h3 id="auditDetailTitle"></h3><p></p><dl></dl>
    <form method="dialog" class="text-right mt-4"><button class="ws-action">关闭</button></form>
</dialog>
<dialog id="draftConflict" aria-labelledby="draftConflictTitle">
    <h3 id="draftConflictTitle">原记录有变化，草稿已保留</h3>
    <p>有记录已更新或不在当前页。为避免覆盖新数据，请复制需要的内容，再核对最新记录。</p>
    <pre></pre>
    <form method="dialog">
        <button type="button" id="draftDiscard" class="ws-action ws-danger">丢弃草稿</button>
        <button class="ws-action ws-primary">保留并关闭</button>
    </form>
</dialog>
<script src="assets/inventory-drafts.js?v=20261215.10"></script>
</body>
</html>
