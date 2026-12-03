<?php

namespace Tests\Feature;

use App\Domain\Editorial\PrivatePreviewService;
use Tests\TestCase;

class ProductOverrideTest extends TestCase
{
    public function test_explicit_editorial_overrides_match_source_and_preserve_untouched_tracking_bytes(): void
    {
        foreach (json_decode(file_get_contents(base_path('tests/Fixtures/product-override-vectors.json')), true) as $index => $vector) {
            $actual = app(PrivatePreviewService::class)->override($vector['product'], $vector['block']);
            $this->assertSame($vector['expected'], $actual, 'Override source vector '.$index);
            if (! array_key_exists('affiliateUrl', $vector['block'] ?? [])) {
                $this->assertSame($vector['product']['affiliateUrl'], $actual['affiliateUrl']);
            }
        }
    }
}
