<?php

namespace App\Domain\PrivateTemplates;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\PageBriefs\BriefService;
use App\Domain\Suitability\DecisionEngine;
use App\Domain\Suitability\DecisionService;
use App\Models\Category;
use App\Models\Product;
use App\Models\UseCaseEvaluation;

class PreviewService
{
    public function __construct(private BriefService $briefs, private PrivateRenderer $renderer, private ResearchLibrary $library) {}

    public function build(string $renderedAt): array
    {
        $run = $this->library->read('docs/data-governance/2026-11-01/step-8/RUN.json');
        $snapshot = $this->briefs->build($run->as_of);
        if (app(DecisionEngine::class)->fingerprint($snapshot) !== $run->result_hash) {
            throw new \RuntimeException('Current canonical brief inputs changed; Step 8 revalidation required');
        }
        $contexts = $this->contexts($snapshot, $renderedAt);

        return ['previews' => array_map(fn ($c) => $this->renderer->render($c), $contexts), 'contexts' => $contexts, 'source_brief_hash' => $run->result_hash];
    }

    /** Build private rendering inputs only; this does not grant archive, publication or indexing approval. */
    public function contexts(array $snapshot, string $renderedAt): array
    {
        $ids = array_values(array_unique(collect($snapshot['inputs'])->flatMap(fn ($i) => array_column($i['verified_records'], 'product_id'))->all()));
        $truths = array_map(fn ($id) => app(CanonicalProductTruth::class)->get($id), $ids);
        $products = Product::whereIn('id', $ids)->orderBy('id')->get();
        $categories = Category::orderBy('id')->get();
        $fit = UseCaseEvaluation::where('id', 'like', 'core5-result-%')->orderBy('id')->get()->map(function ($row) {
            $replay = app(DecisionService::class)->replay($row->id);
            if ($replay['status'] !== 'REPRODUCIBLE') {
                throw new \RuntimeException('Historical fit evidence changed');
            }
            $r = $replay['result'];

            return ['product_id' => $r['product_id'], 'scope' => $r['evaluation_scope'], 'eligibility' => $r['eligibility_status'], 'reasons' => array_column($r['reasons'], 'reason'), 'missing' => array_values(array_unique(array_column($r['missing_fields'], 'field'))), 'confidence' => $r['confidence'], 'source_ids' => array_values(array_unique(collect($r['field_provenance'])->pluck('source_id')->filter(fn ($id) => $id !== null && $id !== '')->all())), 'calculated_at' => $r['calculated_at'], 'score' => $r['score']];
        })->all();
        $contexts = [];
        foreach ($snapshot['briefs'] as $brief) {
            $input = collect($snapshot['inputs'])->firstWhere('page_candidate_id', $brief['page_id']);
            $parentId = preg_replace('/^hub:/', '', $input['candidate']['parent_page_id']);
            $parent = $categories->firstWhere('id', $parentId);
            $parents = $parent ? [$parent] : [];
            $p = $parent;
            while ($p?->parentId) {
                $next = $categories->firstWhere('id', $p->parentId);
                if (! $next || collect($parents)->contains(fn ($p) => $p->id === $next->id)) {
                    break;
                }
                array_unshift($parents, $next);
                $p = $next;
            }
            $affiliates = $products->map(function ($p) use ($truths) {
                $t = collect($truths)->firstWhere('product_id', $p->id);

                return ['product_id' => $p->id, 'cms_status' => $p->status, 'affiliate_status' => data_get($t, 'sections.AFFILIATE.recorded_audit_status') ?? 'MISSING', 'destination' => $p->affiliateUrl ?: null, 'is_demo' => $p->isDemo, 'cta_text' => $p->buttonText];
            })->all();
            $images = [];
            foreach ($truths as $t) {
                foreach (data_get($t, 'sections.AUDIT.metadata.images', []) ?? [] as $image) {
                    $images[] = ['product_id' => $t['product_id'], 'source' => data_get($image, 'image_source'), 'exact_variant' => data_get($image, 'exact_model_variant'), 'rights_status' => data_get($image, 'rights_status'), 'verification_status' => data_get($image, 'verification_status'), 'verified_at' => data_get($image, 'verified_at'), 'source_ids' => data_get($image, 'rights_evidence_source_ids'), 'alt' => data_get($image, 'alt_text')];
                }
            }
            $contexts[] = ['brief' => $brief, 'input' => $input, 'rendered_at' => $renderedAt, 'breadcrumbs' => [['label' => 'Home', 'path' => '/'], ...array_map(fn ($p) => ['label' => $p->name, 'path' => $p->path], array_values(array_filter($parents, fn ($p) => $p->status === 'PUBLISHED')))], 'affiliates' => $affiliates, 'images' => $images, 'disclosure' => null, 'link_targets' => array_map(fn ($l) => ['id' => $l['target_page_id'], 'state' => 'PLANNED', 'private_file' => null], $brief['internal_links']), 'fit_evaluations' => $fit];
        }

        return $contexts;
    }
}
