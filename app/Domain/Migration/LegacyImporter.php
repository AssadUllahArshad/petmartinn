<?php

namespace App\Domain\Migration;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

class LegacyImporter
{
    public function __construct(private TargetGuard $guard) {}

    public function import(ConnectionInterface $connection, LegacyBackup $backup): array
    {
        $this->guard->assertIsolated($connection);
        // Validate every file before touching target tables.
        foreach (array_keys($backup->counts) as $table) {
            $backup->rows($table);
        }

        return $connection->transaction(function () use ($connection, $backup): array {
            $connection->statement("SET LOCAL TIME ZONE 'UTC'");
            $tables = array_keys($backup->counts);
            sort($tables);
            // Prevent a concurrent editor/import from populating an inspected empty target.
            $connection->statement('LOCK TABLE '.implode(', ', array_map($this->quote(...), $tables)).' IN ACCESS EXCLUSIVE MODE');
            foreach ($tables as $table) {
                if ($connection->table($table)->exists()) {
                    throw new RuntimeException('Target table is not empty: '.$table);
                }
            }
            $foreignKeys = $connection->select("SELECT c.relname AS table_name, con.conname AS name, pg_get_constraintdef(con.oid) AS definition FROM pg_constraint con JOIN pg_class c ON c.oid = con.conrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND con.contype = 'f'");
            // Read definitions from the target catalog, not executable backup content.
            foreach ($foreignKeys as $key) {
                $connection->statement('ALTER TABLE '.$this->quote($key->table_name).' DROP CONSTRAINT '.$this->quote($key->name));
            }
            foreach ($tables as $table) {
                $columns = $backup->columns($table);
                $sql = 'INSERT INTO '.$this->quote($table).' ('.implode(', ', array_map($this->quote(...), $columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')';
                foreach ($backup->rows($table) as $row) {
                    $connection->insert($sql, array_values($row));
                }
            }
            foreach ($foreignKeys as $key) {
                $connection->statement('ALTER TABLE '.$this->quote($key->table_name).' ADD CONSTRAINT '.$this->quote($key->name).' '.$key->definition);
            }
            $report = $this->reconcile($connection, $backup);
            if (! $report['matches']) {
                throw new RuntimeException('Imported values do not match the backup; transaction rolled back.');
            }

            return $report;
        });
    }

    public function reconcile(ConnectionInterface $connection, LegacyBackup $backup): array
    {
        $this->guard->assertIsolated($connection);

        return $connection->transaction(function () use ($connection, $backup) {
            // UTC normalizes timestamptz output across source/server/client timezone settings.
            $connection->statement("SET LOCAL TIME ZONE 'UTC'");
            $tables = [];
            $matches = true;
            $total = 0;
            foreach ($backup->counts as $table => $count) {
                $columns = $backup->columns($table);
                $select = implode(', ', array_map(fn ($c) => $this->quote($c).'::text AS '.$this->quote($c), $columns));
                $rows = array_map(fn ($row) => (array) $row, $connection->select('SELECT '.$select.' FROM '.$this->quote($table)));
                $expected = $this->normalize($backup->rows($table), $columns, $backup, $table);
                $actual = $this->normalize($rows, $columns, $backup, $table);
                $same = count($rows) === $count && $expected === $actual;
                $tables[] = ['table' => $table, 'expected_rows' => $count, 'actual_rows' => count($rows), 'values_match' => $same];
                $matches = $matches && $same;
                $total += count($rows);
            }

            return ['matches' => $matches, 'tables' => $tables, 'rows' => $total];
        });
    }

    private function normalize(array $rows, array $columns, LegacyBackup $backup, string $table): array
    {
        $tz = array_column(array_filter($backup->catalog['columns'], fn ($c) => $c['table_name'] === $table && $c['data_type'] === 'timestamp with time zone'), 'column_name');
        $hashes = array_map(function ($row) use ($columns, $tz) {
            $values = array_map(function ($column) use ($row, $tz) {
                $value = $row[$column];

                return $value !== null && in_array($column, $tz, true) ? (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP') : $value;
            }, $columns);

            return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }, $rows);
        sort($hashes, SORT_STRING);

        return $hashes;
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
