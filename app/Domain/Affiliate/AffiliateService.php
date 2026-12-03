<?php

namespace App\Domain\Affiliate;

use App\Domain\Admin\RecordSnapshot;
use App\Domain\Seo\ContentPath;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AffiliateService
{
    public function __construct(private AffiliatePolicy $policy) {}

    public function rows(): array
    {
        Gate::authorize('editor');
        $products = Product::with(['brand', 'categories.category', 'recommendations.content'])->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->orderBy('title')->orderBy('id')->get()->reject(fn ($p) => $this->fictional($p->brand?->name ?? ''));
        $peers = $products->all();
        $rows = [];
        foreach ($products as $p) {
            $primary = $p->recommendations->firstWhere('contentId', data_get($p->research, 'fullContent.articleId')) ?? $p->recommendations->first(fn ($r) => $r->content?->type === 'REVIEW') ?? $p->recommendations->first(fn ($r) => $r->content?->type === 'BUYING_GUIDE');
            $content = $primary?->content;
            $purchase = $this->policy->purchase($p, $peers);
            $rows[] = ['id' => $p->id, 'slug' => $p->slug, 'title' => $p->title, 'model' => data_get($p->research, 'model') ?: data_get($p->research, 'modelFamily') ?: 'Not recorded', 'brand' => $p->brand?->name ?? 'Unknown', 'species' => data_get($p->research, 'species') ?: explode('/', $p->categories->first()?->category?->path ?? '//Unknown')[1], 'categories' => $p->categories->map(fn ($r) => $r->category->name)->all(), 'categoryPaths' => $p->categories->map(fn ($r) => $r->category->path)->all(), 'reviewTitle' => $content?->title ?? 'No individual review — existing research coverage', 'reviewPath' => $content ? app(ContentPath::class)->path($content) : ($p->id === 'walking-b2-product-crag-leash' ? '/dogs/leashes#crag-research' : ''), 'merchant' => $p->merchant, 'amazonAsin' => $p->amazonAsin ?? '', 'affiliateUrl' => $p->affiliateUrl, 'buttonText' => $p->buttonText, 'disabled' => data_get($p->research, 'affiliateControl.disabled') === true, 'affiliateStatus' => $this->policy->status($p), 'updatedAt' => $p->updatedAt->utc()->format('Y-m-d\TH:i:s.v\Z'), 'purchase' => $purchase, 'duplicateMapping' => $this->policy->asin($p->affiliateUrl) !== '' && $products->contains(fn ($other) => $other->id !== $p->id && $this->policy->asin($other->affiliateUrl) === $this->policy->asin($p->affiliateUrl)), 'mapping' => $this->mapping($p)];
        }
        usort($rows, fn ($a, $b) => $this->policy->priority($a['mapping']['state'], $a['purchase']['active']) <=> $this->policy->priority($b['mapping']['state'], $b['purchase']['active']) ?: ((int) $b['purchase']['active'] <=> (int) $a['purchase']['active']) ?: strcasecmp($a['title'], $b['title']));
        $active = count(array_filter($rows, fn ($r) => $r['affiliateStatus'] === 'ACTIVE'));

        return ['rows' => $rows, 'withLinks' => count(array_filter($rows, fn ($r) => $r['affiliateUrl'] !== '')), 'activeCtas' => count(array_filter($rows, fn ($r) => $r['purchase']['active'])), 'invalid' => count(array_filter($rows, fn ($r) => $r['purchase']['state'] === 'INVALID')), 'unmatched' => count(array_filter($rows, fn ($r) => $r['purchase']['state'] === 'REVIEW_REQUIRED')), 'duplicateMappings' => count(array_filter($rows, fn ($r) => $r['duplicateMapping'])), 'total' => count($rows), 'active' => $active, 'missing' => count(array_filter($rows, fn ($r) => $r['affiliateStatus'] === 'AFFILIATE LINK NEEDED')), 'inactive' => count($rows) - $active, 'demosExcluded' => Product::where('isDemo', true)->count()];
    }

    public function mapping(Product $product): array
    {
        static $evidence,$candidates;
        $evidence ??= json_decode(file_get_contents(database_path('schema/affiliate-mapping-evidence.json')), false, 512, JSON_THROW_ON_ERROR);
        $candidates ??= json_decode(file_get_contents(database_path('schema/affiliate-proposed-candidates.json')), false, 512, JSON_THROW_ON_ERROR);
        $seed = collect($evidence)->first(fn ($row) => $row->productId === $product->id);
        $control = data_get($product->research, 'affiliateControl');
        $verification = data_get($control, 'verification');
        $saved = data_get($verification, 'url') === $product->affiliateUrl ? $verification : null;
        $current = $seed?->savedAffiliateUrl === $product->affiliateUrl;
        $fallback = ['INCORRECT' => 'WRONG_PRODUCT', 'VARIANT_MISMATCH' => 'WRONG_VARIANT', 'SUSPECTED_MISMATCH' => 'SUSPECTED_CONFLICT', 'CORROBORATED' => 'CATALOG_CORROBORATED'][$current ? ($seed->auditClassification ?? '') : ''] ?? 'VERIFICATION_PENDING';

        return ['proposedCandidates' => array_values(array_filter($candidates, fn ($row) => $row->productId === $product->id)), 'state' => app(MappingSafety::class)->conflict($product) ?? (app(MappingSafety::class)->ownerAuthorizedAligned($product) ? 'OWNER_AUTHORIZED' : (data_get($saved, 'state') ?: $fallback)), 'verification' => $saved, 'evidence' => $seed, 'evidenceCurrent' => $current, 'history' => data_get($control, 'verificationHistory', [])];
    }

    public function save(string $id, array $entry, ?array $verification = null): array
    {
        Gate::authorize('owner');
        $entry = $this->validateEntry($entry);
        if ($verification !== null) {
            $verification = $this->validateVerification($verification);
        }

        return DB::transaction(fn () => $this->write($id, $entry, $verification), 3);
    }

    public function verify(string $id, array $payload): array
    {
        Gate::authorize('owner');
        Validator::make($payload, ['affiliateUrl' => 'present|string|max:4096', 'expectedUpdatedAt' => 'required|string', 'disabled' => 'required|boolean', 'replacementApproved' => 'required|boolean', 'trackingChangeApproved' => 'required|boolean', 'verification' => 'required|array'])->validate();

        return DB::transaction(function () use ($id, $payload) {
            $old = Product::lockForUpdate()->findOrFail($id);
            $verification = $this->validateVerification($payload['verification']);
            if ($verification['state'] === 'OWNER_VERIFIED' && $payload['affiliateUrl'] === '') {
                $this->fail('A missing destination cannot be verified.');
            }
            $entry = $this->validateEntry(['merchant' => $old->merchant, 'amazonAsin' => $old->affiliateUrl === $payload['affiliateUrl'] ? ($old->getRawOriginal('amazonAsin') ?? '') : '', 'affiliateUrl' => $payload['affiliateUrl'], 'buttonText' => $old->buttonText, 'disabled' => $payload['disabled'], 'matchConfirmed' => $verification['state'] === 'OWNER_VERIFIED', 'expectedUpdatedAt' => $payload['expectedUpdatedAt'], 'replacementApproved' => $payload['replacementApproved'], 'trackingChangeApproved' => $payload['trackingChangeApproved']]);

            return $this->write($id, $entry, $verification);
        }, 3);
    }

    public function hold(string $id, string $expectedUpdatedAt, string $note = ''): void
    {
        Gate::authorize('owner');
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && $actor->role === 'OWNER', 403);
        DB::transaction(function () use ($id, $expectedUpdatedAt, $note, $actor): void {
            $product = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->lockForUpdate()->findOrFail($id);
            if ($product->updatedAt->utc()->format('Y-m-d\TH:i:s.v\Z') !== $expectedUpdatedAt) {
                abort(409, 'Reload this product before holding its CTA.');
            }
            $research = json_decode(json_encode($product->research));
            $control = (object) (array) data_get($research, 'affiliateControl', new \stdClass);
            $control->disabled = true;
            $history = is_array($control->verificationHistory ?? null) ? $control->verificationHistory : [];
            $message = mb_substr(trim($note) ?: 'Owner held existing destination pending verification; no replacement supplied.', 0, 2000);
            $history[] = (object) ['at' => now()->utc()->toIso8601String(), 'by' => $actor->id, 'previousUrl' => $product->affiliateUrl, 'nextUrl' => $product->affiliateUrl, 'state' => data_get($control, 'verification.state', 'VERIFICATION_PENDING'), 'note' => $message];
            $control->verificationHistory = $history;
            $research->affiliateControl = $control;
            $product->forceFill(['research' => $research])->save();
            $audit = new AuditLog;
            $audit->forceFill(['adminId' => $actor->id, 'action' => 'affiliate_cta_held', 'entity' => 'Product', 'entityId' => $id, 'detail' => json_encode(['previousUrl' => $product->affiliateUrl, 'nextUrl' => $product->affiliateUrl, 'note' => $message, 'changedAt' => now()->utc()->toIso8601String()], JSON_UNESCAPED_SLASHES)])->save();
        }, 3);
    }

    public function import(array $rows): array
    {
        Gate::authorize('owner');
        if (count($rows) < 1 || count($rows) > 200) {
            $this->fail('Import between 1 and 200 exact product IDs.');
        }$ids = [];
        foreach ($rows as &$row) {
            $row = (array) $row;
            if (! is_string($row['productId'] ?? null) || strlen($row['productId']) > 150 || in_array($row['productId'], $ids, true)) {
                $this->fail('Duplicate or invalid product IDs in import.');
            }$ids[] = $row['productId'];
            $row['entry'] = $this->validateEntry((array) ($row['entry'] ?? []));
        }unset($row);

        return DB::transaction(function () use ($rows, $ids) {
            Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $saved = [];
            foreach ($rows as $row) {
                $saved[] = $this->write($row['productId'], $row['entry']);
            }

            return $saved;
        }, 3);
    }

    private function write(string $id, array $entry, ?array $verification = null): array
    {
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && $actor->role === 'OWNER', 403);
        $old = Product::with('brand')->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->lockForUpdate()->findOrFail($id);
        if ($this->fictional($old->brand?->name ?? '')) {
            $this->fail('Real product not found.');
        }
        try {
            $expected = new \DateTimeImmutable($entry['expectedUpdatedAt']);
        } catch (\Throwable) {
            abort(409, 'Reload this product before saving.');
        }if ($expected->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v') !== $old->updatedAt->utc()->format('Y-m-d H:i:s.v')) {
            abort(409, 'This product changed in another editor. Reload before saving; the current link was not overwritten.');
        }
        try {
            $this->policy->replacement($old->affiliateUrl, $entry['affiliateUrl'], $entry['replacementApproved'], $entry['trackingChangeApproved']);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([str_starts_with($e->getMessage(), 'Tracking') ? 'trackingChangeApproved' : 'replacementApproved' => $e->getMessage()]);
        }
        $asin = $this->policy->asin($entry['affiliateUrl']);
        if ($entry['amazonAsin'] && $asin && $entry['amazonAsin'] !== $asin && (! $verification || $verification['state'] === 'OWNER_VERIFIED')) {
            $this->fail('URL ASIN and supplied ASIN disagree.');
        }
        $research = json_decode(json_encode($old->research, JSON_PRESERVE_ZERO_FRACTION));
        $control = (object) (array) data_get($research, 'affiliateControl', new \stdClass);
        $prior = $control->verification ?? null;
        $changed = $old->affiliateUrl !== $entry['affiliateUrl'];
        $now = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        if (! $verification && $entry['matchConfirmed'] && (app(MappingSafety::class)->conflict($old) !== null || in_array(data_get($prior, 'state'), MappingSafety::CONFLICTS, true))) {
            $this->fail('Resolve the mapping conflict in the verification queue first.');
        }
        if ($verification && ! $entry['disabled'] && $verification['state'] === 'VERIFICATION_PENDING' && ! $this->policy->purchase($old)['active']) {
            $this->fail('A held destination needs an exact owner verification before activation.');
        }
        $nextVerification = $verification ? (object) [...$verification, 'url' => $entry['affiliateUrl'], 'productId' => $id, 'verifiedBy' => $actor->id, 'checkedAt' => $now] : (($changed || ! $entry['matchConfirmed'] && data_get($prior, 'state') === 'OWNER_VERIFIED') ? (object) ['state' => 'VERIFICATION_PENDING', 'url' => $entry['affiliateUrl'], 'productId' => $id, 'checkedAt' => $now, 'verifiedBy' => $actor->id, 'note' => 'Destination changed; exact mapping requires fresh verification.'] : $prior);
        $disabled = ($verification && in_array($verification['state'], ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true)) || $entry['disabled'] || ($changed && ($verification['state'] ?? null) !== 'OWNER_VERIFIED' && ! (! $verification && $entry['matchConfirmed']));
        $history = is_array($control->verificationHistory ?? null) ? $control->verificationHistory : [];
        $history[] = (object) ['at' => $now, 'by' => $actor->id, 'previousUrl' => $old->affiliateUrl, 'nextUrl' => $entry['affiliateUrl'], 'state' => data_get($nextVerification, 'state') ?: ($entry['matchConfirmed'] ? 'OWNER_VERIFIED' : 'VERIFICATION_PENDING'), 'note' => $verification['note'] ?? 'Affiliate entry saved'];
        $control->disabled = $disabled;
        if ($nextVerification) {
            $control->verification = $nextVerification;
        }$control->verificationHistory = $history;
        $control->match = (object) ['productId' => $id, 'url' => $entry['affiliateUrl'], 'confirmed' => $verification ? $verification['state'] === 'OWNER_VERIFIED' : $entry['matchConfirmed'], 'confirmedBy' => $entry['matchConfirmed'] ? $actor->id : null, 'confirmedAt' => $entry['matchConfirmed'] ? $now : null];
        $research->affiliateControl = $control;
        $research->affiliateStatus = $this->policy->status((object) ['affiliateUrl' => $entry['affiliateUrl'], 'merchant' => $entry['merchant'], 'research' => $research]);
        $previous = ['status' => $this->policy->status($old), 'url' => $old->affiliateUrl, 'destinationPresent' => $old->affiliateUrl !== '', 'destinationSha256' => hash('sha256', $old->affiliateUrl), 'merchant' => $old->merchant, 'asin' => $old->amazonAsin, 'cta' => $old->buttonText];
        $storedAsin = $entry['amazonAsin'] ?: null;
        if ($storedAsin && $storedAsin === $asin && Product::where('id', '<>', $id)->where('amazonAsin', $storedAsin)->exists()
            && (($verification['state'] ?? null) === 'OWNER_VERIFIED' || app(MappingSafety::class)->ownerAuthorizedAligned($old) && ! $changed)) {
            $research->destinationIdentity = (object) [...(array) data_get($research, 'destinationIdentity', new \stdClass), 'asin' => $asin];
            $storedAsin = null;
        }
        $old->forceFill(['affiliateUrl' => $entry['affiliateUrl'], 'merchant' => $entry['merchant'], 'amazonAsin' => $storedAsin, 'buttonText' => $entry['buttonText'], 'research' => $research])->save();
        if ($changed && $previous['url'] !== '') {
            $this->updateArticleReferences($id, $previous['url'], $entry['affiliateUrl'], $actor);
        }
        $audit = new AuditLog;
        $audit->forceFill(['adminId' => $actor->id, 'action' => 'affiliate_destination_updated', 'entity' => 'Product', 'entityId' => $id, 'detail' => json_encode(['productId' => $id, 'previous' => $previous, 'next' => ['status' => $research->affiliateStatus, 'url' => $entry['affiliateUrl'], 'destinationPresent' => $entry['affiliateUrl'] !== '', 'destinationSha256' => hash('sha256', $entry['affiliateUrl']), 'merchant' => $entry['merchant'], 'asin' => $entry['amazonAsin'] ?: null, 'cta' => $entry['buttonText']], 'disabled' => $disabled, 'verification' => $nextVerification, 'changedAt' => $now], JSON_UNESCAPED_SLASHES)])->save();

        return ['id' => $id];
    }

    private function updateArticleReferences(string $productId, string $oldUrl, string $newUrl, AdminUser $actor): void
    {
        $articles = Content::whereJsonContains('blocks', [['type' => 'product', 'productId' => $productId, 'affiliateUrl' => $oldUrl]])->orderBy('id')->lockForUpdate()->get();
        foreach ($articles as $article) {
            $snapshot = app(RecordSnapshot::class)->capture('pages', $article);
            $blocks = json_decode(json_encode($article->blocks, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $changed = false;
            foreach ($blocks as $block) {
                if (data_get($block, 'type') === 'product' && data_get($block, 'productId') === $productId && data_get($block, 'affiliateUrl') === $oldUrl) {
                    $block->affiliateUrl = $newUrl;
                    $changed = true;
                }
            }
            if (! $changed) {
                continue;
            }
            $revision = new EditorialRecord;
            $revision->forceFill(['kind' => 'article-revisions', 'title' => $article->title, 'data' => (object) ['contentId' => $article->id, 'editedBy' => $actor->id, 'reason' => 'Owner affiliate destination replacement', 'capturedAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'snapshot' => $snapshot]])->save();
            $article->forceFill(['blocks' => $blocks])->save();
            $audit = new AuditLog;
            $audit->forceFill(['adminId' => $actor->id, 'action' => 'affiliate_reference_updated', 'entity' => 'Content', 'entityId' => $article->id, 'detail' => json_encode(['productId' => $productId, 'previousDestinationSha256' => hash('sha256', $oldUrl), 'nextDestinationSha256' => hash('sha256', $newUrl)])])->save();
        }
    }

    public function validateEntry(array $entry): array
    {
        $allowed = ['merchant', 'amazonAsin', 'affiliateUrl', 'buttonText', 'disabled', 'matchConfirmed', 'expectedUpdatedAt', 'replacementApproved', 'trackingChangeApproved'];
        if (array_diff(array_keys($entry), $allowed)) {
            $this->fail('Unexpected affiliate entry fields.');
        }
        $entry = Validator::make($entry, ['merchant' => 'required|string|min:1|max:100', 'amazonAsin' => ['present', 'string', 'regex:/^(?:[A-Z0-9]{10})?$/D'], 'affiliateUrl' => 'present|string|max:4096', 'buttonText' => 'required|string|min:1|max:120', 'disabled' => 'required|boolean', 'matchConfirmed' => 'sometimes|boolean', 'expectedUpdatedAt' => 'required|string', 'replacementApproved' => 'sometimes|boolean', 'trackingChangeApproved' => 'sometimes|boolean'])->validate();
        if ($entry['affiliateUrl'] !== '' && ! $this->policy->valid($entry['affiliateUrl'], $entry['merchant'])) {
            throw ValidationException::withMessages(['affiliateUrl' => 'Paste a valid HTTPS destination without credentials or whitespace.']);
        }if ($entry['affiliateUrl'] !== '') {
            $this->policy->destination($entry['affiliateUrl']);
        }if (preg_match('/^buy now$/i', trim($entry['buttonText']))) {
            throw ValidationException::withMessages(['buttonText' => 'Use a merchant CTA such as Check on Amazon.']);
        }

        return array_replace(['matchConfirmed' => false, 'replacementApproved' => false, 'trackingChangeApproved' => false], $entry);
    }

    private function validateVerification(array $value): array
    {
        if (array_diff(array_keys($value), ['state', 'note', 'destinationTitle', 'checkedVariant', 'evidenceUrl', 'exactMatchChecked'])) {
            $this->fail('Unexpected verification fields.');
        }
        foreach (['note', 'destinationTitle', 'checkedVariant'] as $key) {
            if (isset($value[$key]) && is_string($value[$key])) {
                $value[$key] = trim($value[$key]);
            }
        }
        $value = Validator::make(['verification' => $value], ['verification.state' => ['required', Rule::in(['OWNER_VERIFIED', 'VERIFICATION_PENDING', 'WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'])], 'verification.note' => 'required|string|min:8|max:2000', 'verification.destinationTitle' => 'present|string|max:500', 'verification.checkedVariant' => 'present|string|max:500', 'verification.evidenceUrl' => 'present|string|max:4096', 'verification.exactMatchChecked' => 'required|boolean'])->validate()['verification'];
        if ($value['evidenceUrl'] !== '' && ! $this->policy->valid($value['evidenceUrl'], 'Reference')) {
            throw ValidationException::withMessages(['verification.evidenceUrl' => 'Evidence must be a safe HTTPS reference.']);
        }if ($value['state'] === 'OWNER_VERIFIED' && (! $value['exactMatchChecked'] || ! $value['destinationTitle'] || ! $value['checkedVariant'] || ! $value['evidenceUrl'])) {
            throw ValidationException::withMessages(collect(['destinationTitle', 'checkedVariant', 'evidenceUrl', 'exactMatchChecked'])->filter(fn ($key) => empty($value[$key]))->mapWithKeys(fn ($key) => ['verification.'.$key => 'Required for exact owner verification.'])->all());
        }

        return $value;
    }

    private function fictional(string $name): bool
    {
        return (bool) preg_match('/^(softpaw studio|trail\s*&\s*tail|whisker\s*&\s*co\.?)$/i', trim($name));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['affiliate' => $message]);
    }
}
