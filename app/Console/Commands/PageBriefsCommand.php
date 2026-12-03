<?php

namespace App\Console\Commands;

use App\Domain\Editorial\PrivateArtifact;
use App\Domain\PageBriefs\BriefService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('research:briefs {--as-of= : Explicit ISO evaluation timestamp} {--output= : New private JSON artifact path}')]
#[Description('Generate source-backed private diagnostic briefs without modifying articles or publication')]
class PageBriefsCommand extends Command
{
    public function handle(BriefService $service, PrivateArtifact $artifacts): int
    {
        try {
            $path = $artifacts->prepare($this->option('output'), 'json');
            $result = $service->build($this->option('as-of') ?? now()->utc()->format('Y-m-d\TH:i:s.v\Z'));
            if ($path !== null) {
                $artifacts->json($path, $result);
            }
            $this->line(json_encode(['summary' => $result['summary'], 'cms_mutations' => false, 'publication_authorized' => false], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException|ValidationException) {
            $this->error('Private brief generation failed; existing data remain unchanged.');

            return self::FAILURE;
        }
    }
}
