<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
$user = Auth::user();
if (!$user) { header('Location: login.php'); exit; }
if ($user['two_factor_enabled']) { header('Location: index.php'); exit; }
$error = '';
if (empty($_SESSION['pending_2fa_secret'])) $_SESSION['pending_2fa_secret'] = Auth::newTotpSecret();
$secret = $_SESSION['pending_2fa_secret'];
$issuer = 'AssetSphere';
$label = rawurlencode($issuer . ':' . $user['email']);
$otpauth = 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $code = trim((string)($_POST['code'] ?? ''));
    if (!Auth::verifyTotp($secret, $code)) $error = 'That code did not match. Check your phone time and try again.';
    else {
        try {
            $pdo = Database::getConnection();
            $codes = Auth::randomRecoveryCodes();
            $pdo->beginTransaction();
            $s = $pdo->prepare('UPDATE users SET two_factor_enabled=TRUE,two_factor_secret=:secret,updated_at=NOW() WHERE user_id=:id');
            $s->execute(['secret'=>Auth::encryptSecret($secret),'id'=>$user['user_id']]);
            $pdo->prepare('DELETE FROM user_recovery_codes WHERE user_id=:id')->execute(['id'=>$user['user_id']]);
            $insert = $pdo->prepare('INSERT INTO user_recovery_codes(user_id,code_hash) VALUES(:id,:hash)');
            foreach ($codes as $c) $insert->execute(['id'=>$user['user_id'],'hash'=>hash('sha256',$c)]);
            $pdo->commit();
            unset($_SESSION['pending_2fa_secret']);
            $_SESSION['new_recovery_codes'] = $codes;
            header('Location: recovery-codes.php'); exit;
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            error_log('2FA enrollment failed: '.get_class($e)); $error = 'Could not save 2FA setup. Try again.';
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Set up Google Authenticator | AssetSphere</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script></head><body class="bg-light"><main class="container py-5" style="max-width:600px"><div class="card shadow-sm"><div class="card-body p-4"><h1 class="h3">Set up Google Authenticator</h1><p>Scan this QR code in Google Authenticator, then enter the current six-digit code to activate your account.</p><div id="qrcode" class="d-flex justify-content-center my-4"></div><p class="small text-secondary">Can't scan? Enter this setup key manually:</p><code class="user-select-all"><?=htmlspecialchars($secret,ENT_QUOTES)?></code><p class="small text-secondary mt-3">Account: <?=htmlspecialchars($user['email'],ENT_QUOTES)?></p><?php if($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error,ENT_QUOTES)?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(Auth::csrf(),ENT_QUOTES)?>"><label class="form-label">Six-digit code</label><input class="form-control mb-3" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required><button class="btn btn-primary w-100">Enable two-factor authentication</button></form></div></div></main><script>new QRCode(document.getElementById('qrcode'),{text:<?=json_encode($otpauth,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>,width:220,height:220});</script></body></html>
