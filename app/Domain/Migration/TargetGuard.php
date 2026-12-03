<?php

namespace App\Domain\Migration;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

class TargetGuard
{
    public function assertIsolated(ConnectionInterface $connection): void
    {
        if (! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Migration tools currently require a local isolated MySQL host.');
        }
        $identity = $connection->selectOne('SELECT DATABASE() AS name');
        // Never accept the source, a generic DB name, or caller-provided bypasses.
        if (! preg_match('/^petsmartinn_laravel_(dev|test)(?:_[a-z0-9]+)*$/D', $identity->name)) {
            throw new RuntimeException('Migration tools require a dedicated petsmartinn_laravel_dev or petsmartinn_laravel_test database.');
        }
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('MySQL or MariaDB is required.');
        }
    }
}
