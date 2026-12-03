<?php

namespace App\Console\Commands;

use App\Domain\Editorial\SourceContract;
use App\Domain\EvidenceIntake\IntakePolicy;
use App\Domain\EvidenceIntake\IntakeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('research:evidence {operation=receive : receive, history, or reconcile} {--input= : Metadata JSON file} {--id= : Reviewed intake ID} {--local= : Normalized local identities JSON file}')]
#[Description('Receive private evidence or inspect reviewed reconciliation inputs without publishing or mutating business records')]
class EvidenceIntakeCommand extends Command
{
    public function handle(IntakeService $service): int
    {
        try {
            $operation = $this->argument('operation');
            if (! in_array($operation, ['receive', 'history', 'reconcile'], true)) {
                throw new \InvalidArgumentException('Unknown evidence operation');
            }
            $store = $service->store();
            if ($operation === 'receive') {
                $record = $store->receive($this->inputFile($this->option('input')));
                $result = ['intake_id' => $record['intake_id'], 'verification_status' => $record['verification_status'], 'action_resolved' => false];
            } elseif ($operation === 'history') {
                $rows = $store->history();
                $result = ['events' => count($rows), 'integrity' => 'VERIFIED', 'publication_authorized' => false];
            } else {
                $id = $this->option('id');
                if (! is_string($id) || $id === '') {
                    throw new \InvalidArgumentException('Reviewed intake ID required');
                }$local = $this->inputFile($this->option('local'));
                if (! is_array($local)) {
                    throw new \InvalidArgumentException('Local identity list required');
                }$schema = app(IntakePolicy::class)->schemas()['export']['properties']['records']['items'];
                foreach ($local as $row) {
                    app(SourceContract::class)->parse($row, $schema);
                }
                $local = array_map(fn ($row) => (array) $row, $local);
                $snapshot = $store->reconcileExport($id, $local);
                $result = ['kind' => $snapshot['kind'], 'local_records' => count($snapshot['rows']), 'operational_mutations' => false, 'reconciliation_completed' => false];
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException|ValidationException $e) {
            $this->error('Evidence operation rejected. Check metadata, private paths, timestamps, duplicate IDs and checksums. No approval or publication was recorded.');

            return self::FAILURE;
        }
    }

    private function inputFile(mixed $input): mixed
    {
        $path = is_string($input) ? realpath($input) : false;
        if (! $path || ! is_file($path) || preg_match('/^\.env(?:\.|$)/', basename($path)) || filesize($path) > 10 * 1024 * 1024) {
            throw new \InvalidArgumentException('Bounded metadata JSON file required');
        }

        return json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    }
}
