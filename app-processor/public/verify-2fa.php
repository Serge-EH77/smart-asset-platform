<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
$uid = $_SESSION['pending_user_id'] ?? null;
if (!is_string($uid)) { header('Location: login.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $code = trim((string)($_POST['code'] ?? ''));
    try {
        $pdo = Database::getConnection();
        $s = $pdo->prepare('SELECT user_id,email,two_factor_enabled,two_factor_secret FROM users WHERE user_id=:id');
        $s->execute(['id'=>$uid]); $u = $s->fetch();
        $ok = false;
        $ipHash = hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), Auth::authKey());
        if ($u && $u['two_factor_enabled'] && $u['two_factor_secret']) {
            $attemptQuery = $pdo->prepare('SELECT locked_until FROM auth_login_attempts WHERE email=:email AND ip_hash=:ip');
            $attemptQuery->execute(['email'=>$u['email'],'ip'=>$ipHash]);
            $attemptRow = $attemptQuery->fetch();
            if ($attemptRow && $attemptRow['locked_until'] && strtotime($attemptRow['locked_until']) > time()) {
                $error = 'Too many verification attempts. Try again later.';
            } else {
                $ok = Auth::verifyTotp(Auth::decryptSecret($u['two_factor_secret']), $code);
                if (!$ok) $ok = Auth::consumeRecoveryCode($pdo, $uid, $code);
                if ($ok) {
                    $pdo->prepare('DELETE FROM auth_login_attempts WHERE email=:email AND ip_hash=:ip')->execute(['email'=>$u['email'],'ip'=>$ipHash]);
                } else {
                    $pdo->prepare("INSERT INTO auth_login_attempts(email,ip_hash,attempts,window_started_at,locked_until)
                        VALUES(:email,:ip,1,NOW(),NULL)
                        ON CONFLICT(email,ip_hash) DO UPDATE SET
                        attempts=CASE WHEN auth_login_attempts.window_started_at < NOW()-INTERVAL '15 minutes' THEN 1 ELSE auth_login_attempts.attempts+1 END,
                        window_started_at=CASE WHEN auth_login_attempts.window_started_at < NOW()-INTERVAL '15 minutes' THEN NOW() ELSE auth_login_attempts.window_started_at END,
                        locked_until=CASE WHEN (CASE WHEN auth_login_attempts.window_started_at < NOW()-INTERVAL '15 minutes' THEN 1 ELSE auth_login_attempts.attempts+1 END) >= 8 THEN NOW()+INTERVAL '15 minutes' ELSE NULL END")
                        ->execute(['email'=>$u['email'],'ip'=>$ipHash]);
                }
            }
        } elseif ($u && !$u['two_factor_enabled']) {
            $_SESSION['user_id'] = $uid;
            unset($_SESSION['pending_user_id']);
            header('Location: setup-2fa.php'); exit;
        }
        if ($ok) {
            Auth::regenerate();
            $_SESSION['user_id'] = $uid;
            header('Location: index.php'); exit;
        }
        if ($error === '') $error = 'The authenticator code or recovery code is invalid.';
    } catch (Throwable $e) { error_log('2FA verification failed: '.get_class($e)); $error = 'Verification is temporarily unavailable.'; }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Two-factor verification | SmartAsset</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5" style="max-width:480px"><div class="card shadow-sm"><div class="card-body p-4"><h1 class="h3">Two-factor verification</h1><p class="text-secondary">Enter the six-digit code from Google Authenticator, or a one-time recovery code.</p><?php if($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(Auth::csrf(),ENT_QUOTES)?>"><label class="form-label">Authentication code</label><input class="form-control mb-3" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus><button class="btn btn-primary w-100">Verify and sign in</button></form></div></div></main></body></html>
