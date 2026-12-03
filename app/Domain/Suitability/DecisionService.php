<?php

namespace App\Domain\Suitability;

use App\Domain\Database\MySqlNamedLock;
use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\Evidence\TruthPolicy;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\EditorialRecord;
use App\Models\Product;
use App\Models\UseCase;
use App\Models\UseCaseEvaluation;
use App\Models\UseCaseMethod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DecisionService
{
    public function __construct(private DecisionEngine $engine, private Contracts $contracts, private MySqlNamedLock $locks) {}

    private function actor(bool $owner = false): AdminUser
    {
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && in_array($actor->role, $owner ? ['OWNER'] : ['OWNER', 'EDITOR'], true), 403);

        return $actor;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['decision' => $message]);
    }

    public function decisionProduct(string $id, ?string $asOf = null): array
    {
        $now = $asOf ? app(TruthPolicy::class)->timestamp($asOf) : null;
        if ($asOf && $now === null) {
            $this->fail('Valid as-of evidence date required');
        }
        $p = Product::with('verifiedSpecs.source')->findOrFail($id);
        $truth = app(CanonicalProductTruth::class)->get($id);
        $iso = fn ($v) => $v ? CarbonImmutable::parse($v)->utc()->format('Y-m-d\TH:i:s.v\Z') : null;
        $facts = [];
        foreach ($truth['readiness']['facts'] as $fact) {
            if ($asOf && (! $fact['verifiedAt'] || app(TruthPolicy::class)->timestamp($fact['verifiedAt']) > $now)) {
                continue;
            }
            $observation = $p->verifiedSpecs->firstWhere('id', $fact['observationId']);
            $facts[] = ['field' => $fact['key'], 'value' => $fact['value'], 'value_state' => $fact['value_state'], 'state_reason' => $fact['state_reason'] ?? null, 'unit' => $fact['unit'], 'observation_id' => $fact['observationId'], 'source_id' => $fact['sourceId'], 'source_priority' => $observation ? (TruthPolicy::PRIORITY[$observation->source->sourceType] ?? null) : null, 'verified_at' => $iso($fact['verifiedAt']), 'source_verified_at' => $iso($observation?->source?->verifiedAt), 'source_status' => $observation?->source?->status, 'confidence' => $observation?->confidence, 'valid_until' => $iso($observation?->validUntil), 'conflict' => $fact['conflict']];
        }
        usort($facts, fn ($a, $b) => strcmp($a['field'], $b['field']));

        return ['product_id' => $p->id, 'is_demo' => $p->isDemo, 'source' => $p->source, 'status' => data_get($truth, 'sections.AUDIT.metadata.product_status') ?? $p->status, 'identity_status' => $truth['readiness']['verification_status'], 'variant' => is_string(data_get($truth, 'sections.IDENTITY.variant_name')) ? data_get($truth, 'sections.IDENTITY.variant_name') : null, 'facts' => $facts];
    }

    public function approval(string $methodId, string $hash): array
    {
        $events = EditorialRecord::where('kind', 'suitability-method-review')->where('data->method_id', $methodId)->orderByDesc('updatedAt')->orderByDesc('id')->limit(2)->get();
        $first = $events->first();
        $data = $first?->data;
        $approved = $first && data_get($data, 'method_hash') === $hash && data_get($data, 'decision') === 'APPROVE' && AdminUser::whereKey(data_get($data, 'reviewer_id', ''))->where('role', 'OWNER')->exists();
        if ($approved && $events->count() > 1 && $events[1]->updatedAt->equalTo($first->updatedAt) && data_get($events[1]->data, 'decision') !== data_get($data, 'decision')) {
            $approved = false;
        }

        return ['approved' => (bool) $approved, 'evidence_id' => $approved ? $first->id : null];
    }

    public function register(mixed $raw): UseCaseMethod
    {
        $actor = $this->actor(true);
        $definition = $this->contracts->parse('method', $raw);
        $key = $definition['method_id'].'@'.$definition['version'];
        $hash = $this->engine->fingerprint($definition);

        return $this->locks->synchronized('suitability:'.$key, fn (): UseCaseMethod => DB::transaction(function () use ($actor, $definition, $key, $hash): UseCaseMethod {
            $use = UseCase::findOrFail($definition['use_case_id']);
            $model = $this->contracts->parse('useCase', $use->decisionModel);
            if ($model['classification'] !== 'REQUIREMENTS_DEFINABLE' || $model['product_family'] !== $definition['product_family'] || $model['species'] !== $definition['species']) {
                $this->fail('Only explicitly scoped, requirements-definable methods may be registered');
            }
            $old = UseCaseMethod::find($key);
            if ($old) {
                if ($old->definitionHash !== $hash || $this->engine->fingerprint($old->definition) !== $hash) {
                    $this->fail('Immutable method version: create a new version');
                }

                return $old;
            }
            $row = new UseCaseMethod;
            $row->forceFill(['id' => $key, 'key' => $definition['method_id'], 'useCaseId' => $definition['use_case_id'], 'version' => $definition['version'], 'definition' => (object) $definition, 'definitionHash' => $hash])->save();
            $this->audit($actor, 'decision-method-registered', 'UseCaseMethod', $row->id, $hash);

            return $row;
        }, 3));
    }

    public function review(string $methodId, string $decision, string $reason): EditorialRecord
    {
        $actor = $this->actor(true);
        $reason = trim($reason);
        if (! in_array($decision, ['APPROVE', 'REJECT'], true) || mb_strlen($reason) < 12 || mb_strlen($reason) > 2000) {
            $this->fail('A substantive review reason and explicit decision are required');
        }

        return DB::transaction(function () use ($actor, $methodId, $decision, $reason) {
            $m = UseCaseMethod::whereKey($methodId)->lockForUpdate()->firstOrFail();
            $this->checkMethod($m);
            $row = new EditorialRecord;
            $row->forceFill(['kind' => 'suitability-method-review', 'title' => $decision.' '.$methodId, 'data' => (object) ['method_id' => $methodId, 'method_hash' => $m->definitionHash, 'decision' => $decision, 'reason' => $reason, 'reviewer_id' => $actor->id, 'reviewed_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'original_definition' => $m->definition]])->save();
            $this->audit($actor, 'decision-method-reviewed', 'UseCaseMethod', $m->id, $row->id);

            return $row;
        }, 3);
    }

    private function checkMethod(UseCaseMethod $method): array
    {
        if ($this->engine->fingerprint($method->definition) !== $method->definitionHash) {
            $this->fail('Method definition changed outside version history');
        }

        return $this->contracts->parse('method', $method->definition);
    }

    public function preview(string $methodId, string $productId, mixed $subject, ?string $asOf = null): array
    {
        $this->actor();
        $stored = UseCaseMethod::with('useCase')->findOrFail($methodId);
        $method = $this->checkMethod($stored);
        $model = $this->contracts->parse('useCase', $stored->useCase->decisionModel);
        $product = $this->decisionProduct($productId);
        $parsed = $this->contracts->parse('subject', $subject);
        if ($model['status'] === 'DEPRECATED') {
            $this->fail('Deprecated use case cannot produce current evaluations');
        }
        if ($product['is_demo'] || $product['source'] === 'AMAZON_MOCK') {
            $this->fail('Demo/mock products are excluded from this workbench');
        }
        $approval = $this->approval($stored->id, $stored->definitionHash);
        $context = ['as_of' => $asOf ?? now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'method_approved' => $approval['approved'], 'approval_evidence_id' => $approval['evidence_id'], 'use_case_risk' => $model['classification']];
        $input = ['method' => $method, 'product' => $product, 'subject' => (object) $parsed, 'context' => $context];
        $result = $this->engine->evaluate($method, $product, $parsed, $context);
        if ($result['result_hash'] !== $this->engine->evaluate($method, $product, $parsed, $context)['result_hash']) {
            $this->fail('Reproducibility gate failed');
        }

        return ['method_record_id' => $stored->id, 'definition_hash' => $stored->definitionHash, 'input' => $input, 'input_hash' => $this->engine->fingerprint($input), 'result' => $result];
    }

    public function save(string $methodId, string $productId, mixed $subject): UseCaseEvaluation
    {
        $actor = $this->actor();

        return DB::transaction(function () use ($actor, $methodId, $productId, $subject) {
            UseCaseMethod::whereKey($methodId)->lockForUpdate()->firstOrFail();
            Product::whereKey($productId)->lockForUpdate()->firstOrFail();
            $preview = $this->preview($methodId, $productId, $subject);
            $r = $preview['result'];
            $row = new UseCaseEvaluation;
            $values = ['productId' => $productId, 'useCaseId' => $r['use_case_id'], 'methodId' => $methodId, 'methodVersion' => $r['method_version'], 'eligibilityStatus' => $r['eligibility_status'], 'score' => $r['score'], 'scoreMax' => $r['score_max'], 'scorePercentage' => $r['score_percentage'], 'scoreStatus' => $r['score_status'], 'confidence' => $r['confidence'], 'manualReviewRequired' => $r['manual_review_required'], 'inputSnapshot' => (object) $preview['input'], 'inputHash' => $preview['input_hash'], 'resultHash' => $r['result_hash'], 'actorId' => $actor->id, 'calculatedAt' => $r['calculated_at']];
            foreach (['reasons' => 'reasons', 'evidence' => 'evidence', 'missingFields' => 'missing_fields', 'disqualifiers' => 'disqualifiers', 'fieldProvenance' => 'field_provenance', 'qualityGates' => 'quality_gates', 'limitations' => 'situations_where_not_best'] as $key => $source) {
                $values[$key] = $r[$source];
            }
            $row->forceFill($values)->save();
            $this->audit($actor, 'decision-evaluation-recorded', 'UseCaseEvaluation', $row->id, $preview['input_hash']);

            return $row;
        }, 3);
    }

    public function replay(string $id): array
    {
        $this->actor();
        $row = UseCaseEvaluation::with('method')->findOrFail($id);
        $input = $row->inputSnapshot;
        if ($this->engine->fingerprint($input) !== $row->inputHash || $this->engine->fingerprint($input->method) !== $row->method->definitionHash) {
            $this->fail('Historical input/method integrity mismatch');
        }
        $product = json_decode(json_encode($input->product), true, 512, JSON_THROW_ON_ERROR);
        $context = (array) $input->context;
        $result = $this->engine->evaluate($input->method, $product, $input->subject, $context);

        return ['status' => $result['result_hash'] === $row->resultHash ? 'REPRODUCIBLE' : 'MISMATCH', 'result' => $result, 'historical_only' => true, 'current_recommendation' => false];
    }

    private function audit(AdminUser $actor, string $action, string $entity, string $id, string $detail): void
    {
        $audit = new AuditLog;
        $audit->forceFill(['adminId' => $actor->id, 'action' => $action, 'entity' => $entity, 'entityId' => $id, 'detail' => $detail])->save();
    }

    public function normalizedComparison(string $a, string $b, ?string $asOf = null): array
    {
        $this->actor();
        if ($a === $b) {
            $this->fail('Two different exact products required');
        }
        $x = $this->decisionProduct($a);
        $y = $this->decisionProduct($b);
        if ($x['is_demo'] || $y['is_demo'] || $x['source'] === 'AMAZON_MOCK' || $y['source'] === 'AMAZON_MOCK') {
            $this->fail('No demo/mock comparison inputs');
        }
        $asOf ??= now()->utc()->format('Y-m-d\TH:i:s.v\Z');

        return ['product_ids' => [$a, $b], 'as_of' => $asOf, 'columns' => $this->engine->comparisonInputs($x, $y, $asOf), 'publication_ready' => false, 'ranking' => []];
    }
}
