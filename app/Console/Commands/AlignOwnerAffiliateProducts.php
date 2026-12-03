<?php

namespace App\Console\Commands;

use App\Domain\Affiliate\OwnerAlignment;
use App\Models\AdminUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

class AlignOwnerAffiliateProducts extends Command
{
    protected $signature = 'affiliate:align-owner-products {--apply : Apply the explicitly authorized pinned batch} {--repair-consistency : Repair stale references without reapplying product approvals}';

    protected $description = 'Apply the 30 November owner-authorized URL-preserving product alignment exactly once';

    public function handle(OwnerAlignment $alignment): int
    {
        $plan = $alignment->plan();
        if (! $this->option('apply') && ! $this->option('repair-consistency')) {
            $this->line(json_encode(['mode' => 'READ_ONLY_PLAN', 'products' => count($plan['expectedUrls']), 'corrections' => count($plan['corrections']), 'unresolved' => $plan['unresolved'], 'urlsChanged' => 0]));

            return self::SUCCESS;
        }
        $owners = AdminUser::where('role', 'OWNER')->where('active', true)->get();
        if ($owners->count() !== 1) {
            $this->error('A unique active owner is required; no data was changed.');

            return self::FAILURE;
        }
        Auth::setUser($owners->first());
        $this->line(json_encode($this->option('repair-consistency') ? $alignment->repairConsistency($owners->first()) : $alignment->apply($owners->first()), JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
