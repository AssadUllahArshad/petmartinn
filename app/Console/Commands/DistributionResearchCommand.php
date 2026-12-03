<?php

namespace App\Console\Commands;

use App\Domain\Editorial\PrivateArtifact;
use App\Domain\ExternalDistribution\ResearchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('research:distribution {phase=p1 : p1, p2, p25, p26 or p27} {--as-of= : Explicit ISO evaluation timestamp} {--references : Verify p1 owned content/spec/source references against the isolated database} {--output= : New private JSON artifact path}')]
#[Description('Validate preserved private distribution research without publishing, sending messages, creating accounts or modifying business data')]
class DistributionResearchCommand extends Command
{
    public function handle(ResearchService $research, PrivateArtifact $artifacts): int
    {
        try {
            $path = $artifacts->prepare($this->option('output'), 'json');
            $result = $research->build($this->argument('phase'), $this->option('as-of') ?? now()->utc()->format('Y-m-d\TH:i:s.v\Z'), (bool) $this->option('references'));
            if ($path !== null) {
                $artifacts->json($path, $result);
            }
            $this->line(json_encode(['phase' => $result['phase'], 'counts' => $result['validation']['counts'] ?? (object) [], 'references_verified' => $result['references_verified'], 'database_writes' => 0, 'publication_authorized' => false], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException|ValidationException) {
            $this->error('Private distribution validation failed. Source data, publication, external accounts and destinations remain unchanged.');

            return self::FAILURE;
        }
    }
}
