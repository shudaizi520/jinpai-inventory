<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';

const API_READ_ACTIONS = [
    'part_sources',
    'heartbeat',
    'check_update',
    'list',
    'list_sub_accounts',
    'get_sec_questions',
    'get_registration_settings',
    'list_audit_events',
];

const API_KNOWN_ACTIONS = [
    'part_sources',
    'inventory_draft',
    'heartbeat',
    'check_update',
    'list',
    'batch_update_status',
    'batch_edit',
    'batch_delete',
    'dispatch_part',
    'save',
    'update_status',
    'delete',
    'import',
    'verify_lock',
    'relock',
    'get_sec_questions',
    'reset_lock_with_sec',
    'reset_sub_lock',
    'update_sec_questions',
    'change_my_password',
    'set_lock',
    'set_timeout',
    'update_master_tabs',
    'delete_my_account',
    'list_sub_accounts',
    'save_sub_account',
    'verify_login',
    'delete_sub_account',
    'get_registration_settings',
    'set_registration_mode',
    'create_invitation',
    'revoke_invitation',
    'list_audit_events',
    'restore_deleted_inventory',
];

function enforce_api_action_method(string $action, string $method): void
{
    if ($action === '' || !in_array($action, API_KNOWN_ACTIONS, true)) {
        throw new HttpException('未知操作。', 400);
    }

    $method = strtoupper($method);
    if (in_array($action, API_READ_ACTIONS, true)) {
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new HttpException('请求方法不受支持。', 405);
        }
        return;
    }

    if ($method !== 'POST') {
        throw new HttpException('此操作只接受 POST 请求。', 405);
    }
}

function establish_authenticated_session(array $user, ?callable $regenerate = null): void
{
    $_SESSION = [];
    $regenerate ??= static fn (bool $deleteOld): bool => session_regenerate_id($deleteOld);
    if (!$regenerate(true)) {
        throw new RuntimeException('无法建立安全会话。');
    }

    $_SESSION['is_logged_in'] = true;
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['username'] = (string) $user['username'];
    $_SESSION['role'] = (string) $user['role'];
    $_SESSION['parent_id'] = (int) ($user['parent_id'] ?? 0);
    $_SESSION['session_version'] = (int) ($user['session_version'] ?? 1);
    $_SESSION['last_active_time'] = time();
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}

function validate_authenticated_session_user(?array $user): array
{
    $valid = ($_SESSION['is_logged_in'] ?? false) === true
        && (int) ($_SESSION['user_id'] ?? 0) > 0
        && $user !== null
        && (int) ($user['id'] ?? 0) === (int) $_SESSION['user_id']
        && (int) ($user['session_version'] ?? 0) === (int) ($_SESSION['session_version'] ?? 0);
    if (!$valid) {
        perform_logout();
        throw new HttpException('登录状态失效', 401);
    }
    return $user;
}

function require_current_session_user(PDO $pdo): array
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $user = null;
    if ($userId > 0) {
        $statement = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $statement->execute([$userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $user = is_array($row) ? $row : null;
    }
    return validate_authenticated_session_user($user);
}

function advance_session_version(PDO $pdo, int $userId, int $expectedVersion): int
{
    if ($userId < 1 || $expectedVersion < 1) {
        throw new InvalidArgumentException('账号编号无效。');
    }
    $statement = $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ? AND session_version = ?');
    $statement->execute([$userId, $expectedVersion]);
    if ($statement->rowCount() !== 1) {
        throw new HttpException('登录状态失效', 401);
    }
    return $expectedVersion + 1;
}

function perform_logout(bool $destroySession = true): void
{
    $_SESSION = [];

    if (!$destroySession || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
}

/**
 * @return array{valid: bool, upgrade_hash: ?string}
 */
function verify_stored_secret(string $input, string $stored): array
{
    $info = password_get_info($stored);
    $isPasswordHash = ($info['algo'] ?? null) !== null;

    if ($isPasswordHash) {
        if (!password_verify($input, $stored)) {
            return ['valid' => false, 'upgrade_hash' => null];
        }
        return [
            'valid' => true,
            'upgrade_hash' => password_needs_rehash($stored, PASSWORD_DEFAULT)
                ? password_hash($input, PASSWORD_DEFAULT)
                : null,
        ];
    }

    if ($stored === '' || !hash_equals($stored, $input)) {
        return ['valid' => false, 'upgrade_hash' => null];
    }

    return ['valid' => true, 'upgrade_hash' => password_hash($input, PASSWORD_DEFAULT)];
}

function financial_credential_stamp(array $user, array $owner): string
{
    return hash('sha256', json_encode([
        (int) $owner['id'], (string) ($owner['lock_password'] ?? ''),
        (int) $user['id'], (string) ($user['lock_password'] ?? ''),
    ], JSON_THROW_ON_ERROR));
}

function clear_financial_unlock(int $userId): void
{
    unset($_SESSION['finance_unlocked_' . $userId], $_SESSION['finance_stamp_' . $userId]);
}

function grant_financial_unlock(array $user, array $owner): void
{
    $_SESSION['finance_unlocked_' . (int) $user['id']] = true;
    $_SESSION['finance_stamp_' . (int) $user['id']] = financial_credential_stamp($user, $owner);
}

function financial_session_is_unlocked(array $user, array $owner): bool
{
    $userId = (int) $user['id'];
    $stamp = $_SESSION['finance_stamp_' . $userId] ?? null;
    if (($_SESSION['finance_unlocked_' . $userId] ?? false) === true
        && is_string($stamp) && hash_equals(financial_credential_stamp($user, $owner), $stamp)) {
        return true;
    }
    clear_financial_unlock($userId);
    return false;
}

/** Authenticate one credential owner, sharing a bounded counter across all proof routes. */
function financial_rate_key(int $credentialId): string
{
    // Login usernames are limited to 50 bytes. This longer namespace cannot be
    // supplied as a username, or cleared by an unrelated account's login.
    return 'financial-vault-password-verification-account-rate-limit:' . $credentialId;
}

function require_financial_password(PDO $pdo, int $credentialId, string $input): string
{
    if ($pdo->inTransaction()) throw new LogicException('Financial proof must precede the mutation transaction.');
    $key = financial_rate_key($credentialId);
    $pdo->beginTransaction();
    try {
        // Serialize guesses for this credential, including attempts from different sessions.
        $statement = $pdo->prepare('SELECT lock_password FROM users WHERE id = ? FOR UPDATE');
        $statement->execute([$credentialId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new HttpException('账号不存在。', 403);
        $stored = (string) ($row['lock_password'] ?? '');
        if ($stored !== '' && auth_lock_until($pdo, 'username', $key) !== null) {
            throw new HttpException('财务密码尝试过多，请在 15 分钟后重试。', 429);
        }
        $proof = $stored === '' ? ['valid'=>true, 'upgrade_hash'=>null] : verify_stored_secret($input, $stored);
        if (!$proof['valid']) {
            $failures = record_auth_failure($pdo, 'username', $key);
            // Persist the attempt before returning an error (the outer handler may roll back).
            $pdo->commit();
            throw new HttpException($failures >= 5
                ? '财务密码尝试过多，请在 15 分钟后重试。' : '财务密码验证失败。', $failures >= 5 ? 429 : 403);
        }
        if ($proof['upgrade_hash'] !== null) {
            $stored = $proof['upgrade_hash'];
            $pdo->prepare('UPDATE users SET lock_password = ? WHERE id = ?')->execute([$stored, $credentialId]);
        }
        clear_auth_failures($pdo, 'username', $key);
        $pdo->commit();
        return $stored;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function auth_lock_until(PDO $pdo, string $type, string $identifier): ?DateTimeImmutable
{
    assert_auth_rate_key($type, $identifier);
    $statement = $pdo->prepare('SELECT lock_until FROM login_blocks WHERE type = ? AND identifier = ?');
    $statement->execute([$type, $identifier]);
    $lockUntil = $statement->fetchColumn();

    if (!is_string($lockUntil) || $lockUntil === '') {
        return null;
    }

    $lock = new DateTimeImmutable($lockUntil);
    return $lock > new DateTimeImmutable('now') ? $lock : null;
}

function record_auth_failure(
    PDO $pdo,
    string $type,
    string $identifier,
    int $threshold = 5,
    int $lockMinutes = 15
): int {
    assert_auth_rate_key($type, $identifier);
    if ($threshold < 1 || $lockMinutes < 1) {
        throw new InvalidArgumentException('认证限制参数无效。');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $statement = $pdo->prepare(
            'SELECT failed_count, lock_until FROM login_blocks WHERE type = ? AND identifier = ? FOR UPDATE'
        );
        $statement->execute([$type, $identifier]);
        $row = $statement->fetch();

        $now = new DateTimeImmutable('now');
        $existingLock = $row && is_string($row['lock_until']) && $row['lock_until'] !== ''
            ? new DateTimeImmutable($row['lock_until'])
            : null;
        $count = (!$row || ($existingLock !== null && $existingLock <= $now))
            ? 1
            : (int) $row['failed_count'] + 1;
        $lockUntil = $count >= $threshold
            ? $now->modify("+{$lockMinutes} minutes")->format('Y-m-d H:i:s')
            : null;

        $upsert = $pdo->prepare(
            'INSERT INTO login_blocks (type, identifier, failed_count, lock_until) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE failed_count = VALUES(failed_count), lock_until = VALUES(lock_until)'
        );
        $upsert->execute([$type, $identifier, $count, $lockUntil]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $count;
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function clear_auth_failures(PDO $pdo, string $type, string $identifier): void
{
    assert_auth_rate_key($type, $identifier);
    $statement = $pdo->prepare('DELETE FROM login_blocks WHERE type = ? AND identifier = ?');
    $statement->execute([$type, $identifier]);
}

/** @return array{ip:string,username:string} */
function recovery_rate_keys(string $ip, string $username): array
{
    $validatedIp = filter_var($ip, FILTER_VALIDATE_IP);
    return [
        'ip' => 'recovery-ip:' . (is_string($validatedIp) ? $validatedIp : '0.0.0.0'),
        'username' => 'recovery-account:' . strtolower(trim($username)),
    ];
}

function recovery_lock_until(PDO $pdo, array $keys): ?DateTimeImmutable
{
    $ipLock = auth_lock_until($pdo, 'ip', (string) ($keys['ip'] ?? ''));
    $accountLock = auth_lock_until($pdo, 'username', (string) ($keys['username'] ?? ''));
    if ($ipLock === null) {
        return $accountLock;
    }
    if ($accountLock === null) {
        return $ipLock;
    }
    return $ipLock > $accountLock ? $ipLock : $accountLock;
}

function record_recovery_failure(PDO $pdo, array $keys): void
{
    record_auth_failure($pdo, 'ip', (string) ($keys['ip'] ?? ''), 20, 30);
    record_auth_failure($pdo, 'username', (string) ($keys['username'] ?? ''), 5, 30);
}

function clear_recovery_account_failures(PDO $pdo, array $keys): void
{
    clear_auth_failures($pdo, 'username', (string) ($keys['username'] ?? ''));
}

function assert_auth_rate_key(string $type, string $identifier): void
{
    if (!in_array($type, ['ip', 'username'], true)) {
        throw new InvalidArgumentException('认证限制类型无效。');
    }
    if ($identifier === '' || strlen($identifier) > 100) {
        throw new InvalidArgumentException('认证限制标识无效。');
    }
}
