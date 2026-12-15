<?php
declare(strict_types=1);
// Invoked only as an ECS one-off task; not in Apache's document root.
require_once '/var/www/shared/Database.php';
$phase = 'connect';
try {
    $pdo = Database::getConnection();
    $phase = 'initialize schema';
    $sql = file_get_contents('/var/www/bootstrap/init.sql');
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('Schema file missing');
    }
    // Only initialize an empty cloud database. Never reset an existing schema.
    if (!$pdo->query("SELECT CASE WHEN to_regclass('public.assets') IS NULL THEN 0 ELSE 1 END")->fetchColumn()) {
        $pdo->exec($sql);
    }
    $phase = 'apply multi-user authentication migration';
    $migration = file_get_contents('/var/www/bootstrap/004_multi_user_auth.sql');
    if ($migration === false || trim($migration) === '') {
        throw new RuntimeException('Authentication migration missing');
    }
    $pdo->exec($migration);
    $phase = 'verify schema';
    $columns = $pdo->query("SELECT attname, format_type(atttypid, atttypmod) AS type
        FROM pg_attribute WHERE attrelid = 'public.assets'::regclass AND attnum > 0 AND NOT attisdropped")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['text_embedding', 'multimodal_embedding'] as $column) {
        if (($columns[$column] ?? '') !== 'vector(1024)') {
            throw new RuntimeException('Unexpected embedding schema');
        }
    }
    foreach (['claim_token', 'next_attempt_at', 'retry_count', 'status'] as $column) {
        if (!isset($columns[$column])) {
            throw new RuntimeException('Incomplete worker schema');
        }
    }
    $phase = 'configure application login';
    $password = getenv('APP_DB_PASSWORD');
    if ($password === false || !preg_match('/^[A-Za-z0-9]{32,}$/D', $password)) {
        throw new RuntimeException('Invalid app secret');
    }
    $pdo->beginTransaction();
    if (!$pdo->query("SELECT 1 FROM pg_roles WHERE rolname='smartasset_app'")->fetchColumn()) {
        $pdo->exec('CREATE ROLE smartasset_app LOGIN');
    }
    $pdo->exec('ALTER ROLE smartasset_app LOGIN PASSWORD ' . $pdo->quote($password));
    $pdo->exec('GRANT CONNECT ON DATABASE smart_assets TO smartasset_app');
    $pdo->exec('GRANT USAGE ON SCHEMA public TO smartasset_app');
    $pdo->exec('GRANT SELECT, INSERT, UPDATE ON TABLE public.assets TO smartasset_app');
    $pdo->exec('GRANT SELECT, INSERT, UPDATE ON TABLE public.users TO smartasset_app');
    $pdo->exec('GRANT SELECT, INSERT, DELETE ON TABLE public.user_recovery_codes TO smartasset_app');
    $pdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.auth_login_attempts TO smartasset_app');
    $pdo->commit();
    $phase = 'verify application login';
    $dsn = sprintf('pgsql:host=%s;port=5432;dbname=smart_assets;sslmode=verify-full;sslrootcert=/var/www/rds-ca-bundle.pem;connect_timeout=10', getenv('DB_HOST'));
    $app = new PDO($dsn, 'smartasset_app', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $app->query('SELECT COUNT(*) FROM public.assets');
    echo "RDS schema and application login verified.\n";
} catch (Throwable $e) {
    // Do not emit SQL or exception messages that might contain secrets.
    fwrite(STDERR, "Bootstrap failed at stage: " . $phase . " (" . get_class($e) . ").\n");
    exit(1);
}
