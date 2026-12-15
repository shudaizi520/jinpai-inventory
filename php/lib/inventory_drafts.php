<?php
declare(strict_types=1);

// The browser keeps only a random per-editor reference. A draft never writes an inventory row.
function inventory_draft_request(PDO $pdo, array $user, array $owner, array $request): array
{
    $slot = $request['slot'] ?? '';
    $op = $request['op'] ?? '';
    if (!is_string($slot) || !preg_match('/^[a-f0-9]{32}$/D', $slot) || !in_array($op, ['put','get','clear','resume'], true)) {
        throw new HttpException('草稿请求无效。', 400);
    }
    $userId = (int) $user['id'];
    $ownerId = (int) $owner['id'];
    // A different tab may have signed in as another account while this editor was offline.
    if ($op === 'resume' && ($request['draft_owner'] ?? '') !== "$ownerId-$userId") {
        throw new HttpException('账号已切换，请使用原账号继续编辑。', 409);
    }
    $key = "draft:$ownerId:$userId:$slot";
    if ($op === 'clear') {
        $pdo->prepare('DELETE FROM app_settings WHERE setting_key=?')->execute([$key]);
        return [];
    }
    if ($op === 'get') {
        $stmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=? AND updated_at > NOW() - INTERVAL 24 HOUR');
        $stmt->execute([$key]);
        $raw = $stmt->fetchColumn();
        if ($raw === false) return ['draft'=>null];
    } else {
        $raw = $request['draft'] ?? '';
    }
    if (!is_string($raw) || strlen($raw) > 32000) throw new HttpException('草稿过长。', 400);
    $data = json_decode($raw, true, 8);
    $mode = $data['mode'] ?? '';
    $tab = $data['tab'] ?? '';
    $fields = $data['fields'] ?? null;
    $versions = $data['versions'] ?? null;
    $allowed = match ($mode) {
        'new', 'edit' => ['form_service_no','form_status','form_batch_no','form_quantity','form_config_desc',
            'form_remarks','form_unit_cost','form_unit_freight','form_receiver','form_unit_collected','form_return_expense'],
        'return' => ['returnQty','returnExpense'],
        'batchReturn' => array_map(static fn($id) => 'returnFee_' . $id, array_keys(is_array($versions) ? $versions : [])),
        'batch' => ['batch_batch_no','batch_config','batch_cost','batch_freight','batch_receiver','batch_remarks','batch_collected_amount'],
        'dispatch' => ['dispatch_qty','dispatch_unit_collected','dispatch_receiver'],
        default => throw new HttpException('草稿类型无效。', 400),
    };
    if (!is_string($tab) || !is_array($fields) || !is_array($versions) || array_diff(array_keys($fields), $allowed)
        || count(array_filter($fields, 'is_string')) !== count($fields)) {
        throw new HttpException('草稿字段无效。', 400);
    }
    require_status_access($tab, $user, $owner);
    if (in_array($mode, ['return','batchReturn'], true)) {
        if (!in_array($tab, ['SOLD','PARTS_SOLD'], true)) throw new HttpException('退回草稿仓库无效。',400);
        require_status_access($tab === 'SOLD' ? 'CN_WH' : 'PARTS', $user, $owner);
    }
    if (isset($fields['form_status'])) require_status_access($fields['form_status'], $user, $owner);
    if ((int) ($user[$mode === 'new' ? 'perm_add' : 'perm_edit'] ?? 0) !== 1) {
        throw new HttpException('当前账号已无权编辑这份草稿。', 403);
    }
    if ($mode === 'new') {
        $versions = [];
    } else {
        $ids = parse_ids(implode(',', array_keys($versions)), in_array($mode, ['batch','batchReturn'], true) ? 50 : 1);
        $versions = parse_version_map(json_encode($versions), $ids);
    }
    $unlocked = financial_session_is_unlocked($user, $owner);
    $hasCost = isset($fields['form_unit_cost']) || isset($fields['batch_cost']);
    if ($hasCost && !can_manage_financial_values((int) $user['perm_finance'], $owner, [$tab], $unlocked)) {
        if ($op === 'get' && (int) $user['perm_finance'] === 1) return ['needs_unlock'=>true];
        // Restoring an interrupted write may deposit an editor's own input only.
        // Reading protected costs still requires a new financial grant above.
        if ($op === 'get') {
            unset($fields['form_unit_cost'], $fields['batch_cost']);
        } elseif ($op !== 'resume' || (int) $user['perm_finance'] !== 1) {
            throw new HttpException('请先验证成本查看权限。', 403);
        }
    }
    $draft = compact('mode', 'tab', 'versions', 'fields');
    // An edit still targets a single record. Its selection is only for restoring the list.
    $selection = $data['selection'] ?? [];
    if ($mode === 'edit' && $selection !== []) {
        if (!is_array($selection)) throw new HttpException('草稿勾选记录无效。', 400);
        $selectedIds = parse_ids(implode(',', array_keys($selection)), 50);
        $draft['selection'] = parse_version_map(json_encode($selection), $selectedIds);
    }
    $draft['page'] = positive_int_input($data['page'] ?? 1, '页码', 100000);
    $draft['query'] = bounded_text($data['query'] ?? '', '搜索词', 100);
    $draft['date'] = bounded_text($data['date'] ?? '', '日期筛选', 20);
    if ($op === 'get') {
        // Apply the same sold-history limits as the list before returning any draft data.
        if ($versions && in_array($tab, ['SOLD','PARTS_SOLD'], true)) {
            $condition = inventory_history_condition($tab, $user, $owner, $unlocked);
            $placeholders = implode(',', array_fill(0, count($versions), '?'));
            $visible = $pdo->prepare("SELECT COUNT(*) FROM inventory_items WHERE user_id=? AND status=? AND id IN ($placeholders) $condition");
            $visible->execute([$ownerId, $tab, ...array_keys($versions)]);
            if ((int) $visible->fetchColumn() !== count($versions)) {
                if (!$unlocked && !empty($owner[INVENTORY_STATUS_LOCKS[$tab]])) return ['needs_unlock'=>true];
                throw new HttpException('原记录已不在可见的已售范围内。', 403);
            }
        }
        return ['draft'=>$draft];
    }

    $stmt = $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()');
    $stmt->execute([$key, json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $userId]);
    $pdo->exec("DELETE FROM app_settings WHERE setting_key LIKE 'draft:%' AND updated_at <= NOW() - INTERVAL 24 HOUR");
    return [];
}
