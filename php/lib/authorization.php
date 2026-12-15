<?php
declare(strict_types=1);

/** Round the dispatched share once, then assign the exact remainder in integer cents. */
function split_inventory_money(mixed $total, int $quantity, int $dispatch): array
{
    if ($quantity < 1 || $quantity > 100000 || $dispatch < 1 || $dispatch > $quantity) {
        throw new RuntimeException('出库数量无效。');
    }
    $cents = (int) round(bounded_money($total, '库存金额') * 100);
    $dispatched = intdiv($cents * $dispatch + intdiv($quantity, 2), $quantity);
    $format = static fn (int $amount): string => sprintf('%d.%02d', intdiv($amount, 100), $amount % 100);
    return ['dispatched'=>$format($dispatched), 'remaining'=>$format($cents - $dispatched)];
}

require_once __DIR__ . '/security.php';

const INVENTORY_STATUS_PERMISSIONS = [
    'US' => 'perm_tab_us',
    'TRANSIT' => 'perm_tab_transit',
    'CN_WH' => 'perm_tab_cn',
    'SOLD' => 'perm_tab_sold',
    'PARTS' => 'perm_tab_parts',
    'PARTS_SOLD' => 'perm_tab_parts_sold',
    'REPAIR' => 'perm_tab_repair',
    'REPAIR_DONE' => 'perm_tab_repair_done',
];

const INVENTORY_STATUS_LOCKS = [
    'US' => 'lock_tab_us',
    'TRANSIT' => 'lock_tab_transit',
    'CN_WH' => 'lock_tab_cn',
    'SOLD' => 'lock_tab_sold',
    'PARTS' => 'lock_tab_parts',
    'PARTS_SOLD' => 'lock_tab_parts_sold',
    'REPAIR' => 'lock_tab_repair',
    'REPAIR_DONE' => 'lock_tab_repair_done',
];

const INVENTORY_PART_STATUSES = ['PARTS', 'PARTS_SOLD'];
const INVENTORY_REPAIR_STATUSES = ['REPAIR', 'REPAIR_DONE'];

function tenant_id(array $user): int
{
    $id = (int) ($user['id'] ?? 0);
    $parentId = (int) ($user['parent_id'] ?? 0);
    $tenantId = $parentId > 0 ? $parentId : $id;
    if ($tenantId < 1) {
        throw new InvalidArgumentException('账号租户信息无效。');
    }
    return $tenantId;
}

/** @return list<string> */
function allowed_statuses(array $user, array $owner): array
{
    $isEmployee = (int) ($user['parent_id'] ?? 0) > 0;
    $allowed = [];
    foreach (INVENTORY_STATUS_PERMISSIONS as $status => $permission) {
        $ownerAllows = (int) ($owner[$permission] ?? 1) === 1;
        $userAllows = !$isEmployee || (int) ($user[$permission] ?? 1) === 1;
        if ($ownerAllows && $userAllows) {
            $allowed[] = $status;
        }
    }
    return $allowed;
}

function require_status_access(string $status, array $user, array $owner): void
{
    if (!array_key_exists($status, INVENTORY_STATUS_PERMISSIONS)) {
        throw new HttpException('仓库状态无效。', 400);
    }
    if (!in_array($status, allowed_statuses($user, $owner), true)) {
        throw new HttpException('您没有访问该仓库的权限。', 403);
    }
}

function inventory_history_condition(string $status, array $user, array $owner, bool $unlocked): string
{
    if (!in_array($status, ['SOLD', 'PARTS_SOLD'], true)) return '';
    if (!$unlocked && !empty($owner[INVENTORY_STATUS_LOCKS[$status]])) {
        return ' AND status_date >= DATE_SUB(CURRENT_DATE(), INTERVAL 30 DAY)';
    }
    $months = (int) ($user['perm_history_view'] ?? 999);
    if ((int) ($user['parent_id'] ?? 0) > 0 && $months > 0 && $months !== 999) {
        return " AND status_date >= DATE_SUB(CURRENT_DATE(), INTERVAL $months MONTH)";
    }
    return '';
}

function inventory_workflow(string $status): string
{
    if (in_array($status, INVENTORY_PART_STATUSES, true)) return 'parts';
    if (in_array($status, INVENTORY_REPAIR_STATUSES, true)) return 'repair';
    return 'computer';
}

function require_inventory_workflow_transition(string $source, string $target, bool $allowPartsReturn = false): void
{
    $workflow = inventory_workflow($source);
    if ($workflow !== inventory_workflow($target)) {
        throw new HttpException('整机、售后和配件各自流转，不能互相转仓。', 400);
    }
    if ($workflow === 'parts' && $source !== $target
        && !($allowPartsReturn && $source === 'PARTS_SOLD' && $target === 'PARTS')) {
        throw new HttpException('配件请使用“拆分出库”或“退回配件仓”操作。', 400);
    }
}

/** Only an explicit purchase-cost edit can require a financial grant during a move. */
function require_transfer_cost_authorization(array $owner, int $permission, array $existing, string $target, ?float $cost, bool $unlocked): void
{
    $source = $existing['status'];
    if ($source === $target || $cost === null || $permission !== 1 || $unlocked) return;
    if (can_manage_financial_values($permission, $owner, [$source, $target], false)) return;
    // Only compare against costs the user can already see.
    if (can_manage_financial_values($permission, $owner, [$source], false)
        && bounded_money($cost, '成本') === (float) $existing['cost_rmb']) return;
    throw new HttpException('本次操作还修改了受保护的采购成本，请验证财务密码。', 403, 'FINANCIAL_LOCKED');
}

/** @param list<int> $ids Verified tenant item IDs, inside the tenant mutation lock. */
function require_unique_main_flow_transition(PDO $pdo, int $tenantId, array $ids, string $target): void
{
    if ($ids === [] || in_array($target, ['REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD'], true)) return;
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    // SQL equality follows the same case/accent-insensitive collation as normal saves.
    // Other selected items will also enter the main flow, even if currently in repair/parts.
    $statement = $pdo->prepare("SELECT incoming.service_no FROM inventory_items incoming
        JOIN inventory_items other ON other.user_id = incoming.user_id
            AND other.service_no = incoming.service_no AND other.id <> incoming.id
        WHERE incoming.user_id = ? AND incoming.id IN ($placeholders)
            AND (other.status NOT IN ('REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD')
                OR other.id IN ($placeholders)) LIMIT 1");
    $statement->execute(array_merge([$tenantId], $ids, $ids));
    if ($statement->fetchColumn() !== false) {
        throw new HttpException('流转失败：主流程中存在重复服务编号，请先核对记录。', 409);
    }
}

/** @return list<int> */
function parse_ids(string $value, int $maximum = 200): array
{
    if ($maximum < 1) {
        throw new InvalidArgumentException('批量数量上限无效。');
    }
    $value = trim($value);
    if ($value === '') {
        throw new HttpException('未选择任何记录。', 400);
    }

    $ids = [];
    foreach (explode(',', $value) as $raw) {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^[1-9][0-9]*$/', $raw) !== 1) {
            throw new HttpException('记录编号格式无效。', 400);
        }
        $id = (int) $raw;
        if ($id < 1) {
            throw new HttpException('记录编号格式无效。', 400);
        }
        $ids[$id] = $id;
        if (count($ids) > $maximum) {
            throw new HttpException("单次最多操作 {$maximum} 条记录。", 400);
        }
    }
    return array_values($ids);
}

function positive_int_input(mixed $value, string $label, int $maximum = PHP_INT_MAX): int
{
    $stringValue = is_int($value) || is_string($value) ? trim((string) $value) : '';
    if (preg_match('/^[1-9][0-9]*$/', $stringValue) !== 1) {
        throw new HttpException("{$label}格式无效。", 400);
    }
    $integer = filter_var($stringValue, FILTER_VALIDATE_INT);
    if ($integer === false || $integer < 1 || $integer > $maximum) {
        throw new HttpException("{$label}超出允许范围。", 400);
    }
    return (int) $integer;
}

function inventory_quantity(mixed $value, string $status): int
{
    $quantity = positive_int_input($value, '数量', 100000);
    if ($quantity !== 1 && !in_array($status, INVENTORY_PART_STATUSES, true)) {
        throw new HttpException('整机和售后维修记录每条只允许 1 台，请核对数量后重试。', 400);
    }
    return $quantity;
}

/**
 * @return array{service_no:string,batch_no:string,quantity:int,status:string,config_desc:string,cost_rmb:float,freight:float,receiver:string,remarks:string,collected_amount:float}
 */
function validate_inventory_input(array $input): array
{
    $status = trim((string) ($input['status'] ?? 'US'));
    if (!array_key_exists($status, INVENTORY_STATUS_PERMISSIONS)) {
        throw new HttpException('仓库状态无效。', 400);
    }

    $serviceNo = bounded_text($input['service_no'] ?? '', '服务编号', 100, true);
    $quantity = inventory_quantity($input['quantity'] ?? 1, $status);

    $validated = [
        'service_no' => $serviceNo,
        'batch_no' => bounded_text($input['batch_no'] ?? '', '批次', 100),
        'quantity' => $quantity,
        'status' => $status,
        'config_desc' => bounded_text($input['config_desc'] ?? '', '配置', 255),
        'cost_rmb' => bounded_money($input['cost_rmb'] ?? 0, '成本'),
        'freight' => bounded_money($input['freight'] ?? 0, '运费'),
        'receiver' => bounded_text($input['receiver'] ?? '', '收货人', 100),
        'remarks' => bounded_text($input['remarks'] ?? '', '备注', 255),
        'collected_amount' => bounded_money($input['collected_amount'] ?? 0, '收款金额'),
    ];

    return $validated;
}

function bounded_text(mixed $value, string $label, int $maximum, bool $required = false): string
{
    $value = trim((string) $value);
    if ($required && $value === '') {
        throw new HttpException("{$label}不能为空。", 400);
    }
    // Match utf8mb4 VARCHAR limits, including multi-byte characters and line breaks.
    $length = strlen($value) > 4 * $maximum ? $maximum + 1 : preg_match_all('/./us', $value);
    if ($length === false) {
        throw new HttpException("{$label}包含无效字符。", 400);
    }
    if ($length > $maximum) {
        throw new HttpException("{$label}不能超过 {$maximum} 个字符。", 400);
    }
    return $value;
}

function bounded_money(mixed $value, string $label, bool $required = false): float
{
    if ($value === '' || $value === null) {
        if ($required) {
            throw new HttpException("请填写{$label}，清零请输入 0。", 400);
        }
        return 0.0;
    }
    if (!is_numeric($value)) {
        throw new HttpException("{$label}必须是数字。", 400);
    }
    $number = (float) $value;
    if (!is_finite($number) || $number < 0 || $number > 9999999999.99) {
        throw new HttpException("{$label}超出允许范围。", 400);
    }
    return round($number, 2);
}

function mask_financial_fields(array $row): array
{
    foreach (['cost_rmb', 'profit'] as $field) {
        if (array_key_exists($field, $row)) {
            $row[$field] = '***';
        }
    }
    return $row;
}

/** @return array{cost_rmb:float,freight:float,collected_amount:float} */
function financial_values_for_write(array $input, ?array $existing, bool $canEdit): array
{
    $oldQuantity = max(1, (int) ($existing['quantity'] ?? 1));
    $newQuantity = positive_int_input($input['quantity'] ?? 1, '数量', 100000);
    if (isset($input['status'], $existing['status'])
        && !in_array($input['status'], INVENTORY_PART_STATUSES, true)
        && !in_array($existing['status'], INVENTORY_PART_STATUSES, true)) {
        // Correcting a legacy computer count does not change its stored total cost.
        $oldQuantity = $newQuantity;
    }
    // Unsubmitted amounts keep their original totals (or their unit price when resizing parts).
    $result = [];
    foreach (['cost_rmb'=>'成本', 'freight'=>'运费', 'collected_amount'=>'收款金额'] as $field => $label) {
        $fallback = (float) ($existing[$field] ?? 0) / $oldQuantity * $newQuantity;
        $result[$field] = bounded_money($field === 'cost_rmb' && !$canEdit
            ? $fallback : ($input[$field] ?? $fallback), $label);
    }
    return $result;
}

function can_manage_financial_values(int $permission, array $owner, array $statuses, bool $unlocked): bool
{
    if ($permission !== 1) {
        return false;
    }
    foreach (array_unique($statuses) as $status) {
        $lockColumn = INVENTORY_STATUS_LOCKS[$status] ?? null;
        if ($lockColumn === null) {
            throw new HttpException('仓库状态无效。', 400);
        }
        if ((int) ($owner[$lockColumn] ?? 0) === 1 && !$unlocked) {
            return false;
        }
    }
    return true;
}

function require_sold_record_details(string $status, string $receiver, float $collectedAmount): void
{
    if (in_array($status, ['SOLD', 'PARTS_SOLD'], true)
        && (trim($receiver) === '' || $collectedAmount <= 0)) {
        throw new HttpException('已售记录必须填写收货人和有效收款金额。', 400);
    }
}

function require_self_delete_allowed(array $user): void
{
    if ((int) ($user['parent_id'] ?? 0) > 0) {
        throw new HttpException('员工账号不能执行主账号注销。', 403);
    }
    if (($user['role'] ?? '') === 'admin') {
        throw new HttpException('系统管理员不能在应用内注销，以免系统失去管理账号。', 403);
    }
}

/** @return list<array<string, mixed>> */
function load_tenant_items(PDO $pdo, array $ids, int $tenantId, bool $forUpdate = false): array
{
    if ($tenantId < 1 || $ids === []) {
        throw new InvalidArgumentException('租户或记录编号无效。');
    }
    $normalized = parse_ids(implode(',', $ids));
    if ($forUpdate && !$pdo->inTransaction()) {
        throw new LogicException('加锁读取必须在事务中执行。');
    }

    $placeholders = implode(',', array_fill(0, count($normalized), '?'));
    $sql = "SELECT * FROM inventory_items WHERE user_id = ? AND id IN ({$placeholders})";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $statement = $pdo->prepare($sql);
    $statement->execute(array_merge([$tenantId], $normalized));
    $items = $statement->fetchAll(PDO::FETCH_ASSOC);
    if (count($items) !== count($normalized)) {
        throw new HttpException('部分记录不存在或不属于当前账号。', 404);
    }
    return $items;
}

function require_tenant_item(PDO $pdo, int $id, int $tenantId, bool $forUpdate = false): array
{
    if ($id < 1) {
        throw new HttpException('记录编号无效。', 400);
    }
    return load_tenant_items($pdo, [$id], $tenantId, $forUpdate)[0];
}
