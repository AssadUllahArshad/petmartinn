<?php

namespace App\Livewire\Admin;

use App\Domain\Affiliate\AffiliateCsv;
use App\Domain\Affiliate\AffiliateService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AffiliateWorkspace extends Component
{
    public string $search = '';

    public string $queue = '';

    #[Locked]
    public ?string $productId = null;

    #[Locked]
    public string $expectedUpdatedAt = '';

    public string $affiliateUrl = '';

    public bool $disabled = true;

    public bool $replacementApproved = false;

    public bool $trackingChangeApproved = false;

    public array $verification = ['state' => 'VERIFICATION_PENDING', 'note' => '', 'destinationTitle' => '', 'checkedVariant' => '', 'evidenceUrl' => '', 'exactMatchChecked' => false];

    public string $merchant = '';

    public string $amazonAsin = '';

    public string $buttonText = '';

    public bool $matchConfirmed = false;

    public string $notice = '';

    public string $csv = '';

    #[Locked]
    public array $preview = [];

    public function mount(): void
    {
        Gate::authorize('editor');
        $id = request()->query('product');
        if (is_string($id) && $id !== '') {
            $this->select($id);
        }
    }

    public function updatedCsv(): void
    {
        $this->preview = [];
    }

    public function inspectImport(): void
    {
        Gate::authorize('owner');
        $this->preview = [];
        try {
            $service = app(AffiliateService::class);
            $this->preview = app(AffiliateCsv::class)->preview($this->csv, $service->rows()['rows'], $service);
        } catch (\InvalidArgumentException|ValidationException $e) {
            $this->addError('csv', $e->getMessage());
        }
    }

    public function import(): void
    {
        Gate::authorize('owner');
        try {
            app(AffiliateService::class)->import($this->preview);
            $this->preview = [];
            $this->csv = '';
            $this->notice = 'Affiliate import saved transactionally.';
        } catch (\InvalidArgumentException|ValidationException $e) {
            $this->addError('csv', $e->getMessage());
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            } $this->preview = [];
            $this->addError('csv', 'A product changed. Preview the import again. No links were changed.');
        }
    }

    public function export(): StreamedResponse
    {
        Gate::authorize('editor');
        $csv = app(AffiliateCsv::class)->export(app(AffiliateService::class)->rows()['rows']);

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, 'affiliate-links.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function saveAndNext(): void
    {
        $this->save();
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        $rows = app(AffiliateService::class)->rows()['rows'];
        $next = collect($rows)->first(fn ($r) => $r['id'] !== $this->productId && in_array($r['mapping']['state'], ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT', 'VERIFICATION_PENDING'], true));
        if ($next) {
            $this->select($next['id']);
        }
    }

    public function select(string $id): void
    {
        Gate::authorize('editor');
        $row = collect(app(AffiliateService::class)->rows()['rows'])->firstWhere('id', $id);
        abort_unless($row, 404);
        $this->resetValidation();
        $this->productId = $id;
        $this->expectedUpdatedAt = $row['updatedAt'];
        $this->affiliateUrl = $row['affiliateUrl'];
        $this->merchant = $row['merchant'];
        $this->amazonAsin = $row['amazonAsin'];
        $this->buttonText = $row['buttonText'];
        $this->matchConfirmed = $row['purchase']['match'] === 'OWNER_CONFIRMED';
        $this->disabled = $row['disabled'];
        $this->replacementApproved = false;
        $this->trackingChangeApproved = false;
        $saved = (array) ($row['mapping']['verification'] ?? []);
        foreach (array_keys($this->verification) as $key) {
            $this->verification[$key] = $saved[$key] ?? ($key === 'state' ? 'VERIFICATION_PENDING' : ($key === 'exactMatchChecked' ? false : ''));
        }
    }

    public function decisionTemplate(string $decision): void
    {
        Gate::authorize('owner');
        $templates = [
            'WRONG_PRODUCT' => 'Expected reviewed product: [brand/model]. Observed destination: [actual brand/model/ASIN]. Difference: [describe]. Source checked: [URL/date]. CTA held; no replacement supplied.',
            'WRONG_VARIANT' => 'Expected variant: [size/color/recipe/model]. Observed variant: [actual selection]. Difference: [describe]. Source checked: [URL/date]. CTA held; no replacement supplied.',
            'UNAVAILABLE' => 'Exact Amazon US listing not verified: [unavailable/access restricted/not found]. Checked: [source/date]. Access restrictions do not establish a mismatch. CTA held pending manual verification.',
        ];
        abort_unless(isset($templates[$decision]), 422);
        $this->verification['state'] = $decision === 'UNAVAILABLE' ? 'VERIFICATION_PENDING' : $decision;
        $this->verification['note'] = $templates[$decision];
        $this->verification['exactMatchChecked'] = false;
        $this->disabled = true;
    }

    public function holdCurrent(): void
    {
        Gate::authorize('owner');
        $this->resetValidation();
        abort_unless($this->productId, 404);
        try {
            app(AffiliateService::class)->hold($this->productId, $this->expectedUpdatedAt, $this->verification['note']);
            $this->select($this->productId);
            $this->notice = 'Current CTA held. Original URL and verification evidence preserved; no replacement required.';
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $this->addError('affiliate', 'This product changed. Reload before holding.');
        }
    }

    public function saveEntry(): void
    {
        Gate::authorize('owner');
        $this->resetValidation();
        abort_unless($this->productId, 404);
        try {
            app(AffiliateService::class)->save($this->productId, ['merchant' => $this->merchant, 'amazonAsin' => $this->amazonAsin, 'affiliateUrl' => $this->affiliateUrl, 'buttonText' => $this->buttonText, 'disabled' => $this->disabled, 'matchConfirmed' => $this->matchConfirmed, 'expectedUpdatedAt' => $this->expectedUpdatedAt, 'replacementApproved' => $this->replacementApproved, 'trackingChangeApproved' => $this->trackingChangeApproved]);
            $this->select($this->productId);
            $this->notice = 'Affiliate entry saved with exact destination history.';
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($key, implode(' ', $messages));
            }
        } catch (\InvalidArgumentException $e) {
            $this->addError('affiliate', $e->getMessage());
        } catch (QueryException) {
            $this->addError('affiliate', 'That ASIN is already assigned or the entry could not be saved.');
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            } $this->addError('affiliate', 'This record changed. Reload it before saving.');
        }
    }

    public function save(): void
    {
        Gate::authorize('owner');
        $this->resetValidation();
        abort_unless($this->productId, 404);
        try {
            app(AffiliateService::class)->verify($this->productId, ['affiliateUrl' => $this->affiliateUrl, 'expectedUpdatedAt' => $this->expectedUpdatedAt, 'disabled' => $this->disabled, 'replacementApproved' => $this->replacementApproved, 'trackingChangeApproved' => $this->trackingChangeApproved, 'verification' => $this->verification]);
            $this->select($this->productId);
            $this->notice = 'Verification saved with an audit record.';
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($key, implode(' ', $messages));
            }
        } catch (\InvalidArgumentException $e) {
            $this->addError('affiliate', $e->getMessage());
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }$this->addError('affiliate', 'This record changed. Reload it before saving.');
        }
    }

    public function render(): View
    {
        Gate::authorize('editor');
        $data = app(AffiliateService::class)->rows();
        $selected = collect($data['rows'])->firstWhere('id', $this->productId);
        $rows = array_filter($data['rows'], fn ($r) => ($this->search === '' || str_contains(mb_strtolower($r['title'].' '.$r['brand'].' '.$r['id']), mb_strtolower($this->search))) && ($this->queue === '' || $r['mapping']['state'] === $this->queue));

        return view('livewire.admin.affiliate-workspace', ['data' => $data, 'rows' => $rows, 'selected' => $selected]);
    }
}
