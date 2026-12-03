<?php

namespace App\Domain\PilotGate;

use App\Domain\PreindexQa\QaPolicy;

class LaunchPolicy
{
    public const VERSION = 'pilot-gate-1.0.0';

    public function assessLaunch(array $input): array
    {
        $names = app(QaPolicy::class)->reference()['gateNames'];
        $unique = array_values(array_unique(array_column($input['gates'], 'gate')));
        $complete = count($unique) === count($names) && count($input['gates']) === count($names) && ! array_diff($names, $unique);
        $critical = array_values(array_filter($input['gates'], fn ($g) => $g['applicable'] && $g['criticality'] === 'CRITICAL' && ($g['status'] !== 'PASS' || ! count($g['evidence']))));
        $dataHeld = $input['qa_decision'] === 'HOLD_DATA' || collect($input['gates'])->contains(fn ($g) => $g['gate'] === 'DATA_GATE' && $g['status'] !== 'PASS');
        $flags = $input['publication_eligible'] && $input['index_eligible'] && $input['launch_eligible'];
        $blocked = ! $complete || count($critical) > 0 || $dataHeld || ! $flags;
        $state = $blocked ? ($input['long_term'] ? 'LONG_TERM_HOLD' : 'BLOCKED_CRITICAL') : (! $input['remaining_tasks'] ? 'LAUNCH_READY' : (collect($input['remaining_tasks'])->every(fn ($t) => $t['severity'] === 'MINOR' && $t['verified_noncritical'] && $t['narrow_scope']) ? 'NEAR_READY' : 'BLOCKED_MAJOR'));

        return ['candidate_id' => $input['candidate_id'], 'family' => $input['family'], 'state' => $state, 'critical_blocked' => $blocked, 'critical_nonpasses' => array_column($critical, 'gate'), 'gate_set_complete' => $complete, 'qa_decision' => $input['qa_decision'], 'READY_FOR_FINAL_QA' => ! $blocked, 'EDITORIAL_LAUNCH_READY' => $state === 'LAUNCH_READY', 'MONETIZATION_READY' => $input['monetization_eligible'], 'remaining_tasks' => $input['remaining_tasks'], 'public_actions_authorized' => false];
    }

    public function pilotDecision(array $candidates): array
    {
        $ready = array_values(array_filter($candidates, fn ($c) => $c['state'] === 'LAUNCH_READY'));
        $conditional = array_values(array_filter($candidates, fn ($c) => $c['state'] === 'NEAR_READY'));
        $cohort = $ready ? [$ready[0]['candidate_id']] : [];

        return ['decision' => $ready ? 'GO' : ($conditional ? 'CONDITIONAL_GO' : 'NO_GO'), 'PILOT_COHORT_SIZE' => count($cohort), 'cohort' => $cohort, 'conditional_preparation' => $ready ? [] : ($conditional ? [$conditional[0]['candidate_id']] : []), 'NO_PILOT_AUTHORIZED' => ! $cohort, 'public_actions_authorized' => false];
    }

    public function preparedRoute(bool $criticalContentBlocked, bool $controlsValid, bool $routeWorkVerified): string
    {
        return $criticalContentBlocked ? 'BLOCKED_BY_CONTENT' : (! $controlsValid ? 'BLOCKED_BY_INDEX_CONTROL' : ($routeWorkVerified ? 'READY' : 'NEEDS_ROUTE_WORK'));
    }

    public function futureSitemap(array $flags): bool
    {
        return $flags['public'] && $flags['index_eligible'] && $flags['canonical_preferred'] && $flags['status'] === 200 && ! $flags['noindex'] && ! $flags['redirect'];
    }
}
