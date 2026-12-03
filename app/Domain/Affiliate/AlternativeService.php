<?php

namespace App\Domain\Affiliate;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Media;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AlternativeService
{
    public const KIND = 'affiliate-alternatives';

    public const CLICK_KIND = 'affiliate-alternative-clicks';

    public function __construct(private AffiliatePolicy $policy) {}

    public function defaults(): array
    {
        return ['name' => '', 'brand' => '', 'model' => '', 'asin' => '', 'affiliateUrl' => '', 'mediaId' => '', 'imageRights' => 'UNRESOLVED', 'imageRightsReference' => '', 'imageRightsNotes' => '', 'reason' => '', 'verificationStatus' => 'PENDING', 'verificationReference' => '', 'verificationNote' => '', 'exactMatchChecked' => false, 'ownerApproved' => false, 'enabled' => false];
    }

    public function forProduct(string $productId): Collection
    {
        Gate::authorize('editor');

        return EditorialRecord::where('kind', self::KIND)->where('data->productId', $productId)->orderBy('id')->get();
    }

    public function save(string $productId, ?string $id, string $expected, array $input): EditorialRecord
    {
        Gate::authorize('owner');
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && $actor->role === 'OWNER', 403);
        if (array_diff(array_keys($input), array_keys($this->defaults()))) {
            throw ValidationException::withMessages(['name' => 'Unexpected alternative fields.']);
        }
        $v = Validator::make($input, [
            'name' => 'required|string|min:2|max:240', 'brand' => 'present|string|max:150', 'model' => 'present|string|max:150',
            'asin' => ['present', 'string', 'regex:/^(?:[A-Z0-9]{10})?$/D'], 'affiliateUrl' => 'present|string|max:4096',
            'mediaId' => 'present|string|max:150', 'imageRights' => ['required', Rule::in(['UNRESOLVED', 'OWNER_OWNED', 'LICENSED'])],
            'imageRightsReference' => 'present|string|max:4096', 'imageRightsNotes' => 'present|string|max:2000', 'reason' => 'present|string|max:2000',
            'verificationStatus' => ['required', Rule::in(['PENDING', 'OWNER_VERIFIED', 'REJECTED'])],
            'verificationReference' => 'present|string|max:4096', 'verificationNote' => 'present|string|max:2000',
            'exactMatchChecked' => 'required|boolean', 'ownerApproved' => 'required|boolean', 'enabled' => 'required|boolean',
        ])->validate();
        $errors = [];
        foreach (['affiliateUrl', 'verificationReference', 'imageRightsReference'] as $key) {
            if ($v[$key] !== '' && ! $this->policy->valid($v[$key], 'Reference')) {
                $errors[$key] = 'Use an exact HTTPS URL without credentials or whitespace.';
            }
        }
        if ($v['affiliateUrl'] !== '' && ! $this->usProductUrl($v['affiliateUrl'], $v['asin'])) {
            $errors['affiliateUrl'] = 'Supply the exact Amazon.com product URL matching this alternative ASIN, with your own tag parameter. Unresolved short links cannot establish the US listing here.';
        }
        if ($v['verificationStatus'] === 'OWNER_VERIFIED') {
            foreach (['brand', 'model', 'asin', 'affiliateUrl', 'reason', 'verificationReference', 'verificationNote'] as $key) {
                if (trim($v[$key]) === '') {
                    $errors[$key] = 'Required to verify an alternative.';
                }
            }
            if (! $v['exactMatchChecked']) {
                $errors['exactMatchChecked'] = 'Explicitly verify this alternative brand, model, ASIN and variant; it is not the reviewed product.';
            }
        }
        if (($v['enabled'] || $v['ownerApproved']) && $v['verificationStatus'] !== 'OWNER_VERIFIED') {
            $errors['verificationStatus'] = 'Only a verified alternative can be approved or enabled.';
        }
        if ($v['enabled'] && ! $v['ownerApproved']) {
            $errors['ownerApproved'] = 'Explicit owner approval is required before enabling the alternative CTA.';
        }
        $media = $v['mediaId'] !== '' ? Media::find($v['mediaId']) : null;
        if ($v['mediaId'] !== '' && ! $media) {
            $errors['mediaId'] = 'Select an existing Media record.';
        }
        if ($media && ! $this->safeImage($media)) {
            $errors['mediaId'] = 'Use a safe JPEG, PNG or WebP Media asset.';
        }
        if ($media && ($v['enabled'] || $v['ownerApproved']) && (! in_array($v['imageRights'], ['OWNER_OWNED', 'LICENSED'], true) || $v['imageRightsReference'] === '' || mb_strlen(trim($v['imageRightsNotes'])) < 8)) {
            $errors['imageRightsReference'] = 'Supply the actual image permission/license reference and notes, or remove the image for an imageless alternative.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($productId, $id, $expected, $v, $media, $actor): EditorialRecord {
            $product = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->lockForUpdate()->findOrFail($productId);
            $old = $id ? EditorialRecord::where('kind', self::KIND)->where('data->productId', $product->id)->lockForUpdate()->findOrFail($id) : null;
            if ($old && $expected !== $old->getRawOriginal('updatedAt')) {
                abort(409, 'This alternative changed. Reload it before saving.');
            }
            $now = now()->utc()->toIso8601String();
            $data = [...$v, 'productId' => $productId, 'relationship' => 'ALTERNATIVE_NOT_EXACT_MATCH', 'imageUrl' => $media?->url ?? '', 'verifiedBy' => $v['verificationStatus'] === 'OWNER_VERIFIED' ? $actor->id : null, 'verifiedAt' => $v['verificationStatus'] === 'OWNER_VERIFIED' ? $now : null, 'approvedBy' => $v['ownerApproved'] ? $actor->id : null, 'approvedAt' => $v['ownerApproved'] ? $now : null];
            $data['verifiedFingerprint'] = $v['verificationStatus'] === 'OWNER_VERIFIED' ? $this->fingerprint($data) : null;
            $data['approvedFingerprint'] = $v['ownerApproved'] ? $this->fingerprint($data) : null;
            $record = $old ?? new EditorialRecord;
            $previous = $old?->data;
            $record->forceFill(['kind' => self::KIND, 'title' => $v['name'], 'data' => (object) $data])->save();
            $audit = new AuditLog;
            $audit->forceFill(['adminId' => $actor->id, 'action' => 'affiliate_alternative_saved', 'entity' => 'EditorialRecord', 'entityId' => $record->id, 'detail' => json_encode(['productId' => $productId, 'previous' => $previous, 'next' => $data, 'changedAt' => $now], JSON_UNESCAPED_SLASHES)])->save();

            return $record;
        }, 3);
    }

    public function disable(string $productId, string $id): void
    {
        Gate::authorize('owner');
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && $actor->role === 'OWNER', 403);
        DB::transaction(function () use ($productId, $id, $actor): void {
            $record = EditorialRecord::where('kind', self::KIND)->where('data->productId', $productId)->lockForUpdate()->findOrFail($id);
            $data = json_decode(json_encode($record->data));
            $previous = clone $data;
            $data->enabled = false;
            $record->forceFill(['data' => $data])->save();
            $audit = new AuditLog;
            $audit->forceFill(['adminId' => $actor->id, 'action' => 'affiliate_alternative_disabled', 'entity' => 'EditorialRecord', 'entityId' => $record->id, 'detail' => json_encode(['previous' => $previous, 'next' => $data, 'changedAt' => now()->utc()->toIso8601String()], JSON_UNESCAPED_SLASHES)])->save();
        }, 3);
    }

    public function eligible(EditorialRecord $record): bool
    {
        $d = (array) $record->data;
        if ($record->kind !== self::KIND || ($d['relationship'] ?? '') !== 'ALTERNATIVE_NOT_EXACT_MATCH' || ($d['enabled'] ?? false) !== true || ($d['ownerApproved'] ?? false) !== true || ($d['verificationStatus'] ?? '') !== 'OWNER_VERIFIED' || empty($d['verifiedBy']) || empty($d['approvedBy']) || empty($d['verifiedAt']) || empty($d['approvedAt'])) {
            return false;
        }
        foreach (['name', 'brand', 'model', 'asin', 'affiliateUrl', 'reason', 'verificationReference', 'verificationNote'] as $key) {
            if (! is_string($d[$key] ?? null) || trim($d[$key]) === '') {
                return false;
            }
        }
        $hash = $this->fingerprint($d);
        if (($d['verifiedFingerprint'] ?? null) !== $hash || ($d['approvedFingerprint'] ?? null) !== $hash || ! $this->usProductUrl($d['affiliateUrl'], $d['asin'])) {
            return false;
        }
        if (! empty($d['mediaId'])) {
            $media = Media::find($d['mediaId']);
            if (! $media || ! $this->safeImage($media) || $media->url !== ($d['imageUrl'] ?? '') || ! in_array($d['imageRights'] ?? '', ['OWNER_OWNED', 'LICENSED'], true) || empty($d['imageRightsReference']) || empty($d['imageRightsNotes'])) {
                return false;
            }
        }

        return true;
    }

    public function forReview(?Content $article): Collection
    {
        if (! $article || $article->type !== 'REVIEW' || $article->status !== 'PUBLISHED') {
            return collect();
        }
        $subject = $article->products->sortBy('order')->first()?->product;
        if (! $subject || $subject->status !== 'PUBLISHED' || $subject->isDemo || $subject->source === 'AMAZON_MOCK') {
            return collect();
        }

        return EditorialRecord::where('kind', self::KIND)->where('data->productId', $subject->id)->orderBy('id')->get()->filter(fn ($record) => $this->eligible($record))->values();
    }

    public function recentClicks(): Collection
    {
        Gate::authorize('editor');

        return EditorialRecord::where('kind', self::CLICK_KIND)->orderByDesc('updatedAt')->limit(100)->get();
    }

    private function usProductUrl(string $url, string $asin): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $this->policy->valid($url, 'Amazon') && in_array($host, ['amazon.com', 'www.amazon.com'], true) && preg_match('/^[A-Z0-9]{10}$/D', $asin) === 1 && $this->policy->asin($url) === $asin && is_string($query['tag'] ?? null) && trim($query['tag']) !== '';
    }

    private function safeImage(Media $media): bool
    {
        return in_array($media->mimeType, ['image/jpeg', 'image/png', 'image/webp'], true) && ((str_starts_with($media->url, '/') && ! str_starts_with($media->url, '//') && ! str_contains($media->url, '\\')) || $this->policy->valid($media->url, 'Image'));
    }

    private function fingerprint(array $data): string
    {
        $core = [];
        foreach (array_keys($this->defaults()) as $key) {
            if (! in_array($key, ['enabled', 'ownerApproved'], true)) {
                $core[$key] = $data[$key] ?? null;
            }
        }
        $core['productId'] = $data['productId'] ?? null;
        $core['imageUrl'] = $data['imageUrl'] ?? '';

        return hash('sha256', json_encode($core, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
