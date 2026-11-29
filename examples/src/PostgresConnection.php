<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use Kaly\Tests\Resource\ResourceException;
use PDO;
use PDOException;

use function getenv;
use function is_string;
use function preg_match;
use function sprintf;
use function stripos;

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
        $dsn = self::resolveDsn($dsn);
        self::assertDisposable($dsn);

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

    /**
     * There is deliberately no default DSN: connecting is the first step that
     * may write, so the caller must opt in explicitly.
     */
    public static function resolveDsn(?string $dsn = null): string
    {
        $dsn = $dsn ?? self::environment('KALY_TEST_POSTGRES_DSN');

        if ($dsn === null) {
            throw new ResourceException(
                'KALY_TEST_POSTGRES_DSN is required; the PostgreSQL example only connects to an explicit disposable database.',
            );
        }

        return $dsn;
    }

    /**
     * The guard lives in the provider so every caller, including the runnable
     * example, refuses a database that is not marked as disposable before the
     * first CREATE or TRUNCATE.
     */
    public static function assertDisposable(string $dsn, ?bool $allowDestructive = null): void
    {
        $database = self::databaseName($dsn);
        $allowDestructive ??= self::environment('KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE') === '1';

        if ($database === '') {
            throw new ResourceException(
                'The PostgreSQL DSN must name a database with dbname= so the destructive guard can inspect it.',
            );
        }

        if (!$allowDestructive && stripos($database, 'test') === false) {
            throw new ResourceException(sprintf(
                'Refusing to run destructive PostgreSQL checks against database "%s". '
                . 'Use a database whose name contains "test" or set KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1.',
                $database,
            ));
        }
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

    private static function databaseName(string $dsn): string
    {
        return preg_match('/(?:^|[;:])dbname=([^;]+)/', $dsn, $matches) === 1 ? $matches[1] : '';
    }

    private static function probe(string $event): void
    {
        $path = self::environment('KALY_PG_PROBE');

        if ($path !== null) {
            file_put_contents($path, $event . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
