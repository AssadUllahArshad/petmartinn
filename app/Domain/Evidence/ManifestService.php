<?php

namespace App\Domain\Evidence;

use App\Domain\Database\MySqlNamedLock;
use App\Domain\Seo\RedirectPolicy;
use App\Http\Controllers\PublicController;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\PageManifest;
use App\Models\Product;
use App\Models\UseCase;
use Illuminate\Validation\ValidationException;

class ManifestService
{
    public function __construct(private ManifestPolicy $policy, private FoundationMetadata $metadata, private MySqlNamedLock $locks) {}

    public function save(PageManifest $record, array $d, string $title, AdminUser $actor): PageManifest
    {
        return $this->locks->synchronized('evidence:manifest-intent', fn (): PageManifest => $this->saveLocked($record, $d, $title, $actor));
    }

    private function saveLocked(PageManifest $record, array $d, string $title, AdminUser $actor): PageManifest
    {
        $type = $d['pageType'] ?? '';
        $slug = $d['slug'] ?? '';
        if (! isset(ManifestPolicy::TYPES[$type]) || ! $this->policy->stable($slug)) {
            $this->fail('Use a supported page family and stable lowercase URL without volatile/year modifiers.');
        }
        $roots = ['PRODUCT_REVIEW' => '~^/reviews/~', 'BEST_USE_CASE' => '~^/best/~', 'BEST_FEATURE' => '~^/best/~', 'BEST_SIZE' => '~^/best/~', 'BEST_LIFE_STAGE' => '~^/best/~', 'PRODUCT_VS_PRODUCT' => '~^/compare/~', 'PRODUCT_TYPE_VS_PRODUCT_TYPE' => '~^/compare/~', 'ALTERNATIVES' => '~^/alternatives/~', 'GUIDE' => '~^/(guides|buying-guides|advice|blog)/~', 'CATEGORY_HUB' => '~^/(dogs|cats)(/|$)~', 'BRAND_CATEGORY' => '~^/brands/[^/]+/[^/]+$~'];
        if (! preg_match($roots[$type], $slug)) {
            $this->fail('Preferred path does not match the selected page family.');
        }
        if (array_key_exists($slug, RedirectPolicy::ALIASES) || EditorialRecord::where('kind', 'redirects')->where('data->from', $slug)->where('data->status', 'ACTIVE')->exists()) {
            $this->fail('Preferred URL is already a redirect source; resolve that retirement before using it.');
        }
        foreach (['entityId', 'comparisonEntityId'] as $key) {
            if (! empty($d[$key]) && ! Product::whereKey($d[$key])->exists()) {
                $this->fail('Referenced product does not exist.');
            }
        }if (! empty($d['useCaseId']) && ! UseCase::whereKey($d['useCaseId'])->exists()) {
            $this->fail('Referenced use case does not exist.');
        }
        if (! empty($d['contentId'])) {
            $article = Content::find($d['contentId']);
            if (! $article) {
                $this->fail('Article not found.');
            }if (! in_array($article->type, ManifestPolicy::TYPES[$type], true)) {
                $this->fail('Article type does not match page family.');
            }if ($article->type === 'PAGE' && in_array($article->slug, ['about', 'contact', 'privacy-policy', 'terms', 'affiliate-disclosure', 'editorial-policy', 'medical-review-policy', 'how-we-choose-products', 'how-we-review-products', 'fact-checking-policy', 'corrections-policy'], true)) {
                $this->fail('Trust-policy records retain their existing URLs and cannot be repurposed as product SEO candidates.');
            }
        }
        if (! empty($d['parentId'])) {
            $parent = PageManifest::find($d['parentId']);
            if (! $parent) {
                $this->fail('Parent manifest not found.');
            }$seen = $record->exists ? [$record->id] : [];
            while ($parent) {
                if (in_array($parent->id, $seen, true)) {
                    $this->fail('Parent relationship cycle.');
                }$seen[] = $parent->id;
                $parent = $parent->parentId ? PageManifest::find($parent->parentId) : null;
            }
        }
        $quality = $this->json($d['qualityGate'] ?? '{}');
        if (! $quality instanceof \stdClass) {
            $this->fail('Eligibility gates must be a structured JSON object.');
        }$references = trim($d['canonicalReferences'] ?? '') !== '' ? $this->json($d['canonicalReferences']) : ($quality->canonicalReferences ?? null);
        if ($references !== null) {
            $envelope = $this->metadata->blank();
            $envelope->references = $references;
            $this->metadata->parse($envelope);
            $this->metadata->references($envelope, $d['entityId'] ?? '', $actor);
            $quality->canonicalReferences = $references;
        }
        $keyword = preg_replace('/\s+/u', ' ', trim($d['primaryKeyword'] ?? ''));
        $intentKey = strtolower(trim($d['intentKey'] ?? ''));
        if (mb_strlen($keyword) < 2 || mb_strlen($intentKey) < 3) {
            $this->fail('Provide an explicit primary keyword and unique user-job intent key.');
        }
        if (! empty($d['comparedPageId'])) {
            if (! PageManifest::whereKey($d['comparedPageId'])->exists()) {
                $this->fail('Compared manifest not found.');
            }$pct = $this->number($d['serpOverlapPercent'] ?? '', 0, 100);
            $decision = $this->policy->intent($pct, ($d['sameUserOutcome'] ?? '') === 'true', ($d['sameProductSet'] ?? '') === 'true', ($d['sameAnswer'] ?? '') === 'true');
            if ($decision === 'MERGE') {
                $this->fail('Merge this intent with the compared candidate; do not split synonymous outcomes.');
            }if ($decision === 'MANUAL_REVIEW' && ($d['indexable'] ?? '') === 'true' && trim($d['intentReviewNotes'] ?? '') === '') {
                $this->fail('Document the manual SERP/intent review before requesting indexing.');
            }$quality->intentReview = (object) ['comparedPageId' => $d['comparedPageId'], 'overlapPercent' => $pct, 'sameUserOutcome' => $d['sameUserOutcome'] ?? 'unknown', 'sameProductSet' => $d['sameProductSet'] ?? 'unknown', 'sameAnswer' => $d['sameAnswer'] ?? 'unknown', 'notes' => $d['intentReviewNotes'] ?? ''];
        }
        if (PageManifest::whereRaw('lower("primaryKeyword") = ?', [strtolower($keyword)])->when($record->exists, fn ($q) => $q->where('id', '<>', $record->id))->exists()) {
            $this->fail('Review or merge the existing exact primary intent before adding another page.');
        }
        $facts = $this->json($d['uniqueFacts'] ?? '[]');
        if (! is_array($facts) || ! array_is_list($facts) || count($facts) > 50 || collect($facts)->contains(fn ($v) => ! is_string($v))) {
            $this->fail('Distinct verified facts must be a JSON array of at most 50 strings.');
        }
        $record->forceFill(['title' => $title, 'h1' => ($d['h1'] ?? '') ?: $title, 'pageType' => $type, 'slug' => $slug, 'canonicalUrl' => app(PublicController::class)->origin().$slug, 'intentKey' => $intentKey, 'primaryKeyword' => $keyword, 'secondaryKeywords' => array_values(array_filter(explode("\n", $d['secondaryKeywords'] ?? ''), fn ($v) => $v !== '')), 'intent' => $d['intent'] ?? '', 'entityId' => ($d['entityId'] ?? '') ?: null, 'comparisonEntityId' => ($d['comparisonEntityId'] ?? '') ?: null, 'useCaseId' => ($d['useCaseId'] ?? '') ?: null, 'contentId' => ($d['contentId'] ?? '') ?: null, 'parentId' => ($d['parentId'] ?? '') ?: null, 'parentCluster' => ($d['parentCluster'] ?? '') ?: null, 'summary' => $d['summary'] ?? '', 'uniqueFacts' => $facts, 'sourceIds' => preg_split('/\s+/u', trim($d['sourceIds'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), 'lastVerified' => $this->date($d['lastVerified'] ?? ''), 'status' => ($d['status'] ?? '') ?: 'RESEARCHED', 'qualityGate' => $quality, 'indexable' => false])->save();
        if (($d['indexable'] ?? '') === 'true') {
            if ($actor->role !== 'OWNER') {
                $this->fail('Only an owner can request indexing.');
            }$blockers = $this->policy->blockers($record);
            if ($blockers) {
                $this->fail(implode('; ', $blockers));
            }$record->forceFill(['indexable' => true])->save();
        }

        return $record;
    }

    private function json(string $text): mixed
    {
        try {
            return json_decode(trim($text) === '' ? 'null' : $text, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->fail('Enter valid structured JSON.');
        }
    }

    private function number(string $value, float $min, float $max): ?float
    {
        if (trim($value) === '') {
            return null;
        }if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < $min || (float) $value > $max) {
            $this->fail('Invalid numeric observation.');
        }

        return (float) $value;
    }

    private function date(string $value): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2}))?$/D', $value) || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            $this->fail('Use an explicit valid ISO evidence date/timestamp.');
        }try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            $this->fail('Use a valid evidence date.');
        }if ($date > now()) {
            $this->fail('Evidence dates cannot be in the future.');
        }

        return $date;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['manifest' => $message]);
    }
}
