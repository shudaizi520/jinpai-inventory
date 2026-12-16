<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/registration.php';

$registrationMode = registration_mode($pdo);
$ip = client_ip($_SERVER, app_config_list('TRUSTED_PROXIES'));

if (initial_admin_setup_available($pdo)) {
    header('Location: register.php');
    exit;
}

// A locked tab can outlive its PHP login. Use the normal sign-in checks with a fresh form.
$inlineUnlock = ($_GET['unlock'] ?? '') === '1';
if ($inlineUnlock) {
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        json_response(['csrf' => csrf_token()]);
    }
}

function login_lock_message(PDO $pdo, string $ip, string $username): ?string
{
    $ipLock = auth_lock_until($pdo, 'ip', $ip);
    $usernameLock = $username !== '' ? auth_lock_until($pdo, 'username', $username) : null;
    $lock = $ipLock ?? $usernameLock;
    if ($lock === null) {
        return null;
    }
    $minutes = max(1, (int) ceil(($lock->getTimestamp() - time()) / 60));
    return "登录尝试过多，请 {$minutes} 分钟后再试。";
}

function record_login_failure(PDO $pdo, string $ip, string $username, bool $includeUsername = true): int
{
    record_auth_failure($pdo, 'ip', $ip, 20, 15);
    return $includeUsername && $username !== ''
        ? record_auth_failure($pdo, 'username', $username, 5, 15)
        : 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['api_action'])) {
    header('Content-Type: application/json');
    try {
        require_csrf();
        $u = trim((string) ($_POST['username'] ?? ''));
        if ($u === '' || strlen($u) > 50) {
            throw new HttpException('无法验证该账号的找回信息。', 400);
        }
        $recoveryKeys = recovery_rate_keys($ip, $u);
        $recoveryLock = recovery_lock_until($pdo, $recoveryKeys);
        if ($recoveryLock !== null) {
            $minutes = max(1, (int) ceil(($recoveryLock->getTimestamp() - time()) / 60));
            throw new HttpException("找回尝试过多，请 {$minutes} 分钟后再试。", 429);
        }

        if ($_POST['api_action'] === 'get_q') {
            $stmt = $pdo->prepare("SELECT sec_q1, sec_q2, sec_q3 FROM users WHERE username = ? AND parent_id = 0");
            $stmt->execute([$u]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user || empty($user['sec_q1'])) {
                record_recovery_failure($pdo, $recoveryKeys);
                throw new HttpException('无法验证该账号的找回信息。', 400);
            }
            echo json_encode(['status' => 'success', 'data' => $user], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($_POST['api_action'] === 'reset_pwd') {
            $answers = [
                trim((string) ($_POST['a1'] ?? '')),
                trim((string) ($_POST['a2'] ?? '')),
                trim((string) ($_POST['a3'] ?? '')),
            ];
            $newPassword = (string) ($_POST['new_pwd'] ?? '');
            $passwordCheck = validate_password($newPassword);
            if (!$passwordCheck['valid']) {
                throw new HttpException(implode(' ', $passwordCheck['errors']), 400);
            }

            $stmt = $pdo->prepare("SELECT id, sec_a1, sec_a2, sec_a3 FROM users WHERE username = ? AND parent_id = 0");
            $stmt->execute([$u]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            $checks = $user ? [
                verify_stored_secret($answers[0], (string) $user['sec_a1']),
                verify_stored_secret($answers[1], (string) $user['sec_a2']),
                verify_stored_secret($answers[2], (string) $user['sec_a3']),
            ] : [];

            if ($user && array_reduce($checks, fn (bool $valid, array $check): bool => $valid && $check['valid'], true)) {
                $stmt = $pdo->prepare("UPDATE users SET password = ?, sec_a1 = ?, sec_a2 = ?, sec_a3 = ?, session_version = session_version + 1 WHERE id = ?");
                $stmt->execute([
                    password_hash($newPassword, PASSWORD_DEFAULT),
                    $checks[0]['upgrade_hash'] ?? $user['sec_a1'],
                    $checks[1]['upgrade_hash'] ?? $user['sec_a2'],
                    $checks[2]['upgrade_hash'] ?? $user['sec_a3'],
                    $user['id'],
                ]);
                clear_recovery_account_failures($pdo, $recoveryKeys);
                echo json_encode(['status' => 'success'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            record_recovery_failure($pdo, $recoveryKeys);
            throw new HttpException('无法验证该账号的找回信息。', 400);
        }
        throw new HttpException('未知操作。', 400);
    } catch (HttpException $exception) {
        http_response_code($exception->statusCode());
        echo json_encode(['status' => 'error', 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $exception) {
        $requestId = safe_log($exception);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => '请求暂时无法完成，请稍后重试。请求编号：' . $requestId], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['api_action'])) {
    try {
        $username = trim((string) ($_POST['username'] ?? ''));
        require_csrf();
        $password = (string) ($_POST['password'] ?? '');
        if ($inlineUnlock) {
            $expectedId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$expectedId || $expectedId < 1 || (isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] !== $expectedId)) {
                throw new HttpException('当前登录账号已切换，请选择「切换账号」重新登录。', 409);
            }
        }
        if ($username === '' || strlen($username) > 50) {
            throw new HttpException('用户名或密码不正确。', 400);
        }
        if ($lockMsg = login_lock_message($pdo, $ip, $username)) {
            throw new HttpException($lockMsg, 429);
        }

            $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch();
            $verification = $user
                ? verify_stored_secret($password, (string) $user['password'])
                : ['valid' => false, 'upgrade_hash' => null];
            if ($user && $verification['valid'] && (!$inlineUnlock || (int) $user['id'] === $expectedId)) {
                clear_auth_failures($pdo, 'ip', $ip);
                clear_auth_failures($pdo, 'username', $username);
                if ($verification['upgrade_hash'] !== null) {
                    $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                        ->execute([$verification['upgrade_hash'], $user['id']]);
                }
                establish_authenticated_session($user);
                $_SESSION["fresh_login"] = true;
                session_write_close();
                if ($inlineUnlock) json_response(['status'=>'success']);
                header('Location: index.php');
                exit;
            }
            $failures = record_login_failure($pdo, $ip, $username);
            $remaining = max(0, 5 - $failures);
            throw new HttpException($remaining > 0
                ? "用户名或密码不正确，还可尝试 {$remaining} 次。"
                : '登录尝试过多，账号已暂时锁定。', 401);
    } catch (HttpException $exception) {
        http_response_code($exception->statusCode());
        if ($inlineUnlock) {
            json_response(['status'=>'error', 'message'=>$exception->statusCode() === 403
                ? '验证已更新，请重新输入密码。' : $exception->getMessage()], $exception->statusCode());
        }
        $error = $exception->statusCode() === 403
            ? '登录页已过期，页面已更新，请重新输入密码。'
            : $exception->getMessage();
    } catch (Throwable $exception) {
        $requestId = safe_log($exception);
        $error = '登录暂时无法完成，请稍后重试。请求编号：' . $requestId;
        if ($inlineUnlock) json_response(['status'=>'error', 'message'=>$error], 500);
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>登录 - 金牌卖家进销存</title>
    <script src="assets/theme.js?v=1"></script>
    <link rel="icon" type="image/svg+xml" href="assets/inventory-logo.svg?v=20261215.3">
    <link rel="stylesheet" href="assets/workstation.css?v=20261216.1">
</head>
<body class="access-page sign-in">
    <main class="login-shell">
        <div class="theme-picker"></div>
        <div class="login-brand">
            <div class="login-name">
                <img width="40" height="40" src="assets/inventory-logo.svg?v=20261215.3" alt="">
                金牌卖家<span>进销存系统</span>
            </div>
            <img class="login-art" src="assets/warehouse.svg?v=20261215.3" width="480" height="360" alt="">
            <div class="login-modules" aria-hidden="true">整机库存 <i></i> 零配件 <i></i> 售后维修</div>
        </div>
        <div class="login-content">
            <section id="loginPanel" aria-labelledby="login-title">
                <h1 id="login-title">登录工作台</h1>
                <p class="login-hint"><?= match ($_GET['reason'] ?? '') {
                    'expired' => '登录状态已失效，请重新登录。',
                    'locked' => '连续输入错误，账号已暂时锁定，请稍后再试。',
                    default => '主账号和员工账号均可登录',
                } ?></p>
                <form method="post" id="loginForm">
                    <input type="hidden" name="_csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <div>
                        <label for="access_username">用户名</label>
                        <div class="login-field">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2"/></svg>
                            <input type="text" name="username" id="access_username" required placeholder="请输入用户名"
                                   value="<?= e($username ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false">
                        </div>
                    </div>
                    <div>
                        <div class="login-row">
                            <label for="access_password">登录密码</label>
                            <button type="button" id="forgot">忘记密码？</button>
                        </div>
                        <div class="login-field">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M7 10V7a5 5 0 0 1 10 0v3m-5 5v2"/></svg>
                            <input type="password" name="password" id="access_password" required placeholder="请输入登录密码" autocomplete="current-password">
                            <button type="button" class="login-eye" aria-label="显示密码" aria-pressed="false" aria-controls="access_password">
                                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 12q10-16 20 0-10 16-20 0Z"/><circle cx="12" cy="12" r="3"/><path class="eye-slash" d="M3 3l18 18"/></svg>
                            </button>
                        </div>
                        <small id="capsNote" hidden>大写锁定已开启</small>
                    </div>
                    <p class="login-message" role="alert" id="loginMessage"><?= e($error) ?></p>
                    <button type="submit" class="login-action" id="loginBtn">登录</button>
                </form>
                <?php if (registration_is_available($registrationMode)): ?>
                    <p class="login-register">还没有主账号？ <a href="register.php"><?= $registrationMode === 'invite' ? '使用邀请码注册' : '注册主账号' ?></a></p>
                <?php endif; ?>
            </section>
            <section id="recoverPanel" aria-labelledby="recovery-title" hidden>
                <h1 id="recovery-title">找回主账号密码</h1>
                <p class="login-hint">员工账号请联系主账号重置密码</p>
                <form id="recoverForm">
                    <div id="rec_step1">
                        <label for="rec_user">主账号用户名</label>
                        <input id="rec_user" placeholder="请输入用户名" autocomplete="username" required>
                    </div>
                    <fieldset id="rec_step2" disabled hidden>
                        <?php for ($i=1; $i<=3; $i++): ?>
                        <div>
                            <label for="rec_a<?= $i ?>" id="lbl_q<?= $i ?>"></label>
                            <input id="rec_a<?= $i ?>" placeholder="请输入答案" autocomplete="off" required>
                        </div>
                        <?php endfor; ?>
                        <div>
                            <label for="rec_new_pwd">新登录密码</label>
                            <input type="password" id="rec_new_pwd" placeholder="至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位"
                                   autocomplete="new-password" minlength="<?= LOGIN_PASSWORD_MIN_LENGTH ?>" maxlength="128" required>
                        </div>
                    </fieldset>
                    <p class="login-message" id="recMessage" role="alert"></p>
                    <button type="submit" class="login-action" id="recSubmit">下一步</button>
                </form>
                <button type="button" class="login-back" id="backToLogin">返回登录</button>
            </section>
        </div>
    </main>
    <footer>© <?= date('Y') ?> 金牌卖家进销存系统</footer>
    <script>
    const byId = id => document.getElementById(id);
    const form = byId('loginForm');
    const password = byId('access_password');
    const eye = document.querySelector('.login-eye');
    function showPassword(visible) {
        password.type = visible ? 'text' : 'password';
        eye.setAttribute('aria-pressed', String(visible));
        eye.setAttribute('aria-label', visible ? '隐藏密码' : '显示密码');
    }
    eye.addEventListener('click', () => showPassword(password.type === 'password'));
    for (const type of ['keydown', 'keyup']) {
        password.addEventListener(type, event => {
            byId('capsNote').hidden = !event.getModifierState('CapsLock');
        });
    }
    password.addEventListener('blur', () => byId('capsNote').hidden = true);
    form.addEventListener('submit', event => {
        const button = byId('loginBtn');
        if (button.disabled) return event.preventDefault();
        showPassword(false);
        button.disabled = true;
        button.textContent = '登录中…';
    });
    window.addEventListener('pageshow', () => {
        byId('loginBtn').disabled = false;
        byId('loginBtn').textContent = '登录';
    });

    const recovery = byId('recoverForm');
    const questions = byId('rec_step2');
    const user = byId('rec_user');
    const submit = byId('recSubmit');
    let pending = null;
    function toggleRecover(show) {
        pending?.abort();
        pending = null;
        showPassword(false);
        password.value = '';
        byId('loginPanel').hidden = show;
        byId('recoverPanel').hidden = !show;
        byId('recMessage').textContent = byId('loginMessage').textContent = '';
        byId('loginMessage').classList.remove('success');
        recovery.reset();
        questions.hidden = questions.disabled = true;
        byId('rec_step1').hidden = false;
        user.disabled = submit.disabled = false;
        submit.textContent = '下一步';
        if (show) user.value = byId('access_username').value;
        (show ? user : byId('access_username')).focus();
    }
    byId('forgot').addEventListener('click', () => toggleRecover(true));
    byId('backToLogin').addEventListener('click', () => toggleRecover(false));
    recovery.addEventListener('submit', async event => {
        event.preventDefault();
        if (pending) return;
        const reset = !questions.disabled;
        const fd = new FormData();
        fd.set('_csrf_token', form.elements._csrf_token.value);
        fd.set('username', user.value.trim());
        fd.set('api_action', reset ? 'reset_pwd' : 'get_q');
        if (reset) {
            for (let i=1; i<=3; i++) fd.set('a'+i, byId('rec_a'+i).value.trim());
            fd.set('new_pwd', byId('rec_new_pwd').value);
        }
        const request = pending = new AbortController();
        submit.disabled = user.disabled = true;
        byId('recMessage').textContent = '';
        try {
            const response = await fetch('login.php', {method:'POST', body:fd, signal:request.signal});
            const result = await response.json();
            if (pending !== request) return;
            if (result.status !== 'success') {
                byId('recMessage').textContent = result.message || '验证失败，请重试。';
            } else if (!reset) {
                for (let i=1; i<=3; i++) byId('lbl_q'+i).textContent = result.data['sec_q'+i];
                byId('rec_step1').hidden = true;
                questions.disabled = questions.hidden = false;
                submit.textContent = '重置密码';
                byId('rec_a1').focus();
            } else {
                byId('access_username').value = user.value.trim();
                toggleRecover(false);
                byId('loginMessage').classList.add('success');
                byId('loginMessage').textContent = '密码已重置，请使用新密码登录。';
                password.focus();
            }
        } catch (error) {
            if (pending === request) byId('recMessage').textContent = '暂时无法连接，请重试。';
        } finally {
            if (pending === request) {
                pending = null;
                submit.disabled = false;
                user.disabled = !questions.disabled;
            }
        }
    });
    </script>
</body>
</html>
