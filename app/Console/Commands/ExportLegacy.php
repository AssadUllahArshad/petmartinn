<?php

namespace App\Console\Commands;

use App\Domain\Migration\LegacyExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExportLegacy extends Command
{
    protected $signature = 'legacy:export {directory : New absolute private directory; must not exist}';

    protected $description = 'Export a consistent read-only isolated database snapshot in the preserved Next.js format';

    public function handle(LegacyExporter $exporter): int
    {
        $this->line(json_encode($exporter->export(DB::connection(), $this->argument('directory')), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
