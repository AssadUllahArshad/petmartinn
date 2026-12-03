<?php

namespace App\Console\Commands;

use App\Domain\Migration\LegacyBackup;
use App\Domain\Migration\LegacyImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileLegacy extends Command
{
    protected $signature = 'legacy:reconcile {directory : Verified private backup directory}';

    protected $description = 'Compare all isolated target business values with a verified backup';

    public function handle(LegacyImporter $importer): int
    {
        $report = $importer->reconcile(DB::connection(), new LegacyBackup($this->argument('directory')));
        $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return $report['matches'] ? self::SUCCESS : self::FAILURE;
    }
}
