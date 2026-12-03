<?php

namespace App\Domain\PrivateTemplates;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Evidence\TruthPolicy;
use Illuminate\Validation\ValidationException;

class SafetyPolicy
{
    public function escape(mixed $value): string
    {
        return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&quot;', '&#39;'], $value === null ? '' : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value));
    }

    public function blockedText(string $text, array $brief): bool
    {
        return collect($brief['claims_blocked'])->contains(fn ($claim) => str_contains(mb_strtolower($text), mb_strtolower($claim['claim'])));
    }

    public function safeText(string $text, array $brief): string
    {
        if ($this->blockedText($text, $brief)) {
            throw new \InvalidArgumentException('Blocked claim in visible rendering channel');
        }

        return $this->escape($text);
    }

    public function sourceHref(string $url): ?string
    {
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true) && ! empty($parts['host']) && empty($parts['user']) && empty($parts['pass']) ? $url : null;
    }

    public function resolveCta(array $record, string $expectedProduct, ?string $disclosure): ?array
    {
        if ($record['product_id'] !== $expectedProduct || $record['is_demo'] || $record['cms_status'] !== 'PUBLISHED' || $record['affiliate_status'] !== 'ACTIVE' || ! $record['destination'] || ! $disclosure) {
            return null;
        }
        try {
            $exact = app(AffiliatePolicy::class)->destination($record['destination'], 'https://petsmartinn.com/private-fixture');

            return ['href' => '/go/'.rawurlencode($expectedProduct), 'destination' => $exact, 'rel' => 'sponsored noopener noreferrer', 'text' => $record['cta_text']];
        } catch (\InvalidArgumentException|ValidationException) {
            return null;
        }
    }

    public function resolveImage(array $r, string $expectedProduct, ?string $variant, string $asOf): ?array
    {
        $time = app(TruthPolicy::class)->timestamp($r['verified_at']);
        $at = app(TruthPolicy::class)->timestamp($asOf);

        return $r['product_id'] === $expectedProduct && $variant !== null && $r['exact_variant'] === $variant && $r['verification_status'] === 'VERIFIED' && in_array($r['rights_status'], ['OWNER_SUPPLIED', 'OFFICIAL_ALLOWED', 'LICENSED'], true) && count($r['source_ids']) > 0 && $time !== null && $at !== null && $time <= $at && $r['alt'] !== null && $r['source'] !== null && $this->sourceHref($r['source']) !== null ? $r : null;
    }

    public function cellState(string $status, mixed $value, ?array $notApplicableEvidence = null): string
    {
        if (($notApplicableEvidence['state'] ?? null) === 'NOT_APPLICABLE' && ($notApplicableEvidence['source_id'] ?? '') !== '' && app(TruthPolicy::class)->timestamp($notApplicableEvidence['verified_at'] ?? null) !== null && $value === null) {
            return 'NOT_APPLICABLE';
        }

        return $status === 'NOT VERIFIED' || $value === null ? 'NOT_VERIFIED' : ($value === false ? 'VERIFIED_FALSE' : 'VERIFIED_VALUE');
    }

    public function internalLink(?array $target): ?string
    {
        return $target && in_array($target['state'], ['PRIVATE', 'LIVE'], true) && preg_match('/^\.\/[a-zA-Z0-9-]+\.html$/D', $target['private_file'] ?? '') ? $target['private_file'] : null;
    }
}
