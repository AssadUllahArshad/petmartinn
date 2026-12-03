<?php

namespace App\Domain\Migration;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

class TargetGuard
{
    public function assertMigrationTarget(ConnectionInterface $connection, bool $isProduction, bool $productionMigrationsAllowed, ?string $productionDatabase): void
    {
        $this->assertProductionTarget($connection, $isProduction, $productionMigrationsAllowed, $productionDatabase, 'Production migrations');
    }

    public function assertImportTarget(ConnectionInterface $connection, bool $isProduction, bool $productionImportsAllowed, ?string $productionDatabase): void
    {
        $this->assertProductionTarget($connection, $isProduction, $productionImportsAllowed, $productionDatabase, 'Production data imports');
    }

    private function assertProductionTarget(ConnectionInterface $connection, bool $isProduction, bool $productionOperationAllowed, ?string $productionDatabase, string $operation): void
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('MySQL or MariaDB is required.');
        }

        if (! $isProduction) {
            $this->assertIsolated($connection);

            return;
        }

        $identity = $connection->selectOne('SELECT DATABASE() AS name');
        $database = (string) ($identity->name ?? '');

        if (! $productionOperationAllowed || ! $productionDatabase || ! hash_equals($productionDatabase, $database)) {
            throw new RuntimeException($operation.' require explicit opt-in and an exact production database name.');
        }
    }

    public function assertIsolated(ConnectionInterface $connection): void
    {
        if (! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Migration tools currently require a local isolated MySQL host.');
        }
        $identity = $connection->selectOne('SELECT DATABASE() AS name');
        // Never accept the source, a generic DB name, or caller-provided bypasses.
        if (! preg_match('/^petsmartinn_laravel_(dev|test)(?:_[a-z0-9]+)*$/D', (string) ($identity->name ?? ''))) {
            throw new RuntimeException('Migration tools require a dedicated petsmartinn_laravel_dev or petsmartinn_laravel_test database.');
        }
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('MySQL or MariaDB is required.');
        }
    }
}
