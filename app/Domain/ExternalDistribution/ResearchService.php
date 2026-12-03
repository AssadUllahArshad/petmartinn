<?php

namespace App\Domain\ExternalDistribution;

use App\Domain\Evidence\TruthPolicy;
use App\Models\Content;
use App\Models\EvidenceSource;
use App\Models\ProductSpec;

class ResearchService
{
    public function __construct(private Contracts $contracts, private RegistryValidator $validator) {}

    public function artifact(string $name): mixed
    {
        $expected = $this->contracts->reference()['artifactHashes'][$name] ?? null;
        if (! $expected) {
            throw new \InvalidArgumentException('Unknown preserved distribution artifact');
        }
        $root = realpath(database_path('schema/research/external-distribution'));
        $path = realpath(database_path('schema/research/external-distribution/'.$name));
        if (! $path || ! $root || ! str_starts_with($path, $root.'/') || ! is_file($path) || filesize($path) !== $expected['bytes'] || ! hash_equals($expected['sha256'], hash_file('sha256', $path))) {
            throw new \RuntimeException('Preserved distribution artifact integrity failure');
        }

        return json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    }

    public function build(string $phase, string $asOf, bool $verifyReferences = false): array
    {
        if (! in_array($phase, ['p1', 'p2', 'p25', 'p26', 'p27'], true) || app(TruthPolicy::class)->timestamp($asOf) === null || $verifyReferences && $phase !== 'p1') {
            throw new \InvalidArgumentException('Valid distribution phase, timestamp and reference scope required');
        }
        $registry = $this->artifact($phase.'/registry.json');
        $p1 = $this->artifact('p1/registry.json');
        $references = $verifyReferences ? ['contentIds' => Content::pluck('id')->all(), 'sourceIds' => EvidenceSource::pluck('id')->all(), 'specSources' => ProductSpec::pluck('sourceId', 'id')->all()] : null;
        $validation = match ($phase) {
            'p1' => $this->validator->validateRegistry($registry, $references, app(TruthPolicy::class)->timestamp($asOf)),
            'p2' => $this->validator->validateP2($registry, array_map(fn ($h) => $h->host_id, $p1->hosts)),
            'p25' => $this->validator->validateP25($registry, json_decode(json_encode($this->artifact('p2/registry.json'), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)),
            default => ['registry' => $registry, 'status' => 'PRESERVED_PRIVATE_RESEARCH_ONLY'],
        };
        $artifacts = match ($phase) {
            'p26' => ['methodology_specification' => $this->artifact('p26/methodology-spec.json')], 'p27' => ['private_content_drafts' => $this->artifact('p27/private-content-drafts.json')], default => []
        };

        return ['phase' => $phase, 'as_of' => $asOf, 'validation' => $validation, 'artifacts' => $artifacts, 'references_verified' => $verifyReferences, 'database_writes' => 0, 'publications_created' => 0, 'accounts_created' => 0, 'messages_sent' => 0, 'affiliate_destinations_changed' => false, 'publication_authorized' => false];
    }
}
