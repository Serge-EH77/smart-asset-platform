<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
if (Auth::user()) { header('Location: index.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $ipHash = hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), Auth::authKey());
    try {
        $pdo = Database::getConnection();
        $q = $pdo->prepare('SELECT attempts, locked_until, window_started_at FROM auth_login_attempts WHERE email=:email AND ip_hash=:ip');
        $q->execute(['email'=>$email,'ip'=>$ipHash]); $attempt = $q->fetch();
        if ($attempt && $attempt['locked_until'] && strtotime($attempt['locked_until']) > time()) {
            $error = 'Too many attempts. Try again later.';
        } else {
            $s = $pdo->prepare('SELECT user_id, password_hash, two_factor_enabled FROM users WHERE email=:email');
            $s->execute(['email'=>$email]); $user = $s->fetch();
            if ($user && password_verify($password, $user['password_hash'])) {
                $pdo->prepare('DELETE FROM auth_login_attempts WHERE email=:email AND ip_hash=:ip')->execute(['email'=>$email,'ip'=>$ipHash]);
                session_regenerate_id(true);
                if (!$user['two_factor_enabled']) {
                    $_SESSION['user_id'] = $user['user_id'];
                    header('Location: setup-2fa.php'); exit;
                }
                $_SESSION['pending_user_id'] = $user['user_id'];
                header('Location: verify-2fa.php'); exit;
            }
            $pdo->prepare("INSERT INTO auth_login_attempts(email,ip_hash,attempts,window_started_at,locked_until)
                VALUES(:email,:ip,1,NOW(),NULL)
                ON CONFLICT(email,ip_hash) DO UPDATE SET
                attempts=CASE WHEN auth_login_attempts.window_started_at < NOW()-INTERVAL '15 minutes' THEN 1 ELSE auth_login_attempts.attempts+1 END,
                window_started_at=CASE WHEN auth_login_attempts.window_started_at < NOW()-INTERVAL '15 minutes' THEN NOW() ELSE auth_login_attempts.window_started_at END,
                locked_until=CASE WHEN (CASE WHEN auth_login_attempts.window_started_at < NOW()-INTERVAL '15 minutes' THEN 1 ELSE auth_login_attempts.attempts+1 END) >= 8 THEN NOW()+INTERVAL '15 minutes' ELSE NULL END")
                ->execute(['email'=>$email,'ip'=>$ipHash]);
            $error = 'Email or password is incorrect.';
        }
    } catch (Throwable $e) { error_log('Login failed: '.get_class($e)); $error = 'Sign-in is temporarily unavailable.'; }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sign in | SmartAsset</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5" style="max-width:480px"><div class="card shadow-sm"><div class="card-body p-4"><h1 class="h3">Sign in</h1><p class="text-secondary">Access your private asset dashboard.</p><?php if($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(Auth::csrf(),ENT_QUOTES)?>"><label class="form-label">Email</label><input class="form-control mb-3" type="email" name="email" autocomplete="username" required><label class="form-label">Password</label><input class="form-control mb-3" type="password" name="password" autocomplete="current-password" required><button class="btn btn-primary w-100">Continue</button></form><p class="mt-3 mb-0 text-center"><a href="signup.php">Create an account</a></p></div></div></main></body></html>
