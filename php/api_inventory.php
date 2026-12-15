<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/authorization.php';
require_once __DIR__ . '/lib/inventory_consistency.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/inventory_returns.php';
require_once __DIR__ . '/lib/registration.php';

header('Content-Type: application/json');

$action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
try {
    enforce_api_action_method($action, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        require_csrf();
    }
} catch (HttpException $exception) {
    json_response(['status' => 'error', 'message' => $exception->getMessage()], $exception->statusCode());
}

try {
    $currUser = require_current_session_user($pdo);
} catch (HttpException $exception) {
    json_response(['status' => 'error', 'message' => $exception->getMessage()], $exception->statusCode());
}
$user_id = (int) $currUser['id'];

$parent_id = (int) ($currUser['parent_id'] ?? 0);
$owner_id = tenant_id($currUser);

$perm_finance = intval($currUser['perm_finance'] ?? 1);
$perm_edit = intval($currUser['perm_edit'] ?? 1);
$perm_delete = intval($currUser['perm_delete'] ?? 1);
$perm_download_tpl = intval($currUser['perm_download_tpl'] ?? 1);
$perm_import = intval($currUser['perm_import'] ?? 1);
$perm_add = intval($currUser['perm_add'] ?? 1);
$perm_export = intval($currUser['perm_export'] ?? 1);

// 提前提取主账号 (Owner) 数据，用于判断各个仓库的独立保险箱锁
$stmtOwner = $pdo->prepare("SELECT * FROM users WHERE id = ? AND parent_id = 0");
$stmtOwner->execute([$owner_id]);
$ownerData = $stmtOwner->fetch(PDO::FETCH_ASSOC);
if (!$ownerData) { json_response(['status' => 'error', 'message' => '登录状态失效'], 401); }
// Credentials are read afresh on every request; invalidate grants from old devices too.
financial_session_is_unlocked($currUser, $ownerData);
// -----------------------------------------------------------

// 修复：全局定义状态锁映射，供所有 API (特别是 import) 共享，防止变量未定义被绕过
$statusLockMap = [
    'US' => 'lock_tab_us', 'TRANSIT' => 'lock_tab_transit', 'CN_WH' => 'lock_tab_cn',
    'SOLD' => 'lock_tab_sold', 'PARTS' => 'lock_tab_parts', 'PARTS_SOLD' => 'lock_tab_parts_sold',
    'REPAIR' => 'lock_tab_repair', 'REPAIR_DONE' => 'lock_tab_repair_done'
];

// === 🚨 后端绝对防御：防止 F12 绕过前端锁屏抓取 API 数据 ===
$timeout_minutes = intval($currUser['timeout_minutes'] ?? 20);
// ⚠️ 注意：必须放行 'verify_login'，否则锁屏后员工连密码都发不进来了
// ⚠️ 注意：必须放行 'verify_login' 和 'relock'，否则锁屏请求发来会直接销毁掉整个会话！
if ($timeout_minutes > 0 && !in_array($action, ['verify_login', 'relock'])) {
    $now = time();
    if (isset($_SESSION['last_active_time']) && ($now - $_SESSION['last_active_time'] > $timeout_minutes * 60)) {
        session_unset();
        session_destroy();
        echo json_encode(['status' => 'error', 'message' => '登录状态失效']);
        exit;
    }
    // 只要有合法的请求，统一刷新服务器端的活跃时间
    $_SESSION['last_active_time'] = $now;
}
// ====================================================================

// --- 接收前端保活心跳 ---
if ($action === 'heartbeat') {
    // 上面已经统一刷新过时间了，这里直接返回成功即可
    echo json_encode(['status' => 'success']);
    exit;
}

// --- ⚡ 性能提升：轻量级更新探针，拒绝无效的重型查询 ---
// --- ⚡ 性能提升：轻量级更新探针，拒绝无效的重型查询 ---
if ($action === 'check_update') {
    echo json_encode(['status' => 'success', 'last_update' => (string) tenant_inventory_revision($pdo, $owner_id),
        'finance_unlocked' => financial_session_is_unlocked($currUser, $ownerData)]);
    exit;
}
// ---------------------------------

try {
    if ($action === 'inventory_draft') {
        require_once __DIR__ . '/lib/inventory_drafts.php';
        echo json_encode(['status'=>'success'] + inventory_draft_request($pdo, $currUser, $ownerData, $_POST));
    }
    elseif ($action === 'part_sources') {
        if (!$perm_edit) throw new HttpException('没有编辑权限。', 403);
        require_status_access('PARTS_SOLD', $currUser, $ownerData);
        require_status_access('PARTS', $currUser, $ownerData);
        $history = inventory_history_condition('PARTS_SOLD', $currUser, $ownerData, financial_session_is_unlocked($currUser, $ownerData));
        $query = $pdo->prepare("SELECT * FROM inventory_items WHERE id=? AND user_id=? AND status='PARTS_SOLD' $history");
        $query->execute([positive_int_input($_GET['id'] ?? $_POST['id'] ?? null,'记录编号'), $owner_id]);
        $sale = $query->fetch(PDO::FETCH_ASSOC);
        if (!$sale || $sale['part_origin_id']) throw new HttpException('当前销售记录无法另选来源。',409);
        require_expected_version($sale, positive_int_input($_GET['row_version'] ?? $_POST['row_version'] ?? null,'记录版本'));
        echo json_encode(['status'=>'success','data'=>matching_part_stock($pdo, $owner_id, $sale, false)]);
    }
    elseif ($action === 'list_audit_events') {
        if ($parent_id > 0) throw new HttpException('员工账号无权查看操作日志。', 403);
        $page = positive_int_input($_GET['page'] ?? 1, '页码', 100000);
        $limit = positive_int_input($_GET['limit'] ?? 20, '每页数量', 100);
        $auditData = list_tenant_audit_events($pdo, $owner_id, $page, $limit);
        $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
        $allowed = allowed_statuses($currUser, $ownerData);
        foreach ($auditData['events'] as &$event) {
            if (($event['entity_type'] ?? '') !== 'inventory') continue;
            // The same cost may appear on both sides of a transfer.
            $statuses = array_filter([$event['before_json']['status'] ?? null, $event['after_json']['status'] ?? null]);
            $canView = !array_diff($statuses, $allowed)
                && can_manage_financial_values($perm_finance, $ownerData, $statuses, $unlocked);
            foreach (['before_json', 'after_json'] as $snapshotField) {
                $snapshot = $event[$snapshotField] ?? null;
                if (!is_array($snapshot)) continue;
                unset($snapshot['sale_basis_qty'], $snapshot['sale_basis_amount']);
                $status = (string) ($snapshot['status'] ?? '');
                $event[$snapshotField] = $canView ? $snapshot : mask_financial_fields($snapshot);
                if (!in_array($status, $allowed, true)) {
                    $event['return_expense'] = null;
                    foreach (['freight', 'collected_amount'] as $key) $event[$snapshotField][$key] = '***';
                }
            }
        }
        unset($event);
        echo json_encode(['status' => 'success', 'data' => $auditData], JSON_UNESCAPED_UNICODE);
    }
    elseif ($action === 'restore_deleted_inventory') {
        if ($parent_id > 0) throw new HttpException('员工账号无权恢复删除记录。', 403);
        $eventId = positive_int_input($_POST['event_id'] ?? null, '日志编号');
        $restoredId = with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $owner_id, $eventId, $currUser, $user_id): int {
            return restore_deleted_inventory($pdo, $owner_id, $eventId, $currUser, function (array $snapshot) use ($pdo, $owner_id, $user_id): void {
                $ownerStatement = $pdo->prepare('SELECT * FROM users WHERE id = ? AND parent_id = 0 FOR UPDATE');
                $ownerStatement->execute([$owner_id]);
                $currentOwner = $ownerStatement->fetch(PDO::FETCH_ASSOC);
                if (!is_array($currentOwner)) throw new HttpException('登录状态失效', 401);
                $status = (string) ($snapshot['status'] ?? '');
                require_status_access($status, $currentOwner, $currentOwner);
                $unlocked = financial_session_is_unlocked($currentOwner, $currentOwner);
                if (!can_manage_financial_values((int) ($currentOwner['perm_finance'] ?? 1), $currentOwner, [$status], $unlocked)) {
                    throw new HttpException('当前仓库的财务保险箱尚未解锁，无法恢复。', 403);
                }
            });
        });
        echo json_encode(['status' => 'success', 'data' => ['id' => $restoredId]], JSON_UNESCAPED_UNICODE);
    }
    elseif ($action === 'get_registration_settings') {
        echo json_encode(['status' => 'success', 'data' => admin_registration_snapshot($pdo, (int) $user_id)]);
    }
    elseif ($action === 'set_registration_mode') {
        set_registration_mode($pdo, (int) $user_id, (string) ($_POST['mode'] ?? ''));
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'create_invitation') {
        $expiresDays = filter_var($_POST['expires_days'] ?? 7, FILTER_VALIDATE_INT);
        if ($expiresDays === false || $expiresDays < 1 || $expiresDays > 365) {
            throw new HttpException('邀请码有效期必须在 1 到 365 天之间。', 400);
        }
        $invite = create_invitation($pdo, (int) $user_id, new DateTimeImmutable("+{$expiresDays} days"));
        echo json_encode(['status' => 'success', 'data' => $invite]);
    }
    elseif ($action === 'revoke_invitation') {
        $inviteId = filter_var($_POST['invite_id'] ?? null, FILTER_VALIDATE_INT);
        if ($inviteId === false || $inviteId < 1) {
            throw new HttpException('邀请码编号无效。', 400);
        }
        revoke_invitation_as_admin($pdo, (int) $user_id, (int) $inviteId);
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'list') {
        $status = (string) ($_GET['status'] ?? 'US');
        require_status_access($status, $currUser, $ownerData);

        $keyword = bounded_text($_GET['keyword'] ?? '', '搜索词', 100);
        $dateFilter = bounded_text($_GET['dateFilter'] ?? '', '日期筛选', 20);
        $page = positive_int_input($_GET['page'] ?? 1, '页码', 100000);
        $limit = positive_int_input($_GET['limit'] ?? 50, '每页数量', 200);
        $offset = ($page - 1) * $limit;

        $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
        $date_condition = inventory_history_condition($status, $currUser, $ownerData, $unlocked);

        $summary = ['tc' => 0, 'tf' => 0, 'total_count' => 0, 'tp' => 0, 'years' => [], 'months' => []];
        $where = "WHERE status = ? AND user_id = ?" . $date_condition;
        $params = [$status, $owner_id];

        if ($keyword !== '') {
            $where .= " AND (service_no LIKE ? ESCAPE '!' OR receiver LIKE ? ESCAPE '!' OR batch_no LIKE ? ESCAPE '!' OR config_desc LIKE ? ESCAPE '!' OR remarks LIKE ? ESCAPE '!' OR status_date LIKE ? ESCAPE '!')";
            $kw = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            array_push($params, $kw, $kw, $kw, $kw, $kw, $kw);
        }

        // Keep all matching periods available when navigating between months.
        $periodWhere = $where;
        $periodParams = $params;
        if ($dateFilter !== '') {
            $df = str_replace(['年', '月'], ['-', ''], $dateFilter);
            $where .= " AND status_date LIKE ?";
            $params[] = "$df%";
        }

        $stmtTotalStats = $pdo->prepare("SELECT COUNT(*) as record_count, SUM(quantity) as total_count, SUM(cost_rmb) as tc, SUM(freight) as tf, SUM(collected_amount - cost_rmb - freight) as tp FROM inventory_items $where");
        $stmtTotalStats->execute($params);
        $totalStats = $stmtTotalStats->fetch(PDO::FETCH_ASSOC);

        $filteredTotal = (int)$totalStats['record_count'];
        if ($filteredTotal > 0) {
            $summary['total_count'] = (int)$totalStats['total_count'];
            $summary['tc'] = (float)$totalStats['tc'];
            $summary['tf'] = (float)$totalStats['tf'];
            $summary['tp'] = (float)$totalStats['tp'];
        }

        if ($filteredTotal > 0 || $dateFilter !== '') {
            $stmtGroup = $pdo->prepare("SELECT LEFT(status_date, 4) as y, LEFT(status_date, 7) as m, SUM(quantity) as c, SUM(collected_amount - cost_rmb - freight) as p FROM inventory_items $periodWhere GROUP BY m, y ORDER BY m DESC");
            $stmtGroup->execute($periodParams);

            while ($row = $stmtGroup->fetch(PDO::FETCH_ASSOC)) {
                $yKey = $row['y'] ? $row['y'] . '年' : '历史未知年';
                $mKey = $row['m'] ? str_replace('-', '年', $row['m']) . '月' : '历史未知月';

                if (!isset($summary['years'][$yKey])) $summary['years'][$yKey] = ['count' => 0, 'profit' => 0];
                if (!isset($summary['months'][$mKey])) $summary['months'][$mKey] = ['count' => 0, 'profit' => 0];

                $summary['years'][$yKey]['count'] += (int)$row['c'];
                $summary['years'][$yKey]['profit'] += (float)$row['p'];
                $summary['months'][$mKey]['count'] += (int)$row['c'];
                $summary['months'][$mKey]['profit'] += (float)$row['p'];
            }
        }

        if (in_array($status, ['SOLD','PARTS_SOLD'], true)) {
            apply_sale_adjustments($pdo, $summary, $periodWhere, $periodParams, $dateFilter);
        }

        $orderBy = ($status === 'SOLD' || $status === 'REPAIR' || $status === 'REPAIR_DONE' || $status === 'PARTS_SOLD') ? "ORDER BY status_date DESC, status_timestamp DESC, id DESC" : "ORDER BY status_date ASC, status_timestamp ASC, id ASC";
        $stmt = $pdo->prepare("SELECT *, (collected_amount - cost_rmb - freight) as profit FROM inventory_items $where $orderBy LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // --- 【核心修复】：执行 API 后端强制脱敏，切断 F12 抓包泄露 ---
        $statusLockMap = [
            'US' => 'lock_tab_us', 'TRANSIT' => 'lock_tab_transit', 'CN_WH' => 'lock_tab_cn',
            'SOLD' => 'lock_tab_sold', 'PARTS' => 'lock_tab_parts', 'PARTS_SOLD' => 'lock_tab_parts_sold',
            'REPAIR' => 'lock_tab_repair', 'REPAIR_DONE' => 'lock_tab_repair_done'
        ];
        $lock_col = $statusLockMap[$status] ?? '';
        $is_tab_locked = $lock_col ? (($ownerData[$lock_col] ?? 0) == 1) : false;

        $can_view_finance = ($perm_finance == 1) && !($is_tab_locked && !$unlocked);

        if (!$can_view_finance) {
            foreach ($data as &$row) {
                $row = mask_financial_fields($row);
            }
            unset($row);

            $summary['tc'] = '***';
            $summary['tp'] = '***';
            if (isset($summary['years'])) {
                foreach ($summary['years'] as &$y) { $y['profit'] = '***'; }
            }
            if (isset($summary['months'])) {
                foreach ($summary['months'] as &$m) { $m['profit'] = '***'; }
            }
        }
        // ----------------------------------------------------

        echo json_encode(['status' => 'success', 'data' => $data, 'total' => $filteredTotal, 'summary' => $summary,
            'finance_unlocked' => financial_session_is_unlocked($currUser, $ownerData)]);
    }
    elseif ($action === 'batch_update_status') {
        if ($perm_edit == 0) throw new HttpException("权限不足");
        $ids = parse_ids((string) ($_POST['ids'] ?? ''));
        $versions = parse_version_map($_POST['versions'] ?? null, $ids);
        $new_status = (string) ($_POST['status'] ?? '');
        require_status_access($new_status, $currUser, $ownerData);
        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $ids, $versions, $new_status, $currUser, $ownerData, $owner_id): void {
        $expenses = $_POST['return_expenses'] ?? [];
        if (!is_array($expenses)) $expenses = is_string($expenses) ? json_decode($expenses, true) : null;
        if (!is_array($expenses) || array_diff(array_keys($expenses), $ids)) {
            throw new HttpException('退货运费与所选记录不匹配。',400);
        }
        $batchItems = load_tenant_items($pdo, $ids, $owner_id, true);
        foreach ($batchItems as $batchItem) {
            require_status_access((string) $batchItem['status'], $currUser, $ownerData);
            require_expected_version($batchItem, $versions[(int) $batchItem['id']]);
            $key = (int)$batchItem['id'];
            if (array_key_exists($key, $expenses)) {
                if (!in_array($batchItem['status'], ['SOLD','PARTS_SOLD'], true)) throw new HttpException('仅退回操作可填费用。',400);
                $fee = return_expense($expenses[$key]);
                if ($fee > 0) {
                    $cost = bounded_money($batchItem['cost_rmb'] + $fee, '回仓成本');
                    $updateCost ??= $pdo->prepare('UPDATE inventory_items SET cost_rmb=? WHERE id=? AND user_id=?');
                    $updateCost->execute([$cost, $key, $owner_id]);
                }
            }
            require_inventory_workflow_transition($batchItem['status'], $new_status, allowPartsReturn: true);
            if ($batchItem['status'] === $new_status) throw new HttpException('记录已在目标仓库。', 409);
            inventory_quantity($batchItem['quantity'], $new_status);
            require_sold_record_details($new_status, (string) $batchItem['receiver'], (float) $batchItem['collected_amount']);
        }
        require_unique_main_flow_transition($pdo, $owner_id, $ids, $new_status);
        if ($ids !== []) {
            $inQuery = implode(',', array_fill(0, count($ids), '?'));

            $params = array_merge([$new_status], $ids, [$owner_id]);
            $stmt = $pdo->prepare("UPDATE inventory_items SET status = ?, status_date = CURRENT_DATE(), status_timestamp = CURRENT_TIMESTAMP(), row_version = row_version + 1 WHERE id IN ($inQuery) AND user_id = ?");
            $stmt->execute($params);
            $updatedItems = load_tenant_items($pdo, $ids, $owner_id, true);
            $beforeById = [];
            foreach ($batchItems as $beforeItem) $beforeById[(int) $beforeItem['id']] = $beforeItem;
            foreach ($updatedItems as $afterItem) {
                record_inventory_change($pdo, $owner_id, $currUser, 'inventory.status', $beforeById[(int)$afterItem['id']], $afterItem);
            }
        }
        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'batch_edit') {
        if ($perm_edit == 0) throw new HttpException("权限不足");

        // 🚀 核心修复：安全拦截，防止越权抓包批量修改财务数据（增加保险箱锁校验）
        $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
        $ids = parse_ids((string) ($_POST['ids'] ?? ''));
        $versions = parse_version_map($_POST['versions'] ?? null, $ids);
        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $ids, $versions, $owner_id, $currUser, $ownerData, $perm_finance, $unlocked): void {
        $batchItems = load_tenant_items($pdo, $ids, $owner_id, true);
        foreach ($batchItems as $batchItem) {
            require_status_access((string) $batchItem['status'], $currUser, $ownerData);
            require_expected_version($batchItem, $versions[(int) $batchItem['id']]);
        }
        $maxBatchQuantity = max(array_map(static fn (array $item): int => (int) $item['quantity'], $batchItems));

        if (isset($_POST['update_cost'])) {
            if ($perm_finance == 0) throw new HttpException("安全拦截：您没有修改财务数据的权限！");

            // 校验当前这批设备所在的仓库是否被锁
            if (!empty($ids)) {
                $inQueryCheck = implode(',', array_fill(0, count($ids), '?'));
                // 修复：去除 LIMIT 1 抽样漏洞，检索该批次跨越的所有独立状态
                $stmtStatus = $pdo->prepare("SELECT DISTINCT status FROM inventory_items WHERE id IN ($inQueryCheck) AND user_id = ?");
                $stmtStatus->execute(array_merge($ids, [$owner_id]));
                $batch_statuses = $stmtStatus->fetchAll(PDO::FETCH_COLUMN);

                if (!can_manage_financial_values($perm_finance, $ownerData, $batch_statuses, $unlocked)) {
                    throw new HttpException("安全拦截：选定批次包含已锁定财务的仓库，请先输入保险箱密码解锁后再批量修改！");
                }
            }
        }
        if (empty($ids)) throw new HttpException("未选择");
        $updates = []; $params = [];

        if (isset($_POST['update_batch_no'])) { $updates[] = "batch_no = ?"; $params[] = bounded_text($_POST['batch_no'] ?? '', '批次', 100); }
        if (isset($_POST['update_config'])) { $updates[] = "config_desc = ?"; $params[] = bounded_text($_POST['config_desc'] ?? '', '配置', 255); }
        // 核心修改：利用 SQL 语句在底层自动将输入的单价乘以设备本身的 quantity 数量
        if (isset($_POST['update_cost'])) {
            $updates[] = "cost_rmb = quantity * ?";
            $unitCost = bounded_money($_POST['unit_cost'] ?? null, '单件成本', true);
            bounded_money($unitCost * $maxBatchQuantity, '总成本');
            $params[] = $unitCost;
        }
        if (isset($_POST['update_freight'])) {
            $updates[] = "freight = quantity * ?";
            $unitFreight = bounded_money($_POST['unit_freight'] ?? null, '单件运费', true);
            bounded_money($unitFreight * $maxBatchQuantity, '总运费');
            $params[] = $unitFreight;
        }
        if (isset($_POST['update_receiver'])) { $updates[] = "receiver = ?"; $params[] = bounded_text($_POST['receiver'] ?? '', '收货人', 100); }
        if (isset($_POST['update_remarks'])) { $updates[] = "remarks = ?"; $params[] = bounded_text($_POST['remarks'] ?? '', '备注', 255); }
        if (isset($_POST['update_collected_amount'])) {
            $updates[] = "collected_amount = quantity * ?, sale_basis_qty=NULL, sale_basis_amount=NULL";
            $unitCollected = bounded_money($_POST['unit_collected'] ?? null, '单件收款金额', true);
            bounded_money($unitCollected * $maxBatchQuantity, '总收款金额');
            $params[] = $unitCollected;
        }

        if ($updates === []) throw new HttpException('未选择任何需要修改的字段。', 400);

        if ($updates !== []) {
            $setClause = implode(', ', $updates);
            $inQuery = implode(',', array_fill(0, count($ids), '?'));
            $sql = "UPDATE inventory_items SET $setClause, row_version = row_version + 1 WHERE id IN ($inQuery) AND user_id = ?";
            $finalParams = array_merge($params, $ids, [$owner_id]);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($finalParams);

            if (isset($_POST['update_receiver']) || isset($_POST['update_collected_amount'])) {
                $validateSold = $pdo->prepare("SELECT status, receiver, collected_amount FROM inventory_items WHERE id IN ($inQuery) AND user_id = ? AND status IN ('SOLD', 'PARTS_SOLD')");
                $validateSold->execute(array_merge($ids, [$owner_id]));
                foreach ($validateSold->fetchAll(PDO::FETCH_ASSOC) as $soldItem) {
                    require_sold_record_details(
                        (string) $soldItem['status'],
                        (string) $soldItem['receiver'],
                        (float) $soldItem['collected_amount']
                    );
                }
            }
            $updatedItems = load_tenant_items($pdo, $ids, $owner_id, true);
            $beforeById = [];
            foreach ($batchItems as $beforeItem) $beforeById[(int) $beforeItem['id']] = $beforeItem;
            foreach ($updatedItems as $afterItem) {
                record_audit_event($pdo, $owner_id, $currUser, 'inventory.update', 'inventory', (int) $afterItem['id'], $beforeById[(int) $afterItem['id']], $afterItem);
            }
        }
        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'batch_delete') {
        if ($perm_delete == 0) throw new HttpException("无权删除");
        $ids = parse_ids((string) ($_POST['ids'] ?? ''));
        $versions = parse_version_map($_POST['versions'] ?? null, $ids);
        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $ids, $versions, $owner_id, $currUser, $ownerData, $statusLockMap, $user_id): void {
        $batchItems = load_tenant_items($pdo, $ids, $owner_id, true);
        foreach ($batchItems as $batchItem) {
            require_status_access((string) $batchItem['status'], $currUser, $ownerData);
            require_expected_version($batchItem, $versions[(int) $batchItem['id']]);
        }
        if (!empty($ids)) {
            $inQuery = implode(',', array_fill(0, count($ids), '?'));

            // --- 核心修复：批量删除锁校验 ---
            $stmtStatus = $pdo->prepare("SELECT DISTINCT status FROM inventory_items WHERE id IN ($inQuery) AND user_id = ?");
            $stmtStatus->execute(array_merge($ids, [$owner_id]));
            $batch_statuses = $stmtStatus->fetchAll(PDO::FETCH_COLUMN);
            $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;

            foreach ($batch_statuses as $batch_status) {
                $lock_col = $statusLockMap[$batch_status] ?? '';
                if ($lock_col && ($ownerData[$lock_col] ?? 0) == 1 && !$unlocked) {
                    throw new HttpException("安全拦截：选定批次包含已锁定财务的仓库，请先解锁后再删除！");
                }
            }
            // ------------------------------------------------

            $params = array_merge($ids, [$owner_id]);
            foreach ($batchItems as $beforeItem) {
                record_audit_event($pdo, $owner_id, $currUser, 'inventory.delete', 'inventory', (int) $beforeItem['id'], $beforeItem, null);
            }
            $stmt = $pdo->prepare("DELETE FROM inventory_items WHERE id IN ($inQuery) AND user_id = ?");
            $stmt->execute($params);
        }
        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'dispatch_part') {
        if ($perm_edit == 0) throw new HttpException("无权操作");
        require_status_access('PARTS', $currUser, $ownerData);
        require_status_access('PARTS_SOLD', $currUser, $ownerData);
        $id = positive_int_input($_POST['id'] ?? null, '记录编号');
        $expectedVersion = positive_int_input($_POST['row_version'] ?? null, '记录版本');
        $dispatch_qty = positive_int_input($_POST['dispatch_qty'] ?? null, '出库数量', 100000);
        $receiver = bounded_text($_POST['receiver'] ?? '', '收货人', 100, true);
        $unit_collected = bounded_money($_POST['unit_collected'] ?? 0, '单件收款金额');

        // Staff enter receipts only. The server allocates the stored cost and freight.
        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $id, $expectedVersion, $owner_id, $dispatch_qty, $receiver, $unit_collected, $currUser): void {
            $item = require_tenant_item($pdo, $id, $owner_id, true);
            require_expected_version($item, $expectedVersion);
            if ($item['status'] !== 'PARTS') throw new HttpException("找不到该配件或配件已被转移");
            if ($dispatch_qty <= 0 || $dispatch_qty > $item['quantity']) throw new HttpException("出库数量输入不合法 (必须大于0且不能超过实际库存)");

            $total_collected = bounded_money($unit_collected * $dispatch_qty, '总收款金额');
            require_sold_record_details('PARTS_SOLD', $receiver, $total_collected);
            $costSplit = split_inventory_money($item['cost_rmb'], (int) $item['quantity'], $dispatch_qty);
            $freightSplit = split_inventory_money($item['freight'], (int) $item['quantity'], $dispatch_qty);
            $dispatch_cost = $costSplit['dispatched'];
            $dispatch_freight = $freightSplit['dispatched'];

            if ($dispatch_qty == $item['quantity']) {
                $stmtUpdate = $pdo->prepare("UPDATE inventory_items SET status='PARTS_SOLD', sale_basis_qty=NULL, sale_basis_amount=NULL, part_origin_id=COALESCE(part_origin_id,id), receiver=?, collected_amount=?, status_date=CURRENT_DATE(), status_timestamp=CURRENT_TIMESTAMP(), row_version=row_version+1 WHERE id=? AND user_id=?");
                $stmtUpdate->execute([$receiver, $total_collected, $id, $owner_id]);
                $afterItem = require_tenant_item($pdo, $id, $owner_id, true);
                record_audit_event($pdo, $owner_id, $currUser, 'inventory.dispatch', 'inventory', $id, $item, $afterItem);
            } else {
                $new_qty = $item['quantity'] - $dispatch_qty;
                $new_cost = $costSplit['remaining'];
                $new_freight = $freightSplit['remaining'];

                // --- 修复：同步按比例扣减留在仓库里的母体收款金额，防止被两头重复计算利润 ---
                $new_collected = split_inventory_money($item['collected_amount'], (int) $item['quantity'], $dispatch_qty)['remaining'];

                $stmt1 = $pdo->prepare("UPDATE inventory_items SET quantity=?, cost_rmb=?, freight=?, collected_amount=?, row_version=row_version+1 WHERE id=? AND user_id=?");
                $stmt1->execute([$new_qty, $new_cost, $new_freight, $new_collected, $id, $owner_id]);

                $stmt2 = $pdo->prepare("INSERT INTO inventory_items (user_id, service_no, batch_no, quantity, status, status_date, status_timestamp, config_desc, cost_rmb, freight, receiver, remarks, collected_amount, part_origin_id) VALUES (?, ?, ?, ?, 'PARTS_SOLD', CURRENT_DATE(), CURRENT_TIMESTAMP(), ?, ?, ?, ?, ?, ?, ?)");
                $stmt2->execute([$owner_id, $item['service_no'], $item['batch_no'], $dispatch_qty, $item['config_desc'], $dispatch_cost, $dispatch_freight, $receiver, $item['remarks'], $total_collected, $item['part_origin_id'] ?? $id]);
                $createdId = (int) $pdo->lastInsertId();
                $remainingItem = require_tenant_item($pdo, $id, $owner_id, true);
                $createdItem = require_tenant_item($pdo, $createdId, $owner_id, true);
                record_audit_event($pdo, $owner_id, $currUser, 'inventory.dispatch', 'inventory', $id, $item, $remainingItem);
                record_audit_event($pdo, $owner_id, $currUser, 'inventory.create', 'inventory', $createdId, null, $createdItem);
            }
        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'save') {
        $id = (string) ($_POST['id'] ?? '');
        if ($id !== '') {
            $id = (string) positive_int_input($id, '记录编号');
            if ($perm_edit == 0) throw new HttpException("安全拦截：您没有编辑/流转设备的权限！");
        } else {
            if ($perm_add == 0) throw new HttpException("安全拦截：您没有新增设备的权限！");
        }
        $input = validate_inventory_input($_POST);
        $new_status = $input['status'];
        $collected = $input['collected_amount'];
        $qty = $input['quantity'];
        $service_no = $input['service_no'];
        require_status_access($new_status, $currUser, $ownerData);
        $expectedVersion = $id !== ''
            ? positive_int_input($_POST['row_version'] ?? null, '记录版本')
            : null;
        // Older open tabs submit zero for values that used to be hidden.
        $legacyMasked = ($_POST['preserve_finance'] ?? '') === '1';
        foreach (['cost_rmb', 'freight', 'collected_amount'] as $field) {
            if ($legacyMasked || !array_key_exists($field, $_POST)) unset($input[$field]);
        }
        $preserveCost = $legacyMasked || ($_POST['preserve_cost'] ?? '') === '1';

        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $owner_id, $id, $expectedVersion, $new_status, $service_no, $currUser, $ownerData, $user_id, $perm_finance, $input, $qty, $preserveCost): void {
            $item = $id !== '' ? require_tenant_item($pdo, (int) $id, $owner_id, true) : null;
            if ($item !== null) {
                require_status_access($item['status'], $currUser, $ownerData);
                require_expected_version($item, (int) $expectedVersion);
                require_inventory_workflow_transition($item['status'], $new_status);
            }
            if (inventory_workflow($new_status) === 'computer') {
                if ($item !== null) {
                    $stmtCheck = $pdo->prepare("SELECT id FROM inventory_items WHERE service_no = ? AND id != ? AND user_id = ? AND status NOT IN ('REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD')");
                    $stmtCheck->execute([$service_no, $id, $owner_id]);
                } else {
                    $stmtCheck = $pdo->prepare("SELECT id FROM inventory_items WHERE service_no = ? AND user_id = ? AND status NOT IN ('REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD')");
                    $stmtCheck->execute([$service_no, $owner_id]);
                }
                if ($stmtCheck->fetch()) {
                    throw new HttpException("操作失败：服务编号【{$service_no}】在您的主流程电脑仓库中已存在！只有售后维修或零配件仓允许重复录入。");
                }
            }

            if ($item !== null) {
                // 重新校验财务权限
                $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
                require_transfer_cost_authorization($ownerData, $perm_finance, $item, $new_status,
                    $preserveCost ? null : ($input['cost_rmb'] ?? null), $unlocked);
                $can_edit_finance = can_manage_financial_values(
                    $perm_finance,
                    $ownerData,
                    [(string) $item['status'], $new_status],
                    $unlocked
                );
                $financial = financial_values_for_write($input, $item, $can_edit_finance && !$preserveCost);
                $origin = $item['part_origin_id'];
                if ($item['status'] === 'PARTS_SOLD' && $qty !== (int)$item['quantity']) {
                    require_status_access('PARTS', $currUser, $ownerData);
                    $choice = isset($_POST['source_id']) ? ['id'=>$_POST['source_id'],'version'=>$_POST['source_version'] ?? null] : null;
                    $expense = $qty < (int)$item['quantity'] ? return_expense($_POST['return_expense'] ?? 0) : 0;
                    $financial = resize_sold_part($pdo, $owner_id, $currUser, $item, $qty, $choice, $expense);
                    $origin = $financial['part_origin_id'];
                }
                [$basisQty,$basisAmount] = sale_basis_for_write($item, $financial);
                $cost_rmb = $financial['cost_rmb'];
                $freight = $financial['freight'];
                $collected = $financial['collected_amount'];
                require_sold_record_details($new_status, $input['receiver'], (float)$collected);

                if ($item['status'] !== $new_status) {
                    $stmt = $pdo->prepare("UPDATE inventory_items SET service_no=?, batch_no=?, quantity=?, status=?, part_origin_id=?, sale_basis_qty=?, sale_basis_amount=?, status_date=CURRENT_DATE(), status_timestamp=CURRENT_TIMESTAMP(), config_desc=?, cost_rmb=?, freight=?, receiver=?, remarks=?, collected_amount=?, row_version=row_version+1 WHERE id=? AND user_id=?");
                } else {
                    $stmt = $pdo->prepare("UPDATE inventory_items SET service_no=?, batch_no=?, quantity=?, status=?, part_origin_id=?, sale_basis_qty=?, sale_basis_amount=?, config_desc=?, cost_rmb=?, freight=?, receiver=?, remarks=?, collected_amount=?, row_version=row_version+1 WHERE id=? AND user_id=?");
                }
                $stmt->execute([$service_no, $input['batch_no'], $qty, $new_status, $origin, $basisQty, $basisAmount, $input['config_desc'], $cost_rmb, $freight, $input['receiver'], $input['remarks'], $collected, $id, $owner_id]);
                $afterItem = require_tenant_item($pdo, (int) $id, $owner_id, true);
                record_inventory_change($pdo, $owner_id, $currUser, 'inventory.update', $item, $afterItem);
            } else {
                $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
                $can_edit_finance = can_manage_financial_values($perm_finance, $ownerData, [$new_status], $unlocked);
                $financial = financial_values_for_write($input, null, $can_edit_finance);
                $cost_rmb = $financial['cost_rmb'];
                $freight = $financial['freight'];
                $collected = $financial['collected_amount'];
                require_sold_record_details($new_status, $input['receiver'], (float)$collected);

                $stmt = $pdo->prepare("INSERT INTO inventory_items (user_id, service_no, batch_no, quantity, status, status_date, status_timestamp, config_desc, cost_rmb, freight, receiver, remarks, collected_amount) VALUES (?, ?, ?, ?, ?, CURRENT_DATE(), CURRENT_TIMESTAMP(), ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$owner_id, $service_no, $input['batch_no'], $qty, $new_status, $input['config_desc'], $cost_rmb, $freight, $input['receiver'], $input['remarks'], $collected]);
                $createdId = (int) $pdo->lastInsertId();
                $createdItem = require_tenant_item($pdo, $createdId, $owner_id, true);
                record_audit_event($pdo, $owner_id, $currUser, 'inventory.create', 'inventory', $createdId, null, $createdItem);
            }

        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'update_status') {
        if ($perm_edit == 0) throw new HttpException("无权操作");
        $new_status = (string) ($_POST['status'] ?? '');
        $id = positive_int_input($_POST['id'] ?? null, '记录编号');
        $expectedVersion = positive_int_input($_POST['row_version'] ?? null, '记录版本');
        require_status_access($new_status, $currUser, $ownerData);
        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $id, $expectedVersion, $owner_id, $new_status, $currUser, $ownerData): void {
            $item = require_tenant_item($pdo, $id, $owner_id, true);
            require_expected_version($item, $expectedVersion);
            require_status_access((string) $item['status'], $currUser, $ownerData);
            require_inventory_workflow_transition($item['status'], $new_status, allowPartsReturn: true);
            inventory_quantity($item['quantity'], $new_status);

            require_sold_record_details($new_status, (string) $item['receiver'], (float) $item['collected_amount']);
            require_unique_main_flow_transition($pdo, $owner_id, [$id], $new_status);

            $returning = in_array($item['status'], ['SOLD','PARTS_SOLD'], true) && $item['status'] !== $new_status;
            $expense = $returning ? return_expense($_POST['return_expense'] ?? 0) : 0;
            if (isset($_POST['return_qty'])) {
                $returnQty = positive_int_input($_POST['return_qty'], '退回数量', (int)$item['quantity']);
                if (!$returning || $item['status'] !== 'PARTS_SOLD') throw new HttpException('仅已售配件支持指定退回数量。',400);
                $remaining = (int)$item['quantity'] - $returnQty;
                if ($remaining > 0) {
                    $values = resize_sold_part($pdo, $owner_id, $currUser, $item, $remaining, expense: $expense);
                    require_sold_record_details('PARTS_SOLD', (string)$item['receiver'], (float)$values['collected_amount']);
                    $pdo->prepare("UPDATE inventory_items SET quantity=?,cost_rmb=?,freight=?,collected_amount=?,part_origin_id=?,sale_basis_qty=?,sale_basis_amount=?,row_version=row_version+1 WHERE id=? AND user_id=?")
                        ->execute([$remaining,$values['cost_rmb'],$values['freight'],$values['collected_amount'],$values['part_origin_id'],$values['sale_basis_qty'],$values['sale_basis_amount'],$id,$owner_id]);
                    $afterItem = require_tenant_item($pdo, $id, $owner_id, true);
                    record_inventory_change($pdo, $owner_id, $currUser, 'inventory.return', $item, $afterItem);
                    return;
                }
            }
            if ($item['status'] === $new_status) throw new HttpException('记录已在目标仓库。', 409);
            $cost = bounded_money($item['cost_rmb'] + $expense, '回仓成本');
            $stmt = $pdo->prepare("UPDATE inventory_items SET status = ?, cost_rmb = ?, status_date = CURRENT_DATE(), status_timestamp = CURRENT_TIMESTAMP(), row_version=row_version+1 WHERE id = ? AND user_id = ?");
            $stmt->execute([$new_status, $cost, $id, $owner_id]);
            $afterItem = require_tenant_item($pdo, $id, $owner_id, true);
            record_inventory_change($pdo, $owner_id, $currUser, 'inventory.status', $item, $afterItem);
        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'delete') {
        if ($perm_delete == 0) throw new HttpException("无权操作");
        $id = positive_int_input($_POST['id'] ?? null, '记录编号');
        $expectedVersion = positive_int_input($_POST['row_version'] ?? null, '记录版本');
        with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $id, $expectedVersion, $owner_id, $currUser, $ownerData, $statusLockMap, $user_id): void {
        $item = require_tenant_item($pdo, $id, $owner_id, true);
        require_expected_version($item, $expectedVersion);
        require_status_access((string) $item['status'], $currUser, $ownerData);

        // --- 核心修复：删除时校验仓库的保险箱锁 ---
        $stmtOld = $pdo->prepare("SELECT status FROM inventory_items WHERE id = ? AND user_id = ?");
        $stmtOld->execute([$id, $owner_id]);
        $old_status = $stmtOld->fetchColumn();
        if ($old_status) {
            $source_lock = $statusLockMap[$old_status] ?? '';
            $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
            if ($source_lock && ($ownerData[$source_lock] ?? 0) == 1 && !$unlocked) {
                throw new HttpException("安全拦截：该设备所在仓库的财务已锁定，请先解锁后再删除！");
            }
        }
        // ------------------------------------------------

        record_audit_event($pdo, $owner_id, $currUser, 'inventory.delete', 'inventory', $id, $item, null);
        $stmt = $pdo->prepare("DELETE FROM inventory_items WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $owner_id]);
        });
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'import') {
        if ($perm_import == 0) throw new HttpException("安全拦截：您没有批量导入数据的权限！");
        $json = file_get_contents('php://input', false, null, 0, 5 * 1024 * 1024 + 1);
        if (!is_string($json) || strlen($json) > 5 * 1024 * 1024) throw new HttpException("导入文件不能超过 5MB。");
        $rows = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || $rows === []) throw new HttpException("无数据");
        if (count($rows) > 500) throw new HttpException("单次最多导入 500 条记录。");

        $requestId = $_SERVER['HTTP_X_INVENTORY_IMPORT_ID'] ?? '';
        if ($requestId !== '') {
            if (preg_match('/^([0-9]{13})-[0-9a-f]{32}$/D', $requestId, $matches) !== 1) {
                throw new HttpException('导入请求编号无效。', 400);
            }
            $submittedAt = intdiv((int) $matches[1], 1000);
            if ($submittedAt > time() + 300) {
                throw new HttpException('设备时间与服务器不一致。请校准时间、核对库存，再另存为新文件导入。', 400);
            }
            if ($submittedAt <= time() - 86400) {
                throw new HttpException('导入重试已超过 24 小时。请先核对库存，需要继续时请另存为新文件后导入。', 409);
            }
        }
        $retryPrefix = "inventory-import:{$user_id}:";
        $requestHash = hash('sha256', $json);
        [$success, $unchanged] = with_tenant_inventory_mutation($pdo, $owner_id, function () use ($pdo, $rows, $owner_id, $currUser, $ownerData, $user_id, $perm_finance, $perm_edit, $requestId, $requestHash, $retryPrefix): array {
            if ($requestId !== '') {
                $cached = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
                $cached->execute([$retryPrefix . $requestId]);
                $receipt = $cached->fetchColumn();
                if ($receipt !== false) {
                    [$previousHash, $written, $unchanged] = json_decode($receipt, true, 32, JSON_THROW_ON_ERROR);
                    if ($previousHash !== $requestHash) {
                        throw new HttpException('重试的文件内容已变化，请先核对库存，需要继续时请另存为新文件后导入。', 409);
                    }
                    return [$written, $unchanged];
                }
            }
            $statusMap = ['美国'=>'US', '美国仓'=>'US', '国外途中'=>'TRANSIT', '国内仓'=>'CN_WH', '已售'=>'SOLD', '售后维修'=>'REPAIR', '维修完毕'=>'REPAIR_DONE', '零配件仓'=>'PARTS', '已售配件'=>'PARTS_SOLD'];
            $success = 0;
            $unchanged = 0;

            $position = 0;
            foreach ($rows as $row) {
                $position++;
                if (!is_array($row)) throw new HttpException("导入数据格式无效。");
                $recordId = $row['记录ID'] ?? '';
                $recordVersion = $row['记录版本'] ?? '';
                $hasReference = $recordId !== '' || $recordVersion !== '';
                $operation = $row['操作'] ?? '';
                $service_no = bounded_text($row['服务编号'] ?? '', '服务编号', 100);
                if ($service_no === '') $service_no = bounded_text($row['编号'] ?? '', '服务编号', 100);
                if ($service_no === '') {
                    foreach ($row as $value) {
                        if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                            throw new HttpException("第 {$position} 条数据缺少服务编号，未导入任何记录。", 400);
                        }
                    }
                    continue;
                }
                $statusName = $row['状态'] ?? '';
                if (!is_string($statusName)) throw new HttpException("导入失败：编号【{$service_no}】的仓库状态无效。", 400);
                $statusName = trim($statusName);
                $status = $statusMap[$statusName] ?? null;
                if ($statusName !== '' && $status === null) {
                    throw new HttpException("导入失败：编号【{$service_no}】的仓库状态无法识别。", 400);
                }
                if ($status !== null) {
                    require_status_access($status, $currUser, $ownerData);
                }

                $existsData = null;
                if ($operation !== '') {
                    if ($operation !== '新增维修' || $hasReference || !in_array($status, INVENTORY_REPAIR_STATUSES, true)) {
                        throw new HttpException('“新增维修”仅适用于未填写记录 ID 和版本的售后记录。', 400);
                    }
                } elseif ($hasReference) {
                    $id = positive_int_input($recordId, '记录 ID');
                    $version = positive_int_input($recordVersion, '记录版本');
                    $existsData = require_tenant_item($pdo, $id, $owner_id, true);
                    require_status_access((string) $existsData['status'], $currUser, $ownerData);
                    require_expected_version($existsData, $version);
                    if ($service_no !== $existsData['service_no']) {
                        throw new HttpException("编号【{$service_no}】与导出时的记录不符，请重新导出后重试。", 409);
                    }
                } else {
                    $params = [$service_no, $owner_id];
                    $condition = match ($status) {
                        null => '',
                        'REPAIR', 'REPAIR_DONE' => " AND status IN ('REPAIR', 'REPAIR_DONE')",
                        'PARTS', 'PARTS_SOLD' => ' AND status = ?',
                        default => " AND status NOT IN ('REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD')",
                    };
                    if (in_array($status, INVENTORY_PART_STATUSES, true)) $params[] = $status;
                    $stmtCheck = $pdo->prepare("SELECT * FROM inventory_items WHERE service_no = ? AND user_id = ?$condition LIMIT 2");
                    $stmtCheck->execute($params);
                    $candidates = $stmtCheck->fetchAll(PDO::FETCH_ASSOC);
                    if (count($candidates) > 1) {
                        throw new HttpException("导入失败：编号【{$service_no}】匹配多条记录，请导出最新版后编辑对应记录。", 409);
                    }
                    $existsData = $candidates[0] ?? null;
                }
                $status ??= $existsData['status'] ?? 'US';
                $source = $existsData['status'] ?? $status;
                require_status_access($status, $currUser, $ownerData);
                require_status_access($source, $currUser, $ownerData);
                require_inventory_workflow_transition($source, $status);

                $quantityRaw = $row['数量'] ?? '';
                if (is_string($quantityRaw)) $quantityRaw = trim($quantityRaw);
                if ($quantityRaw === '') $quantityRaw = $existsData['quantity'] ?? 1;
                $qty = inventory_quantity($quantityRaw, $status);
                $resizeSale = $existsData && $source === 'PARTS_SOLD' && $qty !== (int)$existsData['quantity'];
                $batch_no = bounded_text(array_key_exists('批次', $row) ? $row['批次'] : ($existsData['batch_no'] ?? ''), '批次', 100);
                $config_desc = bounded_text(array_key_exists('配置', $row) ? $row['配置'] : ($existsData['config_desc'] ?? ''), '配置', 255);
                $remarks = bounded_text(array_key_exists('备注', $row) ? $row['备注'] : ($existsData['remarks'] ?? ''), '备注', 255);

                $unlocked = isset($_SESSION['finance_unlocked_' . $user_id]) && $_SESSION['finance_unlocked_' . $user_id] === true;
                if ($source !== $status && !$perm_edit) throw new HttpException('没有流转设备的权限。', 403);
                $can_edit_finance = can_manage_financial_values($perm_finance, $ownerData, [$status, $source], $unlocked);

                $old_qty = max(1, (int) ($existsData['quantity'] ?? 1));
                $amounts = [];
                foreach ([
                    'cost_rmb' => ['成本' => false, '人民币成本' => false, '单件成本' => true],
                    'freight' => ['运费' => false, '单件运费' => true],
                    'collected_amount' => ['收款金额' => false, '单件收款金额' => true],
                ] as $field => $columns) {
                    $previousTotal = (float) ($existsData[$field] ?? 0);
                    $imported = null;
                    foreach ($columns as $column => $perUnit) {
                        if (!isset($row[$column]) || $row[$column] === '') continue;
                        bounded_money($row[$column], $column);
                        if ($imported !== null) continue;
                        $value = (float) $row[$column];
                        if ($perUnit && !$hasReference && $existsData && $old_qty === $qty && round($value, 2) === $value
                            && abs((int) round($value * 100) * $qty - (int) round($previousTotal * 100)) * 2 <= $qty) {
                            // Keep the exact total if a legacy rounded unit price represents it.
                            $imported = $previousTotal;
                        } else {
                            $imported = $value * ($perUnit ? $qty : 1);
                        }
                    }
                    $fallback = in_array($status, INVENTORY_PART_STATUSES, true) ? $previousTotal * ($qty / $old_qty) : $previousTotal;
                    if ($resizeSale && $imported !== null && round($imported,2) !== $previousTotal && round($imported,2) !== round($fallback,2)) {
                        throw new HttpException("【{$service_no}】数量变化时金额自动分摊，请分开修改金额和数量。", 400);
                    }
                    if ($field === 'cost_rmb' && $existsData) {
                        require_transfer_cost_authorization($ownerData, $perm_finance, $existsData, $status, $imported, $unlocked);
                    }
                    $amount = $field === 'cost_rmb' && !$can_edit_finance ? $fallback : ($imported ?? $fallback);
                    $amounts[$field] = bounded_money($amount, array_key_first($columns));
                }
                ['cost_rmb' => $cost, 'freight' => $freight, 'collected_amount' => $collected] = $amounts;

                $rec = bounded_text($row['收货人'] ?? ($existsData['receiver'] ?? ''), '收货人', 100);
                if (in_array($status, ['SOLD', 'PARTS_SOLD']) && (empty($rec) || $collected <= 0)) {
                    throw new HttpException("安全拦截：导入失败！编号 [{$service_no}] 流转至已售必须填写收货人和有效收款金额！");
                }

                if ($existsData) {
                    if ($status === $source && $qty === (int) $existsData['quantity']
                        && $batch_no === (string) $existsData['batch_no'] && $config_desc === (string) $existsData['config_desc']
                        && $rec === (string) $existsData['receiver'] && $remarks === (string) $existsData['remarks']
                        && $cost === (float) $existsData['cost_rmb'] && $freight === (float) $existsData['freight']
                        && $collected === (float) $existsData['collected_amount']) {
                        $unchanged++;
                        continue;
                    }
                    if (!$hasReference) {
                        throw new HttpException("编号【{$service_no}】已有记录，旧表缺少记录版本。请导出最新表格再修改导入。", 409);
                    }

                    require_unique_main_flow_transition($pdo, $owner_id, [(int) $existsData['id']], $status);
                    $origin = $existsData['part_origin_id'];
                    if ($resizeSale) {
                        if (!$perm_edit) throw new HttpException('没有流转配件的权限。',403);
                        require_status_access('PARTS', $currUser, $ownerData);
                        $values = resize_sold_part($pdo, $owner_id, $currUser, $existsData, $qty);
                        $origin = $values['part_origin_id'];
                        $cost = $values['cost_rmb'];
                        $freight = $values['freight'];
                        $collected = $values['collected_amount'];
                        require_sold_record_details($status, $rec, (float)$collected);
                    }
                    if ($existsData['status'] !== $status) {
                        $stmtUpdate = $pdo->prepare("UPDATE inventory_items SET batch_no=?, quantity=?, config_desc=?, status=?, cost_rmb=?, freight=?, receiver=?, remarks=?, collected_amount=?, status_date=CURRENT_DATE(), status_timestamp=CURRENT_TIMESTAMP(), row_version=row_version+1 WHERE id=? AND user_id=?");
                        $stmtUpdate->execute([$batch_no, $qty, $config_desc, $status, $cost, $freight, $rec, $remarks, $collected, $existsData['id'], $owner_id]);
                    } else {
                        [$basisQty,$basisAmount] = sale_basis_for_write($existsData, $resizeSale ? $values : $amounts);
                        // 状态没变，单纯更新业务资料，禁止覆盖原本的 status_date
                        $stmtUpdate = $pdo->prepare("UPDATE inventory_items SET batch_no=?, quantity=?, config_desc=?, status=?, cost_rmb=?, freight=?, receiver=?, remarks=?, collected_amount=?, part_origin_id=?, sale_basis_qty=?, sale_basis_amount=?, row_version=row_version+1 WHERE id=? AND user_id=?");
                        $stmtUpdate->execute([$batch_no, $qty, $config_desc, $status, $cost, $freight, $rec, $remarks, $collected, $origin, $basisQty, $basisAmount, $existsData['id'], $owner_id]);
                    }
                    $afterItem = require_tenant_item($pdo, (int) $existsData['id'], $owner_id, true);
                    record_inventory_change($pdo, $owner_id, $currUser, 'inventory.import', $existsData, $afterItem);
                } else {
                    $stmtInsert = $pdo->prepare("INSERT INTO inventory_items (user_id, service_no, batch_no, quantity, config_desc, status, status_date, status_timestamp, cost_rmb, freight, receiver, remarks, collected_amount) VALUES (?, ?, ?, ?, ?, ?, CURRENT_DATE(), CURRENT_TIMESTAMP(), ?, ?, ?, ?, ?)");
                    $stmtInsert->execute([$owner_id, $service_no, $batch_no, $qty, $config_desc, $status, $cost, $freight, $rec, $remarks, $collected]);
                    $createdId = (int) $pdo->lastInsertId();
                    $createdItem = require_tenant_item($pdo, $createdId, $owner_id, true);
                    record_audit_event($pdo, $owner_id, $currUser, 'inventory.import', 'inventory', $createdId, null, $createdItem);
                }
                $success++;
            }
            if (!$success && !$unchanged) throw new HttpException('表格没有可导入的数据。', 400);
            if ($requestId !== '') {
                // Write the receipt in the same transaction as the imported rows.
                $pdo->prepare('DELETE FROM app_settings WHERE setting_key LIKE ? AND updated_at < CURRENT_TIMESTAMP - INTERVAL 2 DAY')
                    ->execute([$retryPrefix . '%']);
                $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)')
                    ->execute([$retryPrefix . $requestId, json_encode([$requestHash, $success, $unchanged], JSON_THROW_ON_ERROR), $user_id]);
            }
            return [$success, $unchanged];
        });
        echo json_encode(['status' => 'success', 'message' => "成功写入 {$success} 条数据，{$unchanged} 条保持原样。"]);
    }
    elseif ($action === 'verify_lock') {
        $target_id = ($parent_id > 0 && (string) ($currUser['lock_password'] ?? '') !== '') ? $user_id : $owner_id;
        $authenticatedHash = require_financial_password($pdo, $target_id, (string) ($_POST['pwd'] ?? ''));
        // Bind to the hash actually verified, not a later concurrent password change.
        if ($target_id === $owner_id) $ownerData['lock_password'] = $authenticatedHash;
        if ($target_id === $user_id) $currUser['lock_password'] = $authenticatedHash;
        grant_financial_unlock($currUser, $ownerData);
        echo json_encode(['status' => 'success']);
    }
    // === 🚀 新增：接收前端主动上锁的强制指令 ===
    elseif ($action === 'relock') {
        clear_financial_unlock($user_id);
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'get_sec_questions') {
        if ($parent_id > 0) throw new HttpException("子账号不支持找回功能");
        $stmt = $pdo->prepare("SELECT sec_q1, sec_q2, sec_q3 FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user && !empty($user['sec_q1'])) { echo json_encode(['status' => 'success', 'data' => $user]); }
        else { throw new HttpException("您未绑定密保问题，请先在设置中绑定。"); }
    }
    elseif ($action === 'reset_lock_with_sec') {
        if ($parent_id > 0) throw new HttpException("无权操作");

        $login_pwd = $_POST['login_pwd'] ?? '';
        $stmt_pwd = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt_pwd->execute([$user_id]);
        $hash = $stmt_pwd->fetchColumn();
        if (!password_verify($login_pwd, $hash)) throw new HttpException("登录密码输入错误！拒绝重置！");

        $a1 = trim($_POST['a1'] ?? ''); $a2 = trim($_POST['a2'] ?? ''); $a3 = trim($_POST['a3'] ?? '');
        $new_lock = $_POST['new_lock'] ?? '';
        $stmt = $pdo->prepare("SELECT sec_a1, sec_a2, sec_a3 FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            $a1_match = password_verify($a1, $user['sec_a1']) || ($user['sec_a1'] === $a1);
            $a2_match = password_verify($a2, $user['sec_a2']) || ($user['sec_a2'] === $a2);
            $a3_match = password_verify($a3, $user['sec_a3']) || ($user['sec_a3'] === $a3);

            if ($a1_match && $a2_match && $a3_match) {
                $hash_to_store = empty($new_lock) ? '' : password_hash($new_lock, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET lock_password = ? WHERE id = ?");
                $stmt->execute([$hash_to_store, $user_id]);
                clear_financial_unlock($user_id);
                echo json_encode(['status' => 'success']);
                exit;
            }
        }

        echo json_encode(['status' => 'error', 'message' => '密保答案验证失败！']);
    }
    elseif ($action === 'reset_sub_lock') {
        if ($parent_id == 0) throw new HttpException("主账号请使用密保找回流程！");
        $login_pwd = $_POST['login_pwd'] ?? '';
        $new_lock = $_POST['new_lock'] ?? '';

        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();

        if (!password_verify($login_pwd, $hash)) throw new HttpException("子账号登录密码错误！");

        $hash_to_store = empty($new_lock) ? '' : password_hash($new_lock, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE users SET lock_password = ? WHERE id = ?");
        $stmt->execute([$hash_to_store, $user_id]);
        clear_financial_unlock($user_id);
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'update_sec_questions') {
        if ($parent_id > 0) throw new HttpException("子账号无此功能");
        $pwd = $_POST['pwd'] ?? '';
        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();
        if (!password_verify($pwd, $hash)) throw new HttpException("当前登录密码验证失败！");

        $q1 = $_POST['q1'] ?? ''; $a1 = trim($_POST['a1'] ?? '');
        $q2 = $_POST['q2'] ?? ''; $a2 = trim($_POST['a2'] ?? '');
        $q3 = $_POST['q3'] ?? ''; $a3 = trim($_POST['a3'] ?? '');

        if (!$a1 || !$a2 || !$a3) throw new HttpException("三个密保答案都必须填写！");

        // --- 增加对密保答案的加密 ---
        $hash_a1 = password_hash($a1, PASSWORD_DEFAULT);
        $hash_a2 = password_hash($a2, PASSWORD_DEFAULT);
        $hash_a3 = password_hash($a3, PASSWORD_DEFAULT);

        // --- 注意：execute 里面存入的是加密后的 $hash_a1 等变量 ---
        $currentSessionVersion = (int) $_SESSION['session_version'];
        $stmt = $pdo->prepare("UPDATE users SET sec_q1=?, sec_a1=?, sec_q2=?, sec_a2=?, sec_q3=?, sec_a3=?, session_version=session_version + 1 WHERE id=? AND session_version=?");
        $stmt->execute([$q1, $hash_a1, $q2, $hash_a2, $q3, $hash_a3, $user_id, $currentSessionVersion]);
        if ($stmt->rowCount() !== 1) throw new HttpException('登录状态失效', 401);
        $_SESSION['session_version'] = $currentSessionVersion + 1;
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'change_my_password') {
        $old_pwd = (string) ($_POST['old_pwd'] ?? '');
        $new_pwd = (string) ($_POST['new_pwd'] ?? '');
        $passwordCheck = validate_password($new_pwd);
        if (!$passwordCheck['valid']) throw new HttpException(implode(' ', $passwordCheck['errors']));
        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $hash = (string) $stmt->fetchColumn();
        if (!verify_stored_secret($old_pwd, $hash)['valid']) throw new HttpException("原密码错误！");
        $new_hash = password_hash($new_pwd, PASSWORD_DEFAULT);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$new_hash, $user_id]);
            $newSessionVersion = advance_session_version($pdo, $user_id, (int) $_SESSION['session_version']);
            $pdo->commit();
            $_SESSION['session_version'] = $newSessionVersion;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'set_lock') {
        $old_lock = $_POST['old_lock'] ?? '';
        $new_pwd = $_POST['new_pwd'] ?? '';
        $real_pwd = require_financial_password($pdo, $user_id, (string) $old_lock);

        $hash_to_store = empty($new_pwd) ? '' : password_hash($new_pwd, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE users SET lock_password = ? WHERE id = ? AND COALESCE(lock_password, '') = ?");
        $stmt->execute([$hash_to_store, $user_id, $real_pwd]);
        if ($stmt->rowCount() !== 1 && $hash_to_store !== $real_pwd) throw new HttpException('财务密码已变更，请重试。', 409);
        clear_financial_unlock($user_id);
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'set_timeout') {
        $mins = positive_int_input($_POST['minutes'] ?? 20, '自动锁定时间', 120);
        if (!in_array($mins, [1, 3, 5, 10, 20], true)) throw new HttpException("不支持的自动锁定时间。");
        $stmt = $pdo->prepare("UPDATE users SET timeout_minutes = ? WHERE id = ?");
        $stmt->execute([$mins, $user_id]);
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'update_master_tabs') {
        if ($parent_id > 0) throw new HttpException("无权修改全局配置！");

        // --- 新增：强制校验保险箱密码 ---
        require_financial_password($pdo, $user_id, (string) ($_POST['lock_pwd'] ?? ''));
        // ---------------------------------

        // 👇 这里是你刚刚不小心删掉的变量定义，我已经帮你补全了
        $p_us = isset($_POST['p_us']) ? 1 : 0; $p_transit = isset($_POST['p_transit']) ? 1 : 0; $p_cn = isset($_POST['p_cn']) ? 1 : 0; $p_sold = isset($_POST['p_sold']) ? 1 : 0; $p_repair = isset($_POST['p_repair']) ? 1 : 0; $p_repair_done = isset($_POST['p_repair_done']) ? 1 : 0;
        $p_parts = isset($_POST['p_parts']) ? 1 : 0; $p_parts_sold = isset($_POST['p_parts_sold']) ? 1 : 0;

        $l_us = isset($_POST['l_us']) ? 1 : 0; $l_transit = isset($_POST['l_transit']) ? 1 : 0; $l_cn = isset($_POST['l_cn']) ? 1 : 0; $l_sold = isset($_POST['l_sold']) ? 1 : 0; $l_repair = isset($_POST['l_repair']) ? 1 : 0; $l_repair_done = isset($_POST['l_repair_done']) ? 1 : 0;
        $l_parts = isset($_POST['l_parts']) ? 1 : 0; $l_parts_sold = isset($_POST['l_parts_sold']) ? 1 : 0;

        $currentSessionVersion = (int) $_SESSION['session_version'];
        $stmt = $pdo->prepare("UPDATE users SET perm_tab_us=?, perm_tab_transit=?, perm_tab_cn=?, perm_tab_sold=?, perm_tab_repair=?, perm_tab_repair_done=?, perm_tab_parts=?, perm_tab_parts_sold=?, lock_tab_us=?, lock_tab_transit=?, lock_tab_cn=?, lock_tab_sold=?, lock_tab_repair=?, lock_tab_repair_done=?, lock_tab_parts=?, lock_tab_parts_sold=?, session_version=session_version + 1 WHERE id=? AND session_version=?");
        $stmt->execute([$p_us, $p_transit, $p_cn, $p_sold, $p_repair, $p_repair_done, $p_parts, $p_parts_sold, $l_us, $l_transit, $l_cn, $l_sold, $l_repair, $l_repair_done, $l_parts, $l_parts_sold, $user_id, $currentSessionVersion]);
        if ($stmt->rowCount() !== 1) throw new HttpException('登录状态失效', 401);
        $_SESSION['session_version'] = $currentSessionVersion + 1;
        echo json_encode(['status' => 'success']);
    }
    elseif ($action === 'delete_my_account') {
        require_self_delete_allowed($currUser);
        $pwd = $_POST['pwd'] ?? '';
        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();
        if (!password_verify($pwd, $hash)) throw new HttpException("验证失败！");

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM inventory_items WHERE user_id = ?")->execute([$user_id]);
            $pdo->prepare("DELETE FROM users WHERE parent_id = ?")->execute([$user_id]);
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$user_id]);
            $pdo->commit();
            session_destroy();
            echo json_encode(['status' => 'success']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    elseif ($action === 'list_sub_accounts') {
        if ($parent_id > 0) throw new HttpException("无权操作");
        $stmt = $pdo->prepare("SELECT id, username, perm_finance, perm_edit, perm_delete, perm_download_tpl, perm_import, perm_add, perm_export, perm_tab_us, perm_tab_transit, perm_tab_cn, perm_tab_sold, perm_tab_parts, perm_tab_parts_sold, perm_tab_repair, perm_tab_repair_done, perm_history_view, created_at FROM users WHERE parent_id = ? ORDER BY id DESC");
        $stmt->execute([$user_id]);
        echo json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }
    elseif ($action === 'save_sub_account') {
        if ($parent_id > 0) throw new HttpException("无权操作");
        $sub_id = $_POST['sub_id'] ?? '';
        $sub_user = trim((string) ($_POST['sub_user'] ?? ''));
        $sub_pass = (string) ($_POST['sub_pass'] ?? '');
        if ($sub_user === '' || strlen($sub_user) > 50) throw new HttpException("员工用户名格式不正确。");
        if ($sub_pass !== '') {
            $passwordCheck = validate_password($sub_pass);
            if (!$passwordCheck['valid']) throw new HttpException(implode(' ', $passwordCheck['errors']));
        }

        $p_fin = isset($_POST['p_fin']) ? 1 : 0; $p_edt = isset($_POST['p_edt']) ? 1 : 0; $p_del = isset($_POST['p_del']) ? 1 : 0;
        $p_dl = isset($_POST['p_dl']) ? 1 : 0; $p_imp = isset($_POST['p_imp']) ? 1 : 0; $p_add = isset($_POST['p_add']) ? 1 : 0; $p_exp = isset($_POST['p_exp']) ? 1 : 0;

        // === 核心安全修复：如果开启或保留了财务查看权限，后端强制校验主账号财务锁，防止恶意添加后门账号 ===
        if ($p_fin === 1) {
            require_financial_password($pdo, $user_id, (string) ($_POST['lock_pwd'] ?? ''));
        }
        // ==================================================================================

        $p_us = isset($_POST['p_us']) ? 1 : 0; $p_transit = isset($_POST['p_transit']) ? 1 : 0; $p_cn = isset($_POST['p_cn']) ? 1 : 0; $p_sold = isset($_POST['p_sold']) ? 1 : 0;
        $p_parts = isset($_POST['p_parts']) ? 1 : 0; $p_parts_sold = isset($_POST['p_parts_sold']) ? 1 : 0;
        $p_repair = isset($_POST['p_repair']) ? 1 : 0; $p_repair_done = isset($_POST['p_repair_done']) ? 1 : 0;
        $p_hist = positive_int_input($_POST['p_hist'] ?? 999, '历史查看范围', 999);
        if (!in_array($p_hist, [3, 6, 999], true)) throw new HttpException("不支持的历史查看范围。");

        $beforeAccount = null;
        $accountAction = 'account.create';
        $pdo->beginTransaction();
        try {
        if ($sub_id) {
            $sub_id = positive_int_input($sub_id, '员工账号编号');
            $stmtOwned = $pdo->prepare("SELECT * FROM users WHERE id = ? AND parent_id = ? FOR UPDATE");
            $stmtOwned->execute([$sub_id, $user_id]);
            $beforeAccount = $stmtOwned->fetch(PDO::FETCH_ASSOC);
            if (!$beforeAccount) throw new HttpException("员工账号不存在或不属于当前主账号。");
            $accountAction = 'account.update';
            $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
            $stmtCheck->execute([$sub_user, $sub_id]);
            if($stmtCheck->fetchColumn()) throw new HttpException("该用户名已被占用，请换一个！");

            if (!empty($sub_pass)) {
                $hash = password_hash($sub_pass, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET username=?, perm_finance=?, perm_edit=?, perm_delete=?, perm_download_tpl=?, perm_import=?, perm_add=?, perm_export=?, perm_tab_us=?, perm_tab_transit=?, perm_tab_cn=?, perm_tab_sold=?, perm_tab_parts=?, perm_tab_parts_sold=?, perm_tab_repair=?, perm_tab_repair_done=?, perm_history_view=?, password=?, session_version=session_version+1 WHERE id=? AND parent_id=?");
                $stmt->execute([$sub_user, $p_fin, $p_edt, $p_del, $p_dl, $p_imp, $p_add, $p_exp, $p_us, $p_transit, $p_cn, $p_sold, $p_parts, $p_parts_sold, $p_repair, $p_repair_done, $p_hist, $hash, $sub_id, $user_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET username=?, perm_finance=?, perm_edit=?, perm_delete=?, perm_download_tpl=?, perm_import=?, perm_add=?, perm_export=?, perm_tab_us=?, perm_tab_transit=?, perm_tab_cn=?, perm_tab_sold=?, perm_tab_parts=?, perm_tab_parts_sold=?, perm_tab_repair=?, perm_tab_repair_done=?, perm_history_view=?, session_version=session_version+1 WHERE id=? AND parent_id=?");
                $stmt->execute([$sub_user, $p_fin, $p_edt, $p_del, $p_dl, $p_imp, $p_add, $p_exp, $p_us, $p_transit, $p_cn, $p_sold, $p_parts, $p_parts_sold, $p_repair, $p_repair_done, $p_hist, $sub_id, $user_id]);
            }
        } else {
            $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmtCheck->execute([$sub_user]);
            if($stmtCheck->fetchColumn()) throw new HttpException("该用户名已被占用，请换一个！");

            if (empty($sub_pass)) throw new HttpException("需设置密码");
        $hash = password_hash($sub_pass, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (username, password, role, parent_id, perm_finance, perm_edit, perm_delete, perm_download_tpl, perm_import, perm_add, perm_export, perm_tab_us, perm_tab_transit, perm_tab_cn, perm_tab_sold, perm_tab_parts, perm_tab_parts_sold, perm_tab_repair, perm_tab_repair_done, perm_history_view) VALUES (?, ?, 'user', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$sub_user, $hash, $user_id, $p_fin, $p_edt, $p_del, $p_dl, $p_imp, $p_add, $p_exp, $p_us, $p_transit, $p_cn, $p_sold, $p_parts, $p_parts_sold, $p_repair, $p_repair_done, $p_hist]);
        $sub_id = (int) $pdo->lastInsertId();
    }
        $stmtAfter = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmtAfter->execute([(int) $sub_id]);
        $afterAccount = $stmtAfter->fetch(PDO::FETCH_ASSOC);
        if (!is_array($afterAccount)) throw new RuntimeException('员工账号写入后无法读取。');
        record_audit_event($pdo, $owner_id, $currUser, $accountAction, 'account', (int) $sub_id, is_array($beforeAccount) ? $beforeAccount : null, $afterAccount);
        $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    echo json_encode(['status' => 'success']);
}
elseif ($action === 'verify_login') {
        $pwd = $_POST['pwd'] ?? '';
        $u = $_SESSION['username'] ?? '';

        $stmtLock = $pdo->prepare("SELECT lock_until FROM login_blocks WHERE type='username' AND identifier=?");
        $stmtLock->execute([$u]);
        $lock_until = $stmtLock->fetchColumn();
        if ($lock_until && strtotime($lock_until) > time()) {
            $rem = ceil((strtotime($lock_until) - time()) / 60);
            throw new HttpException("🚫 账号已被安全锁定，请 $rem 分钟后再试。");
        }

        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();

        $verification = verify_stored_secret((string) $pwd, (string) $hash);
        if ($verification['valid']) {
            clear_auth_failures($pdo, 'username', (string) $u);
            if ($verification['upgrade_hash'] !== null) {
                $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                    ->execute([$verification['upgrade_hash'], $user_id]);
            }
            $_SESSION['last_active_time'] = time();
            echo json_encode(['status' => 'success']);
        } else {
            $new_count = record_auth_failure($pdo, 'username', (string) $u, 5, 15);
            if ($new_count >= 5) {
                perform_logout();
                throw new HttpException("FORCE_LOGOUT");
            } else {
                $remains = 5 - $new_count;
                throw new HttpException("密码错误！还剩 $remains 次尝试机会。");
            }
        }
    }
    elseif ($action === 'delete_sub_account') {
        if ($parent_id > 0) throw new HttpException("无权");
        $subId = positive_int_input($_POST['sub_id'] ?? null, '员工账号编号');
        $pdo->beginTransaction();
        try {
            $before = $pdo->prepare('SELECT * FROM users WHERE id = ? AND parent_id = ? FOR UPDATE');
            $before->execute([$subId, $user_id]);
            $beforeAccount = $before->fetch(PDO::FETCH_ASSOC);
            if (!$beforeAccount) throw new HttpException("员工账号不存在或不属于当前主账号。");
            record_audit_event($pdo, $owner_id, $currUser, 'account.delete', 'account', $subId, $beforeAccount, null);
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND parent_id = ?");
            $stmt->execute([$subId, $user_id]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        echo json_encode(['status' => 'success']);
    }
    else { echo json_encode(['status' => 'error', 'message' => '无效请求']); }
} catch (HttpException $e) {
    http_response_code($e->statusCode());
    $payload = ['status' => 'error', 'message' => $e->getMessage()];
    if ($e->errorCode() !== null) $payload['code'] = $e->errorCode();
    echo json_encode($payload);
} catch (PDOException $e) {
    $requestId = safe_log($e);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => '数据库操作暂时无法完成，请稍后重试。请求编号：' . $requestId]);
} catch (Exception $e) {
    $requestId = safe_log($e);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => '请求暂时无法完成，请稍后重试。请求编号：' . $requestId]);
} catch (Throwable $e) {
    $requestId = safe_log($e);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => '请求暂时无法完成，请稍后重试。请求编号：' . $requestId]);
}
?>
