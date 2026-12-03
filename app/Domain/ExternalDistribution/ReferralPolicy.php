<?php

namespace App\Domain\ExternalDistribution;

use App\Domain\Evidence\TruthPolicy;
use GuzzleHttp\Psr7\UriResolver;
use League\Uri\Uri;

class ReferralPolicy
{
    public function __construct(private Contracts $contracts) {}

    private function resolve(string $input, string $base): Uri
    {
        $root = Uri::new($base);
        if (! $root->getScheme() || ! $root->getHost()) {
            throw new \InvalidArgumentException('Absolute referral origin required');
        }
        $origin = $root->getScheme().'://'.$root->getHost().($root->getPort() ? ':'.$root->getPort() : '');

        return Uri::new((string) UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($origin.'/'), new \GuzzleHttp\Psr7\Uri($input)));
    }

    private function origin(Uri $uri): string
    {
        $port = $uri->getPort();

        return strtolower($uri->getScheme()).'://'.strtolower($uri->getHost()).($port !== null && ! ($uri->getScheme() === 'https' && $port === 443 || $uri->getScheme() === 'http' && $port === 80) ? ':'.$port : '');
    }

    public function cleanLanding(string $input, string $base = 'https://petsmartinn.com'): string
    {
        try {
            $root = Uri::new($base);
            $uri = $this->resolve($input, $base);
            $decoded = rawurldecode($uri->getPath());
            if ($this->origin($uri) !== $this->origin($root) || ! in_array($uri->getUserInfo(), [null, ''], true) || ! in_array($uri->getScheme(), ['http', 'https'], true) || ! mb_check_encoding($decoded, 'UTF-8') || preg_match('~^/(admin|api|go|_next|search)(/|$)~', $decoded) || preg_match('/[\r\n\t\\\\]/', $input)) {
                throw new \InvalidArgumentException('Use a normal owned editorial destination');
            }

            return preg_replace('~/$~', '', $uri->getPath()) ?: '/';
        } catch (\InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Use a normal owned editorial destination');
        }
    }

    private function campaign(mixed $raw): array
    {
        $c = $this->contracts->parse('externalCampaignSchema', $raw);
        $this->check($c['Petsmartinn_landing_page'] === $this->cleanLanding($c['Petsmartinn_landing_page']), 'Store a clean owned path without query or fragment');
        $this->check($c['tracking_parameters']['utm_campaign'] === $c['campaign_id'], 'Campaign identifier mismatch');
        $measured = collect(['referral_sessions', 'engaged_sessions', 'Petsmartinn_outbound_clicks', 'affiliate_clicks', 'conversion_value_if_available'])->contains(fn ($key) => $c[$key] !== null);
        $this->check(! $measured || $c['observed_at'] !== null, 'Measurements need a real observation date');
        $this->check($c['conversion_value_if_available'] === null || $c['conversion_attribution_supported'] && is_string($c['conversion_reporting_source']) && trim($c['conversion_reporting_source']) !== '', 'Conversion value needs authorized attributable merchant reporting');
        $this->check(! in_array($c['campaign_status'], ['PLANNED', 'READY'], true) || ! $measured && $c['publish_date'] === null, 'Unlaunched campaigns cannot contain publication or performance observations');
        $this->check($c['campaign_status'] !== 'LIVE' || $c['article_id'] !== null && $c['article_id'] !== '' && $c['publish_date'] !== null, 'LIVE requires an actual external article and publication date');

        return $c;
    }

    private function event(mixed $raw): array
    {
        $e = $this->contracts->parse('referralEventSchema', $raw);
        $this->check($e['landing_page'] === $this->cleanLanding($e['landing_page']), 'Store a clean owned path without query or fragment');
        $this->check($e['country'] === null || is_string($e['country_source']) && trim($e['country_source']) !== '', 'Country needs authorized analytics provenance; do not infer it');
        if ($e['type'] === 'AFFILIATE_CLICK') {
            $this->check($e['product_id'] !== null && $e['product_id'] !== '' && $e['affiliate_click_id'] !== null && $e['affiliate_click_id'] !== '', 'Affiliate event requires a real server click ID and product');
        } else {
            $this->check(in_array($e['affiliate_click_id'], [null, ''], true) && in_array($e['product_id'], [null, ''], true) && in_array($e['cta_position'], [null, ''], true), 'Session events cannot claim affiliate activity');
        }

        return $e;
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new \InvalidArgumentException($message);
        }
    }

    public function referralContext(string $url, ?string $referrer, string $userAgent, array $campaigns, string $base = 'https://petsmartinn.com'): array
    {
        $uri = $this->resolve($url, $base);
        $path = $this->cleanLanding($url, $base);
        $hostname = null;
        try {
            $r = Uri::new($referrer ?? '');
            if ($r->getHost() !== null && in_array($r->getScheme(), ['http', 'https'], true) && in_array($r->getUserInfo(), [null, ''], true)) {
                $hostname = strtolower($r->getHost());
            }
        } catch (\Throwable) {
        }
        $keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'];
        $params = array_fill_keys($keys, []);
        foreach (explode('&', $uri->getQuery() ?? '') as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            if (isset($params[$key])) {
                $params[$key][] = urldecode($value);
            }
        }
        $safe = collect($keys)->every(fn ($k) => count($params[$k]) <= 1 && (! $params[$k] || preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/D', $params[$k][0])));
        $c = $safe ? collect($campaigns)->first(fn ($c) => $c['campaign_id'] === ($params['utm_campaign'][0] ?? null) && $c['Petsmartinn_landing_page'] === $path && collect($keys)->every(fn ($k) => ! $params[$k] || $params[$k][0] === $c['tracking_parameters'][$k])) : null;

        return ['landing_page' => $path, 'referrer' => $hostname, 'external_host' => $c['host_id'] ?? null, 'external_article_id' => $c['article_id'] ?? null, 'external_campaign_id' => $c['campaign_id'] ?? null, 'attribution_basis' => $c ? 'REGISTERED_PARAMETER_CLAIM' : ($hostname ? 'REFERRER_ONLY_UNMATCHED' : 'UNKNOWN'), 'device' => preg_match('/ipad|tablet/i', $userAgent) ? 'tablet' : (preg_match('/mobile|iphone|android/i', $userAgent) ? 'mobile' : ($userAgent !== '' ? 'desktop' : 'unknown')), 'country' => null];
    }

    public function summarizeReferrals(mixed $campaignInput, array $input, array $verifiedClicks): array
    {
        $campaign = $this->campaign($campaignInput);
        $this->check($campaign['campaign_status'] === 'LIVE', 'Only a genuinely LIVE campaign can accept observations');
        $date = fn ($at) => app(TruthPolicy::class)->timestamp($at);
        $unique = [];
        foreach ($input as $item) {
            $e = $this->event($item);
            $this->check($e['campaign_id'] === $campaign['campaign_id'] && $e['landing_page'] === $campaign['Petsmartinn_landing_page'], 'Cross-campaign or landing mismatch');
            $this->check($date($e['observed_at']) >= $date($campaign['publish_date']), 'Observation precedes publication');
            $old = $unique[$e['event_id']] ?? null;
            $this->check($old === null || app(TruthPolicy::class)->canonical($old) === app(TruthPolicy::class)->canonical($e), 'Conflicting replay ID');
            $unique[$e['event_id']] = $e;
        }
        $events = array_values($unique);
        usort($events, fn ($a, $b) => $date($a['observed_at']) <=> $date($b['observed_at']));
        $sessions = $engaged = $clickIds = [];
        $clicks = array_column($verifiedClicks, null, 'id');
        foreach ($events as $e) {
            $time = $date($e['observed_at']);
            if ($e['type'] === 'REFERRAL_SESSION') {
                $this->check(! array_key_exists($e['session_id'], $sessions), 'Duplicate session with another event ID');
                $sessions[$e['session_id']] = $time;

                continue;
            }
            $started = $sessions[$e['session_id']] ?? null;
            $this->check($started !== null && $time - $started <= 30 * 60 * 1000, 'Orphan or expired session event');
            if ($e['type'] === 'ENGAGED_SESSION') {
                $engaged[$e['session_id']] = true;
            } else {
                $actual = $clicks[$e['affiliate_click_id']] ?? null;
                $this->check($actual !== null && $actual['productId'] === $e['product_id'], 'Affiliate click lacks matching server evidence');
                $clickIds[$e['affiliate_click_id']] = true;
            }
        }
        $observed = count($sessions) > 0;

        return ['referral_sessions' => $observed ? count($sessions) : null, 'engaged_sessions' => $observed ? count($engaged) : null, 'Petsmartinn_outbound_clicks' => $observed ? count($clickIds) : null, 'affiliate_clicks' => $observed ? count($clickIds) : null, 'conversion_value_if_available' => null, 'observation_scope' => 'Only affiliate outbound clicks joined to actual AffiliateClick IDs; general editorial exits are not instrumented.', 'engagement_definition' => 'Explicit engaged event after a deliberate decision interaction or 30 seconds active foreground time; collector not enabled.'];
    }

    public function externalPilotGate(array $gates, bool $directAffiliate): array
    {
        $required = ['HOST_POLICY_PASS', 'SURFACE_PASS', 'AUDIENCE_FIT_PASS', 'CONTENT_VALUE_PASS', 'PETSMARTINN_DESTINATION_PASS', 'DISCLOSURE_PASS', 'TRACKING_READY', ...($directAffiliate ? ['MERCHANT_SURFACE_PASS'] : [])];
        $blockers = array_values(array_filter($required, fn ($g) => ($gates[$g] ?? null) !== true));

        return ['pass' => ! $blockers, 'blockers' => $blockers];
    }
}
