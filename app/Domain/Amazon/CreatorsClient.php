<?php

namespace App\Domain\Amazon;

use App\Exceptions\AmazonApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

class CreatorsClient
{
    private const RESOURCES = ['itemInfo.title', 'itemInfo.byLineInfo', 'itemInfo.features', 'images.primary.large', 'images.variants.large', 'browseNodeInfo.browseNodes', 'browseNodeInfo.browseNodes.ancestor', 'browseNodeInfo.browseNodes.salesRank', 'offersV2.listings.price', 'offersV2.listings.availability', 'offersV2.listings.isBuyBoxWinner'];

    private function tokenKey(): string
    {
        return 'amazon:token:'.hash('sha256', config('amazon.credential_id').':'.config('amazon.credential_secret').':'.config('amazon.version'));
    }

    public function configured(): bool
    {
        foreach (['credential_id', 'credential_secret', 'version', 'partner_tag', 'marketplace'] as $key) {
            if (! is_string(config('amazon.'.$key)) || trim(config('amazon.'.$key)) === '') {
                return false;
            }
        }

        return array_key_exists(config('amazon.version'), config('amazon.token_endpoints')) && in_array(config('amazon.marketplace'), config('amazon.marketplaces'), true);
    }

    private function token(): string
    {
        if (! $this->configured()) {
            throw new AmazonApiException('NOT_CONFIGURED');
        }$key = $this->tokenKey();
        $cached = Cache::get($key);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (\Throwable) {
                Cache::forget($key);
            }
        }

        return Cache::lock($key.':lock', 20)->block(20, function () use ($key) {
            $cached = Cache::get($key);
            if (is_string($cached)) {
                return Crypt::decryptString($cached);
            }
            try {
                $response = Http::acceptJson()->asJson()->withUserAgent('Agent/PetsmartinnAmazonFinder')->connectTimeout(5)->timeout(15)->withoutRedirecting()->post(config('amazon.token_endpoints')[config('amazon.version')], ['grant_type' => 'client_credentials', 'client_id' => config('amazon.credential_id'), 'client_secret' => config('amazon.credential_secret'), 'scope' => 'creatorsapi::default']);
            } catch (ConnectionException) {
                throw new AmazonApiException('NETWORK_ERROR');
            }
            if (! $response->successful()) {
                throw new AmazonApiException($response->status() === 429 ? 'RATE_LIMIT' : 'AUTH_ERROR', $response->status() === 429 ? 429 : 502);
            }$body = $response->json();
            $token = data_get($body, 'access_token');
            $seconds = data_get($body, 'expires_in');
            if (! is_string($token) || $token === '' || (! is_int($seconds) && ! is_float($seconds)) || ! is_finite((float) $seconds) || $seconds <= 0) {
                throw new AmazonApiException('AUTH_ERROR', 502);
            }if ($seconds > 60) {
                Cache::put($key, Crypt::encryptString($token), (int) min($seconds - 60, 3540));
            }

            return $token;
        });
    }

    public function call(string $operation, array $payload, ?callable $onRateLimit = null): array
    {
        if (! in_array($operation, ['searchItems', 'getItems'], true)) {
            throw new \InvalidArgumentException('Unsupported catalog operation.');
        }if (config('amazon.mock') || ! $this->configured()) {
            throw new AmazonApiException('NOT_CONFIGURED');
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (! RateLimiter::attempt('amazon:creators:global', 1, fn () => true, 1)) {
                Sleep::for(1100)->milliseconds();
                if (! RateLimiter::attempt('amazon:creators:global', 1, fn () => true, 1)) {
                    throw new AmazonApiException('RATE_LIMIT', 429);
                }
            }
            $token = $this->token();
            try {
                $response = Http::acceptJson()->asJson()->withToken($token)->withHeaders(['x-marketplace' => config('amazon.marketplace')])->withUserAgent('Agent/PetsmartinnAmazonFinder')->connectTimeout(5)->timeout(15)->withoutRedirecting()->post('https://creatorsapi.amazon/catalog/v1/'.$operation, [...$payload, 'marketplace' => config('amazon.marketplace'), 'partnerTag' => config('amazon.partner_tag'), 'resources' => self::RESOURCES]);
            } catch (ConnectionException) {
                throw new AmazonApiException('NETWORK_ERROR');
            }
            if ($response->status() === 401 && $attempt === 0) {
                Cache::forget($this->tokenKey());

                continue;
            }
            if ($response->status() === 429) {
                $onRateLimit && $onRateLimit();
                if ($attempt < 2) {
                    $seconds = $response->header('Retry-After');
                    Sleep::for(is_numeric($seconds) && (float) $seconds > 0 ? (int) min((float) $seconds * 1000, 5000) : 1000 * 2 ** $attempt)->milliseconds();

                    continue;
                }throw new AmazonApiException('RATE_LIMIT', 429);
            }
            if ($response->serverError() && $attempt < 2) {
                Sleep::for(1000 * 2 ** $attempt)->milliseconds();

                continue;
            }
            if (! $response->successful() || ! is_array($response->json())) {
                throw new AmazonApiException('API_ERROR', 502);
            }
            try {
                return app(Normalizer::class)->response($response->json(), config('amazon.marketplace'), $operation === 'searchItems' ? 'search' : 'get');
            } catch (\UnexpectedValueException) {
                throw new AmazonApiException('API_ERROR', 502);
            }
        }
        throw new AmazonApiException('API_ERROR', 502);
    }

    public function get(array $asins, ?callable $onRateLimit = null): array
    {
        if (count($asins) < 1 || count($asins) > 10 || collect($asins)->contains(fn ($id) => ! is_string($id) || ! preg_match('/^[A-Z0-9]{10}$/D', $id))) {
            throw new \InvalidArgumentException('Retrieve between one and ten valid ASINs.');
        }

        return $this->call('getItems', ['itemIds' => $asins, 'itemIdType' => 'ASIN'], $onRateLimit);
    }

    public function search(array $rule, string $keywords, int $count, ?callable $onRateLimit = null): array
    {
        if ($count < 1 || $count > 100) {
            throw new \InvalidArgumentException('Search count must be between 1 and 100.');
        }$items = [];
        $errors = 0;
        for ($page = 1; $page <= ceil($count / 10); $page++) {
            $result = $this->call('searchItems', ['keywords' => $keywords, 'searchIndex' => $rule['searchIndex'], ...(! empty($rule['browseNodeId']) ? ['browseNodeId' => $rule['browseNodeId']] : []), 'itemCount' => 10, 'itemPage' => $page, 'sortBy' => 'Relevance'], $onRateLimit);
            $items = [...$items, ...$result['items']];
            $errors += $result['partialErrors'];
            if (count($result['items']) < 10) {
                break;
            }
        }

        return ['items' => $items, 'partialErrors' => $errors];
    }
}
