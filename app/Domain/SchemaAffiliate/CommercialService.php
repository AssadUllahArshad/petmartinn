<?php

namespace App\Domain\SchemaAffiliate;

use App\Domain\Evidence\FoundationMetadata;
use App\Domain\Evidence\TruthPolicy;
use App\Models\AuditLog;
use App\Models\EditorialRecord;
use App\Models\SiteSetting;
use Illuminate\Validation\ValidationException;

class CommercialService
{
    public function disclosurePolicy(): array
    {
        foreach (EditorialRecord::where('kind', 'affiliate-disclosure-policy')->orderByDesc('updatedAt')->get() as $record) {
            $d = $record->data;
            $at = data_get($d, 'approvedAt');
            $time = is_string($at) ? app(TruthPolicy::class)->timestamp($at) : null;
            if (data_get($d, 'status') !== 'DISCLOSURE_APPROVED' || ! is_string(data_get($d, 'text')) || trim(data_get($d, 'text')) === '' || $time === null || $time > now()->valueOf()) {
                continue;
            }
            $proof = AuditLog::with('admin')->where('action', 'DISCLOSURE_OWNER_APPROVED')->where('entity', 'affiliate-disclosure-policy')->where('entityId', $record->id)->whereHas('admin', fn ($query) => $query->where('role', 'OWNER'))->orderByDesc('createdAt')->first();
            if (! $proof?->admin || ! hash_equals(hash('sha256', data_get($d, 'text')), $proof->detail ?? '') || (int) $proof->createdAt->valueOf() !== $time || data_get($d, 'scope') !== 'GLOBAL_AND_CTA') {
                continue;
            }

            return ['text' => data_get($d, 'text'), 'status' => 'DISCLOSURE_APPROVED', 'owner_approval_required' => false, 'approval_id' => $record->id, 'owner_id' => $proof->admin->id, 'approved_at' => $at, 'scope' => 'GLOBAL_AND_CTA'];
        }
        $existing = data_get(SiteSetting::find('site')?->value, 'affiliateDisclosure');

        return is_string($existing) && trim($existing) !== '' ? [...SchemaPolicy::MISSING_DISCLOSURE, 'text' => $existing, 'status' => 'DISCLOSURE_REVIEW_REQUIRED'] : SchemaPolicy::MISSING_DISCLOSURE;
    }

    public function productCommercialContext(mixed $product, array $facts, mixed $research, array $disclosure): array
    {
        $identity = collect($facts)->contains(fn ($f) => in_array(data_get($f, 'key'), ['exact_product_name', 'model'], true) && data_get($f, 'value') !== null && ! data_get($f, 'conflict'));
        $truth = null;
        try {
            $truth = app(FoundationMetadata::class)->parse(data_get($research, 'truth'));
        } catch (ValidationException) {
        }
        $at = app(TruthPolicy::class)->timestamp(data_get($truth, 'affiliate_last_checked'));
        $now = now()->valueOf();
        $active = data_get($truth, 'affiliate_status') === 'ACTIVE' && $at !== null && $at <= $now && $now - $at < 86400000;
        $claims = data_get($truth, 'claims', []);

        return ['product_id' => data_get($product, 'id'), 'entity_verified' => $identity, 'relationship_valid' => $identity, 'claim_provenance_pass' => $identity && (bool) data_get($truth, 'editorial_approved_by') && count($claims) > 0 && collect($claims)->every(fn ($c) => data_get($c, 'editorial_status') === 'APPROVED'), 'public_allowed' => data_get($product, 'status') === 'PUBLISHED', 'is_demo' => data_get($product, 'isDemo') !== false, 'active_destinations' => $active && data_get($product, 'affiliateUrl') ? [data_get($product, 'affiliateUrl')] : [], 'disclosure' => $disclosure];
    }
}
