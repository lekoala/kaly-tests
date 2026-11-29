<?php

declare(strict_types=1);

use Kaly\Tests\Examples\PostgresConnection;
use Kaly\Tests\Examples\PostgresTransaction;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

/**
 * Reference composition: the connection and the schema are prepared once for
 * the run (worker scope); the transaction is isolated per case (test scope).
 *
 * The server is external. Set KALY_TEST_POSTGRES_DSN, KALY_TEST_POSTGRES_USER
 * and KALY_TEST_POSTGRES_PASSWORD, and point them at a disposable database.
 * There is no default DSN; the provider refuses a database whose name does not
 * contain "test" before it truncates its own kaly_users table.
 */
return ResourceDefinitions::create()
    ->factory(
        PostgresConnection::class,
        static fn (): PostgresConnection => PostgresConnection::connect(),
        static fn (PostgresConnection $connection) => $connection->close(),
        Scope::Worker,
    )
    ->factory(
        PostgresTransaction::class,
        static fn (PostgresConnection $connection): PostgresTransaction => new PostgresTransaction($connection),
        static fn (PostgresTransaction $transaction) => $transaction->release(),
    );
