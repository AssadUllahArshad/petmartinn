<?php

namespace App\Domain\Migration;

use App\Casts\PostgresTextArray;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

class LegacyImporter
{
    public function __construct(private TargetGuard $guard) {}

    public function import(ConnectionInterface $connection, LegacyBackup $backup): array
    {
        $this->assertImportTarget($connection);
        // Validate every file before touching target tables.
        foreach (array_keys($backup->counts) as $table) {
            $backup->rows($table);
        }

        return $connection->transaction(function () use ($connection, $backup): array {
            $connection->statement("SET time_zone = '+00:00'");
            $tables = array_keys($backup->counts);
            sort($tables);
            $foreignKeyChecksDisabled = false;

            try {
                $connection->statement('SET FOREIGN_KEY_CHECKS=0');
                $foreignKeyChecksDisabled = true;
                foreach ($tables as $table) {
                    if ($connection->table($table)->exists()) {
                        throw new RuntimeException('Target table is not empty: '.$table);
                    }
                }

                foreach ($tables as $table) {
                    $columns = $backup->columns($table);
                    $arrayColumns = $this->arrayColumns($backup, $table);
                    $sql = 'INSERT INTO '.$this->quote($table).' ('.implode(', ', array_map($this->quote(...), $columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')';
                    foreach ($backup->rows($table) as $row) {
                        foreach ($arrayColumns as $column) {
                            if ($row[$column] !== null) {
                                $row[$column] = json_encode((new PostgresTextArray)->decode($row[$column]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                            }
                        }
                        $connection->insert($sql, array_values($row));
                    }
                }
            } finally {
                if ($foreignKeyChecksDisabled) {
                    $connection->statement('SET FOREIGN_KEY_CHECKS=1');
                }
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
        $this->assertImportTarget($connection);

        return $connection->transaction(function () use ($connection, $backup) {
            // UTC normalizes timestamptz output across source/server/client timezone settings.
            $connection->statement("SET time_zone = '+00:00'");
            $tables = [];
            $matches = true;
            $total = 0;
            foreach ($backup->counts as $table => $count) {
                $columns = $backup->columns($table);
                $select = implode(', ', array_map(fn ($c) => 'CAST('.$this->quote($c).' AS CHAR) AS '.$this->quote($c), $columns));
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
        $tz = array_column(array_filter($backup->catalog['columns'], fn ($c) => $c['table_name'] === $table && in_array(strtolower($c['data_type']), ['datetime', 'timestamp', 'timestamp without time zone', 'timestamp with time zone'], true)), 'column_name');
        $arrayColumns = $this->arrayColumns($backup, $table);
        $hashes = array_map(function ($row) use ($columns, $tz, $arrayColumns) {
            $values = array_map(function ($column) use ($row, $tz) {
                $value = $row[$column];

                return $value !== null && in_array($column, $tz, true) ? (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP') : $value;
            }, $columns);
            foreach ($arrayColumns as $column) {
                if ($row[$column] !== null) {
                    $values[array_search($column, $columns, true)] = json_encode((new PostgresTextArray)->decode($row[$column]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
            }

            return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }, $rows);
        sort($hashes, SORT_STRING);

        return $hashes;
    }

    private function arrayColumns(LegacyBackup $backup, string $table): array
    {
        return array_column(array_filter(
            $backup->catalog['columns'],
            fn (array $column): bool => $column['table_name'] === $table && strtolower($column['data_type']) === 'array',
        ), 'column_name');
    }

    private function assertImportTarget(ConnectionInterface $connection): void
    {
        $this->guard->assertImportTarget(
            $connection,
            app()->isProduction(),
            (bool) config('migration.allow_production_imports'),
            config('migration.production_database'),
        );
    }

    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
