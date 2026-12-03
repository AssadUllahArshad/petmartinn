<?php

namespace App\Domain\Migration;

use RuntimeException;

/** Reads reviewed text exports only. It never executes supplied SQL. */
class LegacyBackup
{
    public readonly array $catalog;

    public readonly array $counts;

    private readonly string $directory;

    private readonly array $checksums;

    public function __construct(string $directory)
    {
        $real = realpath($directory);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException('Backup directory does not exist.');
        }
        $this->directory = $real;
        $this->checksums = $this->readJson('checksums.json', false);
        $this->catalog = $this->readJson('database-schema-catalog.json');
        $this->counts = $this->readJson('database-counts.json')['counts'];
        if (! is_array($this->counts) || count($this->counts) !== 39) {
            throw new RuntimeException('Expected all 39 legacy tables.');
        }
        $known = json_decode(file_get_contents(database_path('schema/model-map.json')), true, 512, JSON_THROW_ON_ERROR);
        $tables = array_keys($this->counts);
        sort($tables);
        $expected = [...array_keys($known), '_prisma_migrations'];
        sort($expected);
        if ($tables !== $expected) {
            throw new RuntimeException('Backup tables differ from the reviewed model map.');
        }
        foreach ($this->counts as $table => $count) {
            if (! is_int($count) || $count < 0) {
                throw new RuntimeException('Invalid row count.');
            }
        }
    }

    public function columns(string $table): array
    {
        if (! array_key_exists($table, $this->counts)) {
            throw new RuntimeException('Unknown backup table.');
        }

        return array_values(array_map(fn ($c) => $c['column_name'], array_filter($this->catalog['columns'], fn ($c) => $c['table_name'] === $table)));
    }

    public function rows(string $table): array
    {
        $columns = $this->columns($table);
        $rows = $this->readJson('database-tables/'.$table.'.json');
        if (count($rows) !== $this->counts[$table]) {
            throw new RuntimeException('Backup row count mismatch for '.$table);
        }
        foreach ($rows as $row) {
            if (array_keys($row) !== $columns) {
                throw new RuntimeException('Backup columns differ for '.$table);
            }
            foreach ($row as $value) {
                if ($value !== null && ! is_string($value)) {
                    throw new RuntimeException('Backup values must be PostgreSQL text or SQL NULL.');
                }
            }
        }

        return $rows;
    }

    private function readJson(string $relative, bool $verify = true): array
    {
        $path = realpath($this->directory.'/'.$relative);
        if ($path === false || ! str_starts_with($path, $this->directory.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            throw new RuntimeException('Unsafe or missing backup file.');
        }
        $bytes = file_get_contents($path);
        if ($verify && (! isset($this->checksums[$relative]) || ! hash_equals($this->checksums[$relative], hash('sha256', $bytes)))) {
            throw new RuntimeException('Backup checksum mismatch for '.$relative);
        }
        $value = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('Expected a JSON array/object.');
        }

        return $value;
    }
}
