<?php

namespace App\Console\Commands;

use App\Domain\Amazon\CacheExpiry;
use Illuminate\Console\Command;

class ExpireAmazonData extends Command
{
    protected $signature = 'amazon:expire';

    protected $description = 'Expire retained Amazon-managed catalog data without changing editorial content or affiliate destinations';

    public function handle(CacheExpiry $expiry): int
    {
        $this->components->info($expiry->expire().' expired Amazon products cleared.');

        return self::SUCCESS;
    }
}
