<?php
declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/audit.php';

/**
 * The live sold rows already contribute their remaining quantity and profit on
 * the sale date. Undo the change on that date, then book it on the movement date.
 * This also works for pre-upgrade sales, without replaying stale audit snapshots.
 */
function record_inventory_change(PDO $pdo, int $owner, array $actor, string $action, array $before, array $after, float $expense = 0): void
{
    $auditId = record_audit_event($pdo, $owner, $actor, $action, 'inventory', (int)$before['id'], $before, $after);
    if (!in_array($before['status'], ['SOLD','PARTS_SOLD'], true)) return;
    $stillSold = $after['status'] === $before['status'];
    $delta = ($stillSold ? (int)$after['quantity'] : 0) - (int)$before['quantity'];
    if (!$delta) return;

    $profitCents = static fn(array $row): int => (int)round($row['collected_amount'] * 100)
        - (int)round($row['cost_rmb'] * 100) - (int)round($row['freight'] * 100);
    $profit = (($stillSold ? $profitCents($after) : 0) - $profitCents($before)) / 100;
    $common = [$auditId, $owner, $before['status'], $before['service_no'], $before['batch_no'],
        $before['config_desc'], $before['receiver'], $before['remarks']];
    $insert = $pdo->prepare("INSERT INTO inventory_sale_adjustments
        (audit_id,user_id,status,service_no,batch_no,config_desc,receiver,remarks,entry_kind,status_date,quantity,profit,expense)
        VALUES (?,?,?,?,?,?,?,?,'original',?,?,?,0),
               (?,?,?,?,?,?,?,?,'movement',CURRENT_DATE(),?,?,?)");
    $insert->execute(array_merge($common, [$before['status_date'], -$delta, -$profit], $common, [$delta, $profit, $expense]));
}

/** Apply the same search and history scope to adjustments as to the live sales. */
function apply_sale_adjustments(PDO $pdo, array &$summary, string $periodWhere, array $params, string $dateFilter): void
{
    $stmt = $pdo->prepare("SELECT LEFT(status_date,7) AS m, SUM(quantity) AS qty, SUM(profit-expense) AS net,
        SUM(IF(entry_kind='movement' AND quantity<0,-quantity,0)) AS returned, SUM(expense) AS expense
        FROM inventory_sale_adjustments $periodWhere GROUP BY m");
    $stmt->execute($params);
    $summary['net_count'] = $summary['total_count'];
    $summary['returned'] = 0;
    $summary['expense'] = 0;
    $datePrefix = str_replace(['年','月'], ['-',''], $dateFilter);
    foreach ($stmt as $row) {
        $month = (string)$row['m'];
        $keys = ['years' => $month ? substr($month,0,4).'年' : '历史未知年',
                 'months' => $month ? str_replace('-', '年', $month).'月' : '历史未知月'];
        foreach ($keys as $group => $key) {
            $period = &$summary[$group][$key];
            $period['count'] = ($period['count'] ?? 0) + (int)$row['qty'];
            $period['profit'] = round(($period['profit'] ?? 0) + (float)$row['net'], 2);
            $period['returned'] = ($period['returned'] ?? 0) + (int)$row['returned'];
            $period['expense'] = round(($period['expense'] ?? 0) + (float)$row['expense'], 2);
            unset($period);
        }
        if (str_starts_with($month, $datePrefix)) {
            $summary['net_count'] += (int)$row['qty'];
            $summary['tp'] = round($summary['tp'] + (float)$row['net'], 2);
            $summary['returned'] += (int)$row['returned'];
            $summary['expense'] = round($summary['expense'] + (float)$row['expense'], 2);
        }
    }
}

function return_expense(mixed $value): float
{
    if ($value === '') return 0.0;
    if ((!is_numeric($value)) || !preg_match('/^[0-9]+(?:[.][0-9]{1,2})?$/D', (string)$value)) {
        throw new HttpException('退货费用须为非负金额，最多两位小数。', 400);
    }
    return bounded_money($value, '额外退货费用');
}

/** Source choices are suggestions only. A write must recheck the selected row under lock. */
function matching_part_stock(PDO $pdo, int $owner, array $sold, bool $lock, ?int $selected = null): array
{
    $columns = $lock ? '*' : 'id,row_version,service_no,batch_no,config_desc,status_date,quantity,remarks';
    $sql = "SELECT $columns FROM inventory_items WHERE user_id=? AND status='PARTS'
        AND BINARY service_no=? AND BINARY COALESCE(batch_no,'')=? AND BINARY COALESCE(config_desc,'')=?";
    $params = [$owner, $sold['service_no'], (string)$sold['batch_no'], (string)$sold['config_desc']];
    if ($sold['part_origin_id']) {
        $sql .= ' AND COALESCE(part_origin_id,id)=?';
        $params[] = $sold['part_origin_id'];
    } elseif ($selected !== null) {
        $sql .= ' AND id=?';
        $params[] = $selected;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY id DESC' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function part_stock_sources(PDO $pdo, int $owner, array $sold, ?array $selection): array
{
    $origin = $sold['part_origin_id'];
    if (!$origin && !$selection) {
        throw new HttpException('此单没有关联原库存，请在已售配件中编辑，选择要扣减的库存行。', 409);
    }
    $selected = $origin ? null : positive_int_input($selection['id'], '来源库存');
    $rows = matching_part_stock($pdo, $owner, $sold, true, $selected);
    if (!$origin) {
        if (!$rows) throw new HttpException('所选来源已变化，请重新选择。', 409);
        require_expected_version($rows[0], positive_int_input($selection['version'], '来源版本'));
        $origin = $rows[0]['part_origin_id'] ?? $rows[0]['id'];
    }
    return [(int)$origin, $rows];
}

// Scale from the last explicitly priced sale, never from a rounded partial receipt.
function scaled_sale_receipt(array $sale, int $qty): float
{
    $basis = (int)($sale['sale_basis_qty'] ?? $sale['quantity']);
    $cents = (int)round(($sale['sale_basis_amount'] ?? $sale['collected_amount']) * 100);
    return bounded_money(intdiv($cents * $qty + intdiv($basis, 2), $basis) / 100, '收款金额');
}

/** Called under the tenant mutation lock. The caller saves the sold side in the same transaction. */
function resize_sold_part(PDO $pdo, int $owner, array $actor, array $sold, int $qty, ?array $selection = null): array
{
    $old = (int)$sold['quantity'];
    $delta = $qty - $old;
    if ($sold['status'] !== 'PARTS_SOLD' || !$delta || $qty < 1 || $qty > 100000) {
        throw new HttpException('已售配件数量无效。', 400);
    }
    $result = [
        'sale_basis_qty'=>$sold['sale_basis_qty'] ?? $old,
        'sale_basis_amount'=>$sold['sale_basis_amount'] ?? $sold['collected_amount'],
        'collected_amount'=>scaled_sale_receipt($sold, $qty),
    ];
    if ($delta < 0) {
        // An unlinked return starts its own lot. Never attach a later purchase to it.
        $origin = $sold['part_origin_id'] ?? $sold['id'];
        $result['part_origin_id'] = $origin;
        $back = ['collected_amount'=>round($sold['collected_amount'] - $result['collected_amount'], 2)];
        foreach (['cost_rmb','freight'] as $field) {
            $split = split_inventory_money($sold[$field], $old, $qty);
            $result[$field] = $split['dispatched'];
            $back[$field] = $split['remaining'];
        }
        $stmt = $pdo->prepare("INSERT INTO inventory_items
            (user_id,part_origin_id,service_no,batch_no,quantity,status,status_date,status_timestamp,config_desc,cost_rmb,freight,receiver,remarks,collected_amount)
            VALUES (?,?,?,?,?,'PARTS',CURRENT_DATE(),CURRENT_TIMESTAMP(),?,?,?,?,?,?)");
        $stmt->execute([$owner,$origin,$sold['service_no'],$sold['batch_no'],-$delta,$sold['config_desc'],
            $back['cost_rmb'],$back['freight'],$sold['receiver'],$sold['remarks'],$back['collected_amount']]);
        $id = (int)$pdo->lastInsertId();
        record_audit_event($pdo,$owner,$actor,'inventory.restock','inventory',$id,null,require_tenant_item($pdo,$id,$owner,true));
    } else {
        [$origin, $sources] = part_stock_sources($pdo, $owner, $sold, $selection);
        $result['part_origin_id'] = $origin;
        if (array_sum(array_column($sources,'quantity')) < $delta) {
            throw new HttpException('原批次可用库存不足，无法增加已售数量。', 409);
        }
        $result['cost_rmb'] = $sold['cost_rmb'];
        $result['freight'] = $sold['freight'];
        foreach ($sources as $source) {
            $id = (int)$source['id'];
            $count = (int)$source['quantity'];
            $take = min($count, $delta);
            $remaining = [];
            foreach (['cost_rmb','freight','collected_amount'] as $field) {
                $split = split_inventory_money($source[$field], $count, $take);
                $remaining[$field] = $split['remaining'];
                if ($field !== 'collected_amount') {
                    $result[$field] = bounded_money($result[$field] + $split['dispatched'], '配件总金额');
                }
            }
            if ($take === $count) {
                $pdo->prepare("DELETE FROM inventory_items WHERE id=? AND user_id=?")->execute([$id,$owner]);
                $after = null;
            } else {
                $pdo->prepare("UPDATE inventory_items SET quantity=?,cost_rmb=?,freight=?,collected_amount=?,row_version=row_version+1
                    WHERE id=? AND user_id=?")->execute([$count-$take,$remaining['cost_rmb'],$remaining['freight'],$remaining['collected_amount'],$id,$owner]);
                $after = require_tenant_item($pdo,$id,$owner,true);
            }
            // A consumed lot is a transfer, not a restorable deletion.
            record_audit_event($pdo,$owner,$actor,'inventory.allocate','inventory',$id,$source,$after);
            $delta -= $take;
            if (!$delta) break;
        }
    }
    return $result;
}

// Keep the reference through metadata edits, and start a new basis after an explicit reprice.
function sale_basis_for_write(array $before, array $values): array
{
    if (isset($values['sale_basis_qty'])) return [$values['sale_basis_qty'], $values['sale_basis_amount']];
    if ($before['status'] === 'PARTS_SOLD' && (float)$values['collected_amount'] === (float)$before['collected_amount']) {
        return [$before['sale_basis_qty'], $before['sale_basis_amount']];
    }
    return [null, null];
}
