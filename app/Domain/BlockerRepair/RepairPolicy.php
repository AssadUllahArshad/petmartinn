<?php

namespace App\Domain\BlockerRepair;

use App\Domain\Evidence\TruthPolicy;

class RepairPolicy
{
    public const VERSION = 'blocker-repair-1.0.2';

    public function receiptPass(?array $receipt, string $key, string $asOf): bool
    {
        if (! $receipt) {
            return false;
        }
        $url = parse_url($receipt['url']);
        $at = app(TruthPolicy::class)->timestamp($asOf);
        $observed = app(TruthPolicy::class)->timestamp($receipt['observed_at']);

        return $url !== false && strtolower($url['scheme'] ?? '') === 'https' && in_array(strtolower($url['host'] ?? ''), ['ruffwear.com', 'ruffwear.reamaze.com'], true) && $receipt['sourceType'] === 'MANUFACTURER' && $receipt['http_status'] === 200 && $receipt['model_match'] === true && preg_match('/^[a-f0-9]{64}$/D', $receipt['sha256']) === 1 && $observed !== null && $at !== null && $observed <= $at && ($receipt['verification'][$key] ?? null) === true;
    }

    public function comparisonState(array $a, array $b): string
    {
        return $a['conflict'] || $b['conflict'] ? 'CONFLICT' : (($a['value'] ?? null) === null || ($b['value'] ?? null) === null ? 'UNKNOWN' : 'VERIFIED');
    }

    public function resolveResearchGap(bool $before, bool $verified, bool $applicable = true): string
    {
        return ! $applicable ? 'NOT_REQUIRED_FOR_THIS_PAGE' : (! $before ? 'ALREADY_SUPPORTED' : ($verified ? 'CLOSED_RESEARCH_ONLY' : 'STILL_HOLD'));
    }

    public function readinessAfterRepair(array $flags): string
    {
        return $flags['long_term'] ? 'LONG_TERM_HOLD' : ($flags['remaining_nonhuman_critical'] > 0 ? 'BLOCKED_CRITICAL' : (! $flags['editorial_approved'] || ! $flags['owner_approved'] ? 'RESEARCH_COMPLETE_EDITOR_NEEDED' : ($flags['final_checks_pass'] ? 'READY_FOR_FINAL_QA' : 'NEAR_READY_AFTER_HUMAN_ACTION')));
    }

    public function closureCounts(array $rows): array
    {
        $before = collect($rows)->where('before_gap', true)->count();
        $closed = collect($rows)->filter(fn ($r) => $r['before_gap'] && $r['status'] === 'CLOSED_RESEARCH_ONLY')->count();

        return ['before' => $before, 'closed' => $closed, 'remaining' => $before - $closed];
    }
}
