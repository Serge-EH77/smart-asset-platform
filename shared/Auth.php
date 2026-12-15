<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

final class Auth
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $allowInsecure = getenv('AUTH_ALLOW_INSECURE_HTTP') === 'true';
        if (!$https && !$allowInsecure) {
            http_response_code(426);
            header('Content-Type: text/plain; charset=utf-8');
            exit('HTTPS is required for account authentication. Configure HTTPS on the load balancer.');
        }
        session_name('smartasset_session');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'secure' => $https,
            'httponly' => true, 'samesite' => 'Lax'
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
    }

    public static function csrf(): string
    {
        self::start();
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(): void
    {
        self::start();
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '';
        $expected = $_SESSION['csrf'] ?? null;
        if (!is_string($expected) || $expected === '' || !is_string($token)
            || $token === '' || !hash_equals($expected, $token)) {
            self::json(403, ['error' => 'Invalid security token. Refresh and try again.']);
        }
    }

    public static function user(): ?array
    {
        self::start();
        $id = $_SESSION['user_id'] ?? null;
        if (!is_string($id)) return null;
        $s = Database::getConnection()->prepare(
            'SELECT user_id, full_name, email, two_factor_enabled FROM users WHERE user_id = :id'
        );
        $s->execute(['id' => $id]);
        return $s->fetch() ?: null;
    }

    public static function requireUser(bool $json = false): array
    {
        $user = self::user();
        if (!$user) {
            if ($json) self::json(401, ['error' => 'Please sign in to continue.']);
            header('Location: login.php');
            exit;
        }
        if (!$user['two_factor_enabled']) {
            if ($json) self::json(403, ['error' => 'Complete two-factor authentication setup first.']);
            header('Location: setup-2fa.php');
            exit;
        }
        return $user;
    }

    public static function json(int $status, array $data): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function authKey(): string
    {
        $key = getenv('AUTH_ENCRYPTION_KEY');
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('AUTH_ENCRYPTION_KEY is not configured');
        }
        $decoded = base64_decode($key, true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new RuntimeException('AUTH_ENCRYPTION_KEY must be base64-encoded 32-byte key material');
        }
        return $decoded;
    }

    public static function encryptSecret(string $plain): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::authKey(), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) throw new RuntimeException('Unable to protect authenticator secret');
        return base64_encode($nonce . $tag . $cipher);
    }

    public static function decryptSecret(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Invalid protected authenticator secret');
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::authKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) throw new RuntimeException('Unable to decrypt authenticator secret');
        return $plain;
    }

    public static function newTotpSecret(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $byte) $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        return $out;
    }

    private static function base32Decode(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = strtoupper(rtrim($secret, '='));
        $bits = '';
        foreach (str_split($secret) as $char) {
            $pos = strpos($alphabet, $char);
            if ($pos === false) throw new RuntimeException('Invalid TOTP secret');
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $binary = '';
        foreach (str_split($bits, 8) as $chunk) if (strlen($chunk) === 8) $binary .= chr(bindec($chunk));
        return $binary;
    }

    public static function verifyTotp(string $secret, string $code): bool
    {
        if (!preg_match('/^\d{6}$/D', $code)) return false;
        $key = self::base32Decode($secret);
        $counter = (int) floor(time() / 30);
        for ($offset = -1; $offset <= 1; $offset++) {
            $binCounter = pack('N2', 0, $counter + $offset);
            $hash = hash_hmac('sha1', $binCounter, $key, true);
            $index = ord($hash[19]) & 0x0f;
            $value = ((ord($hash[$index]) & 0x7f) << 24)
                | ((ord($hash[$index + 1]) & 0xff) << 16)
                | ((ord($hash[$index + 2]) & 0xff) << 8)
                | (ord($hash[$index + 3]) & 0xff);
            if (str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT) === $code) return true;
        }
        return false;
    }

    public static function randomRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) $codes[] = strtoupper(bin2hex(random_bytes(5)));
        return $codes;
    }

    public static function consumeRecoveryCode(PDO $pdo, string $userId, string $code): bool
    {
        $hash = hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
        $s = $pdo->prepare('DELETE FROM user_recovery_codes WHERE user_id = :uid AND code_hash = :hash RETURNING code_hash');
        $s->execute(['uid' => $userId, 'hash' => $hash]);
        return (bool) $s->fetchColumn();
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
        unset($_SESSION['pending_user_id'], $_SESSION['pending_2fa_secret']);
    }
}
