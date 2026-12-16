<?php
declare(strict_types=1);

$migrationPath = dirname(__DIR__, 2) . '/php/lib/migrations.php';
if (is_file($migrationPath)) {
    require_once $migrationPath;
}

/** @return array{status:int,body:string,headers:list<string>} */
function endpoint_http_request(string $url, string $method, ?string $body, array $headers, array &$cookies): array
{
    if ($cookies !== []) {
        $pairs = [];
        foreach ($cookies as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ]);
    $responseBody = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    if (isset($responseHeaders[0]) && preg_match('/\s([0-9]{3})\s/', $responseHeaders[0], $match) === 1) {
        $status = (int) $match[1];
    }
    foreach ($responseHeaders as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match) === 1) {
            $cookies[$match[1]] = $match[2];
        }
    }
    return ['status' => $status, 'body' => is_string($responseBody) ? $responseBody : '', 'headers' => $responseHeaders];
}

function endpoint_form_request(string $url, array $data, array &$cookies, ?string $csrf = null): array
{
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($csrf !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }
    return endpoint_http_request($url, 'POST', http_build_query($data), $headers, $cookies);
}

function endpoint_json(array $response): array
{
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded)) {
        throw new TestFailure('Expected JSON response, got HTTP ' . $response['status'] . ': ' . substr($response['body'], 0, 200));
    }
    return $decoded;
}

/** @return array{cookies:array<string,string>,csrf:string} */
function endpoint_login(string $baseUrl, string $username, string $password): array
{
    $cookies = [];
    $loginPage = endpoint_http_request($baseUrl . '/login.php', 'GET', null, [], $cookies);
    assert_same(200, $loginPage['status']);
    assert_true(preg_match('/name="_csrf_token" value="([a-f0-9]+)"/', $loginPage['body'], $csrfMatch) === 1);
    $login = endpoint_form_request($baseUrl . '/login.php', [
        '_csrf_token' => $csrfMatch[1],
        'username' => $username,
        'password' => $password,
    ], $cookies);
    assert_same(302, $login['status']);
    $index = endpoint_http_request($baseUrl . '/index.php', 'GET', null, [], $cookies);
    assert_same(200, $index['status']);
    assert_true(preg_match('/const CSRF_TOKEN = "([a-f0-9]+)";/', $index['body'], $sessionCsrf) === 1);
    return ['cookies' => $cookies, 'csrf' => $sessionCsrf[1]];
}

function endpoint_database(callable $test, bool $seedFixtures = true): void
{
    $dsn = getenv('TEST_DB_DSN');
    if (!is_string($dsn) || $dsn === '') {
        throw new TestFailure('TEST_DB_DSN is required for endpoint integration tests');
    }
    preg_match('/host=([^;]+)/', $dsn, $hostMatch);
    preg_match('/port=([^;]+)/', $dsn, $portMatch);
    $host = $hostMatch[1] ?? '127.0.0.1';
    $port = $portMatch[1] ?? '3306';
    $adminUser = getenv('TEST_DB_USER') ?: 'root';
    $adminPassword = getenv('TEST_DB_PASSWORD') ?: '';
    $admin = new PDO($dsn, $adminUser, $adminPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $suffix = getmypid() . '_' . bin2hex(random_bytes(4));
    $database = 'inventory_endpoint_' . $suffix;
    $databaseUser = 'endpoint_' . substr(hash('sha256', $suffix), 0, 12);
    $databasePassword = 'EndpointDatabase12!';
    $admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $admin->exec("CREATE USER '{$databaseUser}'@'%' IDENTIFIED BY '{$databasePassword}'");
    $admin->exec("GRANT ALL PRIVILEGES ON `{$database}`.* TO '{$databaseUser}'@'%'");

    $databaseDsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
    $pdo = new PDO($databaseDsn, $databaseUser, $databasePassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    run_migrations($pdo);

    $foreignId = 0;
    $foreignPartId = 0;
    if ($seedFixtures) {
        $passwordHash = password_hash('EndpointOwner12!', PASSWORD_DEFAULT);
        $insertUser = $pdo->prepare("INSERT INTO users (id, username, password, role, parent_id, lock_tab_sold, lock_tab_parts_sold) VALUES (?, ?, ?, 'user', ?, 0, 0)");
        $insertUser->execute([10, 'endpoint-owner-a', $passwordHash, 0]);
        $insertUser->execute([11, 'endpoint-worker-a', $passwordHash, 10]);
        $insertUser->execute([20, 'endpoint-owner-b', $passwordHash, 0]);
        $insertUser->execute([21, 'endpoint-worker-b', $passwordHash, 20]);
        $pdo->exec('UPDATE users SET perm_finance = 0 WHERE id = 11');
        $insertItem = $pdo->prepare("INSERT INTO inventory_items (user_id, service_no, quantity, status, cost_rmb, freight, collected_amount) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $insertItem->execute([10, 'OWNER-A-ITEM', 1, 'US', 10, 1, 100]);
        $insertItem->execute([10, 'OWNER-A-PART', 3, 'PARTS', 300, 30, 0]);
        $insertItem->execute([10, 'OWNER-A-SOLD', 1, 'SOLD', 400, 40, 500]);
        $ownerSoldId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE inventory_items SET receiver = ? WHERE id = ?')->execute(['existing-customer', $ownerSoldId]);
        $insertItem->execute([20, 'OWNER-B-ITEM', 1, 'US', 900, 90, 1200]);
        $foreignId = (int) $pdo->lastInsertId();
        $insertItem->execute([20, 'OWNER-B-PART', 3, 'PARTS', 300, 30, 0]);
        $foreignPartId = (int) $pdo->lastInsertId();
    }

    $serverCommand = trim((string) (getenv('TEST_PHP_SERVER_COMMAND') ?: PHP_BINARY));
    $command = preg_split('/\s+/', $serverCommand) ?: [PHP_BINARY];
    // Let the OS choose an available loopback port for each isolated PHP server.
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    if (!$listener) throw new TestFailure('Cannot allocate a local test port');
    $serverPort = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
    $sessionDirectory = sys_get_temp_dir() . '/inventory-endpoint-sessions-' . $suffix;
    mkdir($sessionDirectory, 0700, true);
    array_push($command, '-d', 'session.save_path=' . $sessionDirectory, '-S', '127.0.0.1:' . $serverPort, '-t', dirname(__DIR__, 2) . '/php');
    $logFile = tempnam(sys_get_temp_dir(), 'inventory-endpoint-server-');
    $environment = getenv();
    $environment['DB_HOST'] = $host;
    $environment['DB_PORT'] = $port;
    $environment['DB_NAME'] = $database;
    $environment['DB_USER'] = $databaseUser;
    $environment['DB_PASSWORD'] = $databasePassword;
    $environment['APP_TIMEZONE'] = 'UTC';
    $environment['SESSION_COOKIE_SECURE'] = 'false';
    fclose($listener);
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ], $pipes, dirname(__DIR__, 2), $environment);

    try {
        if (!is_resource($process)) {
            throw new TestFailure('Could not start PHP endpoint server');
        }
        fclose($pipes[0]);
        $baseUrl = 'http://127.0.0.1:' . $serverPort;
        $ready = false;
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $probeCookies = [];
            $probe = endpoint_http_request($baseUrl . '/health.php', 'GET', null, [], $probeCookies);
            if ($probe['status'] === 200 && trim($probe['body']) === 'ok') {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        if (!$ready) {
            throw new TestFailure('Endpoint server did not become healthy; last response was HTTP '
                . ($probe['status'] ?? 0) . ' with body ' . var_export($probe['body'] ?? null, true)
                . ': ' . (string) file_get_contents($logFile));
        }
        $test($pdo, $baseUrl, $foreignId, $foreignPartId);
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        if (is_file($logFile)) {
            unlink($logFile);
        }
        foreach (glob($sessionDirectory . '/*') ?: [] as $sessionFile) {
            unlink($sessionFile);
        }
        rmdir($sessionDirectory);
        $admin->exec("DROP DATABASE IF EXISTS `{$database}`");
        $admin->exec("DROP USER IF EXISTS '{$databaseUser}'@'%'");
    }
}

test('fresh http installation guides the owner through one-time administrator setup', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $cookies = [];
        $login = endpoint_http_request($baseUrl . '/login.php', 'GET', null, [], $cookies);
        assert_same(302, $login['status']);
        assert_true(in_array('Location: register.php', $login['headers'], true));

        $setup = endpoint_http_request($baseUrl . '/register.php', 'GET', null, [], $cookies);
        assert_same(200, $setup['status']);
        assert_true(str_contains($setup['body'], '初始化系统管理员'));
        assert_true(str_contains($setup['body'], 'name="form_action" value="initial_admin_setup"'));
        assert_true(preg_match('/name="_csrf_token" value="([a-f0-9]+)"/', $setup['body'], $csrfMatch) === 1);

        $setupInput = [
            'form_action' => 'initial_admin_setup',
            'username' => 'browser-admin',
            'password' => 'BrowserAdminPassword12!',
            'password_confirm' => 'BrowserAdminPassword12!',
            'q1' => '问题一', 'a1' => '答案一',
            'q2' => '问题二', 'a2' => '答案二',
            'q3' => '问题三', 'a3' => '答案三',
        ];

        $missingCsrf = endpoint_form_request($baseUrl . '/register.php', $setupInput, $cookies);
        assert_same(403, $missingCsrf['status']);
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());

        $wrongCsrf = endpoint_form_request($baseUrl . '/register.php', $setupInput, $cookies, str_repeat('0', 64));
        assert_same(403, $wrongCsrf['status']);
        assert_same(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());

        $created = endpoint_form_request($baseUrl . '/register.php', $setupInput, $cookies, $csrfMatch[1]);
        assert_same(200, $created['status']);
        assert_true(str_contains($created['body'], '管理员创建成功'));
        assert_same(1, (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'browser-admin' AND role = 'admin' AND parent_id = 0")->fetchColumn());

        $staleSetup = endpoint_form_request($baseUrl . '/register.php', $setupInput, $cookies, $csrfMatch[1]);
        assert_same(302, $staleSetup['status']);
        assert_true(in_array('Location: login.php', $staleSetup['headers'], true));
        assert_same(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());

        $registration = endpoint_http_request($baseUrl . '/register.php', 'GET', null, [], $cookies);
        assert_same(200, $registration['status']);
        assert_false(str_contains($registration['body'], '初始化系统管理员'));
        assert_true(str_contains($registration['body'], '邀请码'));

        endpoint_login($baseUrl, 'browser-admin', 'BrowserAdminPassword12!');
    }, false);
});

test('inline unlock reauthenticates an expired editor and returns its draft without visiting the login page', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $password = bin2hex(random_bytes(12));
        $pdo->prepare('UPDATE users SET password=? WHERE id=11')->execute([password_hash($password, PASSWORD_DEFAULT)]);
        $username = $pdo->query('SELECT username FROM users WHERE id=11')->fetchColumn();
        $session = endpoint_login($baseUrl, $username, $password);
        $cookies = $session['cookies'];
        $slot = bin2hex(random_bytes(16));
        $draft = ['mode'=>'new','tab'=>'US','versions'=>[], 'fields'=>['form_remarks'=>'继续编辑']];
        $base = ['action'=>'inventory_draft', 'slot'=>$slot];
        $api = $baseUrl.'/api_inventory.php';
        $save = endpoint_form_request($api, $base + ['op'=>'put', 'draft'=>json_encode($draft)], $cookies, $session['csrf']);
        assert_same('success', endpoint_json($save)['status']);

        // The form is still open in the tab, but the server login no longer exists.
        $cookies = [];
        $url = $baseUrl.'/login.php?unlock=1';
        $prepare = endpoint_json(endpoint_http_request($url, 'GET', null, [], $cookies));
        $form = ['username'=>$username, 'user_id'=>11, 'password'=>$password, '_csrf_token'=>$prepare['csrf']];
        $unlock = endpoint_form_request($url, $form, $cookies);
        assert_same(200, $unlock['status']);
        assert_same('success', endpoint_json($unlock)['status']);
        $index = endpoint_http_request($baseUrl.'/index.php', 'GET', null, [], $cookies);
        assert_same(200, $index['status']);
        assert_true(str_contains($index['body'], "localStorage.removeItem('sys_global_locked')"), 'Fresh workbench should release locked tabs');
        assert_true(preg_match('/const CSRF_TOKEN = "([^"]+)"/', $index['body'], $match) === 1, 'Workbench not ready');
        $restored = endpoint_form_request($api, $base + ['op'=>'get'], $cookies, $match[1]);
        assert_same('继续编辑', endpoint_json($restored)['draft']['fields']['form_remarks']);

        $prepare = endpoint_json(endpoint_http_request($url, 'GET', null, [], $cookies));
        $form['_csrf_token'] = $prepare['csrf'];
        $form['user_id'] = 10;
        assert_same(409, endpoint_form_request($url, $form, $cookies)['status']);
    });
});

test('drafts survive a new login, respect current access and expire without touching inventory', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $request = function ($session, $op, $draft = null, $slot = 'a') use ($baseUrl): array {
            $cookies = $session['cookies'];
            $data = ['action'=>'inventory_draft', 'op'=>$op, 'slot'=>str_repeat($slot, 32), 'draft'=>json_encode($draft)];
            return endpoint_json(endpoint_form_request($baseUrl.'/api_inventory.php', $data, $cookies, $session['csrf']));
        };
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $id = (int) $pdo->query("SELECT id FROM inventory_items WHERE service_no='OWNER-A-ITEM'")->fetchColumn();
        $draft = ['mode'=>'edit','tab'=>'US','versions'=>[$id=>1], 'fields'=>['form_remarks'=>'一半', 'form_unit_cost'=>'17', 'form_status'=>'US']];
        $selection = [$id=>1, $id+10=>7];
        assert_same('success', $request($session, 'put', $draft + ['selection'=>$selection], 'c')['status']);
        $edit = $request($session, 'get', null, 'c')['draft'];
        assert_same([$id=>1], $edit['versions']);
        assert_same($selection, $edit['selection'] ?? null);
        foreach (['bad', [$id=>0], array_fill(1,51,1)] as $invalid) {
            assert_same('error', $request($session, 'put', $draft + ['selection'=>$invalid], 'c')['status']);
        }
        assert_same('success', $request($session, 'put', $draft)['status']);
        assert_same(null, $request($session, 'get', null, 'b')['draft']);
        $session = endpoint_login($baseUrl, 'endpoint-worker-a', 'EndpointOwner12!');
        assert_same(null, $request($session, 'get')['draft']);
        assert_same('error', $request($session, 'put', $draft)['status']);
        $cookies = $session['cookies'];
        $staffRetry = ['action'=>'inventory_draft', 'op'=>'resume', 'slot'=>str_repeat('a',32),
            'draft_owner'=>'10-11', 'draft'=>json_encode($draft)];
        assert_same(403, endpoint_form_request($baseUrl.'/api_inventory.php', $staffRetry, $cookies, $session['csrf'])['status']);
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $restored = $request($session, 'get')['draft'];
        assert_same('一半', $restored['fields']['form_remarks']);
        assert_same('17', $restored['fields']['form_unit_cost']);
        $pdo->exec('UPDATE users SET lock_tab_us=1 WHERE id=10');
        $locked = $request($session, 'get');
        assert_same(true, $locked['needs_unlock']);
        assert_true(!isset($locked['draft']['fields']), 'Protected draft must wait for re-verification');
        $resume = ['action'=>'inventory_draft', 'op'=>'resume', 'slot'=>str_repeat('a',32), 'draft'=>json_encode($draft)];
        $cookies = $session['cookies'];
        $recover = function ($owner) use ($baseUrl, $resume, $session, &$cookies) {
            return endpoint_form_request($baseUrl.'/api_inventory.php', $resume + ['draft_owner'=>$owner], $cookies, $session['csrf']);
        };
        assert_same(409, $recover('10-11')['status']);
        assert_same(200, $recover('10-10')['status']);
        assert_same(true, $request($session, 'get')['needs_unlock']);
        $pdo->exec('UPDATE users SET lock_tab_us=0, perm_tab_us=0 WHERE id=10');
        assert_same('error', $request($session, 'get')['status']);
        $pdo->exec('UPDATE users SET perm_tab_us=1 WHERE id=10');
        assert_same(1, (int) $pdo->query("SELECT row_version FROM inventory_items WHERE id=$id")->fetchColumn());
        $pdo->exec("UPDATE app_settings SET updated_at=NOW()-INTERVAL 25 HOUR WHERE setting_key LIKE 'draft:%'");
        assert_same(null, $request($session, 'get')['draft']);
        assert_same('success', $request($session, 'put', $draft)['status']);
        assert_same('success', $request($session, 'clear')['status']);
        assert_same(null, $request($session, 'get')['draft']);
    });
});

test('batch amount overrides require an explicit number and allow zero', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl, int $foreignId, int $foreignPartId): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];

        $row = $pdo->query("SELECT id, row_version FROM inventory_items WHERE service_no = 'OWNER-A-ITEM'")->fetch();
        $id = (int) $row['id'];
        $base = ['action' => 'batch_edit', 'ids' => (string) $id, 'versions' => json_encode([$id => $row['row_version']])];
        $submit = function (array $changes) use ($baseUrl, $base, $session, &$cookies): string {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $base + $changes, $cookies, $session['csrf']))['status'];
        };
        foreach (['update_cost' => 'unit_cost', 'update_freight' => 'unit_freight', 'update_collected_amount' => 'unit_collected'] as $check => $field) {
            assert_same('error', $submit([$check => 1, $field => '']));
            assert_same('error', $submit([$check => 1]));
        }
        $amounts = fn () => $pdo->query("SELECT cost_rmb, freight, collected_amount FROM inventory_items WHERE id = $id")->fetch(PDO::FETCH_NUM);
        assert_same(['10.00', '1.00', '100.00'], $amounts());
        assert_same('success', $submit(['update_freight' => 1, 'unit_freight' => '0']));
        assert_same(['10.00', '0.00', '100.00'], $amounts());
    });
});

test('inventory searches match literal part numbers and percent signs', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl, int $foreignId, int $foreignPartId): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];

        $pdo->exec("UPDATE inventory_items SET remarks = '型号!A_1 50%' WHERE service_no = 'OWNER-A-ITEM'");
        foreach (['OWNER_A' => 0, 'A_1' => 1, '!A_1' => 1, '50%' => 1, 'A%' => 0, '型号!' => 1] as $term => $count) {
            $url = $baseUrl . '/api_inventory.php?action=list&status=US&keyword=' . rawurlencode($term);
            $result = endpoint_json(endpoint_http_request($url, 'GET', null, [], $cookies));
            assert_same('success', $result['status']);
            assert_same($count, count($result['data']));
            assert_same($count, $result['summary']['total_count']);
            assert_same($count, (int)$result['summary']['tf']);
        }

        $pdo->exec("INSERT INTO inventory_items (user_id, service_no, status, quantity, cost_rmb, freight, collected_amount, status_date) VALUES
            (10,'KIT-1','PARTS',2,100,3.45,0,'2026-11-18'),
            (10,'KIT-2','PARTS',4,200,6.55,0,'2026-12-01'),
            (20,'KIT-3','PARTS',8,500,50,0,'2026-11-20')");
        $query = $baseUrl . '/api_inventory.php?action=list&status=PARTS&keyword=KIT&limit=1';
        $page = endpoint_json(endpoint_http_request($query . '&page=2', 'GET', null, [], $cookies));
        assert_same(1, count($page['data']));
        assert_same(2, (int)$page['total']);
        assert_same(6, $page['summary']['total_count']);
        assert_same(300, (int)$page['summary']['tc']);
        assert_same(10.0, (float)$page['summary']['tf']);
        assert_same(-310, (int)$page['summary']['tp']);

        $month = endpoint_json(endpoint_http_request($query . '&dateFilter=2026-11', 'GET', null, [], $cookies));
        assert_same(1, (int)$month['total']);
        assert_same(2, $month['summary']['total_count']);
        assert_same(3.45, $month['summary']['tf']);
        assert_same(100, (int)$month['summary']['tc']);
        assert_same(6, $month['summary']['years']['2026年']['count']);
        assert_same(4, $month['summary']['months']['2026年12月']['count']);
    });
});

test('http inventory and employee mutations cannot cross tenant boundaries', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl, int $foreignId, int $foreignPartId): void {
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $csrf = $session['csrf'];

        $list = endpoint_json(endpoint_http_request($baseUrl . '/api_inventory.php?action=list&status=US&page=1&limit=200', 'GET', null, [], $cookies));
        assert_same('success', $list['status']);
        assert_same(1, count($list['data']));
        assert_same('OWNER-A-ITEM', $list['data'][0]['service_no']);
        $foreignVersion = (int) $pdo->query("SELECT row_version FROM inventory_items WHERE id = {$foreignId}")->fetchColumn();
        $foreignPartVersion = (int) $pdo->query("SELECT row_version FROM inventory_items WHERE id = {$foreignPartId}")->fetchColumn();

        $mutations = [
            ['action' => 'save', 'id' => $foreignId, 'row_version' => $foreignVersion, 'service_no' => 'OWNER-B-ITEM', 'quantity' => 1, 'status' => 'US', 'cost_rmb' => 1, 'freight' => 1, 'collected_amount' => 1],
            ['action' => 'update_status', 'id' => $foreignId, 'row_version' => $foreignVersion, 'status' => 'CN_WH'],
            ['action' => 'delete', 'id' => $foreignId, 'row_version' => $foreignVersion],
            ['action' => 'batch_update_status', 'ids' => (string) $foreignId, 'versions' => json_encode([$foreignId => $foreignVersion]), 'status' => 'CN_WH'],
            ['action' => 'batch_edit', 'ids' => (string) $foreignId, 'versions' => json_encode([$foreignId => $foreignVersion]), 'update_remarks' => '1', 'remarks' => 'tampered'],
            ['action' => 'batch_delete', 'ids' => (string) $foreignId, 'versions' => json_encode([$foreignId => $foreignVersion])],
            ['action' => 'dispatch_part', 'id' => $foreignPartId, 'row_version' => $foreignPartVersion, 'dispatch_qty' => 1, 'receiver' => 'attacker', 'unit_collected' => 1],
            ['action' => 'save_sub_account', 'sub_id' => 21, 'sub_user' => 'tampered-worker', 'p_hist' => 999],
            ['action' => 'delete_sub_account', 'sub_id' => 21],
        ];
        foreach ($mutations as $mutation) {
            $response = endpoint_form_request($baseUrl . '/api_inventory.php', $mutation, $cookies, $csrf);
            $payload = endpoint_json($response);
            assert_same('error', $payload['status'], 'Cross-tenant action unexpectedly succeeded: ' . $mutation['action']);
        }

        $soldId = (int) $pdo->query("SELECT id FROM inventory_items WHERE user_id = 10 AND service_no = 'OWNER-A-SOLD'")->fetchColumn();
        $partId = (int) $pdo->query("SELECT id FROM inventory_items WHERE user_id = 10 AND service_no = 'OWNER-A-PART'")->fetchColumn();
        $soldVersion = (int) $pdo->query("SELECT row_version FROM inventory_items WHERE id = {$soldId}")->fetchColumn();
        $partVersion = (int) $pdo->query("SELECT row_version FROM inventory_items WHERE id = {$partId}")->fetchColumn();
        $invalidSoldEdits = [
            ['action' => 'batch_edit', 'ids' => (string) $soldId, 'versions' => json_encode([$soldId => $soldVersion]), 'update_receiver' => '1', 'receiver' => ''],
            ['action' => 'batch_edit', 'ids' => (string) $soldId, 'versions' => json_encode([$soldId => $soldVersion]), 'update_collected_amount' => '1', 'unit_collected' => 0],
        ];
        foreach ($invalidSoldEdits as $mutation) {
            $payload = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $mutation, $cookies, $csrf));
            assert_same('error', $payload['status'], 'Invalid sold-record edit unexpectedly succeeded');
        }
        $zeroValueDispatch = endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', [
            'action' => 'dispatch_part',
            'id' => $partId,
            'row_version' => $partVersion,
            'dispatch_qty' => 1,
            'receiver' => 'customer',
            'unit_collected' => 0,
        ], $cookies, $csrf));
        assert_same('error', $zeroValueDispatch['status']);

        $importRows = json_encode([[
            '服务编号' => 'OWNER-B-ITEM',
            '数量' => 1,
            '状态' => '美国',
            '成本' => 1,
        ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $import = endpoint_json(endpoint_http_request(
            $baseUrl . '/api_inventory.php?action=import',
            'POST',
            $importRows,
            ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
            $cookies
        ));
        assert_same('success', $import['status']);

        $foreign = $pdo->query("SELECT service_no, status, cost_rmb, freight, collected_amount FROM inventory_items WHERE id = {$foreignId}")->fetch();
        assert_same('OWNER-B-ITEM', $foreign['service_no']);
        assert_same('US', $foreign['status']);
        assert_same('900.00', $foreign['cost_rmb']);
        assert_same('90.00', $foreign['freight']);
        assert_same('1200.00', $foreign['collected_amount']);
        $sold = $pdo->query("SELECT receiver, collected_amount FROM inventory_items WHERE id = {$soldId}")->fetch();
        assert_same('existing-customer', $sold['receiver']);
        assert_same('500.00', $sold['collected_amount']);
        assert_same(3, (int) $pdo->query("SELECT quantity FROM inventory_items WHERE id = {$partId}")->fetchColumn());
        assert_same('endpoint-worker-b', $pdo->query('SELECT username FROM users WHERE id = 21')->fetchColumn());
        assert_same(1, (int) $pdo->query("SELECT COUNT(*) FROM inventory_items WHERE user_id = 10 AND service_no = 'OWNER-B-ITEM'")->fetchColumn());
    });
});

test('staff can record receipts and freight but cannot read or overwrite protected cost', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec('UPDATE users SET lock_tab_us=1, lock_tab_parts=1, lock_tab_parts_sold=1 WHERE id=10');
        $session = endpoint_login($baseUrl, 'endpoint-worker-a', 'EndpointOwner12!');
        $cookies = $session['cookies'];
        $csrf = $session['csrf'];
        $post = function (array $data) use ($baseUrl, &$cookies, $csrf): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $data, $cookies, $csrf));
        };
        $list = endpoint_json(endpoint_http_request($baseUrl . '/api_inventory.php?action=list&status=US', 'GET', null, [], $cookies));
        $record = $list['data'][0];
        assert_same('***', $record['cost_rmb']);
        assert_same('***', $record['profit']);
        assert_same('1.00', $record['freight']);
        assert_same('100.00', $record['collected_amount']);
        assert_same('***', $list['summary']['tc']);
        assert_same(1, (int)$list['summary']['tf']);
        $id = (int)$record['id'];
        $amounts = fn () => $pdo->query("SELECT cost_rmb,freight,collected_amount FROM inventory_items WHERE id=$id")->fetch(PDO::FETCH_NUM);
        $save = ['action'=>'save','id'=>$id,'row_version'=>1,'service_no'=>$record['service_no'],'quantity'=>1,
            'status'=>'US','cost_rmb'=>99,'freight'=>2.25,'collected_amount'=>108.32];
        assert_same('success', $post($save)['status']);
        assert_same(['10.00','2.25','108.32'], $amounts());

        $batch = ['action'=>'batch_edit','ids'=>(string)$id,'versions'=>json_encode([$id=>2]),
            'update_collected_amount'=>1,'unit_collected'=>102.36,'update_freight'=>1,'unit_freight'=>1.05];
        assert_same('error', $post($batch+['update_cost'=>1,'unit_cost'=>2])['status']);
        assert_same(['10.00','2.25','108.32'], $amounts());
        assert_same('success', $post($batch)['status']);
        assert_same(['10.00','1.05','102.36'], $amounts());

        $rows = [['记录ID'=>$id,'记录版本'=>3,'编号'=>$record['service_no'],'状态'=>'美国仓','成本'=>0,'运费'=>4.21,'收款金额'=>221.03]];
        $result = endpoint_json(endpoint_http_request($baseUrl.'/api_inventory.php?action=import','POST',json_encode($rows),
            ['Content-Type: application/json','X-CSRF-Token: '.$csrf],$cookies));
        assert_same('success', $result['status']);
        assert_same(['10.00','4.21','221.03'], $amounts());

        assert_same('success', $post(['action'=>'save','service_no'=>'NEW-DEVICE','status'=>'US','quantity'=>1,
            'cost_rmb'=>999,'freight'=>9.5,'collected_amount'=>37.03])['status']);
        assert_same(['0.00','9.50','37.03'], $pdo->query("SELECT cost_rmb,freight,collected_amount FROM inventory_items WHERE service_no='NEW-DEVICE'")->fetch(PDO::FETCH_NUM));
        $partId = (int)$pdo->query("SELECT id FROM inventory_items WHERE user_id=10 AND status='PARTS'")->fetchColumn();
        assert_same('success', $post(['action'=>'dispatch_part','id'=>$partId,'row_version'=>1,'dispatch_qty'=>1,
            'receiver'=>'buyer','unit_collected'=>139.99])['status']);
        $sold = endpoint_json(endpoint_http_request($baseUrl.'/api_inventory.php?action=list&status=PARTS_SOLD','GET',null,[],$cookies));
        assert_same('***', $sold['data'][0]['cost_rmb']);
        assert_same('***', $sold['data'][0]['profit']);
        assert_same('10.00', $sold['data'][0]['freight']);
        assert_same('139.99', $sold['data'][0]['collected_amount']);
        assert_same(['300.00','30.00'], $pdo->query("SELECT SUM(cost_rmb),SUM(freight) FROM inventory_items WHERE user_id=10 AND service_no='OWNER-A-PART'")->fetch(PDO::FETCH_NUM));
    });
});

test('staff login accepts six digits, keeps a blank edit and allows a personal password change', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $owner = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $staff = ['action'=>'save_sub_account', 'sub_user'=>'test-employee', 'p_cn'=>'1'];
        $save = function (array $fields) use (&$owner, $baseUrl, $staff): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php',
                $staff + $fields, $owner['cookies'], $owner['csrf']));
        };
        $six = (string)random_int(100000,999999);
        assert_same('error', $save(['sub_pass'=>substr($six, 0, 5)])['status']);
        assert_same('success', $save(['sub_pass'=>$six])['status']);
        $id = $pdo->query("SELECT id FROM users WHERE username='test-employee'")->fetchColumn();
        assert_same('success', $save(['sub_id'=>$id, 'sub_pass'=>''])['status']);
        $employee = endpoint_login($baseUrl, $staff['sub_user'], $six);
        $replacement = bin2hex(random_bytes(3));
        $change = endpoint_json(endpoint_form_request($baseUrl.'/api_inventory.php', [
            'action'=>'change_my_password', 'old_pwd'=>$six, 'new_pwd'=>$replacement,
        ], $employee['cookies'], $employee['csrf']));
        assert_same('success', $change['status']);
        endpoint_login($baseUrl, $staff['sub_user'], $replacement);
    });
});

test('warehouse tabs and editor options reflect both owner and employee settings', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec('UPDATE users SET perm_tab_us=0, perm_tab_repair=0, perm_tab_repair_done=0 WHERE id=10');
        $pdo->exec('UPDATE users SET perm_tab_cn=0, perm_tab_sold=0, perm_tab_transit=0 WHERE id=11');
        foreach ([
            'endpoint-owner-a' => ['TRANSIT','CN_WH','SOLD','PARTS','PARTS_SOLD'],
            'endpoint-worker-a' => ['PARTS','PARTS_SOLD'],
        ] as $username => $expected) {
            $session = endpoint_login($baseUrl, $username, 'EndpointOwner12!');
            $html = endpoint_http_request($baseUrl . '/index.php', 'GET', null, [], $session['cookies'])['body'];
            preg_match_all('/id="tab_([A-Z_]+)"/', $html, $tabs);
            preg_match('/<select id="form_status".*?<\/select>/s', $html, $select);
            preg_match_all('/value="([A-Z_]+)"/', $select[0], $options);
            assert_same($expected, $tabs[1]);
            assert_same($expected, $options[1]);
            assert_false(str_contains($html, 'data-section="repair"'));
        }
    });
});

test('one locked warehouse blocks an entire mixed batch cost edit or deletion', function (): void {
    endpoint_database(function (PDO $pdo, string $baseUrl): void {
        $pdo->exec('UPDATE users SET lock_tab_us=0, lock_tab_sold=1 WHERE id=10');
        $session = endpoint_login($baseUrl, 'endpoint-owner-a', 'EndpointOwner12!');
        $query = "SELECT id, row_version, cost_rmb FROM inventory_items WHERE user_id=10 AND status IN ('US','SOLD') ORDER BY id";
        $rows = $pdo->query($query)->fetchAll();
        assert_same(2, count($rows));
        $batch = ['ids'=>implode(',', array_column($rows, 'id')),
            'versions'=>json_encode(array_column($rows, 'row_version', 'id'), JSON_THROW_ON_ERROR)];
        $post = function (array $data) use ($baseUrl, &$session, $batch): array {
            return endpoint_json(endpoint_form_request($baseUrl . '/api_inventory.php', $batch + $data, $session['cookies'], $session['csrf']));
        };
        foreach ([['action'=>'batch_edit', 'update_cost'=>1, 'unit_cost'=>25], ['action'=>'batch_delete']] as $action) {
            $result = $post($action);
            assert_same('error', $result['status']);
            assert_true(str_contains($result['message'], '锁定'));
            assert_same($rows, $pdo->query($query)->fetchAll());
        }
        $pdo->exec('UPDATE users SET lock_tab_sold=0 WHERE id=10');
        assert_same('success', $post(['action'=>'batch_delete'])['status']);
        assert_same([], $pdo->query($query)->fetchAll());
        assert_same(2, (int) $pdo->query("SELECT COUNT(*) FROM audit_events WHERE tenant_id=10 AND action_type='inventory.delete'")->fetchColumn());
    });
});
