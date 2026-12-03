<?php

namespace App\Domain\Frontend;

use App\Domain\Editorial\CompletionPolicy;
use App\Domain\Evidence\TruthPolicy;

class DiscoveryPolicy
{
    public function discoverySettings(mixed $research): array
    {
        $text = fn ($key) => is_string(data_get($research, $key)) ? data_get($research, $key) : '';
        $raw = trim($text('displayOrder'));
        $order = is_numeric($raw) ? (float) $raw : 0;
        if (preg_match('/^0x[0-9a-f]+$/iD', $raw)) {
            $order = hexdec(substr($raw, 2));
        } elseif (preg_match('/^0[bB][01]+$/D', $raw)) {
            $order = bindec(substr($raw, 2));
        } elseif (preg_match('/^0[oO][0-7]+$/D', $raw)) {
            $order = octdec(substr($raw, 2));
        }

        return ['primaryReviewId' => $text('primaryPublicReview'), 'dogs' => $text('featuredOnDogs') === 'true', 'cats' => $text('featuredOnCats') === 'true', 'homepage' => $text('featuredOnHomepage') === 'true', 'category' => $text('featuredCategory'), 'order' => is_finite((float) $order) ? $order : 0, 'award' => $text('discoveryAward'), 'specialty' => $text('shortSpecialty'), 'verdict' => $text('shortVerdict')];
    }

    public function primaryPublicArticle(mixed $research, array $articles): mixed
    {
        $config = $this->discoverySettings($research);
        $eligible = array_values(array_filter($articles, fn ($c) => data_get($c, 'status') === 'PUBLISHED' && (in_array(data_get($c, 'type'), ['REVIEW', 'COMPARISON'], true) || data_get($c, 'type') === 'BUYING_GUIDE' && data_get($research, 'fullContent.scope') === 'PRODUCT_FAMILY_GUIDE' && app(CompletionPolicy::class)->scopedSourceComplete($research) && data_get($c, 'id') === $config['primaryReviewId']) && app(CompletionPolicy::class)->meaningfulArticle($c)));
        if ($config['primaryReviewId'] !== '') {
            return collect($eligible)->first(fn ($c) => data_get($c, 'id') === $config['primaryReviewId'] && in_array(data_get($c, 'type'), ['REVIEW', 'BUYING_GUIDE'], true));
        }
        usort($eligible, fn ($a, $b) => strcmp(data_get($a, 'id'), data_get($b, 'id')));

        return collect($eligible)->first(fn ($c) => data_get($c, 'type') === 'REVIEW') ?? ($eligible[0] ?? null);
    }

    public function verifiedDiscoveryProduct(mixed $product, ?int $now = null): bool
    {
        $now ??= (int) now()->valueOf();
        $r = data_get($product, 'research');
        $date = is_string(data_get($r, 'lastVerified')) ? app(TruthPolicy::class)->timestamp(data_get($r, 'lastVerified')) : null;
        $raw = data_get($r, 'sourceUrls');
        $sources = is_array($raw) ? $raw : (is_string($raw) ? preg_split('/\s+/', $raw) : []);
        $hasSource = collect($sources)->contains(function ($source) {
            $parts = is_string($source) ? parse_url($source) : false;

            return $parts && isset($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true);
        });
        $workflow = data_get($r, 'imageWorkflow');
        $rights = ! $workflow || app(CompletionPolicy::class)->imagePermissionAllowsUse(data_get($workflow, 'rights_status', ''), data_get($workflow, 'permissionEvidence'));
        $imageless = data_get($r, 'imagePresentation') === 'NO_IMAGE_CARD';
        $photo = $rights && is_string(data_get($r, 'imageSource')) && trim(data_get($r, 'imageSource')) !== '' && (bool) data_get($product, 'mainImage') && ! app(MediaPolicy::class)->isBundledArtwork(data_get($product, 'mainImage'));

        return ($imageless || $photo) && data_get($product, 'status') === 'PUBLISHED' && ! data_get($product, 'isDemo') && data_get($product, 'source') !== 'AMAZON_MOCK' && (data_get($r, 'verificationStatus') === 'VERIFIED' || app(CompletionPolicy::class)->scopedSourceComplete($r)) && $date !== null && $date <= $now && $hasSource;
    }
}
