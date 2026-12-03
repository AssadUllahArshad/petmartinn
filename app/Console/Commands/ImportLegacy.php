<?php

namespace App\Console\Commands;

use App\Domain\Migration\LegacyBackup;
use App\Domain\Migration\LegacyImporter;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class ImportLegacy extends Command
{
    protected $signature = 'legacy:import {directory : Verified private backup directory} {--apply : Import into an empty target permitted by the migration target guard}';

    protected $description = 'Validate a legacy backup; apply only to an empty guarded MySQL target';

    public function handle(LegacyImporter $importer): int
    {
        $backup = new LegacyBackup($this->argument('directory'));
        if (! $this->option('apply')) {
            foreach (array_keys($backup->counts) as $table) {
                $backup->rows($table);
            }
            $this->info('Backup files verified: '.count($backup->counts).' tables, '.array_sum($backup->counts).' rows. No target writes.');

            return self::SUCCESS;
        }
        try {
            $report = $importer->import(DB::connection(), $backup);
        } catch (QueryException $exception) {
            $this->error('Import failed and was rolled back. Database error code: '.$exception->getCode());

            return self::FAILURE;
        }
        $this->info('Imported and reconciled '.$report['rows'].' rows across '.count($report['tables']).' tables.');

        return self::SUCCESS;
    }
}
