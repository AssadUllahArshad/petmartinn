<?php

namespace App\Domain\SearchGrammar;

use App\Domain\EvidenceIntake\IntakeService;
use App\Models\PageManifest;
use App\Models\Product;
use App\Models\UseCase;

class ResearchService
{
    public function __construct(private ResearchCompiler $compiler, private IntakeService $truths) {}

    public function build(): array
    {
        $keywords = json_decode(file_get_contents(database_path('schema/research/normalized-keywords.json')), false, 512, JSON_THROW_ON_ERROR)->records;
        $types = json_decode(file_get_contents(database_path('schema/research/normalized-product-types.json')), false, 512, JSON_THROW_ON_ERROR)->records;
        $truths = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->orderBy('id')->pluck('id')->map(fn ($id) => $this->truths->truthSnapshot($id))->all();
        $research = $this->compiler->buildResearch($keywords, $types, $truths);
        $cases = UseCase::orderBy('id')->get();
        $manifests = PageManifest::whereIn('id', ['pilot-20261030-05', 'pilot-20261030-06', 'pilot-20261030-07'])->orderBy('id')->get(['id', 'entityId', 'comparisonEntityId', 'indexable'])->toArray();
        foreach ($research['variables'] as &$variable) {
            if (in_array($variable['family'], ['USE_CASES', 'FEATURES'], true)) {
                $matching = $cases->filter(fn ($u) => str_contains($variable['normalized_value'], $u->slug) || str_contains(mb_strtolower($u->name, 'UTF-8'), $variable['normalized_value']));
                if ($matching->isNotEmpty()) {
                    $variable['existing_use_case_references'] = $matching->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'method_version' => $u->methodVersion, 'meaning' => 'Existing rule reference, not effectiveness evidence or permission to calculate scores'])->values()->all();
                }
            }
        }unset($variable);
        $briefs = json_decode(file_get_contents(database_path('schema/research/research-data.json')), true, 512, JSON_THROW_ON_ERROR);
        $expansion = json_decode(file_get_contents(database_path('schema/research/expansion-data.json')), true, 512, JSON_THROW_ON_ERROR);

        return [...$research, 'provenance' => ['normalized_keyword_count' => count($keywords), 'observation_count' => array_sum(array_map(fn ($k) => count($k->observations), $keywords)), 'normalized_type_count' => count($types), 'brief_research_keys' => array_keys($briefs), 'expansion_research_keys' => array_keys($expansion), 'available_use_case_records' => $cases->count(), 'current_private_pilot_records' => $manifests, 'source_policy' => 'Keyword observation research_id pointers preserve the exact existing brief/roadmap/cluster-plan provenance. No missing library bodies restored or invented.', 'canonical_product_truth' => array_map(fn ($t) => ['product_id' => $t['product_id'], 'identity' => $t['readiness']['verification_status'], 'readiness' => $t['readiness']['readiness'], 'image_pass' => $t['readiness']['image_pass'], 'affiliate_status' => $t['affiliate']['affiliate_status']], $truths), 'affiliate_urls_read_for_modification' => false], 'keywords' => $keywords];
    }
}
