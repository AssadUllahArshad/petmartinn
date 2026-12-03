<?php

namespace App\Domain\Evidence;

use App\Casts\JsonNull;
use App\Domain\Admin\ResourceRegistry;
use App\Domain\Editorial\ContentBlocks;
use App\Models\AdminUser;
use App\Models\EditorialRecord;
use App\Models\EvidenceSource;
use App\Models\LegacyModel;
use App\Models\PageManifest;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\ProductUseCaseScore;
use App\Models\UseCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EvidenceService
{
    public function __construct(private TruthPolicy $policy, private ContentBlocks $urls) {}

    public function form(string $resource, LegacyModel $record): array
    {
        $data = [];
        foreach ($record->attributesToArray() as $key => $value) {
            $data[$key] = $value === null ? '' : (is_array($value) || is_object($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value));
        }
        if ($record instanceof ProductSpec) {
            $data['valueState'] = $record->valueState ?: $this->policy->state($record->specValue);
            $data['specValue'] = $this->policy->canonical($record->specValue);
        }
        if ($record instanceof PageManifest) {
            foreach (['sourceIds', 'secondaryKeywords'] as $key) {
                $data[$key] = implode("\n", $record->{$key} ?? []);
            }
            $review = data_get($record->qualityGate, 'intentReview');
            foreach (['comparedPageId' => 'comparedPageId', 'serpOverlapPercent' => 'overlapPercent', 'sameUserOutcome' => 'sameUserOutcome', 'sameProductSet' => 'sameProductSet', 'sameAnswer' => 'sameAnswer', 'intentReviewNotes' => 'notes'] as $key => $stored) {
                $value = data_get($review, $stored);
                if ($value !== null) {
                    $data[$key] = (string) $value;
                }
            }
            if (data_get($record->qualityGate, 'canonicalReferences') !== null) {
                $data['canonicalReferences'] = json_encode($record->qualityGate->canonicalReferences);
            }
        }
        if ($resource === 'product-truth') {
            $data = ['productId' => $record->id, 'metadata' => json_encode(data_get($record, 'research.truth') ?? app(FoundationMetadata::class)->blank(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }

        return ['title' => $record->title ?? $record->name ?? $record->specKey ?? $record->id ?? '', 'data' => $data];
    }

    public function save(string $resource, LegacyModel $record, array $payload, AdminUser $actor): LegacyModel
    {
        if (is_object($payload['data'] ?? null)) {
            $payload['data'] = (array) $payload['data'];
        }
        Validator::make($payload, ['title' => 'required|string|min:2|max:240', 'data' => 'required|array', 'data.*' => 'string|max:100000'])->validate();
        $d = $payload['data'];
        $title = $payload['title'];
        if ($resource === 'page-manifest') {
            return app(ManifestService::class)->save($record, $d, $title, $actor);
        }
        if ($resource === 'content-audits') {
            if ($record->exists) {
                $this->fail('Audits are append-only; add a new review.');
            }
            $page = PageManifest::findOrFail($d['pageId'] ?? '');
            try {
                $gates = json_decode($d['gates'] ?? '{}', false, 512, JSON_THROW_ON_ERROR);
                $evidence = json_decode($d['evidence'] ?? '{}', false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->fail('Enter valid audit gate and evidence JSON.');
            }
            if (! $gates instanceof \stdClass || ! $evidence instanceof \stdClass) {
                $this->fail('Audit gates and evidence must be structured objects.');
            }
            foreach ((array) $evidence as $ids) {
                if (! is_array($ids) || collect($ids)->contains(fn ($id) => ! is_string($id))) {
                    $this->fail('Audit evidence must map each gate to source IDs.');
                }
            }
            foreach ((array) $gates as $key => $passed) {
                if (! is_bool($passed)) {
                    $this->fail('Audit gates must be explicit booleans.');
                }
                if ($passed) {
                    $ids = $evidence->{$key} ?? [];
                    $sources = EvidenceSource::whereIn('id', $ids)->get();
                    if (! count($ids) || $sources->count() !== count(array_unique($ids)) || $sources->contains(fn ($source) => ! $this->policy->fresh($source->verifiedAt, 365 * 86400000) || in_array($source->status, ['BLOCKED', 'STALE'], true))) {
                        $this->fail('Every passing audit gate needs fresh verified evidence IDs.');
                    }
                }
            }
            $evidence->_snapshot = app(ManifestFingerprint::class)->calculate($page->id);
            $record->forceFill(['pageId' => $page->id, 'gates' => $gates, 'evidence' => $evidence, 'reviewerId' => $actor->id])->save();

            return $record;
        }
        if ($resource === 'product-truth') {
            $id = $d['productId'] ?? '';
            if ($record->exists && $record->id !== $id) {
                $this->fail('Product identity cannot be changed.');
            }
            $target = Product::lockForUpdate()->findOrFail($id);
            $previous = data_get($target->research, 'truth');
            if (! $record->exists && $previous !== null && ! $previous instanceof JsonNull) {
                $this->fail('Open the existing product truth record before replacing saved metadata.');
            }
            try {
                $metadata = json_decode($d['metadata'] ?? 'null', false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->fail('Enter valid foundation metadata JSON.');
            }
            $service = app(FoundationMetadata::class);
            $metadata = $service->parse($metadata);
            $service->references($metadata, $id, $actor);
            $research = (object) (array) ($target->research ?? new \stdClass);
            $research->truth = $metadata;
            $target->forceFill(['research' => $research])->save();

            return $target;
        }
        if ($resource === 'evidence-sources') {
            if (! $this->urls->safeUrl($d['url'] ?? '') || ! isset(TruthPolicy::PRIORITY[$d['sourceType'] ?? ''])) {
                $this->fail('Use an HTTP(S) source URL and a valid source priority class.');
            }
            if ($record->exists && $record->specs()->exists() && ($record->url !== $d['url'] || $record->sourceType !== $d['sourceType'])) {
                $this->fail('Source provenance is in use; create another source instead of rewriting history.');
            }
            $status = $d['status'] ?? '';
            if (! in_array($status, ['', 'ACTIVE', 'STALE', 'BLOCKED', 'UNKNOWN'], true)) {
                $this->fail('Invalid source lifecycle status.');
            }
            $record->forceFill(['title' => $title, 'url' => $d['url'], 'sourceType' => $d['sourceType'], 'verifiedAt' => $this->date($d['verifiedAt'] ?? '', true), 'notes' => $d['notes'] ?? '', 'publisher' => trim($d['publisher'] ?? '') ?: null, 'retrievedAt' => $this->date($d['retrievedAt'] ?? '', true), 'status' => $status ?: null])->save();

            return $record;
        }
        if ($resource === 'product-specs') {
            return $this->observation($record, $d, $actor);
        }
        if ($resource === 'use-cases') {
            $requirements = $this->rules($d['requirements'] ?? '[]');
            $exclusions = $this->rules($d['exclusions'] ?? '[]');
            $version = $d['methodVersion'] ?? '';
            if (! preg_match('/^[a-zA-Z0-9._-]{1,50}$/D', $version) || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $d['slug'] ?? '')) {
                $this->fail('Use a valid version and lowercase slug.');
            }
            if ($record->exists && $record->decisionModel !== null && ! $record->decisionModel instanceof JsonNull) {
                $this->fail('Versioned decision definitions are immutable here; use the suitability workflow.');
            }
            if ($record->exists && $record->methodVersion === $version && ($this->policy->canonical($record->requirements) !== $this->policy->canonical($requirements) || $this->policy->canonical($record->exclusions) !== $this->policy->canonical($exclusions))) {
                $this->fail('Change method version when rules change.');
            }
            $record->forceFill(['name' => $title, 'slug' => $d['slug'], 'requirements' => $requirements, 'exclusions' => $exclusions, 'methodVersion' => $version])->save();
            $methodId = 'method-'.$record->id.'-'.$version;
            $old = EditorialRecord::find($methodId);
            if ($old && ($this->policy->canonical(data_get($old->data, 'requirements')) !== $this->policy->canonical($requirements) || $this->policy->canonical(data_get($old->data, 'exclusions')) !== $this->policy->canonical($exclusions))) {
                $this->fail('Method versions cannot be reused for different rules.');
            }
            if (! $old) {
                $history = new EditorialRecord;
                $history->forceFill(['id' => $methodId, 'kind' => 'use-case-method', 'title' => $title, 'data' => (object) ['useCaseId' => $record->id, 'methodVersion' => $version, 'requirements' => $requirements, 'exclusions' => $exclusions]])->save();
            }

            return $record;
        }
        if ($resource === 'use-case-scores') {
            Product::findOrFail($d['productId'] ?? '');
            $case = UseCase::findOrFail($d['useCaseId'] ?? '');
            if ($case->decisionModel !== null && ! $case->decisionModel instanceof JsonNull) {
                $this->fail('Versioned use cases must use the suitability workflow; legacy score writes are disabled.');
            }
            $result = $this->policy->score($this->policy->resolve(ProductSpec::with('source')->where('productId', $d['productId'])->get()->all()), $case->requirements, $case->exclusions, $case->methodVersion);
            $row = ProductUseCaseScore::where('productId', $d['productId'])->where('useCaseId', $case->id)->first() ?? new ProductUseCaseScore;
            $row->forceFill(['productId' => $d['productId'], 'useCaseId' => $case->id, 'score' => $result['score'], 'eligibilityStatus' => $result['eligibilityStatus'], 'reasons' => $result['reasons'], 'evidence' => $result['evidence'], 'methodVersion' => $case->methodVersion, 'calculatedAt' => now()])->save();

            return $row;
        }
        if ($resource === 'evidence-relations') {
            if (($d['fromId'] ?? null) === ($d['toId'] ?? null)) {
                $this->fail('Use distinct products.');
            }Product::findOrFail($d['fromId'] ?? '');
            Product::findOrFail($d['toId'] ?? '');
            $allowed = collect(app(ResourceRegistry::class)->reference()['workspaceFields'][$resource])->firstWhere('key', 'type')['options'];
            $reasons = $this->parse($d['reasons'] ?? '[]');
            $evidence = $this->parse($d['evidence'] ?? '[]');
            if (! in_array($d['type'] ?? '', $allowed, true) || ! is_array($reasons) || ! count($reasons) || ! $this->coverage($evidence)) {
                $this->fail('Relationship needs supported reasons and verified source evidence.');
            }
            $record->forceFill(['fromId' => $d['fromId'], 'toId' => $d['toId'], 'type' => $d['type'], 'reasons' => $reasons, 'evidence' => $evidence, 'verifiedAt' => $this->date($d['verifiedAt'] ?? '')])->save();
            DB::table('ProductRelation')->updateOrInsert(['fromId' => $d['fromId'], 'toId' => $d['toId']], []);

            return $record;
        }
        if ($resource === 'page-metrics') {
            if ($record->exists) {
                $this->fail('Metrics are append-only observations.');
            }PageManifest::findOrFail($d['pageId'] ?? '');
            $values = ['pageId' => $d['pageId'], 'source' => $d['source'] ?? '', 'observedAt' => $this->date($d['observedAt'] ?? '')];
            if (strlen($values['source']) < 5) {
                $this->fail('Record the observed reporting source.');
            }
            foreach (['impressions', 'clicks', 'ctr', 'position'] as $key) {
                $value = ($d[$key] ?? '') === '' ? null : $d[$key];
                if ($value !== null && (! is_numeric($value) || (float) $value < 0 || $key === 'ctr' && (float) $value > 1 || in_array($key, ['impressions', 'clicks'], true) && filter_var($value, FILTER_VALIDATE_INT) === false)) {
                    $this->fail('Invalid observed metric; unknown values must remain blank.');
                }$values[$key] = $value;
            }$record->forceFill($values)->save();

            return $record;
        }
        abort(404);
    }

    private function observation(LegacyModel $record, array $d, AdminUser $actor): LegacyModel
    {
        Product::findOrFail($d['productId'] ?? '');
        $source = EvidenceSource::findOrFail($d['sourceId'] ?? '');
        if (! $source->verifiedAt) {
            $this->fail('Verify the evidence source first.');
        }
        $key = $d['specKey'] ?? '';
        if (! preg_match('/^[a-z][a-z0-9_]{1,79}$/D', $key) || preg_match('/^(editors?_rating|our_rating|overall_rating|comfort_score|durability_score|pulling_control_fit|small_dog_fit|travel_suitability|use_case_score)$/', $key)) {
            $this->fail('Scores are derived methods, not source-backed observations.');
        }
        $value = $this->parse($d['specValue'] ?? 'null');
        $state = $d['valueState'] ?? $this->policy->state($value);
        $reason = trim($d['stateReason'] ?? '') ?: null;
        $type = $d['valueType'] ?? '';
        if (! in_array($state, ['KNOWN', 'VERIFIED_FALSE', 'UNKNOWN', 'NOT_APPLICABLE'], true) || ($state === 'VERIFIED_FALSE' && $value !== false) || ($value === false && $state !== 'VERIFIED_FALSE')) {
            $this->fail('Record the correct knowledge state; false is distinct from unknown.');
        }
        if (in_array($state, ['UNKNOWN', 'NOT_APPLICABLE'], true)) {
            if ($value !== null || ! $reason) {
                $this->fail('Unknown/not-applicable values must be JSON null with a reason.');
            }
        } else {
            if (in_array($this->policy->state($value), ['UNKNOWN', 'NOT_APPLICABLE'], true)) {
                $this->fail('Keep unknown attributes absent instead of using placeholders.');
            }
            $valid = match (strtolower($type)) {
                'string','enum','date' => is_string($value),'number' => is_int($value) || is_float($value),'boolean' => is_bool($value),'array','multi_enum' => is_array($value),'range' => is_object($value),'json' => true,default => false
            };
            if (! $valid) {
                $this->fail('Evidence value does not match its declared type.');
            }
            if ($key === 'price' && (! is_numeric($value) || $value < 0 || ! preg_match('/^[A-Z]{3}$/D', $d['unit'] ?? '')) || $key === 'rating' && (! (is_int($value) || is_float($value)) || $value < 0 || $value > 5 || ($d['unit'] ?? '') !== 'out_of_5') || $key === 'review_count' && (! is_int($value) || $value < 0)) {
                $this->fail('Use a typed nonnegative observation with its explicit scale/unit.');
            }
        }
        if (($d['confidence'] ?? '') === '' || ! is_numeric($d['confidence']) || (float) $d['confidence'] < 0 || (float) $d['confidence'] > 1) {
            $this->fail('Record an explicit confidence between zero and one.');
        }
        $verified = $this->date($d['verifiedAt'] ?? '');
        $expires = ($d['validUntil'] ?? '') !== '' ? new \DateTimeImmutable($d['validUntil']) : null;
        if ($expires && $expires <= $verified) {
            $this->fail('Expiry must follow verification.');
        }
        $resolution = $d['resolution'] ?? 'UNRESOLVED';
        if (! in_array($resolution, ['UNRESOLVED', 'SELECTED', 'REJECTED'], true) || $resolution !== 'UNRESOLVED' && ($actor->role !== 'OWNER' || ! trim($d['conflictNotes'] ?? ''))) {
            $this->fail('Manual selection/rejection requires owner review and documented evidence.');
        }
        $data = ['productId' => $d['productId'], 'specKey' => $key, 'specValue' => $value === null ? new JsonNull : $value, 'valueState' => $state, 'stateReason' => $reason, 'valueType' => $type, 'unit' => ($d['unit'] ?? '') ?: null, 'sourceId' => $source->id, 'verifiedAt' => $verified, 'confidence' => (float) $d['confidence'], 'isVolatile' => ($d['isVolatile'] ?? '') === 'true' || $this->policy->volatile($key), 'validUntil' => $expires, 'decisionCritical' => ($d['decisionCritical'] ?? '') !== 'false'];
        if ($record->exists) {
            if (($record->valueState ?: $this->policy->state($record->specValue)) !== $state || $record->stateReason !== $reason) {
                $this->fail('Observation state is immutable; add another observation.');
            }
            foreach ($data as $field => $incoming) {
                $old = $record->{$field};
                if ($old instanceof JsonNull) {
                    $old = null;
                }if ($incoming instanceof JsonNull) {
                    $incoming = null;
                }
                if ($this->policy->canonical($old) !== $this->policy->canonical($incoming)) {
                    $this->fail('Observations are immutable; add a new observation to retain provenance.');
                }
            }
        } else {
            $record->forceFill($data);
        }
        if ($resolution === 'SELECTED') {
            ProductSpec::where('productId', $d['productId'])->where('specKey', $key)->where('resolution', 'SELECTED')->when($record->exists, fn ($q) => $q->where('id', '<>', $record->id))->update(['resolution' => 'UNRESOLVED']);
        }
        $record->forceFill(['resolution' => $resolution, 'conflictNotes' => $d['conflictNotes'] ?? '', 'resolvedBy' => $resolution === 'UNRESOLVED' ? null : $actor->id, 'resolvedAt' => $resolution === 'UNRESOLVED' ? null : now()])->save();
        $group = ProductSpec::with('source')->where('productId', $d['productId'])->where('specKey', $key)->get();
        $resolved = $this->policy->resolve($group->all())[0] ?? null;
        ProductSpec::where('productId', $d['productId'])->where('specKey', $key)->update(['conflictStatus' => ($resolved['conflict'] ?? false) ? 'UNRESOLVED' : ($group->contains('resolution', 'SELECTED') ? 'RESOLVED' : 'NONE')]);

        return $record->fresh();
    }

    public function coverage(mixed $ids): bool
    {
        if (! is_array($ids) || ! count($ids)) {
            return false;
        }$rows = EvidenceSource::whereIn('id', $ids)->get();

        return $rows->count() === count(array_unique($ids)) && $rows->every(fn ($row) => $this->policy->fresh($row->verifiedAt, 365 * 86400000) && ! in_array($row->status, ['BLOCKED', 'STALE'], true));
    }

    private function parse(string $value): mixed
    {
        try {
            return json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->fail('Enter valid structured JSON.');
        }
    }

    private function rules(string $value): array
    {
        $rules = $this->parse($value);
        if (! is_array($rules) || count($rules) > 50) {
            $this->fail('Use at most 50 explicit rules.');
        }foreach ($rules as $rule) {
            if (! is_object($rule) || empty($rule->key) || ! in_array($rule->op ?? '', ['eq', 'gte', 'lte', 'includes'], true) || isset($rule->weight) && (! is_numeric($rule->weight) || $rule->weight <= 0 || $rule->weight > 1000)) {
                $this->fail('Invalid typed requirement or exclusion rule.');
            }
        }

        return $rules;
    }

    private function date(string $value, bool $optional = false): ?\DateTimeImmutable
    {
        if ($value === '' && $optional) {
            return null;
        }try {
            $date = new \DateTimeImmutable($value);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2}))?$/D', $value) || $date->format('Y-m-d') !== substr($value, 0, 10) || $date > now()) {
                $this->fail('Use an explicit valid nonfuture evidence date.');
            }

            return $date;
        } catch (\Throwable) {
            $this->fail('Use an explicit valid nonfuture evidence date.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['data' => $message]);
    }
}
