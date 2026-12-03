<?php

namespace App\Domain\Migration;

use App\Domain\Editorial\PrivateArtifact;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/** Creates a read-only, legacy-compatible snapshot; never restores or overwrites a database. */
class LegacyExporter
{
    public function __construct(private TargetGuard $guard, private PrivateArtifact $artifacts) {}

    public function export(ConnectionInterface $connection, string $directory): array
    {
        $this->guard->assertIsolated($connection);
        if ($connection->transactionLevel() !== 0) {
            throw new RuntimeException('Export requires its own consistent read-only transaction.');
        }
        if (! str_starts_with($directory, '/') || in_array(basename($directory), ['.', '..', ''], true)) {
            throw new RuntimeException('An explicit new private directory is required.');
        }
        $parent = realpath(dirname($directory));
        if (! $parent) {
            throw new RuntimeException('The private parent directory must exist.');
        }
        $directory = $parent.'/'.basename($directory);
        $this->artifacts->prepare($directory.'.json');
        if (file_exists($directory) || is_link($directory) || ! mkdir($directory, 0700)) {
            throw new RuntimeException('Export directory exists or cannot be created.');
        }
        chmod($directory, 0700);
        mkdir($directory.'/database-tables', 0700);
        $written = [];
        try {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            return $connection->transaction(function () use ($connection, $directory, &$written) {
                $connection->statement("SET time_zone = '+00:00'");
                $tables = [...array_keys(json_decode(file_get_contents(database_path('schema/model-map.json')), true, 512, JSON_THROW_ON_ERROR)), '_prisma_migrations'];
                $columns = $connection->select("SELECT table_name,column_name,data_type,column_type AS udt_name,ordinal_position FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY table_name,ordinal_position");
                $columns = array_values(array_filter($columns, fn ($column) => in_array($column->table_name, $tables, true)));
                $counts = [];
                $checksums = [];
                $write = function ($relative, $data) use ($directory, &$checksums, &$written) {
                    $path = $directory.'/'.$relative;
                    $written[] = $path;
                    $this->artifacts->json($path, $data);
                    $checksums[$relative] = hash_file('sha256', $path);
                };
                foreach ($tables as $table) {
                    $names = array_map(fn ($column) => $column->column_name, array_values(array_filter($columns, fn ($column) => $column->table_name === $table)));
                    if (! $names) {
                        throw new RuntimeException('A reviewed legacy table is missing.');
                    }
                    $select = implode(', ', array_map(fn ($name) => 'CAST('.$this->quote($name).' AS CHAR) AS '.$this->quote($name), $names));
                    $rows = $connection->select('SELECT '.$select.' FROM '.$this->quote($table));
                    $counts[$table] = count($rows);
                    $write('database-tables/'.$table.'.json', $rows);
                }
                $write('database-schema-catalog.json', ['columns' => $columns]);
                $write('database-counts.json', ['counts' => $counts]);
                $written[] = $directory.'/checksums.json';
                $this->artifacts->json($directory.'/checksums.json', $checksums);
                $backup = new LegacyBackup($directory);
                foreach ($tables as $table) {
                    $backup->rows($table);
                }

                return ['directory' => $directory, 'read_only' => true, 'tables' => count($tables), 'rows' => array_sum($counts), 'checksums_verified' => true, 'contains_secrets' => true, 'media_included' => false, 'restored' => false];
            });
        } catch (\Throwable $exception) {
            foreach (array_reverse($written) as $path) {
                if (is_file($path) && ! is_link($path)) {
                    unlink($path);
                }
            }
            rmdir($directory.'/database-tables');
            rmdir($directory);
            throw $exception;
        }
    }

    private function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
