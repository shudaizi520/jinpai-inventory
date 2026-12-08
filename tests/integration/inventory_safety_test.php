<?php
declare(strict_types=1);

require_once __DIR__ . '/api_endpoint_test.php';

function safety_import(string $baseUrl, array $rows, array &$cookies, string $csrf, ?string $requestId = null): array
{
    $headers = ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf];
    if ($requestId !== null) $headers[] = 'X-Inventory-Import-Id: ' . $requestId;
    return endpoint_json(endpoint_http_request($baseUrl . '/api_inventory.php?action=import', 'POST',
        json_encode($rows, JSON_THROW_ON_ERROR), $headers, $cookies));
}

function safety_import_reference(array $item): array
{
    return ['记录ID' => $item['id'], '记录版本' => $item['row_version']];
}

test('replaying an import with the same request ID does not open a second repair', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $row = ['编号'=>'RETRY-REPAIR', '状态'=>'售后维修', '操作'=>'新增维修', '备注'=>'first case'];
        $timestamp = (string) (time() * 1000);
        $first = $timestamp . '-' . str_repeat('a', 32);
        $second = $timestamp . '-' . str_repeat('b', 32);
        $result = safety_import($baseUrl, [$row], $cookies, $session['csrf'], $first);
        assert_same('success', $result['status']);
        assert_same($result, safety_import($baseUrl, [$row], $cookies, $session['csrf'], $first));
        assert_same('error', safety_import($baseUrl, [array_replace($row, ['备注'=>'different data'])], $cookies, $session['csrf'], $first)['status']);
        $expired = (string) ((time() - 86401) * 1000) . '-' . str_repeat('c', 32);
        assert_same('error', safety_import($baseUrl, [$row], $cookies, $session['csrf'], $expired)['status']);
        assert_same('success', safety_import($baseUrl, [$row], $cookies, $session['csrf'], $second)['status']);
        assert_same(2, (int) $pdo->query("SELECT COUNT(*) FROM inventory_items WHERE service_no='RETRY-REPAIR'")->fetchColumn());
    });
});

test('import handles service number zero and rolls back when a referenced row has no number', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,status) VALUES (10,'0','US')");
        $zero = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='0'")->fetch();
        $updated = ['服务编号'=>'', '编号'=>'0', '状态'=>'美国仓', '备注'=>'updated'] + safety_import_reference($zero);
        assert_same('success', safety_import($baseUrl, [$updated], $cookies, $session['csrf'])['status']);
        assert_same('updated', $pdo->query("SELECT remarks FROM inventory_items WHERE id=" . (int) $zero['id'])->fetchColumn());
        $rows = [['编号'=>'ROLLBACK-IMPORT', '状态'=>'美国仓'],
            safety_import_reference($pdo->query("SELECT * FROM inventory_items WHERE id=" . (int) $zero['id'])->fetch())];
        assert_same('error', safety_import($baseUrl, $rows, $cookies, $session['csrf'])['status']);
        assert_same(0, (int) $pdo->query("SELECT COUNT(*) FROM inventory_items WHERE service_no='ROLLBACK-IMPORT'")->fetchColumn());
    });
});

test('the three warehouse workflows remain separate and parts keep dedicated dispatch and return', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $data) use ($baseUrl, &$cookies, $session): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,quantity,status) VALUES (10,'REPAIR-FLOW',1,'REPAIR')");
        $part = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        $computer = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='US'")->fetch();
        $repair = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='REPAIR'")->fetch();
        $save = fn (array $item, string $target) => [
            'action'=>'save', 'id'=>$item['id'], 'row_version'=>$item['row_version'], 'status'=>$target,
            'service_no'=>$item['service_no'], 'quantity'=>1, 'receiver'=>'test buyer', 'collected_amount'=>100,
        ];
        assert_same('error', $post($save($part, 'CN_WH'))['status']);
        $pdo->exec("UPDATE inventory_items SET quantity=1, receiver='test buyer', collected_amount=100 WHERE id=" . (int) $part['id']);
        $before = $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll();
        foreach ([[$part, 'CN_WH'], [$computer, 'PARTS'], [$part, 'REPAIR'], [$repair, 'PARTS'],
            [$computer, 'REPAIR'], [$repair, 'CN_WH'], [$part, 'PARTS_SOLD']] as [$item, $target]) {
            assert_same('error', $post($save($item, $target))['status']);
            assert_same('error', $post(['action'=>'update_status', 'id'=>$item['id'], 'row_version'=>$item['row_version'], 'status'=>$target])['status']);
            assert_same('error', $post(['action'=>'batch_update_status', 'ids'=>(string)$item['id'],
                'versions'=>json_encode([$item['id']=>$item['row_version']]), 'status'=>$target])['status']);
            assert_same('error', safety_import($baseUrl, [
                ['编号'=>$item['service_no'], '状态'=>['CN_WH'=>'国内仓', 'PARTS'=>'零配件仓', 'PARTS_SOLD'=>'已售配件', 'REPAIR'=>'售后维修'][$target]]
                    + safety_import_reference($item),
            ], $cookies, $session['csrf'])['status']);
        }
        assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll());

        assert_same('success', $post($save($repair, 'REPAIR_DONE'))['status']);
        assert_same('success', $post(['action'=>'update_status', 'id'=>$computer['id'], 'row_version'=>$computer['row_version'], 'status'=>'TRANSIT'])['status']);
        assert_same('success', $post(['action'=>'dispatch_part', 'id'=>$part['id'], 'row_version'=>$part['row_version'],
            'dispatch_qty'=>1, 'receiver'=>'test buyer', 'unit_collected'=>100])['status']);
        $sale = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS_SOLD'")->fetch();
        assert_same('error', $post($save($sale, 'PARTS'))['status']);
        assert_same('success', $post(['action'=>'batch_update_status', 'ids'=>(string)$sale['id'],
            'versions'=>json_encode([$sale['id']=>$sale['row_version']]), 'status'=>'PARTS'])['status']);
        assert_same('PARTS', $pdo->query("SELECT status FROM inventory_items WHERE id=" . (int) $sale['id'])->fetchColumn());
    });
});

test('versioned spreadsheets cannot overwrite a newer edit and old sheets need a version to make changes', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $part = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        $old = ['编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '成本'=>300] + safety_import_reference($part);
        $updated = ['备注'=>'newer edit', '成本'=>150] + $old;
        assert_same('success', safety_import($baseUrl, [$updated], $cookies, $session['csrf'])['status']);
        $before = $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll();
        assert_same('error', safety_import($baseUrl, [['编号'=>'NEW-PART', '状态'=>'零配件仓'], $old], $cookies, $session['csrf'])['status']);
        unset($old['记录ID'], $old['记录版本']);
        assert_same('error', safety_import($baseUrl, [$old], $cookies, $session['csrf'])['status']);
        assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll());
    });
});

test('legacy rounded prices preserve the original total and reject boolean quantities', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE inventory_items SET cost_rmb=100, freight=5.35, quantity=2, collected_amount=0.01 WHERE user_id=10 AND status='PARTS'");
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $legacy = ['编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '数量'=>2, '单件成本'=>50, '单件运费'=>2.67, '单件收款金额'=>0.01];
        $before = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        assert_same('success', safety_import($baseUrl, [$legacy], $cookies, $session['csrf'])['status']);
        $legacy['数量'] = true;
        $legacy += safety_import_reference($before);
        assert_same('error', safety_import($baseUrl, [$legacy], $cookies, $session['csrf'])['status']);
        assert_same($before, $pdo->query("SELECT * FROM inventory_items WHERE id=" . (int) $before['id'])->fetch());
        $exactChange = ['编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '单件收款金额'=>0] + safety_import_reference($before);
        assert_same('success', safety_import($baseUrl, [$exactChange], $cookies, $session['csrf'])['status']);
        assert_same('0.00', $pdo->query("SELECT collected_amount FROM inventory_items WHERE id=" . (int) $before['id'])->fetchColumn());
    });
});

test('only parts support multiple units, main-flow numbers are unique and repairs can repeat', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        foreach (['国内仓', '售后维修'] as $status) {
            assert_same('error', safety_import($baseUrl, [['编号'=>'INVALID-QTY', '状态'=>$status, '数量'=>2]], $cookies, $session['csrf'])['status']);
        }
        $mainDuplicate = ['action'=>'save', 'service_no'=>'OWNER-A-ITEM', 'status'=>'CN_WH', 'quantity'=>1];
        assert_same('error', endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $mainDuplicate, $cookies, $session['csrf']))['status']);
        $part = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        $move = ['action'=>'update_status', 'id'=>$part['id'], 'row_version'=>$part['row_version'], 'status'=>'CN_WH'];
        assert_same('error', endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $move, $cookies, $session['csrf']))['status']);
        $repairs = [
            ['编号'=>'OWNER-A-ITEM', '状态'=>'售后维修', '操作'=>'新增维修', '备注'=>'first repair'],
            ['编号'=>'OWNER-A-ITEM', '状态'=>'维修完毕', '操作'=>'新增维修', '备注'=>'second repair'],
        ];
        assert_same('success', safety_import($baseUrl, $repairs, $cookies, $session['csrf'])['status']);
        $repair = $pdo->query("SELECT * FROM inventory_items WHERE status='REPAIR' AND service_no='OWNER-A-ITEM'")->fetch();
        $edit = ['编号'=>'OWNER-A-ITEM', '状态'=>'维修完毕', '备注'=>'first completed'] + safety_import_reference($repair);
        assert_same('success', safety_import($baseUrl, [$edit], $cookies, $session['csrf'])['status']);
        assert_same(['first completed', 'second repair'], $pdo->query("SELECT remarks FROM inventory_items WHERE status='REPAIR_DONE' AND service_no='OWNER-A-ITEM' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        assert_same(1, (int) $pdo->query("SELECT COUNT(*) FROM inventory_items WHERE status='US' AND service_no='OWNER-A-ITEM'")->fetchColumn());
    });
});

test('import trims known warehouses and preserves blank stock fields on existing rows', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE inventory_items SET status='CN_WH' WHERE service_no='OWNER-A-ITEM'");
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $computer = fn () => $pdo->query("SELECT * FROM inventory_items WHERE service_no='OWNER-A-ITEM'")->fetch();
        $partBefore = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART'")->fetch();
        $result = safety_import($baseUrl, [
            ['服务编号'=>'OWNER-A-ITEM', '状态'=>' 国内仓 ', '备注'=>'warehouse'] + safety_import_reference($computer()),
            ['服务编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '数量'=>' ', '备注'=>'stock'] + safety_import_reference($partBefore),
            ['服务编号'=>'NEW-STOCK'],
            ['服务编号'=>'TEMPLATE-STOCK', '状态'=>'美国仓'],
        ], $cookies, $session['csrf']);
        assert_same('success', $result['status']);
        $result = safety_import($baseUrl, [
            ['服务编号'=>'OWNER-A-ITEM', '状态'=>'', '备注'=>'keep warehouse'] + safety_import_reference($computer()),
        ], $cookies, $session['csrf']);
        assert_same('success', $result['status']);
        assert_same('CN_WH', $computer()['status']);
        $part = $pdo->query("SELECT quantity, cost_rmb, remarks FROM inventory_items WHERE service_no='OWNER-A-PART'")->fetch();
        assert_same(3, (int) $part['quantity']);
        assert_same('300.00', $part['cost_rmb']);
        assert_same('stock', $part['remarks']);
        assert_same(2, (int) $pdo->query("SELECT COUNT(*) FROM inventory_items WHERE service_no IN ('NEW-STOCK', 'TEMPLATE-STOCK') AND status='US' AND quantity=1")->fetchColumn());
    });
});

test('an unknown warehouse aborts import without committing earlier rows', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $before = $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll();
        $result = safety_import($baseUrl, [
            ['服务编号'=>'NEW-STOCK', '状态'=>'美国'],
            ['服务编号'=>'OWNER-A-ITEM', '状态'=>'国内仓库'],
        ], $cookies, $session['csrf']);
        assert_same('error', $result['status']);
        assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll());
    });
});

test('import prefers exact totals and still supports workbooks with only unit prices', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $part = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        $result = safety_import($baseUrl, [
            ['服务编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '数量'=>3,
                '成本'=>100, '运费'=>2, '收款金额'=>0, '单件成本'=>33.33, '单件运费'=>0.67, '单件收款金额'=>1] + safety_import_reference($part),
            ['服务编号'=>'PART-LEGACY', '状态'=>'零配件仓', '数量'=>3,
                '单件成本'=>20, '单件运费'=>1.50, '单件收款金额'=>22],
        ], $cookies, $session['csrf']);
        assert_same('success', $result['status']);
        assert_same(['100.00', '2.00', '0.00'], $pdo->query("SELECT cost_rmb, freight, collected_amount FROM inventory_items WHERE service_no='OWNER-A-PART'")->fetch(PDO::FETCH_NUM));
        assert_same(['60.00', '4.50', '66.00'], $pdo->query("SELECT cost_rmb, freight, collected_amount FROM inventory_items WHERE service_no='PART-LEGACY'")->fetch(PDO::FETCH_NUM));
    });
});

test('parts import updates remaining stock without overwriting a partial sale', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $item = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART'")->fetch();
        $result = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', [
            'action'=>'dispatch_part', 'id'=>$item['id'], 'row_version'=>$item['row_version'],
            'dispatch_qty'=>1, 'receiver'=>'test-customer', 'unit_collected'=>150,
        ], $cookies, $session['csrf']));
        assert_same('success', $result['status']);
        $sale = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS_SOLD'")->fetch();
        $remaining = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        $result = safety_import($baseUrl, [['服务编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '数量'=>5] + safety_import_reference($remaining)], $cookies, $session['csrf']);
        assert_same('success', $result['status']);
        assert_same($sale, $pdo->query("SELECT * FROM inventory_items WHERE id=" . (int)$sale['id'])->fetch(), 'Sale history changed');
        assert_same(5, (int)$pdo->query("SELECT quantity FROM inventory_items WHERE id=" . (int)$item['id'])->fetchColumn());
        assert_same(2, (int)$pdo->query("SELECT COUNT(*) FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART'")->fetchColumn());
    });
});

test('restocking a sold-out part creates stock without changing the sale', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE inventory_items SET status='PARTS_SOLD', receiver='test-customer', collected_amount=450 WHERE user_id=10 AND service_no='OWNER-A-PART'");
        $sale = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART'")->fetch();
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $result = safety_import($baseUrl, [['服务编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '数量'=>5]], $cookies, $session['csrf']);
        assert_same('success', $result['status']);
        assert_same($sale, $pdo->query("SELECT * FROM inventory_items WHERE id=" . (int)$sale['id'])->fetch());
        assert_same(5, (int)$pdo->query("SELECT quantity FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART' AND status='PARTS'")->fetchColumn());
    });
});

test('ambiguous parts import rejects the entire file without guessing a record', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,quantity,status) VALUES (10,'OWNER-A-PART',4,'PARTS')");
        $before = $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll();
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $result = safety_import($baseUrl, [
            ['服务编号'=>'SHOULD-ROLL-BACK', '状态'=>'美国', '数量'=>1],
            ['服务编号'=>'OWNER-A-PART', '状态'=>'零配件仓', '数量'=>5],
        ], $cookies, $session['csrf']);
        assert_same('error', $result['status']);
        assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll());
    });
});

test('every status-changing entry point enforces source and destination financial locks', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->prepare('UPDATE users SET lock_tab_sold=1, lock_password=? WHERE id=10')->execute([password_hash('FinanceVault12!', PASSWORD_DEFAULT)]);
        $pdo->exec('UPDATE users SET perm_finance=1 WHERE id=11');
        $pdo->exec("UPDATE inventory_items SET status_date=CURRENT_DATE() WHERE user_id=10 AND status='SOLD'");
        $pdo->exec("UPDATE inventory_items SET receiver='test-customer' WHERE user_id=10 AND service_no='OWNER-A-ITEM'");
        $session = endpoint_login($baseUrl, 'endpoint-worker-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $sold = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-SOLD'")->fetch();
        $before = $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll();
        $save = ['action'=>'save', 'id'=>$sold['id'], 'row_version'=>$sold['row_version'],
            'service_no'=>$sold['service_no'], 'quantity'=>1, 'status'=>'CN_WH', 'receiver'=>'test-customer'];
        foreach ([
            ['action'=>'update_status', 'id'=>$sold['id'], 'row_version'=>$sold['row_version'], 'status'=>'CN_WH'],
            ['action'=>'batch_update_status', 'ids'=>(string)$sold['id'], 'versions'=>json_encode([$sold['id']=>1]), 'status'=>'CN_WH'],
            $save,
        ] as $request) {
            $response = endpoint_form_request($baseUrl . '/api_inventory.php', $request, $cookies, $session['csrf']);
            $result = endpoint_json($response);
            assert_same('error', $result['status'], $request['action'] . ' bypassed the financial lock');
            assert_same(403, $response['status']);
            assert_same('FINANCIAL_LOCKED', $result['code'] ?? null);
        }
        $result = safety_import($baseUrl, [['服务编号'=>'OWNER-A-SOLD', '状态'=>'国内仓', '数量'=>1] + safety_import_reference($sold)], $cookies, $session['csrf']);
        assert_same('error', $result['status'], 'Import bypassed the source lock');
        assert_same('FINANCIAL_LOCKED', $result['code']);
        $stock = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-ITEM'")->fetch();
        $response = endpoint_form_request($baseUrl . '/api_inventory.php', [
            'action'=>'update_status', 'id'=>$stock['id'], 'row_version'=>1, 'status'=>'SOLD',
        ], $cookies, $session['csrf']);
        $result = endpoint_json($response);
        assert_same('error', $result['status'], 'Destination lock was not enforced');
        assert_same(403, $response['status']);
        assert_same('FINANCIAL_LOCKED', $result['code'] ?? null);
        assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll());

        $unlock = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', ['action'=>'verify_lock', 'pwd'=>'FinanceVault12!'], $cookies, $session['csrf']));
        assert_same('success', $unlock['status']);
        $result = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', [
            'action'=>'update_status', 'id'=>$sold['id'], 'row_version'=>1, 'status'=>'CN_WH',
        ], $cookies, $session['csrf']));
        assert_same('success', $result['status'], 'A properly unlocked transition must remain available');
    });
});

test('single and batch transitions reject collisions with existing main-flow service numbers', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,quantity,status) VALUES (10,'owner-a-item',1,'TRANSIT')");
        $duplicateId = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,quantity,status) VALUES (10,'UNIQUE-COMPUTER',1,'TRANSIT')");
        $uniqueId = (int)$pdo->lastInsertId();
        $before = $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll();
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        foreach ([
            ['action'=>'update_status', 'id'=>$duplicateId, 'row_version'=>1, 'status'=>'CN_WH'],
            ['action'=>'batch_update_status', 'ids'=>"$uniqueId,$duplicateId", 'versions'=>json_encode([$uniqueId=>1,$duplicateId=>1]), 'status'=>'CN_WH'],
        ] as $request) {
            $result = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $request, $cookies, $session['csrf']));
            assert_same('error', $result['status']);
            assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll(), 'Conflicting batch was not atomic');
        }
        $conflicting = ['编号'=>'owner-a-item', '状态'=>'国内仓', '记录ID'=>$duplicateId, '记录版本'=>1];
        assert_same('error', safety_import($baseUrl, [$conflicting], $cookies, $session['csrf'])['status']);
        assert_same($before, $pdo->query('SELECT * FROM inventory_items ORDER BY id')->fetchAll());
    });
});

test('batch transitions reject duplicate incoming service numbers using database collation', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,quantity,status) VALUES (10,'SAME-COMPUTER',1,'US'), (10,'same-computer',1,'TRANSIT')");
        $items = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='SAME-COMPUTER' ORDER BY id")->fetchAll();
        $ids = array_column($items, 'id');
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $result = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', [
            'action'=>'batch_update_status', 'ids'=>implode(',', $ids), 'versions'=>json_encode(array_fill_keys($ids,1)), 'status'=>'CN_WH',
        ], $cookies, $session['csrf']));
        assert_same('error', $result['status']);
        assert_same($items, $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND service_no='SAME-COMPUTER' ORDER BY id")->fetchAll());
    });
});

test('valid transitions keep their own record and ignore other tenants service numbers', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("INSERT INTO inventory_items (user_id,service_no,quantity,status) VALUES (10,'OWNER-B-ITEM',1,'US')");
        $id = (int)$pdo->lastInsertId();
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        foreach (['CN_WH','TRANSIT'] as $index=>$status) {
            $result = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', [
                'action'=>'update_status', 'id'=>$id, 'row_version'=>$index+1, 'status'=>$status,
            ], $cookies, $session['csrf']));
            assert_same('success', $result['status']);
        }
        assert_same('US', $pdo->query("SELECT status FROM inventory_items WHERE user_id=20 AND service_no='OWNER-B-ITEM'")->fetchColumn());
    });
});

test('retrying a masked save after unlocking preserves unavailable financial fields', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec('UPDATE users SET lock_tab_sold=1 WHERE id=10');
        $pdo->exec("UPDATE inventory_items SET status_date=CURRENT_DATE() WHERE user_id=10 AND status='SOLD'");
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $items = endpoint_json(endpoint_http_request($baseUrl . '/api_inventory.php?action=list&status=SOLD', 'GET', null, [], $cookies));
        $item = $items['data'][0];
        assert_same('***', $item['cost_rmb']);
        $request = ['action'=>'save', 'id'=>$item['id'], 'row_version'=>$item['row_version'],
            'service_no'=>$item['service_no'], 'quantity'=>1, 'status'=>'CN_WH', 'receiver'=>'test-customer',
            'cost_rmb'=>0, 'freight'=>0, 'collected_amount'=>0, 'preserve_finance'=>'1'];
        assert_same(403, endpoint_form_request($baseUrl . '/api_inventory.php', $request, $cookies, $session['csrf'])['status']);
        assert_same('success', endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', ['action'=>'verify_lock', 'pwd'=>''], $cookies, $session['csrf']))['status']);
        assert_same('success', endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $request, $cookies, $session['csrf']))['status']);
        $after = $pdo->query('SELECT cost_rmb,freight,collected_amount FROM inventory_items WHERE id=' . (int)$item['id'])->fetch();
        assert_same(['cost_rmb'=>'400.00', 'freight'=>'40.00', 'collected_amount'=>'500.00'], $after);
    });
});
