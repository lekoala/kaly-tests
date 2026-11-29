<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use Kaly\Tests\Resource\ResourceException;
use PDO;

use function sprintf;

/**
 * Reference PostgreSQL isolation, test scope.
 *
 * Each case begins a transaction on the shared worker connection and rolls it
 * back on release. Rollback does not reset sequences, session settings, or
 * writes performed by other connections: see docs/25-stateful-resources.md.
 */
final class PostgresTransaction
{
    private readonly PDO $pdo;

    public function __construct(private readonly PostgresConnection $connection)
    {
        $this->pdo = $connection->pdo();

        if (!$this->pdo->beginTransaction()) {
            throw new ResourceException('Cannot begin a PostgreSQL transaction.');
        }
    }

    public function insert(string $name): void
    {
        $this->pdo->prepare('INSERT INTO kaly_users (name) VALUES (?)')->execute([$name]);
    }

    public function count(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM kaly_users');

        if ($statement === false) {
            throw new ResourceException('Cannot count PostgreSQL users.');
        }

        return (int) $statement->fetchColumn();
    }

    public function describe(): string
    {
        return sprintf(
            'PostgreSQL transaction on %s',
            (string) $this->connection->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME),
        );
    }

    public function release(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
