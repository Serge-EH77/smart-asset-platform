<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/Auth.php';
Auth::start();
$user = Auth::requireUser();
$codes = $_SESSION['new_recovery_codes'] ?? null;
unset($_SESSION['new_recovery_codes']);
if (!is_array($codes)) { header('Location: index.php'); exit; }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Recovery codes | AssetSphere</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5" style="max-width:600px"><div class="card shadow-sm"><div class="card-body p-4"><h1 class="h3">Save your recovery codes</h1><div class="alert alert-warning">Each code can be used once. Store these somewhere safe. They will not be shown again.</div><div class="row g-2 mb-3"><?php foreach($codes as $c): ?><div class="col-6"><code><?=htmlspecialchars($c,ENT_QUOTES)?></code></div><?php endforeach; ?></div><button class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(<?=json_encode(implode("\n",$codes))?>)">Copy codes</button> <a class="btn btn-primary" href="index.php">Continue to dashboard</a></div></div></main></body></html>
