<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use Kaly\Tests\Resource\ResourceException;
use PDO;
use PDOException;

use function getenv;
use function is_string;

/**
 * Reference PostgreSQL provider, worker scope.
 *
 * The server is external to the runner. One connection and one prepared schema
 * are shared by every case of the run. The provider is not part of the engine:
 * an application can copy it and adapt the DSN, migrations and credentials.
 */
final class PostgresConnection
{
    private function __construct(private ?PDO $pdo) {}

    public static function connect(?string $dsn = null): self
    {
        $dsn = $dsn ?? self::environment('KALY_TEST_POSTGRES_DSN')
            ?? 'pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests';
        $user = self::environment('KALY_TEST_POSTGRES_USER') ?? 'postgres';
        $password = self::environment('KALY_TEST_POSTGRES_PASSWORD') ?? '';

        self::probe('pg-connect');

        try {
            $pdo = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 1,
            ]);
            $pdo->exec('CREATE TABLE IF NOT EXISTS kaly_users (id SERIAL PRIMARY KEY, name TEXT NOT NULL)');
            $pdo->exec('TRUNCATE kaly_users RESTART IDENTITY');
        } catch (PDOException $exception) {
            throw new ResourceException(
                'PostgreSQL is unavailable at ' . $dsn . ': ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        self::probe('pg-prepared');

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new ResourceException('The PostgreSQL connection is already closed.');
        }

        return $this->pdo;
    }

    public function close(): void
    {
        $this->pdo = null;
    }

    private static function environment(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function probe(string $event): void
    {
        $path = self::environment('KALY_PG_PROBE');

        if ($path !== null) {
            file_put_contents($path, $event . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
