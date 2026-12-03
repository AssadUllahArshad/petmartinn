<?php

namespace App\Domain\EvidenceIntake;

use App\Domain\Admin\SourceSnapshot;
use App\Domain\Evidence\FoundationMetadata;
use App\Domain\Evidence\FoundationPolicy;
use App\Domain\Evidence\TruthPolicy;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\LegacyModel;
use App\Models\PageManifest;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class IntakeService
{
    public const WORKFLOW = ['mode' => 'LOCAL_DEVELOPMENT_COMPLETION', 'productionReconciliationStatus' => 'DEFERRED_UNTIL_DEPLOYMENT', 'deploymentCheck' => 'DEPLOYMENT_PREPARATION_CHECK', 'baseline' => 'ESTABLISHED', 'ownerDirectionDate' => '2026-11-02', 'deploymentStarted' => false];

    public function store(): IntakeStore
    {
        $folder = config('evidence.store');
        $root = config('evidence.originals');
        if (! is_string($folder) || ! is_string($root) || $folder === '' || $root === '') {
            throw new \InvalidArgumentException('Private evidence directories required');
        }

        return new IntakeStore($folder, $root, config('evidence.workflow_mode'));
    }

    private function scalarSnapshot(LegacyModel $model): array
    {
        return app(SourceSnapshot::class)->scalar($model);
    }

    private function normalize(mixed $value): mixed
    {
        return app(SourceSnapshot::class)->normalize($value);
    }

    private function ordered(mixed $value, array $schema): mixed
    {
        if ($value instanceof \stdClass) {
            $result = new \stdClass;
            foreach ($schema['properties'] ?? [] as $key => $definition) {
                if (property_exists($value, $key)) {
                    $result->{$key} = $this->ordered($value->{$key}, $definition);
                }
            }foreach ((array) $value as $key => $item) {
                if (! property_exists($result, $key)) {
                    $result->{$key} = $item;
                }
            }

            return $result;
        }
        if (is_array($value)) {
            return array_map(fn ($item) => $this->ordered($item, $schema['items'] ?? []), $value);
        }

        return $value;
    }

    public function truthSnapshot(string $id): array
    {
        $p = Product::with(['verifiedSpecs.source', 'evidenceRelationsFrom'])->findOrFail($id);
        $metadata = null;
        try {
            $metadata = app(FoundationMetadata::class)->parse(data_get($p->research, 'truth'));
            $reference = json_decode(file_get_contents(database_path('schema/foundation-reference.json')), true, 512, JSON_THROW_ON_ERROR);
            $metadata = $this->ordered($metadata, $reference['schema']);
        } catch (ValidationException) {
        }
        $readiness = app(FoundationPolicy::class)->readiness($p, $p->verifiedSpecs->all(), $metadata, (int) now()->valueOf());
        $fact = fn ($key) => collect($readiness['facts'])->firstWhere('key', $key)['value'] ?? null;
        $identity = [];
        foreach (['product_name' => 'exact_product_name', 'brand_name' => 'brand', 'model_name' => 'model', 'variant_name' => 'variant_title', 'manufacturer' => 'manufacturer', 'species' => 'species', 'category' => 'category', 'subcategory' => 'subcategory', 'product_type' => 'product_type', 'life_stage' => 'life_stage', 'asin' => 'asin', 'gtin' => 'gtin', 'upc' => 'upc', 'ean' => 'ean'] as $key => $field) {
            $identity[$key] = $fact($field);
        }
        $observations = $p->verifiedSpecs->map(fn ($spec) => [...$this->scalarSnapshot($spec), 'source' => $this->scalarSnapshot($spec->source), 'source_priority' => TruthPolicy::PRIORITY[$spec->source->sourceType] ?? null, 'stale_after' => $this->normalize($spec->validUntil), 'legacy_value_state' => $spec->valueState === null])->all();

        return $this->normalize(['product_id' => $p->id, 'cms_status' => $p->status, 'identity' => $identity, 'readiness' => $readiness, 'metadata' => $metadata, 'editorial' => ['epistemic_class' => 'EDITORIAL_JUDGMENT', 'quick_verdict' => $p->ourTake ?: null, 'pros' => $p->pros ?: null, 'cons' => $p->cons ?: null, 'best_for' => $p->bestFor ?: null, 'not_ideal_for' => $p->notIdealFor ?: null, 'approved_by' => data_get($metadata, 'editorial_approved_by')], 'affiliate' => ['epistemic_class' => 'AUDIT_OPERATIONAL', 'merchant' => $p->merchant, 'normal_product_url' => $fact('merchant_url'), 'affiliate_url' => $p->affiliateUrl ?: null, 'affiliate_status' => ! $p->affiliateUrl ? 'MISSING' : (data_get($metadata, 'affiliate_status') ?? 'NEEDS_REVIEW'), 'cta_text' => $p->buttonText, 'last_checked' => data_get($metadata, 'affiliate_last_checked')], 'relationships' => $p->evidenceRelationsFrom->map(fn ($r) => $this->scalarSnapshot($r))->all(), 'observations' => $observations]);
    }

    public function context(string $actionId, array $productIds): array
    {
        $inherited = json_decode(file_get_contents(database_path('schema/research/action-control.json')), true, 512, JSON_THROW_ON_ERROR);
        $action = collect($inherited['actions'])->firstWhere('action_id', $actionId);
        if (! $action) {
            throw new \InvalidArgumentException('Unknown action');
        }
        $manifests = PageManifest::whereIn('id', $action['candidate_ids'])->orderBy('id')->get();
        $contents = Content::whereIn('id', $manifests->pluck('contentId')->filter())->orderBy('id')->get();
        $ids = array_values(array_unique($productIds));
        sort($ids, SORT_STRING);
        $truths = array_map($this->truthSnapshot(...), $ids);
        $policy = app(IntakePolicy::class);
        $workflow = array_replace(self::WORKFLOW, ['mode' => config('evidence.workflow_mode')]);
        $artifact = hash('sha256', $policy->json(['workflow' => $workflow, 'action' => $action, 'manifests' => $manifests->map(fn ($m) => $this->scalarSnapshot($m))->all(), 'contents' => $contents->map(fn ($c) => $this->scalarSnapshot($c))->all(), 'packets' => array_values(array_filter($inherited['editor_packets'], fn ($p) => in_array($p['candidate_id'], $action['candidate_ids'], true)))]));

        return ['action' => $action, 'allActions' => $inherited['actions'], 'truths' => $truths, 'artifact_sha256' => hash('sha256', $policy->json(['artifactHash' => $artifact, 'truths' => $truths]))];
    }

    public function review(string $id, array $input): array
    {
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && in_array($actor->role, ['OWNER', 'EDITOR'], true), 403);
        $allowed = ['action_id', 'reason', 'submitter_identity_verified', 'outcome', 'conflicts', 'all_requirements_verified'];
        if (array_diff(array_keys($input), $allowed)) {
            throw new \InvalidArgumentException('Unexpected evidence review fields');
        }
        $input = Validator::make($input, ['action_id' => 'required|string|max:160', 'reason' => 'required|string|max:12000', 'submitter_identity_verified' => 'required|boolean:strict', 'outcome' => 'required|in:SCOPE_VALID,APPROVED_FOR_USE,REJECTED', 'conflicts' => 'present|array', 'conflicts.*' => 'array:field,existing,incoming,source_ids', 'conflicts.*.field' => 'required|string', 'conflicts.*.existing' => 'present', 'conflicts.*.incoming' => 'present', 'conflicts.*.source_ids' => 'present|array', 'conflicts.*.source_ids.*' => 'string', 'all_requirements_verified' => 'required|boolean:strict'])->validate();
        $input['reason'] = trim($input['reason']);
        if ($input['reason'] === '') {
            throw new \InvalidArgumentException('Substantive review reason required');
        }
        $hosts = json_decode(config('evidence.approved_merchant_hosts'), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($hosts) || ! array_is_list($hosts) || collect($hosts)->contains(fn ($h) => ! is_string($h) || ! preg_match('/^[a-z0-9.-]+$/D', $h))) {
            throw new \InvalidArgumentException('Invalid approved merchant hosts');
        }
        $store = $this->store();
        $receipt = collect($store->history())->first(fn ($row) => data_get($row, 'event.kind') === 'RECEIVED' && data_get($row, 'event.record.intake_id') === $id);
        if (! $receipt) {
            throw new \InvalidArgumentException('Unknown receipt');
        }
        $record = $receipt->event->record;
        $context = $this->context($input['action_id'], $record->related_product_ids);
        $existing = [];
        foreach ($context['truths'] as $truth) {
            foreach ($truth['readiness']['facts'] as $fact) {
                $existing[] = ['product_id' => $truth['product_id'], 'field' => $fact['key'], 'value' => $fact['value'], 'source_ids' => $fact['sourceId'] ? [$fact['sourceId']] : []];
            }
        }
        $incoming = collect(data_get($record, 'details.assertions', []))->filter(fn ($a) => is_string(data_get($a, 'product_id')) && is_string(data_get($a, 'field')) && is_array(data_get($a, 'source_ids')))->map(fn ($a) => (array) $a)->all();
        $conflicts = app(IntakePolicy::class)->detectConflicts($existing, $incoming);

        return $store->review($id, $context['action'], [...$input, 'conflicts' => [...$input['conflicts'], ...$conflicts], 'reviewer' => ['id' => $actor->id, 'role' => $actor->role], 'at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'current_artifact_sha256' => $context['artifact_sha256'], 'approved_merchant_hosts' => $hosts], $context['allActions'], $input['all_requirements_verified']);
    }
}
