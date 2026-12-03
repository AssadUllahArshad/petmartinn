<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_representative_public_requests_have_bounded_queries_and_memory_without_persistent_caching(): void
    {
        $rows = [];
        foreach (['/', '/reviews/ruffwear-front-range-harness', '/dogs/harnesses', '/search?q=ruffwear', '/api/search/suggestions?q=ruffwear'] as $path) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $memory = memory_get_usage(true);
            $start = hrtime(true);
            try {
                $this->get($path)->assertOk();
                $count = count(DB::getQueryLog());
                $delta = max(0, memory_get_usage(true) - $memory);
                $rows[] = ['path' => $path, 'queries' => $count, 'retainedMemoryDeltaBytes' => $delta, 'elapsedMs' => (hrtime(true) - $start) / 1000000];
                $this->assertLessThanOrEqual(50, $count, $path.' should not issue a query per corpus record');
                $this->assertLessThanOrEqual(67108864, $delta, $path.' retained memory exceeded the local corpus budget');
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        file_put_contents(base_path('.runtime/public-performance.json'), json_encode(['scope' => 'Local isolated database; development diagnostic, not production/Core Web Vitals', 'rows' => $rows], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
