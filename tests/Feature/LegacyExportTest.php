<?php

namespace Tests\Feature;

use App\Domain\Migration\LegacyBackup;
use App\Domain\Migration\LegacyExporter;
use App\Domain\Migration\LegacyImporter;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyExportTest extends TestCase
{
    public function test_read_only_export_is_private_complete_legacy_compatible_and_refuses_overwrite(): void
    {
        $directory = sys_get_temp_dir().'/petsmartinn-export-test-'.bin2hex(random_bytes(8));
        try {
            $report = app(LegacyExporter::class)->export(DB::connection(), $directory);
            $this->assertTrue($report['read_only']);
            $this->assertFalse($report['restored']);
            $this->assertFalse($report['media_included']);
            $this->assertSame(39, $report['tables']);
            $this->assertSame(0700, fileperms($directory) & 0777);
            $backup = new LegacyBackup($directory);
            foreach (array_keys($backup->counts) as $table) {
                $this->assertSame($backup->counts[$table], count($backup->rows($table)));
                $this->assertSame(0600, fileperms($directory.'/database-tables/'.$table.'.json') & 0777);
            }
            $this->assertTrue(app(LegacyImporter::class)->reconcile(DB::connection(), $backup)['matches']);
            $this->assertSame(0, DB::connection()->transactionLevel());
            $this->expectException(\RuntimeException::class);
            app(LegacyExporter::class)->export(DB::connection(), $directory);
        } finally {
            if (is_dir($directory)) {
                foreach (glob($directory.'/database-tables/*.json') as $file) {
                    unlink($file);
                }
                rmdir($directory.'/database-tables');
                foreach (glob($directory.'/*.json') as $file) {
                    unlink($file);
                }
                rmdir($directory);
            }
        }
    }

    public function test_export_cannot_write_into_a_public_directory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(LegacyExporter::class)->export(DB::connection(), public_path('forbidden-legacy-export'));
    }
}
