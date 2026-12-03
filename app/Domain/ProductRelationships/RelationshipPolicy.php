<?php

namespace App\Domain\ProductRelationships;

use App\Domain\Editorial\SourceContract;
use Illuminate\Validation\ValidationException;

class RelationshipPolicy
{
    public function reference(): array
    {
        static $reference;

        return $reference ??= json_decode(file_get_contents(database_path('schema/product-relationships-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function relationship(mixed $raw): array
    {
        $object = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $schema = $this->reference()['schemas']['relationship'];
        app(SourceContract::class)->parse($object, $schema);
        $r = (array) $object;
        if ($r['product_a'] === $r['product_b']) {
            $this->fail('Distinct exact entities required');
        }
        if ($r['status'] === 'VERIFIED' && (! $r['verified_at'] || ! $r['reviewed_at'] || ! $r['reviewed_by'] || $r['review_status'] !== 'APPROVED' || ! $r['review_reason'] || count($r['missing_evidence']) || $r['manual_review_required'])) {
            $this->fail('VERIFIED requires explicit reviewed evidence and no unresolved decisive evidence');
        }
        if ($r['status'] !== 'VERIFIED' && $r['verified_at'] !== null) {
            $this->fail('Do not claim verification for pending relationships');
        }
        if ($r['relationship_type'] === 'ALTERNATIVE' && (! $r['alternative_type'] || ! $r['why_alternative_matters'] || ! count($r['situations_where_alternative_wins']) || $r['direction'] !== 'A_TO_B')) {
            $this->fail('Alternative must declare its directional job and conditional preference');
        }
        if (in_array($r['relationship_type'], ['BUDGET_ALTERNATIVE', 'PREMIUM_ALTERNATIVE'], true) && ! in_array('CURRENT_PRICE_AND_CURRENCY', $r['evidence'], true)) {
            $this->fail('Price-tier relationship requires current verified price/currency evidence');
        }
        if (in_array($r['relationship_type'], ['UPGRADE', 'REPLACEMENT'], true) && ! in_array('MANUFACTURER_SUCCESSOR_RELATIONSHIP', $r['evidence'], true)) {
            $this->fail('Do not infer model succession from brand/features');
        }
        $result = [];
        foreach ($schema['properties'] as $key => $definition) {
            if (array_key_exists($key, $r)) {
                $result[$key] = $r[$key];
            }
        }

        return $result;
    }

    public function canDrivePublicModule(mixed $raw, string $currentEvidenceHash): bool
    {
        try {
            $r = $this->relationship($raw);
        } catch (ValidationException|\InvalidArgumentException|\JsonException) {
            return false;
        }

        return $r['status'] === 'VERIFIED' && $r['review_status'] === 'APPROVED' && $r['evidence_hash'] === $currentEvidenceHash && ! $r['manual_review_required'];
    }

    public function alternativesPageReadiness(array $relationships, string $sourceProduct, array $context): array
    {
        if (! is_int($context['minimum_substitutes']) || $context['minimum_substitutes'] < 2) {
            $this->fail('A plural alternatives page needs multiple qualified substitutes');
        }$valid = [];
        foreach ($relationships as $raw) {
            try {
                $valid[] = $this->relationship($raw);
            } catch (ValidationException|\InvalidArgumentException|\JsonException) {
            }
        }
        $qualified = array_values(array_filter($valid, fn ($r) => $r['product_a'] === $sourceProduct && $r['relationship_type'] === 'ALTERNATIVE' && $r['status'] === 'VERIFIED' && $r['review_status'] === 'APPROVED' && ! $r['manual_review_required'] && count($r['missing_evidence']) === 0));
        $count = count(array_unique(array_column($qualified, 'product_b')));
        $ready = $count >= $context['minimum_substitutes'] && $context['query_or_user_need'] === true && $context['independent_value'] === true && $context['source_gate'] === true;

        return ['source_product' => $sourceProduct, 'minimum_qualified_substitutes' => $context['minimum_substitutes'], 'qualified_alternative_count' => $count, 'ready' => $ready, 'status' => $ready ? 'CANDIDATE_ONLY' : 'MODULE_ONLY_HOLD_DATA', 'public_page_created' => false];
    }

    public function validateProductGraph(array $nodes, array $edges, array $realProductIds): array
    {
        $ref = $this->reference();
        $nodes = array_map(fn ($n) => (array) $n, $nodes);
        $edges = array_map(fn ($e) => (array) $e, $edges);
        foreach ($nodes as $node) {
            if (array_diff(array_keys($node), ['id', 'type']) || ! isset($node['id'],$node['type']) || ! is_string($node['id']) || ! in_array($node['type'], $ref['graphNodeTypes'], true)) {
                $this->fail('Invalid product graph node');
            }
        }
        foreach ($edges as $edge) {
            if (array_diff(array_keys($edge), ['from', 'to', 'type', 'status', 'relationship_id', 'public_usable']) || ! isset($edge['from'],$edge['to'],$edge['type'],$edge['status']) || ! is_string($edge['from']) || ! is_string($edge['to']) || ! in_array($edge['type'], $ref['graphEdgeTypes'], true) || ! in_array($edge['status'], $ref['relationshipStatuses'], true) || ! array_key_exists('relationship_id', $edge) || $edge['relationship_id'] !== null && ! is_string($edge['relationship_id']) || ($edge['public_usable'] ?? null) !== false) {
                $this->fail('Invalid product graph edge');
            }
        }
        $ids = array_column($nodes, 'id');
        if (count(array_unique($ids)) !== count($nodes)) {
            $this->fail('Duplicate graph node');
        }foreach ($nodes as $node) {
            if ($node['type'] === 'PRODUCT' && ! in_array($node['id'], $realProductIds, true)) {
                $this->fail('Unverified/demo Product graph node');
            }
        }
        $seen = [];
        foreach ($edges as $edge) {
            if (! in_array($edge['from'], $ids, true) || ! in_array($edge['to'], $ids, true) || $edge['from'] === $edge['to']) {
                $this->fail('Dangling/self graph edge');
            }$key = $edge['from'].'|'.$edge['to'].'|'.$edge['type'];
            if (isset($seen[$key])) {
                $this->fail('Duplicate graph edge');
            }$seen[$key] = true;
        }

        return ['nodes' => count($nodes), 'edges' => count($edges)];
    }

    private function fail(string $message): never
    {
        throw new \InvalidArgumentException($message);
    }
}
