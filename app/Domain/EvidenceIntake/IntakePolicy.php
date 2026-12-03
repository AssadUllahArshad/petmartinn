<?php

namespace App\Domain\EvidenceIntake;

use App\Domain\ActionControl\ActionPolicy;
use App\Domain\Editorial\SourceContract;
use App\Domain\Evidence\TruthPolicy;

class IntakePolicy
{
    public const TYPES = ['PRODUCTION_EXPORT', 'EDITOR_DECISION', 'OWNER_APPROVAL', 'POLICY_CONFIRMATION', 'IMAGE_PERMISSION', 'AFFILIATE_DESTINATION', 'MANUFACTURER_DOCUMENTATION', 'EXTERNAL_SERP_EVIDENCE', 'SOURCE_CLARIFICATION', 'OTHER_DOCUMENTED_EVIDENCE'];

    public const STATUSES = ['RECEIVED', 'SCOPE_VALID', 'SCOPE_MISMATCH', 'INSUFFICIENT', 'CONFLICTING', 'APPROVED_FOR_USE', 'REJECTED'];

    public function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    public function schemas(): array
    {
        static $schemas;

        return $schemas ??= json_decode(file_get_contents(database_path('schema/evidence-intake-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    public function receiveEvidence(mixed $input, string $receivedAt): array
    {
        $value = json_decode($this->json($input), false, 512, JSON_THROW_ON_ERROR);
        if ($value instanceof \stdClass) {
            foreach (['submitted_by', 'evidence_source', 'evidence_location', 'approval_text', 'notes'] as $key) {
                if (is_string($value->{$key} ?? null)) {
                    $value->{$key} = trim($value->{$key});
                }
            }
            foreach ($value->supporting_files ?? [] as $file) {
                if (is_string($file->reference ?? null)) {
                    $file->reference = trim($file->reference);
                }
            }
            if (isset($value->scope->gate_ids) && is_array($value->scope->gate_ids)) {
                $value->scope->gate_ids = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $value->scope->gate_ids);
            }
        }
        app(SourceContract::class)->parse($value, $this->schemas()['submission']);
        $received = app(TruthPolicy::class)->timestamp($receivedAt);
        $submitted = app(TruthPolicy::class)->timestamp($value->submitted_at);
        if ($received === null || $submitted > $received) {
            throw new \InvalidArgumentException('Invalid evidence time');
        }

        return [...(array) $value, 'received_at' => $receivedAt, 'verification_status' => 'RECEIVED', 'reviewed_by' => null, 'reviewed_at' => null, 'submitter_role_verified' => false];
    }

    private function acceptedTypes(array $action): array
    {
        $id = $action['action_id'];
        if (str_starts_with($id, 'destination-')) {
            return ['AFFILIATE_DESTINATION'];
        }
        if (str_starts_with($id, 'owner-disclosure-')) {
            return ['OWNER_APPROVAL'];
        }
        if (str_starts_with($id, 'rights-')) {
            return ['IMAGE_PERMISSION'];
        }

        return ['OWNER' => ['OWNER_APPROVAL', 'AFFILIATE_DESTINATION'], 'EDITOR' => ['EDITOR_DECISION'], 'POLICY' => ['POLICY_CONFIRMATION'], 'IMAGE_RIGHTS' => ['IMAGE_PERMISSION'], 'PRODUCTION_LIBRARY' => ['PRODUCTION_EXPORT'], 'RESEARCH' => ['MANUFACTURER_DOCUMENTATION', 'EXTERNAL_SERP_EVIDENCE', 'SOURCE_CLARIFICATION', 'OTHER_DOCUMENTED_EVIDENCE'], 'EXTERNAL_EVIDENCE' => ['MANUFACTURER_DOCUMENTATION', 'SOURCE_CLARIFICATION', 'OTHER_DOCUMENTED_EVIDENCE']][$action['primary_resolver']] ?? [];
    }

    public function validateDetails(array $submission, array $hosts): bool
    {
        $d = (array) $submission['details'];
        $all = fn ($keys) => collect($keys)->every(fn ($key) => $this->filled($d[$key] ?? null));
        $booleans = fn ($keys) => collect($keys)->every(fn ($key) => is_bool($d[$key] ?? null));
        $arrays = fn ($keys) => collect($keys)->every(fn ($key) => is_array($d[$key] ?? null));

        return match ($submission['evidence_type']) {
            'EDITOR_DECISION' => $booleans(['quick_answer', 'tradeoffs', 'who_for', 'who_avoid', 'faq', 'duplicate_role']) && $arrays(['claims_modified', 'claims_rejected', 'additional_research']) && ! empty($submission['decision']) && $this->filled($d['reviewed_version'] ?? null) && $this->filled($submission['approval_text']),
            'OWNER_APPROVAL' => $this->filled($d['subject'] ?? null) && $this->filled($submission['approval_text']) && ($d['explicit_decision'] ?? null) === true && ($d['approved_scope'] ?? null) instanceof \stdClass,
            'POLICY_CONFIRMATION' => $all(['subject', 'source', 'checked_at', 'program', 'market', 'restriction', 'implementation', 'authorization_basis']) && is_array($d['affected_pages'] ?? null) && count($d['affected_pages']) > 0 && app(TruthPolicy::class)->timestamp($d['checked_at']) !== null && app(TruthPolicy::class)->timestamp($d['checked_at']) <= app(TruthPolicy::class)->timestamp($submission['submitted_at']) && $this->filled($submission['approval_text']),
            'IMAGE_PERMISSION' => $all(['asset', 'source', 'rights_holder', 'permission_basis', 'usage_scope', 'territory', 'duration', 'evidence_document']) && $booleans(['modification_allowed', 'attribution_required']) && in_array($d['rights_state'] ?? null, ['RIGHTS_CONFIRMED', 'LIMITED_PERMISSION', 'DO_NOT_USE', 'INSUFFICIENT_EVIDENCE'], true),
            'AFFILIATE_DESTINATION' => $this->destination($submission, $hosts),
            'PRODUCTION_EXPORT' => $all(['environment', 'exported_at', 'authorization_reference']) && app(TruthPolicy::class)->timestamp($d['exported_at']) !== null && app(TruthPolicy::class)->timestamp($d['exported_at']) <= app(TruthPolicy::class)->timestamp($submission['submitted_at']) && ($d['read_only'] ?? null) === true && is_array($d['inventory'] ?? null) && count($d['inventory']) > 0,
            default => $all(['applicable_model_or_query', 'source_scope', 'limitations'])
        };
    }

    private function destination(array $submission, array $hosts): bool
    {
        $d = (array) $submission['details'];
        $raw = $d['exact_url'] ?? null;
        if (! is_string($raw) || $raw !== trim($raw) || preg_match('/[\x00-\x20\x7f\\\\]/', $raw)) {
            return false;
        }
        $url = parse_url($raw);
        $host = strtolower($url['host'] ?? '');

        return $url && strtolower($url['scheme'] ?? '') === 'https' && ! isset($url['user'],$url['pass']) && ! isset($url['user']) && ! isset($url['pass']) && (! isset($url['port']) || $url['port'] === 443) && in_array($host, $hosts, true) && ($d['destination_host'] ?? null) === $host && $this->filled($d['product_id'] ?? null) && in_array($d['product_id'], $submission['related_product_ids'], true) && in_array($d['product_id'], data_get($submission, 'scope.product_ids', []), true) && $this->filled($d['merchant'] ?? null) && is_bool($d['active'] ?? null) && $this->filled($d['go_product_id'] ?? null) && $d['go_product_id'] === $d['product_id'];
    }

    public function assessEvidence(array $intake, array $action, array $review): array
    {
        if ($intake['verification_status'] !== 'RECEIVED') {
            throw new \InvalidArgumentException('Intake receipt cannot be overwritten');
        }
        $at = app(TruthPolicy::class)->timestamp($review['at']);
        $received = app(TruthPolicy::class)->timestamp($intake['received_at']);
        if (! $this->filled($review['reviewer']['id']) || ! $this->filled($review['reason']) || $at === null || $at < $received || $at > (int) now()->valueOf()) {
            throw new \InvalidArgumentException('Invalid reviewer/time/reason');
        }
        $type = $intake['evidence_type'];
        $d = (array) $intake['details'];
        $scope = (array) $intake['scope'];
        $owner = in_array($type, ['OWNER_APPROVAL', 'AFFILIATE_DESTINATION', 'POLICY_CONFIRMATION', 'IMAGE_PERMISSION', 'PRODUCTION_EXPORT'], true);
        if ($owner && $review['reviewer']['role'] !== 'OWNER' || $type === 'EDITOR_DECISION' && $review['reviewer']['role'] !== 'EDITOR') {
            throw new \InvalidArgumentException('Authenticated reviewer role mismatch');
        }
        $authorRole = $type === 'EDITOR_DECISION' ? 'EDITOR' : (in_array($type, ['OWNER_APPROVAL', 'AFFILIATE_DESTINATION'], true) ? 'OWNER' : null);
        $matches = ! $authorRole || $intake['submitter_role'] === $authorRole || $intake['submitter_role'] === 'AUTHORIZED_REPRESENTATIVE' && $this->filled($d['authorization_document'] ?? null) && collect($intake['supporting_files'])->contains(fn ($f) => data_get($f, 'reference') === ($d['authorization_document'] ?? null));
        $same = fn ($a, $b) => count($a) === count(array_unique($a, SORT_STRING)) && count($a) === count($b) && ! array_diff($a, $b);
        $status = 'SCOPE_VALID';
        if ($action['action_id'] !== $intake['action_id'] || $scope['action_id'] !== $action['action_id'] || ! $same($intake['candidate_ids'], $scope['candidate_ids']) || array_diff($intake['candidate_ids'], $action['candidate_ids']) || ! $same($intake['related_product_ids'], $scope['product_ids']) || ! $same($intake['related_page_ids'], $scope['page_ids']) || array_diff($scope['gate_ids'], $action['blocking_gate']) || $review['current_artifact_sha256'] !== $scope['artifact_sha256'] || ! in_array($type, $this->acceptedTypes($action), true) || $type === 'AFFILIATE_DESTINATION' && (array_diff($scope['gate_ids'], ['AFFILIATE_GATE']) || ($d['product_id'] ?? null) !== substr($action['action_id'], strlen('destination-'))) || $type === 'IMAGE_PERMISSION' && ! in_array(substr($action['action_id'], strlen('rights-')), $intake['related_product_ids'], true) || $type === 'OWNER_APPROVAL' && ($d['subject'] ?? null) !== $action['action_id'] || $type === 'POLICY_CONFIRMATION' && ($d['subject'] ?? null) !== substr($action['action_id'], strlen('policy-'))) {
            $status = 'SCOPE_MISMATCH';
        } elseif (! $review['submitter_identity_verified'] || ! $matches || ! $this->validateDetails($intake, $review['approved_merchant_hosts'])) {
            $status = 'INSUFFICIENT';
        } elseif (count($review['conflicts'])) {
            $status = 'CONFLICTING';
        } elseif ($review['outcome'] === 'REJECTED' || $intake['decision'] === 'REJECTED') {
            $status = 'REJECTED';
        } elseif ($review['outcome'] === 'APPROVED_FOR_USE') {
            $status = 'APPROVED_FOR_USE';
        }
        $verified = array_replace($intake, ['verification_status' => $status, 'reviewed_by' => $review['reviewer']['id'], 'reviewed_at' => $review['at'], 'submitter_role_verified' => $review['submitter_identity_verified'] && $matches]);

        return ['record' => $verified, 'audit' => ['previous_state' => $intake['verification_status'], 'new_state' => $status, 'action_id' => $action['action_id'], 'evidence_id' => $intake['intake_id'], 'actor' => $review['reviewer']['id'], 'timestamp' => $review['at'], 'scope' => $intake['scope'], 'reason' => $review['reason']], 'conflicts' => $review['conflicts'], 'dependent_gates' => $status === 'APPROVED_FOR_USE' ? array_values(array_unique($scope['gate_ids'])) : [], 'action_resolved' => false, 'publication_authorized' => false];
    }

    public function actionEffect(array $result, array $action, array $requirements): array
    {
        $r = $result['record'];
        $d = (array) $r['details'];
        $positive = $r['decision'] === null || in_array($r['decision'], ['APPROVED', 'APPROVED_WITH_CHANGES'], true);
        $editor = $r['evidence_type'] !== 'EDITOR_DECISION' || ($r['decision'] !== 'APPROVED_WITH_CHANGES' || ($d['changes_applied'] ?? null) === true) && collect(['quick_answer', 'tradeoffs', 'who_for', 'who_avoid', 'faq', 'duplicate_role'])->every(fn ($k) => ($d[$k] ?? null) === true) && ! count($d['additional_research'] ?? []);
        $limited = $r['evidence_type'] === 'IMAGE_PERMISSION' && ($d['rights_state'] ?? null) !== 'RIGHTS_CONFIRMED';
        $complete = ! array_diff($action['blocking_gate'], data_get($r, 'scope.gate_ids')) && $r['verification_status'] === 'APPROVED_FOR_USE' && $positive && $editor && ! $limited && $requirements['complete'] && $requirements['dependenciesResolved'] && $requirements['allCandidatesCovered'];

        return ['action_id' => $action['action_id'], 'previous_state' => $action['status'], 'new_state' => $complete ? 'RESOLVED' : $action['status'], 'dependent_gates' => $result['dependent_gates'], 'publication_authorized' => false];
    }

    public function detectConflicts(array $existing, array $incoming): array
    {
        $conflicts = [];
        foreach ($incoming as $n) {
            $prior = collect($existing)->first(fn ($p) => $p['product_id'] === $n['product_id'] && $p['field'] === $n['field']);
            if ($prior && $prior['value'] !== null && $n['value'] !== null && $this->json($prior['value']) !== $this->json($n['value'])) {
                $conflicts[] = ['field' => $n['product_id'].':'.$n['field'], 'existing' => $prior['value'], 'incoming' => $n['value'], 'source_ids' => array_values(array_unique([...$prior['source_ids'], ...$n['source_ids']]))];
            }
        }

        return $conflicts;
    }

    public function intakeReentry(array $g): array
    {
        $foundation = $g['criticalResearchComplete'] && $g['sourceSufficient'] && $g['truthClean'] && $g['intentDefined'];
        $ready = $foundation && $g['rolePlanClear'] && $g['packetComplete'];
        $editorial = $ready && (! $g['productionRequired'] || $g['productionComplete']) && $g['editorApproved'] && $g['duplicationResolved'] && $g['ownerLaunchComplete'] && $g['policyLaunchComplete'] && (! $g['imagesRequired'] || $g['imagesCleared']) && $g['technicalPass'];
        $money = $g['destinationPresent'] && $g['merchantRelationshipConfirmed'] && $g['commercialDisclosureApproved'] && $g['policyMonetizationComplete'];
        $state = match (true) {
            $g['longTerm'] => 'LONG_TERM_HOLD',! $foundation => 'BLOCKED_CRITICAL',! $g['rolePlanClear'] || ! $g['packetComplete'] => 'RESEARCH_COMPLETE_EDITOR_REQUIRED',! $g['editorApproved'] => 'READY_FOR_EDITOR',$g['productionRequired'] && ! $g['productionComplete'] => 'PRODUCTION_CONFIRMATION_REQUIRED',! $g['ownerLaunchComplete'] => 'OWNER_ACTION_REQUIRED',! $g['policyLaunchComplete'] => 'POLICY_ACTION_REQUIRED',! $g['duplicationResolved'] || $g['imagesRequired'] && ! $g['imagesCleared'] || ! $g['technicalPass'] => 'BLOCKED_CRITICAL',$editorial && ! $money => 'EDITORIAL_READY_MONETIZATION_BLOCKED',$editorial => 'READY_FOR_FINAL_QA',default => 'RESEARCH_COMPLETE_EDITOR_REQUIRED'
        };

        return ['state' => $state, 'INDEX_READY' => ! $g['longTerm'] && $editorial, 'MONETIZATION_READY' => ! $g['longTerm'] && $editorial && $money, 'PUBLIC' => false, 'INDEX' => false, 'SITEMAP' => false, 'publication_authorized' => false];
    }

    public function reconciliationSnapshot(mixed $input, array $local, string $sourceHash): array
    {
        $data = app(SourceContract::class)->parse($input, $this->schemas()['export']);
        if (! preg_match('/^[a-f0-9]{64}$/D', $sourceHash)) {
            throw new \InvalidArgumentException('Export checksum required');
        }
        $records = array_map(fn ($r) => (array) $r, $data->records);
        if (count(array_unique(array_column($records, 'id'))) !== count($records)) {
            throw new \InvalidArgumentException('Duplicate original ID');
        }
        $matched = [];
        $rows = [];
        foreach ($local as $identity) {
            $matches = app(ActionPolicy::class)->proposeMatches($identity, $records);
            foreach ($matches as $match) {
                $matched[$match['production_id']] = true;
            }
            $conflicting = [];
            foreach ($matches as $match) {
                $production = collect($records)->firstWhere('id', $match['production_id']);
                if (! empty($production['status']) && ! empty($identity['status']) && $production['status'] !== $identity['status']) {
                    $conflicting[] = $match['production_id'];
                }
            }
            $rows[] = ['local_id' => $identity['id'], 'result' => count($matches) ? 'MANUAL_REVIEW' : 'LOCAL_ONLY', 'matches' => $matches, 'conflicting_statuses' => $conflicting];
        }
        $duplicates = [];
        foreach (['url', 'slug', 'productIdentity'] as $key) {
            $groups = [];
            foreach ($records as $record) {
                if (! empty($record[$key])) {
                    $groups[$record[$key]][] = $record['id'];
                }
            }foreach ($groups as $value => $ids) {
                if (count($ids) > 1) {
                    $duplicates[] = ['key' => $key, 'value' => $value, 'production_ids' => $ids, 'decision' => 'MANUAL_REVIEW'];
                }
            }
        }
        $counts = [];
        foreach ((array) $data->inventories as $name => $items) {
            $counts[$name] = count($items);
        }

        return ['kind' => 'PRODUCTION_RECONCILIATION_SNAPSHOT', 'environment' => $data->environment, 'source_sha256' => $sourceHash, 'exported_at' => $data->exported_at, 'inventory_counts' => (object) $counts, 'completeness' => $data->completeness, 'rows' => $rows, 'production_only' => array_values(array_map(fn ($r) => ['production_id' => $r['id'], 'result' => 'PRODUCTION_ONLY'], array_filter($records, fn ($r) => ! isset($matched[$r['id']])))), 'allowed_review_decisions' => ['MATCH_EXISTING', 'REWORK_EXISTING', 'MERGE_CANDIDATE', 'KEEP_SEPARATE', 'PRODUCTION_ONLY', 'LOCAL_ONLY', 'REDIRECT_CANDIDATE', 'MANUAL_REVIEW'], 'duplicate_keys' => $duplicates, 'coverage_note' => 'Only records in supplied export; partial inventories do not prove absence from full production', 'proposed_changes_only' => true, 'operational_mutations' => false, 'reconciliation_completed' => false];
    }
}
