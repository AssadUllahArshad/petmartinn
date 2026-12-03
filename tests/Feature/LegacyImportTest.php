<?php

namespace Tests\Feature;

use App\Domain\Migration\LegacyBackup;
use App\Domain\Migration\LegacyImporter;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyImportTest extends TestCase
{
    public function test_import_requires_empty_target_and_reconciles_all_values_without_source_writes(): void
    {
        $directory = getenv('LEGACY_BACKUP_DIRECTORY');
        if (! $directory) {
            $this->markTestSkipped('Set LEGACY_BACKUP_DIRECTORY to run the full private backup import rehearsal.');
        }
        $backup = new LegacyBackup($directory);
        $importer = app(LegacyImporter::class);
        // Test only the dedicated test database, never truncate an existing import.
        if (DB::table('Content')->exists()) {
            $this->assertTrue($importer->reconcile(DB::connection(), $backup)['matches']);
            $this->expectException(\RuntimeException::class);
            $importer->import(DB::connection(), $backup);

            return;
        }
        $report = $importer->import(DB::connection(), $backup);
        $this->assertTrue($report['matches']);
        $this->assertCount(39, $report['tables']);
        $this->assertSame(array_sum($backup->counts), $report['rows']);
    }
}
