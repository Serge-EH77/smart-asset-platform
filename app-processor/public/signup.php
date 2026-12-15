<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
if (Auth::user()) { header('Location: setup-2fa.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::checkCsrf();
    $name = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    if ($name === '' || strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        $error = 'Enter a valid name and email address.';
    } elseif (strlen($password) < 12 || strlen($password) > 200) {
        $error = 'Use a password between 12 and 200 characters.';
    } else {
        try {
            $pdo = Database::getConnection();
            $s = $pdo->prepare('INSERT INTO users(full_name,email,password_hash) VALUES(:name,:email,:hash) RETURNING user_id');
            $s->execute(['name'=>$name,'email'=>$email,'hash'=>password_hash($password, PASSWORD_DEFAULT)]);
            session_regenerate_id(true);
            $_SESSION['user_id'] = $s->fetchColumn();
            header('Location: setup-2fa.php'); exit;
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') $error = 'An account with that email already exists.';
            else { error_log('Signup failed: '.get_class($e)); $error = 'Registration is temporarily unavailable.'; }
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Create account | SmartAsset</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5" style="max-width:520px"><div class="card shadow-sm"><div class="card-body p-4"><h1 class="h3">Create your AssetSphere account</h1><p class="text-secondary">Your assets and searches will be private to your account.</p><?php if($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(Auth::csrf(),ENT_QUOTES)?>"><label class="form-label">Full name</label><input class="form-control mb-3" name="name" maxlength="150" required><label class="form-label">Email</label><input class="form-control mb-3" type="email" name="email" maxlength="255" autocomplete="email" required><label class="form-label">Password (12+ characters)</label><input class="form-control mb-3" type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required><button class="btn btn-primary w-100">Create account</button></form><p class="mt-3 mb-0 text-center"><a href="login.php">Already have an account? Sign in</a></p></div></div></main></body></html>
