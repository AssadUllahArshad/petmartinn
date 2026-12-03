<?php

namespace Tests\Feature;

use App\Domain\Migration\LegacyBackup;
use Tests\TestCase;

class BackupIntegrityTest extends TestCase
{
    public function test_a_modified_table_file_is_refused_before_any_import(): void
    {
        $directory = sys_get_temp_dir().'/petsmartinn-backup-test-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        mkdir($directory.'/database-tables', 0700);
        $tables = array_keys(json_decode(file_get_contents(database_path('schema/model-map.json')), true, 512, JSON_THROW_ON_ERROR));
        $tables[] = '_prisma_migrations';
        $checksums = [];
        try {
            foreach ($tables as $table) {
                $name = 'database-tables/'.$table.'.json';
                file_put_contents($directory.'/'.$name, '[]');
                $checksums[$name] = hash('sha256', '[]');
            }
            foreach (['database-schema-catalog.json' => ['columns' => []], 'database-counts.json' => ['counts' => array_fill_keys($tables, 0)]] as $name => $data) {
                $raw = json_encode($data, JSON_THROW_ON_ERROR);
                file_put_contents($directory.'/'.$name, $raw);
                $checksums[$name] = hash('sha256', $raw);
            }
            file_put_contents($directory.'/checksums.json', json_encode($checksums, JSON_THROW_ON_ERROR));
            $backup = new LegacyBackup($directory);
            $this->assertSame([], $backup->rows('Content'));
            file_put_contents($directory.'/database-tables/Content.json', '[{}]');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Backup checksum mismatch');
            $backup->rows('Content');
        } finally {
            foreach (glob($directory.'/database-tables/*') as $file) {
                unlink($file);
            }
            rmdir($directory.'/database-tables');
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
