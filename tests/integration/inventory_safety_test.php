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

        $rows[1] = ['服务编号'=>' ', '配置'=>'有数据但无编号', '数量'=>1];
        assert_same('error', safety_import($baseUrl, $rows, $cookies, $session['csrf'])['status']);
        assert_same(0, (int) $pdo->query("SELECT COUNT(*) FROM inventory_items WHERE service_no='ROLLBACK-IMPORT'")->fetchColumn());
        $rows[1] = ['服务编号'=>' ', '配置'=>''];
        assert_same('success', safety_import($baseUrl, $rows, $cookies, $session['csrf'])['status']);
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

test('staff can move complete sales without a financial grant, while costs stay hidden and amounts remain unchanged', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE users SET lock_tab_sold=1, lock_tab_cn=1 WHERE id=10");
        $pdo->exec("UPDATE inventory_items SET status='CN_WH', receiver='buyer' WHERE user_id=10 AND service_no='OWNER-A-ITEM'");
        $session = endpoint_login($baseUrl, 'endpoint-worker-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $data) use ($baseUrl, &$cookies, $session): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        $read = function (string $status) use ($baseUrl, &$cookies): array {
            return endpoint_json(endpoint_http_request($baseUrl . '/api_inventory.php?action=list&status=' . $status, 'GET', null, [], $cookies));
        };
        $row = $read('CN_WH')['data'][0];
        assert_same('***', $row['cost_rmb']);
        assert_same('100.00', $row['collected_amount']);
        assert_same('1.00', $row['freight']);
        $id = (int)$row['id'];
        $get = fn () => $pdo->query("SELECT * FROM inventory_items WHERE id=$id")->fetch();
        $money = fn () => array_intersect_key($get(), array_flip(['cost_rmb','freight','collected_amount']));
        $before = $money();
        $move = ['action'=>'update_status','id'=>$id,'status'=>'SOLD','row_version'=>1];
        assert_same('success', $post($move)['status']);
        assert_same('SOLD', $get()['status']);
        $list = $read('SOLD');
        assert_same(false, $list['finance_unlocked']);
        foreach (['profit','cost_rmb'] as $key) assert_same('***', $list['data'][0][$key]);
        assert_same('***', $list['summary']['tp']);
        assert_same('error', $post($move)['status']);
        $batch = ['action'=>'batch_update_status','ids'=>(string)$id,'status'=>'CN_WH','versions'=>json_encode([$id=>2])];
        assert_same('success', $post($batch)['status']);
        assert_same('CN_WH', $get()['status']);
        assert_same('success', $post(array_replace($batch,['versions'=>json_encode([$id=>3]), 'status'=>'SOLD']))['status']);
        assert_same('success', $post(['action'=>'save', 'id'=>$id, 'row_version'=>4, 'status'=>'CN_WH',
            'service_no'=>$row['service_no'], 'quantity'=>1, 'receiver'=>'buyer', 'preserve_cost'=>'1'])['status']);
        $import = ['编号'=>$row['service_no'],'状态'=>'已售'] + safety_import_reference($get());
        assert_same('success', safety_import($baseUrl, [$import], $cookies, $session['csrf'])['status']);
        assert_same('SOLD', $get()['status']);
        assert_same($before, $money());
        assert_same(false, $read('SOLD')['finance_unlocked']);
    });
});

test('sale transitions still require edit, warehouse access and complete sale details', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE users SET lock_tab_sold=1 WHERE id=10");
        $pdo->exec("UPDATE inventory_items SET status='CN_WH', receiver='buyer' WHERE user_id=10 AND service_no='OWNER-A-ITEM'");
        $id = (int)$pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='CN_WH'")->fetchColumn();
        $session = endpoint_login($baseUrl, 'endpoint-worker-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $data) use ($baseUrl, &$cookies, $session): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        $move = ['action'=>'update_status','id'=>$id,'status'=>'SOLD','row_version'=>1];
        foreach (['perm_edit','perm_tab_cn','perm_tab_sold'] as $permission) {
            $pdo->exec("UPDATE users SET $permission=0 WHERE id=11");
            assert_same('error', $post($move)['status']);
            $import = ['编号'=>'OWNER-A-ITEM','状态'=>'已售','记录ID'=>$id,'记录版本'=>1];
            assert_same('error', safety_import($baseUrl, [$import], $cookies, $session['csrf'])['status']);
            $pdo->exec("UPDATE users SET $permission=1 WHERE id=11");
        }
        foreach (["receiver='   '", "receiver='buyer', collected_amount=0"] as $update) {
            $pdo->exec("UPDATE inventory_items SET $update WHERE id=$id");
            $list = endpoint_json(endpoint_http_request($baseUrl.'/api_inventory.php?action=list&status=CN_WH', 'GET', null, [], $cookies));
            assert_same('***', $list['data'][0]['cost_rmb']);
            assert_same('error', $post($move)['status']);
            assert_same('error', $post(['action'=>'batch_update_status','ids'=>(string)$id,'versions'=>json_encode([$id=>1]),'status'=>'SOLD'])['status']);
        }
        assert_same('CN_WH', $pdo->query("SELECT status FROM inventory_items WHERE id=$id")->fetchColumn());
    });
});

test('a protected financial change still requires verification but an unchanged sale does not', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE users SET lock_tab_sold=1 WHERE id=10");
        $pdo->exec("UPDATE inventory_items SET status='CN_WH', receiver='buyer' WHERE user_id=10 AND service_no='OWNER-A-ITEM'");
        $row = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='CN_WH'")->fetch();
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $save = ['action'=>'save','id'=>$row['id'],'service_no'=>$row['service_no'],'status'=>'SOLD','row_version'=>1,
            'receiver'=>'buyer','quantity'=>1,'cost_rmb'=>10,'freight'=>1,'collected_amount'=>100];
        $post = function (array $data) use ($baseUrl, &$cookies, $session): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        assert_same('FINANCIAL_LOCKED', $post(array_replace($save,['cost_rmb'=>12]))['code']);
        $import = ['编号'=>$row['service_no'],'状态'=>'已售','成本'=>12] + safety_import_reference($row);
        assert_same('FINANCIAL_LOCKED', safety_import($baseUrl, [$import], $cookies, $session['csrf'])['code']);
        assert_same('success', $post(array_replace($save, ['freight'=>3.15, 'collected_amount'=>230.09]))['status']);
        $list = endpoint_json(endpoint_http_request($baseUrl.'/api_inventory.php?action=list&status=SOLD', 'GET', null, [], $cookies));
        assert_same(false, $list['finance_unlocked']);
        assert_same('***', $list['data'][0]['profit']);
        assert_same('3.15', $list['data'][0]['freight']);
        assert_same('230.09', $list['data'][0]['collected_amount']);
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

test('a masked save without unlocking preserves unavailable financial fields', function (): void {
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
        assert_same('success', endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $request, $cookies, $session['csrf']))['status']);
        $after = $pdo->query('SELECT cost_rmb,freight,collected_amount FROM inventory_items WHERE id=' . (int)$item['id'])->fetch();
        assert_same(['cost_rmb'=>'400.00', 'freight'=>'40.00', 'collected_amount'=>'500.00'], $after);
    });
});

test('sold parts resize and partial returns conserve stock and cents within the dispatch lot', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $data) use ($baseUrl, &$cookies, $session): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        $pdo->exec("UPDATE inventory_items SET cost_rmb=100, freight=10 WHERE user_id=10 AND status='PARTS'");
        $item = $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetch();
        assert_same('success', $post(['action'=>'dispatch_part','id'=>$item['id'],'row_version'=>1,
            'dispatch_qty'=>2,'receiver'=>'buyer','unit_collected'=>'79.90'])['status']);
        $sale = fn () => $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS_SOLD'")->fetch();
        $resize = function (int $n) use ($sale,$post): array {
            $row = $sale();
            return $post(['action'=>'save','id'=>$row['id'],'row_version'=>$row['row_version'],'service_no'=>$row['service_no'],
                'status'=>'PARTS_SOLD','quantity'=>$n,'receiver'=>'buyer','collected_amount'=>79.90*$n]);
        };
        $balance = function (int $sold) use ($pdo): void {
            $s = $pdo->query("SELECT SUM(quantity),SUM(IF(status='PARTS_SOLD',quantity,0)),SUM(cost_rmb),SUM(freight)
                FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART'")->fetch(PDO::FETCH_NUM);
            assert_same(['3',(string)$sold,'100.00','10.00'],array_map('strval',$s));
        };
        $return = ['action'=>'update_status','id'=>$sale()['id'],'row_version'=>1,'status'=>'PARTS','return_qty'=>1];
        assert_same('error',$post(['return_qty'=>3]+$return)['status']);
        assert_same('success',$post($return)['status'],'return');
        $balance(1);
        assert_same('79.90',$sale()['collected_amount']);
        assert_same('error',$post($return)['status'],'return');
        assert_same('success',$resize(3)['status'],'increase');
        $balance(3);
        assert_same('success',$resize(1)['status'],'decrease');
        $balance(1);
        $pdo->exec("INSERT INTO inventory_items(user_id,service_no,status,quantity) VALUES (10,'OWNER-A-PART','PARTS',20)");
        $before = $pdo->query("SELECT * FROM inventory_items ORDER BY id")->fetchAll();
        assert_same('error',$resize(4)['status']);
        assert_same($before,$pdo->query("SELECT * FROM inventory_items ORDER BY id")->fetchAll());
        assert_same('success',$resize(3)['status'],'increase');
        assert_same('100.00',$sale()['cost_rmb']);
        assert_same('10.00',$sale()['freight']);
    });
});

test('cross-month returns preserve original profit, reverse it this month and keep resale separate', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE users SET lock_tab_sold=0 WHERE id=10");
        $pdo->exec("UPDATE inventory_items SET status_date=DATE_SUB(CURRENT_DATE(),INTERVAL 1 MONTH) WHERE user_id=10 AND status='SOLD'");
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $data) use ($baseUrl, &$cookies, $session): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        $list = function (string $filter='') use ($baseUrl,&$cookies): array {
            return endpoint_json(endpoint_http_request($baseUrl.'/api_inventory.php?action=list&status=SOLD'.$filter, 'GET',null,[],$cookies))['summary'];
        };
        $id = $pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='SOLD'")->fetchColumn();
        $old = $pdo->query("SELECT DATE_FORMAT(CURRENT_DATE() - INTERVAL 1 MONTH,'%Y年%m月')")->fetchColumn();
        $now = $pdo->query("SELECT DATE_FORMAT(CURRENT_DATE(),'%Y年%m月')")->fetchColumn();
        assert_same('success',$post(['action'=>'update_status','id'=>$id,'row_version'=>1,'status'=>'CN_WH','return_expense'=>'5.50'])['status']);
        $s = $list();
        assert_same(60,(int)$s['months'][$old]['profit']);
        assert_same(-60,(int)$s['months'][$now]['profit']);
        assert_same(1,$s['months'][$now]['returned']);
        assert_same('405.50',$pdo->query("SELECT cost_rmb FROM inventory_items WHERE id=$id")->fetchColumn());
        assert_same('40.00',$pdo->query("SELECT freight FROM inventory_items WHERE id=$id AND status='CN_WH'")->fetchColumn());
        assert_same(0,(int)$s['tp']);
        assert_same(60,(int)$list('&dateFilter='.rawurlencode($old))['tp']);
        assert_same([], $list('&keyword=NOT-FOUND')['months']);
        assert_same('success',$post(['action'=>'save','id'=>$id,'row_version'=>2,'service_no'=>'OWNER-A-SOLD',
            'status'=>'SOLD','quantity'=>1,'receiver'=>'new','collected_amount'=>550,'freight'=>40])['status']);
        $s = $list();
        assert_same(60,(int)$s['months'][$old]['profit']);
        assert_same(44.5,$s['months'][$now]['profit']);
        assert_same(104.5,$s['tp']);
        assert_same('success',$post(['action'=>'batch_update_status','ids'=>(string)$id,
            'versions'=>json_encode([$id=>3]),'status'=>'CN_WH'])['status']);
        assert_same(-60,(int)$list()['months'][$now]['profit']);
        assert_same(2,$list()['months'][$now]['returned']);
        // Historical fees already expensed by older releases still reduce that period's profit.
        $pdo->exec("UPDATE inventory_sale_adjustments SET expense=3.25 WHERE entry_kind='movement' AND user_id=10 LIMIT 1");
        assert_same(-3.25,$list()['tp']);
    });
});

test('legacy sold lots require a unique source and spreadsheet returns use the same monthly allocation', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE users SET lock_tab_parts_sold=0 WHERE id=10");
        $pdo->exec("UPDATE inventory_items SET batch_no='B' WHERE user_id=10 AND status='PARTS'");
        $pdo->exec("INSERT INTO inventory_items(user_id,service_no,status,batch_no,quantity,cost_rmb,freight,receiver,collected_amount,status_date)
            VALUES (10,'OWNER-A-PART','PARTS_SOLD','B',2,10.01,2.01,'A',20,DATE_SUB(CURRENT_DATE(), INTERVAL 1 MONTH)),
                   (10,'OWNER-A-PART','PARTS','B',5,50,20,'',0,CURRENT_DATE())");
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $sale = fn () => $pdo->query("SELECT * FROM inventory_items WHERE user_id=10 AND status='PARTS_SOLD'")->fetch();
        $import = function (int $n) use ($sale, $baseUrl, &$cookies, $session): array {
            return safety_import($baseUrl, [['编号'=>'OWNER-A-PART','状态'=>'已售配件','数量'=>$n]+safety_import_reference($sale())], $cookies, $session['csrf']);
        };
        assert_same('error',$import(3)['status']);
        assert_same(2, (int)$sale()['quantity']);
        assert_same('success',$import(1)['status']);
        assert_same('5.01',$sale()['cost_rmb']);
        assert_same('1.01',$sale()['freight']);
        $url = $baseUrl.'/api_inventory.php?action=list&status=PARTS_SOLD';
        $s = endpoint_json(endpoint_http_request($url, 'GET', null, [], $cookies))['summary'];
        $old = $pdo->query("SELECT DATE_FORMAT(CURRENT_DATE() - INTERVAL 1 MONTH,'%Y年%m月')")->fetchColumn();
        $now = $pdo->query("SELECT DATE_FORMAT(CURRENT_DATE(),'%Y年%m月')")->fetchColumn();
        assert_same(7.98,$s['months'][$old]['profit']);
        assert_same(-4,(int)$s['months'][$now]['profit']);
        assert_same(3.98,$s['tp']);
        assert_same('success',$import(2)['status']);
        assert_same('10.01',$sale()['cost_rmb']);
        assert_same('2.01',$sale()['freight']);
        $s = endpoint_json(endpoint_http_request($url, 'GET', null, [], $cookies))['summary'];
        assert_same(7.98,$s['months'][$old]['profit']);
        assert_same(0,(int)$s['months'][$now]['profit']);
        assert_same(1,$s['months'][$now]['returned']);
    });
});

test('manual sales never infer stock from one matching purchase and require a current selection', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $fields) use ($session, $baseUrl, &$cookies) {
            return endpoint_json(endpoint_form_request($baseUrl.'/api_inventory.php', $fields, $cookies, $session['csrf']));
        };
        $pdo->exec("INSERT INTO inventory_items(user_id,service_no,status,quantity,cost_rmb,freight,receiver,collected_amount,status_date)
            VALUES (10,'OWNER-A-PART','PARTS_SOLD',2,40,1,'A',100,CURRENT_DATE())");
        $id = (int)$pdo->lastInsertId();
        $stock = (int)$pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetchColumn();
        $save = ['action'=>'save','service_no'=>'OWNER-A-PART','id'=>$id,'row_version'=>1,'status'=>'PARTS_SOLD','quantity'=>3,'receiver'=>'A'];
        assert_same('error',$post($save)['status']);
        $options = $post(['action'=>'part_sources','id'=>$id,'row_version'=>1])['data'];
        assert_same([$stock],array_map('intval',array_column($options,'id')));
        assert_false(isset($options[0]['cost_rmb']));
        assert_same('error',$post($save+['source_id'=>$stock,'source_version'=>2])['status']);
        assert_same('error',$post($save+['source_id'=>$id,'source_version'=>1])['status']);
        assert_same(3,(int)$pdo->query("SELECT quantity FROM inventory_items WHERE id=$stock")->fetchColumn());
        assert_same('success',$post($save+['source_id'=>$stock,'source_version'=>1])['status']);
        assert_same(2,(int)$pdo->query("SELECT quantity FROM inventory_items WHERE id=$stock")->fetchColumn());
        assert_same($stock,(int)$pdo->query("SELECT part_origin_id FROM inventory_items WHERE id=$id")->fetchColumn());
    });
});

test('restoring quantities preserves the original receipt after repeated rounding, including spreadsheet changes', function (): void {
    endpoint_database(function (PDO $pdo,string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        foreach ([[3,'100.00',2],[100,'999.50',1]] as [$qty,$amount,$keep]) {
            $pdo->exec("INSERT INTO inventory_items(user_id,service_no,status,quantity,cost_rmb,freight,receiver,collected_amount,status_date)
                VALUES(10,'odd-$qty','PARTS_SOLD',$qty,60.01,5.01,'A',$amount,DATE_SUB(CURRENT_DATE(),INTERVAL 1 MONTH))");
            $id = (int)$pdo->lastInsertId();
            $sale = fn()=>$pdo->query("SELECT * FROM inventory_items WHERE id=$id")->fetch();
            $row = ['编号'=>"odd-$qty",'状态'=>'已售配件'];
            foreach ([$keep, $qty, $keep, $qty] as $n) {
                assert_same('success',safety_import($baseUrl,[$row+['数量'=>$n]+safety_import_reference($sale())],$cookies,$session['csrf'])['status']);
            }
            assert_same($amount,$sale()['collected_amount']);
            assert_same('60.01',$sale()['cost_rmb']);
            assert_same('5.01',$sale()['freight']);
            assert_same('0.00',$pdo->query("SELECT SUM(profit) FROM inventory_sale_adjustments WHERE entry_kind='movement' AND service_no='odd-$qty'")->fetchColumn());
        }
    });
});

test('batch return freight increases each cost once and rolls back on any invalid input', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $pdo->exec("UPDATE inventory_items SET status='SOLD',receiver='client',status_date=CURRENT_DATE() WHERE user_id=10 AND status IN ('US','SOLD')");
        [$a,$b] = $pdo->query("SELECT id FROM inventory_items WHERE status='SOLD' AND user_id=10 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $post = function (array $fees) use ($baseUrl,$session,&$cookies,$a,$b) {
            $data = ['action'=>'batch_update_status','ids'=>"$a,$b",'versions'=>json_encode([$a=>1,$b=>1]),'status'=>'CN_WH','return_expenses'=>json_encode($fees)];
            return endpoint_json(endpoint_form_request($baseUrl.'/api_inventory.php',$data,$cookies,$session['csrf']));
        };
        assert_same('error',$post([$a=>'4.57',$b=>'-1'])['status']);
        assert_same('error',$post([$a=>'4.57',99999=>'3'])['status']);
        assert_same('success',$post([$a=>'4.57',$b=>'2'])['status']);
        $costs = $pdo->query("SELECT id,cost_rmb FROM inventory_items WHERE id IN ($a,$b) ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
        assert_same([$a=>'14.57',$b=>'402.00'],$costs);
        assert_same('0.00',$pdo->query('SELECT SUM(expense) FROM inventory_sale_adjustments')->fetchColumn());
    });
});

test('repeated returns follow the device while monthly profit charges each expense only once', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec("UPDATE users SET lock_tab_sold=0 WHERE id=10");
        $pdo->exec("UPDATE inventory_items SET cost_rmb=3000, freight=100, collected_amount=4000, status_date=CURRENT_DATE()
            WHERE user_id=10 AND status='SOLD'");
        $id = $pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='SOLD'")->fetchColumn();
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $move = function (int $version, string $target, string $fee='0') use ($baseUrl,$session,&$cookies,$id): void {
            $body = ['action'=>'update_status','id'=>$id,'row_version'=>$version,'status'=>$target,'return_expense'=>$fee];
            assert_same('success',endpoint_json(endpoint_form_request($baseUrl.'/api_inventory.php',$body,$cookies,$session['csrf']))['status']);
        };
        $view = function (string $status) use ($baseUrl,&$cookies): array {
            return endpoint_json(endpoint_http_request($baseUrl.'/api_inventory.php?action=list&status='.$status,'GET',null,[],$cookies));
        };
        $move(1,'CN_WH','18.80');
        $move(2,'SOLD');
        $move(3,'CN_WH','25.00');
        $stock = $view('CN_WH');
        assert_same(3043.8,$stock['summary']['tc']);
        assert_same('3043.80',$stock['data'][0]['cost_rmb']);
        assert_same('100.00',$stock['data'][0]['freight']);
        $move(4,'SOLD');
        $sale = $view('SOLD');
        assert_same('856.20',$sale['data'][0]['profit']);
        assert_same(856.2,$sale['summary']['tp']);
        assert_false(isset($sale['summary']['expense']));
    });
});

test('only returned parts absorb new freight, including quantity edits and redispatch', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $post = function (array $body) use ($baseUrl,$session,&$cookies): void {
            $result = endpoint_json(endpoint_form_request($baseUrl.'/api_inventory.php',$body,$cookies,$session['csrf']));
            assert_same('success',$result['status'], $result['message'] ?? '');
        };
        $id = $pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetchColumn();
        $dispatch = ['action'=>'dispatch_part','id'=>$id,'unit_collected'=>150,'receiver'=>'buyer'];
        $post(['row_version'=>1,'dispatch_qty'=>3]+$dispatch);
        $post(['action'=>'update_status','id'=>$id,'row_version'=>2,'status'=>'PARTS','return_expense'=>'10.01']);
        $post(['row_version'=>3,'dispatch_qty'=>2]+$dispatch);
        $query = "SELECT id,cost_rmb FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART' ORDER BY id";
        $costs = fn () => $pdo->query($query)->fetchAll(PDO::FETCH_KEY_PAIR);
        $sale = $pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='PARTS_SOLD'")->fetchColumn();
        assert_same([$id=>'103.34',$sale=>'206.67'],$costs());
        $post(['action'=>'update_status','id'=>$sale,'row_version'=>1,'status'=>'PARTS','return_qty'=>1,'return_expense'=>'2.01']);
        assert_same(['103.34','103.34','105.34'],array_values($costs()));
        $edit = ['action'=>'save','id'=>$sale,'service_no'=>'OWNER-A-PART','status'=>'PARTS_SOLD','receiver'=>'buyer'];
        $post(['row_version'=>2,'quantity'=>3]+$edit);
        assert_same([$sale=>'312.02'],$costs());
        $post(['row_version'=>3,'quantity'=>1,'return_expense'=>'0.01']+$edit);
        assert_same(['104.01','208.02'],array_values($costs()));
        assert_same('0.00',$pdo->query("SELECT SUM(expense) FROM inventory_sale_adjustments WHERE user_id=10")->fetchColumn());
    });
});
