<?php

namespace App\Console\Commands;

use App\Domain\Editorial\PrivateArtifact;
use App\Domain\ProductRelationships\RelationshipService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('research:relationships {--as-of= : Explicit ISO evaluation timestamp} {--output= : New private JSON artifact path}')]
#[Description('Evaluate private product relationship proposals without modifying products, relationships or publication')]
class ProductRelationshipsCommand extends Command
{
    public function handle(RelationshipService $service, PrivateArtifact $artifacts): int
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
            $this->error('Private relationship evaluation failed; existing data remain unchanged.');

            return self::FAILURE;
        }
    }
}
