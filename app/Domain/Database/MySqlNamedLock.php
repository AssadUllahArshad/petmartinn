<?php

namespace App\Domain\Database;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MySqlNamedLock
{
    public function synchronized(string $name, Closure $callback): mixed
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('MySQL or MariaDB named locks require a supported connection.');
        }

        $lockName = $this->lockName($name);
        $result = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);

        if ((int) ($result->acquired ?? 0) !== 1) {
            throw new RuntimeException('Unable to acquire the required database lock.');
        }

        try {
            return $callback();
        } finally {
            $released = $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            if ((int) ($released->released ?? 0) !== 1) {
                throw new RuntimeException('Unable to release the required database lock.');
            }
        }
    }

    public function lockName(string $name): string
    {
        $database = (string) DB::connection()->getConfig('database');

        return 'petmartinn:'.substr(hash('sha256', $database."\0".$name), 0, 52);
    }
}
