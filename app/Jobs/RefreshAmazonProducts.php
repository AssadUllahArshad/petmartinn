<?php

namespace App\Jobs;

use App\Domain\Amazon\CatalogService;
use App\Models\AdminUser;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Auth;

class RefreshAmazonProducts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public int $uniqueFor = 3600;

    public function __construct(public array $productIds, public string $adminId, public string $marketplace, public bool $mock)
    {
        $this->onQueue('amazon');
    }

    public function uniqueId(): string
    {
        $ids = $this->productIds;
        sort($ids);

        return hash('sha256', json_encode([$ids, $this->marketplace, $this->mock]));
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('amazon-catalog-refresh'))->releaseAfter(30)->expireAfter(240)];
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(CatalogService $service): void
    {
        if (config('amazon.scheduled_refresh_enabled') !== true || config('amazon.marketplace') !== $this->marketplace || config('amazon.mock') !== $this->mock) {
            return;
        }$admin = AdminUser::find($this->adminId);
        if (! $admin || ! $admin->active || $admin->role !== 'OWNER') {
            return;
        }$prior = Auth::user();
        try {
            Auth::setUser($admin);
            $service->sync($this->productIds);
        } finally {
            if ($prior) {
                Auth::setUser($prior);
            } else {
                Auth::forgetGuards();
            }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        logger()->error('Scheduled Amazon refresh failed', ['exception_type' => $exception ? get_class($exception) : null, 'products' => count($this->productIds)]);
    }
}
