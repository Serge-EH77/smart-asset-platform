<?php
declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    private function __construct()
    {
    }

    public static function getConnection(): PDO
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        $host = self::getRequiredEnv('DB_HOST');
        $port = self::getRequiredEnv('DB_PORT');
        $name = self::getRequiredEnv('DB_NAME');
        $user = self::getRequiredEnv('DB_USER');
        $password = self::getRequiredEnv('DB_PASSWORD');

        $sslMode = getenv('DB_SSLMODE') ?: 'prefer';

        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s;connect_timeout=5',
            $host,
            $port,
            $name,
            $sslMode
        );

        self::$connection = new PDO(
            $dsn,
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE =>
                    PDO::ERRMODE_EXCEPTION,

                PDO::ATTR_DEFAULT_FETCH_MODE =>
                    PDO::FETCH_ASSOC,

                PDO::ATTR_EMULATE_PREPARES =>
                    false,

                PDO::ATTR_PERSISTENT =>
                    false
            ]
        );

        return self::$connection;
    }

    private static function getRequiredEnv(
        string $name
    ): string {
        $value = getenv($name);

        if ($value === false || $value === '') {
            throw new RuntimeException(
                "Missing environment variable: {$name}"
            );
        }

        return $value;
    }

    public static function disconnect(): void
    {
        self::$connection = null;
    }
}
