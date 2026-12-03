<?php

namespace App\Livewire\Admin;

use App\Domain\Affiliate\AlternativeService;
use App\Models\EditorialRecord;
use App\Models\Media;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AlternativeProducts extends Component
{
    #[Locked]
    public string $productId;

    #[Locked]
    public ?string $alternativeId = null;

    #[Locked]
    public string $expected = '';

    public array $form = [];

    public string $notice = '';

    public function mount(string $productId): void
    {
        Gate::authorize('editor');
        Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->findOrFail($productId);
        $this->productId = $productId;
        $this->newAlternative();
    }

    public function newAlternative(): void
    {
        Gate::authorize('editor');
        $this->alternativeId = null;
        $this->expected = '';
        $this->form = app(AlternativeService::class)->defaults();
        $this->resetValidation();
    }

    public function proposeBedsure(): void
    {
        Gate::authorize('owner');
        abort_unless($this->productId === 'master-product-catit-fluffy-bed', 404);
        $this->newAlternative();
        $this->form['name'] = 'Bedsure proposed alternative — exact product needed';
        $this->form['brand'] = 'Bedsure';
        $this->notice = 'Pending proposal only. Supply the actual model, ASIN, your affiliate URL, evidence and recommendation before approving. No product facts or image rights are assumed.';
    }

    public function selectAlternative(string $id): void
    {
        Gate::authorize('editor');
        $record = EditorialRecord::where('kind', AlternativeService::KIND)->where('data->productId', $this->productId)->findOrFail($id);
        $this->alternativeId = $id;
        $this->expected = $record->getRawOriginal('updatedAt');
        foreach (array_keys(app(AlternativeService::class)->defaults()) as $key) {
            $this->form[$key] = data_get($record->data, $key);
        }
        $this->form['exactMatchChecked'] = false;
        $this->form['ownerApproved'] = false;
        $this->resetValidation();
    }

    public function updatedForm(mixed $value, string $key): void
    {
        if (in_array($key, ['name', 'brand', 'model', 'asin', 'affiliateUrl', 'mediaId', 'reason', 'imageRights', 'imageRightsReference', 'imageRightsNotes', 'verificationReference', 'verificationNote'], true)) {
            $this->form['verificationStatus'] = 'PENDING';
            $this->form['exactMatchChecked'] = false;
            $this->form['ownerApproved'] = false;
            $this->form['enabled'] = false;
        }
    }

    public function disableAlternative(string $id): void
    {
        Gate::authorize('owner');
        app(AlternativeService::class)->disable($this->productId, $id);
        $this->selectAlternative($id);
        $this->notice = 'Alternative CTA disabled immediately. Primary destination and evidence preserved.';
    }

    public function saveAlternative(): void
    {
        Gate::authorize('owner');
        $this->resetValidation();
        try {
            $record = app(AlternativeService::class)->save($this->productId, $this->alternativeId, $this->expected, $this->form);
            $this->selectAlternative($record->id);
            $this->notice = 'Alternative saved separately. Primary destination, article content and publication states were not changed. Reconfirm verification and approval for subsequent saves.';
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('form.'.$key, implode(' ', $messages));
            }
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $this->addError('alternative', 'This alternative changed. Reload before saving.');
        }
    }

    public function render(): View
    {
        Gate::authorize('editor');

        return view('livewire.admin.alternative-products', ['alternatives' => app(AlternativeService::class)->forProduct($this->productId), 'media' => Media::orderBy('id')->get(['id', 'title', 'url']), 'canEdit' => Gate::allows('owner')]);
    }
}
