<?php

namespace App\Livewire\Admin;

use App\Domain\Amazon\CatalogService;
use App\Domain\Amazon\CreatorsClient;
use App\Exceptions\AmazonApiException;
use App\Models\AdminUser;
use App\Models\AmazonExclusion;
use App\Models\AmazonLog;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class AmazonWorkspace extends Component
{
    use WithPagination;

    #[Locked]
    public string $tab = 'product-finder';

    public string $categoryId = '';

    public array $filters = ['keywords' => '', 'minPrice' => '', 'maxPrice' => '', 'minRating' => '', 'minReviews' => '', 'minOpportunity' => '', 'maxResults' => 20, 'onlyExact' => true, 'allowFallback' => true, 'sort' => 'expected'];

    #[Locked]
    public array $preview = [];

    public array $selected = [];

    public array $syncIds = [];

    public string $ruleJson = '';

    public string $notice = '';

    public function mount(string $tab = 'product-finder'): void
    {
        $this->tab = $tab;
        $this->authorizeWorkspace();
        $this->categoryId = Category::orderBy('name')->value('id') ?? '';
        if ($tab === 'import-rules' && $this->categoryId) {
            $this->loadRule();
        }
    }

    private function authorizeWorkspace(): void
    {
        $actor = AdminUser::findOrFail(auth()->id());
        abort_unless($actor->active && in_array($actor->role, ['OWNER', 'EDITOR'], true), 403);
        if (in_array($this->tab, ['import-rules', 'settings'], true)) {
            abort_unless($actor->role === 'OWNER', 403);
        }
    }

    private function run(callable $action): void
    {
        $this->authorizeWorkspace();
        $this->resetValidation();
        $this->notice = '';
        try {
            $action();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($key, implode(' ', $messages));
            }
        } catch (AmazonApiException $e) {
            app(CatalogService::class)->log($e->reason === 'RATE_LIMIT' ? 'rate_limit' : 'api_error', 'ERROR', $e->getMessage(), auth()->id());
            $this->addError('amazon', $e->getMessage());
        } catch (\JsonException) {
            $this->addError('amazon', 'Enter valid rule JSON.');
        } catch (QueryException|\InvalidArgumentException) {
            $this->addError('amazon', 'Amazon operation could not be completed. Check logs and retry.');
        }
    }

    public function search(): void
    {
        $this->run(function () {
            $this->selected = [];
            $this->preview = app(CatalogService::class)->search(['categoryId' => $this->categoryId, ...$this->filters]);
        });
    }

    public function import(): void
    {
        $this->run(function () {
            $r = app(CatalogService::class)->import(['batchId' => $this->preview['batchId'] ?? '', 'asins' => $this->selected]);
            $this->notice = count($r['imported']).' draft imports; '.count($r['duplicates']).' existing ASINs preserved.';
            $this->selected = [];
        });
    }

    public function exclude(): void
    {
        $this->run(function () {
            $r = app(CatalogService::class)->exclude(['batchId' => $this->preview['batchId'] ?? '', 'asins' => $this->selected]);
            $this->notice = count($r['excluded']).' ASINs excluded from future searches.';
            $this->selected = [];
        });
    }

    public function sync(): void
    {
        $this->run(function () {
            $r = app(CatalogService::class)->sync($this->syncIds);
            $this->notice = $r['synced'].' imports synchronized. Editorial fields and affiliate destinations preserved.';
            $this->syncIds = [];
        });
    }

    public function loadRule(): void
    {
        $this->run(function () {
            Gate::authorize('owner');
            $this->ruleJson = json_encode(app(CatalogService::class)->rule($this->categoryId), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        });
    }

    public function saveRule(): void
    {
        $this->run(function () {
            Gate::authorize('owner');
            $input = json_decode($this->ruleJson, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($input)) {
                throw new \JsonException;
            }app(CatalogService::class)->saveRule($input);
            $this->notice = 'Category rule saved.';
        });
    }

    public function unexclude(string $id): void
    {
        $this->run(function () use ($id) {
            Gate::authorize('owner');
            app(CatalogService::class)->unexclude($id);
            $this->notice = 'Exclusion removed.';
        });
    }

    public function render(): View
    {
        $this->authorizeWorkspace();
        $configured = app(CreatorsClient::class)->configured();
        $missing = [];
        foreach (['credential_id' => 'AMAZON_CREATOR_CREDENTIAL_ID', 'credential_secret' => 'AMAZON_CREATOR_CREDENTIAL_SECRET', 'version' => 'AMAZON_CREATOR_CREDENTIAL_VERSION', 'partner_tag' => 'AMAZON_PARTNER_TAG', 'marketplace' => 'AMAZON_MARKETPLACE'] as $key => $name) {
            $missing[$name] = trim((string) config('amazon.'.$key)) === '' ? 'Missing' : 'Set (value hidden)';
        }

        return view('livewire.admin.amazon-workspace', ['categories' => Category::orderBy('name')->get(['id', 'name', 'path']), 'products' => $this->tab === 'imported' ? Product::whereNotNull('amazonAsin')->orderByDesc('updatedAt')->paginate(30) : null, 'logs' => $this->tab === 'logs' ? AmazonLog::orderByDesc('createdAt')->paginate(50) : null, 'exclusions' => $this->tab === 'import-rules' ? AmazonExclusion::where('marketplace', config('amazon.marketplace'))->orderByDesc('createdAt')->limit(200)->get() : collect(), 'configured' => $configured, 'missing' => $missing]);
    }
}
