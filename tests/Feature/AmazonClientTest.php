<?php

namespace Tests\Feature;

use App\Domain\Amazon\CreatorsClient;
use App\Domain\Amazon\Normalizer;
use App\Exceptions\AmazonApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AmazonClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['amazon.mock' => false, 'amazon.credential_id' => 'fixture-client', 'amazon.credential_secret' => 'fixture-secret', 'amazon.version' => '3.1', 'amazon.partner_tag' => 'fixture-20', 'amazon.marketplace' => 'www.amazon.com']);
        Cache::flush();
        RateLimiter::clear('amazon:creators:global');
        Sleep::fake(true, true);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        $this->travelBack();
        parent::tearDown();
    }

    private function item(): array
    {
        return ['asin' => 'B0ZZZZZZZ1', 'detailPageURL' => 'https://www.amazon.com/dp/B0ZZZZZZZ1?tag=fixture-20&tag=second-20', 'itemInfo' => ['title' => ['displayValue' => 'Synthetic test product'], 'features' => ['displayValues' => ['Fixture feature']]], 'offersV2' => ['listings' => [['isBuyBoxWinner' => true, 'price' => ['money' => ['amount' => 12.5, 'currency' => 'USD']], 'availability' => ['type' => 'Now']]]], 'images' => ['primary' => ['large' => ['url' => 'https://m.media-amazon.com/fixture.jpg']]]];
    }

    public function test_client_uses_documented_oauth_headers_and_preserves_exact_returned_tracking(): void
    {
        Http::fake(['https://api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fixture-token', 'expires_in' => 3600]), 'https://creatorsapi.amazon/catalog/v1/getItems' => Http::response(['itemsResult' => ['items' => [$this->item()]]])]);
        $result = app(CreatorsClient::class)->get(['B0ZZZZZZZ1']);
        $this->assertSame($this->item()['detailPageURL'], $result['items'][0]['affiliateUrl']);
        $this->assertSame(12.5, $result['items'][0]['price']);
        $this->assertNull($result['items'][0]['rating']);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.amazon.com/auth/o2/token' && $r['scope'] === 'creatorsapi::default' && $r['client_id'] === 'fixture-client');
        Http::assertSent(fn ($r) => $r->url() === 'https://creatorsapi.amazon/catalog/v1/getItems' && $r->hasHeader('Authorization', 'Bearer fixture-token') && $r->hasHeader('x-marketplace', 'www.amazon.com') && $r['partnerTag'] === 'fixture-20' && $r['itemIds'] === ['B0ZZZZZZZ1']);
        $key = 'amazon:token:'.hash('sha256', 'fixture-client:fixture-secret:3.1');
        $this->assertStringNotContainsString('fixture-token', Cache::get($key));
    }

    public function test_unauthorized_token_is_refreshed_once_then_request_retried(): void
    {
        Http::fake(['https://api.amazon.com/auth/o2/token' => Http::sequence()->push(['access_token' => 'first-token', 'expires_in' => 3600])->push(['access_token' => 'second-token', 'expires_in' => 3600]), 'https://creatorsapi.amazon/catalog/v1/getItems' => Http::sequence()->push([], 401)->push(['itemsResult' => ['items' => [$this->item()]]])]);
        $result = app(CreatorsClient::class)->get(['B0ZZZZZZZ1']);
        $this->assertCount(1, $result['items']);
        Http::assertSentCount(4);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer second-token'));
    }

    public function test_rate_limit_retries_are_bounded_and_do_not_fabricate_results(): void
    {
        Http::fake(['https://api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fixture-token', 'expires_in' => 3600]), 'https://creatorsapi.amazon/catalog/v1/getItems' => Http::response([], 429, ['Retry-After' => '1'])]);
        $calls = 0;
        try {
            app(CreatorsClient::class)->get(['B0ZZZZZZZ1'], function () use (&$calls) {
                $calls++;
            });
            $this->fail('Expected bounded rate-limit exception.');
        } catch (AmazonApiException $e) {
            $this->assertSame('RATE_LIMIT', $e->reason);
            $this->assertSame(429, $e->httpStatus);
            $this->assertSame(3, $calls);
            Http::assertSentCount(4);
        }
    }

    public function test_unconfigured_or_mock_mode_never_makes_live_http_requests(): void
    {
        config(['amazon.mock' => true]);
        try {
            app(CreatorsClient::class)->get(['B0ZZZZZZZ1']);
            $this->fail('Expected configuration refusal.');
        } catch (AmazonApiException $e) {
            $this->assertSame('NOT_CONFIGURED', $e->reason);
        }Http::assertNothingSent();
    }

    public function test_normalizer_rejects_wrong_marketplace_and_unsafe_images_and_omits_map_price(): void
    {
        $normalizer = app(Normalizer::class);
        $item = $this->item();
        $item['detailPageURL'] = 'https://evil.invalid/dp/B0ZZZZZZZ1';
        $this->assertNull($normalizer->item($item, 'www.amazon.com'));
        $item = $this->item();
        $item['offersV2']['listings'][0]['violatesMAP'] = true;
        $item['images']['primary']['large']['url'] = 'https://evil.invalid/pixel';
        $result = $normalizer->item($item, 'www.amazon.com');
        $this->assertNull($result['price']);
        $this->assertNull($result['image']);
        $this->assertSame([], $result['images']);
        $this->expectException(\UnexpectedValueException::class);
        $normalizer->response(['errors' => [['message' => 'Synthetic test error']]], 'www.amazon.com', 'get');
    }
}
