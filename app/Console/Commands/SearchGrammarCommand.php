<?php

namespace App\Console\Commands;

use App\Domain\Editorial\PrivateArtifact;
use App\Domain\SearchGrammar\ResearchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('research:grammar {--output= : New private JSON artifact path; existing files are never overwritten}')]
#[Description('Compile observed search research without generating public URLs, CMS records, rankings or approvals')]
class SearchGrammarCommand extends Command
{
    public function handle(ResearchService $service, PrivateArtifact $artifacts): int
    {
        try {
            $path = $artifacts->prepare($this->option('output'));
            $research = $service->build();
            if ($path !== null) {
                $artifacts->json($path, $research);
            }$this->line(json_encode(['keywords' => count($research['rows']), 'variables' => count($research['variables']), 'combinations' => count($research['combinations']), 'grammars' => count($research['registry']), 'cms_mutations' => false, 'publication_authorized' => false], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException) {
            $this->error('Research compilation failed. No CMS records, public URLs or approvals were generated.');

            return self::FAILURE;
        }
    }
}
