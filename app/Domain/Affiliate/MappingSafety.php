<?php

namespace App\Domain\Affiliate;

class MappingSafety
{
    public const CONFLICTS = ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'];

    public function evidence(string $productId): ?array
    {
        static $evidence;
        $evidence ??= collect(json_decode(file_get_contents(database_path('schema/affiliate-mapping-evidence.json')), true, 512, JSON_THROW_ON_ERROR))->keyBy('productId')->all();

        return $evidence[$productId] ?? null;
    }

    public function fingerprint(mixed $product): string
    {
        return hash('sha256', json_encode([data_get($product, 'id'), data_get($product, 'affiliateUrl'), data_get($product, 'title'), data_get($product, 'brandId'), data_get($product, 'sku'), data_get($product, 'research.model'), data_get($product, 'research.exactVariant')], JSON_THROW_ON_ERROR));
    }

    public function ownerAuthorizedAligned(mixed $product): bool
    {
        $control = data_get($product, 'research.affiliateControl');
        $authorization = data_get($control, 'ownerAuthorization');
        $alignment = data_get($control, 'identityAlignment');
        $id = data_get($product, 'id');
        $url = data_get($product, 'affiliateUrl');

        return (bool) $id && (bool) $url
            && data_get($authorization, 'batch') === 'owner-alignment-20261130'
            && data_get($authorization, 'productId') === $id && data_get($authorization, 'url') === $url
            && (bool) data_get($authorization, 'by') && (bool) data_get($authorization, 'at')
            && data_get($alignment, 'status') === 'OWNER_AUTHORIZED_ALIGNED'
            && data_get($alignment, 'productId') === $id && data_get($alignment, 'url') === $url
            && data_get($alignment, 'fingerprint') === $this->fingerprint($product);
    }

    public function ownerVerified(mixed $product): bool
    {
        $id = data_get($product, 'id');
        $url = data_get($product, 'affiliateUrl');
        $control = data_get($product, 'research.affiliateControl');
        $verification = data_get($control, 'verification');
        if (! $id || ! $url || data_get($verification, 'state') !== 'OWNER_VERIFIED'
            || data_get($verification, 'productId') !== $id || data_get($verification, 'url') !== $url
            || data_get($verification, 'exactMatchChecked') !== true
            || data_get($control, 'match.confirmed') !== true
            || data_get($control, 'match.productId') !== $id || data_get($control, 'match.url') !== $url) {
            return false;
        }
        foreach (['verifiedBy', 'checkedAt', 'destinationTitle', 'checkedVariant', 'evidenceUrl', 'note'] as $field) {
            if (! is_string(data_get($verification, $field)) || trim(data_get($verification, $field)) === '') {
                return false;
            }
        }

        return true;
    }

    public function conflict(mixed $product): ?string
    {
        $verification = data_get($product, 'research.affiliateControl.verification');
        $primaryUrl = data_get($product, 'primaryAffiliateUrl', data_get($product, 'affiliateUrl'));
        $state = data_get($verification, 'state');
        if (in_array($state, self::CONFLICTS, true)
            && in_array(data_get($verification, 'url', $primaryUrl), [$primaryUrl, data_get($product, 'affiliateUrl')], true)) {
            return $state;
        }
        if ($this->ownerAuthorizedAligned($product)) {
            return null;
        }
        if (! $this->ownerVerified($product)) {
            $history = data_get($product, 'research.affiliateControl.verificationHistory', []);
            foreach (array_reverse(is_array($history) ? $history : []) as $decision) {
                if (in_array(data_get($decision, 'state'), self::CONFLICTS, true)) {
                    return data_get($decision, 'state');
                }
            }
        }
        $seed = $this->evidence((string) data_get($product, 'id', ''));
        $historicalConflict = ['INCORRECT' => 'WRONG_PRODUCT', 'VARIANT_MISMATCH' => 'WRONG_VARIANT', 'SUSPECTED_MISMATCH' => 'SUSPECTED_CONFLICT'][$seed['auditClassification'] ?? ''] ?? null;

        // A new URL or a pending decision does not resolve a recorded conflict.
        return $historicalConflict && ! $this->ownerVerified($product) ? $historicalConflict : null;
    }
}
