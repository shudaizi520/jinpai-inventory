<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/registration.php';

$error = '';
$success = '';
$registrationMode = registration_mode($pdo);
$initialSetup = initial_admin_setup_available($pdo);
$registrationClosed = !$initialSetup && !registration_is_available($registrationMode);
$formAction = (string) ($_POST['form_action'] ?? '');

if ($registrationClosed) {
    http_response_code(403);
    $error = '系统当前已关闭新账号注册，请联系管理员。';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();
        if ($formAction === 'initial_admin_setup') {
            register_initial_admin($pdo, $_POST);
            $success = '管理员创建成功！初始化入口已经自动关闭。';
        } elseif ($initialSetup) {
            throw new HttpException('请通过当前初始化页面创建管理员。', 400);
        } else {
            register_primary_account(
                $pdo,
                $_POST,
                client_ip($_SERVER, app_config_list('TRUSTED_PROXIES'))
            );
            $success = '注册成功！您的账号和密保信息已安全保存。';
        }
    } catch (HttpException $exception) {
        if ($formAction === 'initial_admin_setup' && !initial_admin_setup_available($pdo)) {
            header('Location: login.php');
            exit;
        }
        http_response_code($exception->statusCode());
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        $requestId = safe_log($exception);
        $error = '注册暂时无法完成，请稍后重试。请求编号：' . $requestId;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $initialSetup ? '初始化管理员' : '注册'; ?> - 金牌卖家进销存</title>
    <script src="assets/theme.js?v=1"></script>
    <link rel="icon" type="image/svg+xml" href="assets/inventory-logo.svg?v=20261215.3">
    <script src="assets/tailwindcss.js"></script>
    <style>
        input::placeholder { color: #94a3b8; font-size: 14px; }
        /* 隐藏滚动条以保持页面整洁 */
        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
    </style>
    <link rel="stylesheet" href="assets/workstation.css?v=20261216.1">
</head>
<body class="access-page">
    <div class="access-box registration-box">
        <div class="theme-picker"></div>
        <div class="text-center mb-8">
            <div class="flex justify-center mb-3">
                <img src="assets/inventory-logo.svg?v=20261215.3" alt="金牌卖家进销存" class="w-11 h-11">
            </div>
            <h2 class="text-[20px] font-black text-[#8B0000] tracking-wider"><?php echo $initialSetup ? '初始化系统管理员' : '创建主账号'; ?></h2>
            <?php if ($initialSetup): ?>
                <p class="mt-3 text-xs leading-relaxed text-slate-500">这是新系统的一次性初始化。管理员创建成功后，此入口会自动关闭。</p>
            <?php endif; ?>
        </div>

        <?php if($error): ?>
            <div class="bg-red-50 text-red-600 border border-red-100 p-3 rounded-xl mb-6 text-sm font-bold shadow-sm text-center">
                <?php echo e($error); ?>
            </div>
        <?php endif; ?>

        <?php if($registrationClosed): ?>
            <a href="login.php" class="block w-full text-center bg-[#8B0000] text-white font-bold py-3.5 rounded-xl hover:bg-[#600000] shadow-lg shadow-red-900/20 transition-all text-[15px] tracking-widest">返回登录</a>
        <?php elseif($success): ?>
            <div class="bg-emerald-50 text-emerald-700 border border-emerald-200 p-4 rounded-xl mb-6 text-center font-bold shadow-sm">🎉 <?php echo e($success); ?></div>
            <a href="login.php" class="block w-full text-center bg-[#8B0000] text-white font-bold py-3.5 rounded-xl hover:bg-[#600000] shadow-lg shadow-red-900/20 transition-all text-[15px] tracking-widest">立即前往登录</a>
        <?php else: ?>
            <form method="POST" class="flex flex-col gap-5">
                <input type="hidden" name="_csrf_token" value="<?php echo e(csrf_token()); ?>">
                <?php if ($initialSetup): ?>
                    <input type="hidden" name="form_action" value="initial_admin_setup">
                <?php endif; ?>

                <div class="space-y-4">
                    <div>
                        <label for="access_username">用户名</label>
                        <input type="text" name="username" id="access_username" required placeholder="请设置系统用户名" autocomplete="off" class="w-full bg-[#F8F9FA] border border-slate-200 rounded-xl px-4 py-3.5 focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] outline-none transition-all text-slate-800 font-medium text-sm">
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label for="access_password">登录密码</label>
                        <input type="password" name="password" id="access_password" minlength="<?= LOGIN_PASSWORD_MIN_LENGTH ?>" maxlength="128" required autocomplete="new-password" placeholder="至少 <?= LOGIN_PASSWORD_MIN_LENGTH ?> 位" class="w-full bg-[#F8F9FA] border border-slate-200 rounded-xl px-4 py-3.5 focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] outline-none transition-all text-slate-800 font-medium text-sm">
                        </div>
                        <div>
                            <label for="access_password_confirm">确认密码</label>
                        <input type="password" name="password_confirm" id="access_password_confirm" minlength="<?= LOGIN_PASSWORD_MIN_LENGTH ?>" maxlength="128" required autocomplete="new-password" placeholder="再次确认密码" class="w-full bg-[#F8F9FA] border border-slate-200 rounded-xl px-4 py-3.5 focus:bg-white focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] outline-none transition-all text-slate-800 font-medium text-sm">
                        </div>
                    </div>
                    <?php if (!$initialSetup && $registrationMode === 'invite'): ?>
                        <div>
                            <label for="access_invite_code">邀请码</label>
                        <input type="text" name="invite_code" id="access_invite_code" required autocomplete="off" maxlength="64" placeholder="请输入管理员提供的邀请码" class="w-full bg-[#FFF7ED] border border-orange-200 rounded-xl px-4 py-3.5 focus:bg-white focus:border-orange-500 focus:ring-1 focus:ring-orange-500 outline-none transition-all text-slate-800 font-medium text-sm uppercase">
                        </div>
                    <?php endif; ?>
                </div>

                <div class="bg-slate-50 border border-slate-200 p-5 rounded-2xl space-y-4 mt-2">
                    <h3 class="text-[13px] font-black text-[#8B0000] mb-3 flex items-center gap-1.5 tracking-wide">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                        找回密码的密保问题
                    </h3>

                    <div>
                        <select name="q1" class="w-full text-xs font-bold text-slate-500 bg-[#F8F9FA] border border-slate-200 border-b-0 rounded-t-xl px-3 py-2 outline-none focus:border-[#8B0000] transition-all">
                            <option value="您出生的城市是哪里？">问题1：您出生的城市是哪里？</option>
                            <option value="您小学班主任的名字是？">问题1：您小学班主任的名字是？</option>
                            <option value="您的初恋名字是？">问题1：您的初恋名字是？</option>
                            <option value="您第一份工作的公司名是？">问题1：您第一份工作的公司名是？</option>
                            <option value="您最喜欢的明星/偶像名字是？">问题1：您最喜欢的明星/偶像名字是？</option>
                            <option value="您的家乡所在省份是？">问题1：您的家乡所在省份是？</option>
                        </select>
                        <input type="text" name="a1" required placeholder="输入答案" class="w-full text-sm bg-white border border-slate-200 rounded-b-xl px-4 py-2.5 focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] outline-none relative z-10 transition-all text-slate-800 font-medium">
                    </div>

                    <div>
                        <select name="q2" class="w-full text-xs font-bold text-slate-500 bg-[#F8F9FA] border border-slate-200 border-b-0 rounded-t-xl px-3 py-2 outline-none focus:border-[#8B0000] transition-all">
                            <option value="您父亲的姓名是？">问题2：您父亲的姓名是？</option>
                            <option value="您人生中第一辆车的品牌是？">问题2：您人生中第一辆车的品牌是？</option>
                            <option value="您母亲的姓名是？">问题2：您母亲的姓名是？</option>
                            <option value="您最喜欢的宠物名字是？">问题2：您最喜欢的宠物名字是？</option>
                            <option value="您的高中校名是？">问题2：您的高中校名是？</option>
                            <option value="您的学号/工号是？">问题2：您的学号/工号是？</option>
                        </select>
                        <input type="text" name="a2" required placeholder="输入答案" class="w-full text-sm bg-white border border-slate-200 rounded-b-xl px-4 py-2.5 focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] outline-none relative z-10 transition-all text-slate-800 font-medium">
                    </div>

                    <div>
                        <select name="q3" class="w-full text-xs font-bold text-slate-500 bg-[#F8F9FA] border border-slate-200 border-b-0 rounded-t-xl px-3 py-2 outline-none focus:border-[#8B0000] transition-all">
                            <option value="您最好朋友的名字是？">问题3：您最好朋友的名字是？</option>
                            <option value="您最喜欢的一部电影是？">问题3：您最喜欢的一部电影是？</option>
                            <option value="您最喜欢的食物是？">问题3：您最喜欢的食物是？</option>
                            <option value="您的大学室友名字是？">问题3：您的大学室友名字是？</option>
                            <option value="您的伴侣生日是？">问题3：您的伴侣生日是？</option>
                            <option value="您最想去的国家是？">问题3：您最想去的国家是？</option>
                        </select>
                        <input type="text" name="a3" required placeholder="输入答案" class="w-full text-sm bg-white border border-slate-200 rounded-b-xl px-4 py-2.5 focus:border-[#8B0000] focus:ring-1 focus:ring-[#8B0000] outline-none relative z-10 transition-all text-slate-800 font-medium">
                    </div>
                </div>

                <button type="submit" class="w-full bg-[#8B0000] text-white font-bold py-3.5 rounded-xl hover:bg-[#600000] shadow-lg shadow-red-900/20 transition-all mt-2 text-[15px] tracking-widest">
                    <?php echo $initialSetup ? '创建管理员并完成初始化' : '创建主账号'; ?>
                </button>
            </form>

            <?php if (!$initialSetup): ?>
                <div class="mt-6 text-center text-xs font-medium text-slate-400">
                    已有账户？ <a href="login.php" class="text-[#8B0000] font-bold hover:underline transition-colors">返回登录</a>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <footer>© 2026 金牌卖家进销存系统</footer>

</body>
</html>
