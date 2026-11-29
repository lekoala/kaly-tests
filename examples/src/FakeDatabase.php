<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use PDO;

final class FakeDatabase
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, active INTEGER NOT NULL)');
    }

    public function reset(): void
    {
        $this->pdo->exec('DELETE FROM users');
    }

    public function add(string $name, bool $active): void
    {
        $statement = $this->pdo->prepare('INSERT INTO users (name, active) VALUES (?, ?)');
        $statement->execute([$name, $active ? 1 : 0]);
    }

    public function activeUsers(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE active = 1')->fetchColumn();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }
}
