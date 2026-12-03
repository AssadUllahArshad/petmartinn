<?php

namespace App\Domain\Editorial;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\EvidenceIntake\IntakePolicy;
use App\Domain\EvidenceIntake\IntakeService;

class CompletionPolicy
{
    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/editorial-policy-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function scopedSourceComplete(mixed $research): bool
    {
        return data_get($research, 'fullContent.sourceState') === 'SOURCE_COMPLETE_READY_FOR_EDITOR' && in_array(data_get($research, 'fullContent.identityState'), ['EXACT_VERIFIED', 'MODEL_FAMILY_VERIFIED'], true);
    }

    public function explicitlyDemoProduct(mixed $product): bool
    {
        return data_get($product, 'isDemo') === true || in_array(data_get($product, 'source'), ['AMAZON_MOCK', 'DEMO', 'TEST', 'MOCK'], true);
    }

    public function localDependencies(array $ids): array
    {
        return array_values(array_filter($ids, fn ($id) => $id !== 'production-library'));
    }

    public function localReadiness(array $gates): array
    {
        return [...app(IntakePolicy::class)->intakeReentry([...$gates, 'productionRequired' => false]), 'mode' => IntakeService::WORKFLOW['mode'], 'productionReconciliationStatus' => IntakeService::WORKFLOW['productionReconciliationStatus'], 'draftingAllowed' => true, 'affiliateStatus' => $gates['destinationPresent'] ? 'DESTINATION_PRESENT' : 'AFFILIATE LINK NEEDED', 'imageRenderingAllowed' => ! $gates['imagesRequired'] || $gates['imagesCleared'], 'publication_authorized' => false];
    }

    public function releaseEvidenceValid(string $state, ?array $approval): bool
    {
        $at = app(TruthPolicy::class)->timestamp($approval['approvedAt'] ?? null);

        return $state !== 'APPROVED_FOR_LOCAL_RELEASE' || ! empty($approval['actorId']) && ! empty($approval['evidenceId']) && $at !== null && $at <= now()->valueOf();
    }

    public function finalSiteState(array $gates): string
    {
        return ! $gates['technical'] || ! $gates['sections'] || ! $gates['research'] || ! $gates['duplicates'] || $gates['criticalConflicts'] > 0 ? 'NOT_READY_TO_DEPLOY' : ($gates['ownerInputs'] > 0 ? 'SITE_READY_EXCEPT_OWNER_INPUT' : 'SITE_READY_TO_DEPLOY');
    }

    public function imagePermissionAllowsUse(string $state, mixed $evidence): bool
    {
        return in_array($state, ['RIGHTS_VERIFIED', 'OWNER_PROVIDED', 'LICENSED', 'GENERIC_ALLOWED'], true) && is_array($evidence) && array_is_list($evidence) && count($evidence) > 0 && collect($evidence)->every(fn ($item) => is_string($item) && trim($item) !== '');
    }

    public function metadataEqual(mixed $a, mixed $b): bool
    {
        return app(TruthPolicy::class)->canonical($a) === app(TruthPolicy::class)->canonical($b);
    }

    public function metadataKeyEqual(mixed $before, mixed $after, string $key): bool
    {
        $a = (array) ($before ?? []);
        $b = (array) ($after ?? []);

        return array_key_exists($key, $a) === array_key_exists($key, $b) && $this->metadataEqual($a[$key] ?? null, $b[$key] ?? null);
    }

    public function protectedMetadataUnchanged(mixed $before, mixed $after, array $keys): void
    {
        foreach ($keys as $key) {
            if (! $this->metadataKeyEqual($before, $after, $key)) {
                throw new \InvalidArgumentException('Use the dedicated evidence workflow to change '.$key.'; generic editing cannot grant approval or rewrite source metadata.');
            }
        }
    }

    public function meaningfulArticle(mixed $content): bool
    {
        $parts = [];
        foreach (is_array(data_get($content, 'blocks')) ? data_get($content, 'blocks') : [] as $block) {
            if (in_array(data_get($block, 'type'), ['paragraph', 'list', 'h2', 'h3', 'quote', 'callout'], true)) {
                $parts[] = data_get($block, 'text', '');
                array_push($parts, ...(data_get($block, 'items', []) ?? []));
            }
        }
        foreach ((array) data_get($content, 'specialized', []) as $key => $value) {
            if (! in_array($key, ['researchBrief', 'testingEvidence', 'showComparisonTable'], true)) {
                if (is_string($value)) {
                    $parts[] = $value;
                } elseif (is_array($value)) {
                    array_push($parts, ...$value);
                }
            }
        }
        $text = implode(' ', array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $parts));

        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY)) >= 120 && (data_get($content, 'type') === 'PAGE' || (bool) data_get($content, 'authorId'));
    }

    public function walkingIdentityStatus(array $input): string
    {
        return ! $input['modelVerified'] ? 'RESEARCH_DRAFT' : (! $input['exactVariant'] ? 'VARIANT_UNRESOLVED' : ($input['sourceConflict'] ? 'SOURCE_PARTIAL' : 'VERIFIED_EXACT'));
    }

    public function qualifiedWalkingPair(array $a, array $b, int $sharedFields, int $meaningfulDifferences): bool
    {
        return $a['id'] !== $b['id'] && $a['type'] === $b['type'] && $a['identity'] === 'VERIFIED_EXACT' && $b['identity'] === 'VERIFIED_EXACT' && $a['job'] === $b['job'] && ! $a['conflict'] && ! $b['conflict'] && $sharedFields >= 3 && $meaningfulDifferences >= 1;
    }

    public function walkingPreviewHref(string $id): string
    {
        return '/admin/referral-preview/'.$id;
    }

    public function previewHref(string $path): string
    {
        return '/admin/site-preview'.($path === '/' ? '' : $path);
    }
}
