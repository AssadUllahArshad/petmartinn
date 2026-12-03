<?php

namespace App\Domain\EvidenceIntake;

class IntakeStore
{
    private string $folder;

    private string $evidenceRoot;

    public function __construct(string $folder, string $evidenceRoot, private string $workflowMode = 'DEPLOYMENT_PREPARATION')
    {
        if (! str_starts_with($folder, '/') || ! str_starts_with($evidenceRoot, '/')) {
            throw new \InvalidArgumentException('Explicit absolute private directories required');
        }
        if (! in_array($workflowMode, ['LOCAL_DEVELOPMENT_COMPLETION', 'DEPLOYMENT_PREPARATION'], true)) {
            throw new \InvalidArgumentException('Unknown workflow mode');
        }
        $project = realpath(base_path());
        for ($parent = $project; $parent !== dirname($parent); $parent = dirname($parent)) {
            if (is_dir($parent.'/.git') || is_file($parent.'/.git')) {
                $project = $parent;
                break;
            }
        }
        $ancestor = $folder;
        while (! file_exists($ancestor) && $ancestor !== dirname($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        $ancestor = realpath($ancestor);
        if (! $ancestor || $ancestor === $project || $this->inside($project, $ancestor)) {
            throw new \InvalidArgumentException('Intake store must be outside repository and separate from originals');
        }
        if (! is_dir($folder) && ! mkdir($folder, 0700, true)) {
            throw new \RuntimeException('Cannot create private intake store');
        }
        $f = realpath($folder);
        $e = realpath($evidenceRoot);
        if (! $f || ! $e || ! is_dir($e) || $f === $project || $this->inside($project, $f) || $this->inside($f, $e) || $f === $e) {
            throw new \InvalidArgumentException('Intake store must be outside repository and separate from originals');
        }
        $this->folder = $f;
        $this->evidenceRoot = $e;
    }

    private function inside(string $root, string $path): bool
    {
        return str_starts_with($path, rtrim($root, '/').'/');
    }

    public function digest(string $value): string
    {
        return hash('sha256', $value);
    }

    private function json(mixed $value): string
    {
        return app(IntakePolicy::class)->json($value);
    }

    public function history(): array
    {
        $files = array_values(array_filter(scandir($this->folder), fn ($f) => preg_match('/^\d{8}\.json$/D', $f)));
        sort($files, SORT_STRING);
        $rows = [];
        $previous = null;
        foreach ($files as $index => $file) {
            if ($file !== str_pad((string) ($index + 1), 8, '0', STR_PAD_LEFT).'.json' || is_link($this->folder.'/'.$file)) {
                throw new \RuntimeException('Audit integrity failure');
            }
            $row = json_decode(file_get_contents($this->folder.'/'.$file), false, 512, JSON_THROW_ON_ERROR);
            if (! $row instanceof \stdClass || ! property_exists($row, 'previous_hash') || ! property_exists($row, 'event') || ! isset($row->event_sha256) || $row->previous_hash !== $previous || $this->digest($this->json($row->event)) !== $row->event_sha256) {
                throw new \RuntimeException('Audit integrity failure');
            }
            $previous = $this->digest($this->json($row));
            $rows[] = $row;
        }

        return $rows;
    }

    private function locked(callable $work): mixed
    {
        $path = $this->folder.'/.lock';
        $handle = @fopen($path, 'x');
        if (! $handle) {
            throw new \RuntimeException('Evidence store is locked');
        }
        chmod($path, 0600);
        try {
            return $work();
        } finally {
            fclose($handle);
            unlink($path);
        }
    }

    private function append(array $event): void
    {
        $rows = $this->history();
        $previous = $rows ? end($rows) : null;
        $record = ['previous_hash' => $previous ? $this->digest($this->json($previous)) : null, 'event_sha256' => $this->digest($this->json($event)), 'event' => $event];
        $path = $this->folder.'/'.str_pad((string) (count($rows) + 1), 8, '0', STR_PAD_LEFT).'.json';
        $handle = @fopen($path, 'x');
        if (! $handle) {
            throw new \RuntimeException('Evidence event already exists');
        }
        chmod($path, 0600);
        try {
            $raw = $this->json($record)."\n";
            $written = 0;
            while ($written < strlen($raw)) {
                $count = fwrite($handle, substr($raw, $written));
                if ($count === false || $count === 0) {
                    throw new \RuntimeException('Evidence write failed');
                }$written += $count;
            }fflush($handle);
        } finally {
            fclose($handle);
        }
    }

    private function file(mixed $file): string
    {
        $reference = data_get($file, 'reference');
        if (! is_string($reference) || str_contains($reference, "\0")) {
            throw new \InvalidArgumentException('Unsafe evidence reference');
        }
        $path = realpath(str_starts_with($reference, '/') ? $reference : $this->evidenceRoot.'/'.$reference);
        if (! $path || ! $this->inside($this->evidenceRoot, $path) || preg_match('/^\.env(?:\.|$)/', basename($path)) || ! is_file($path) || filesize($path) > 100 * 1024 * 1024) {
            throw new \InvalidArgumentException('Unsafe evidence reference');
        }
        if (! hash_equals((string) data_get($file, 'sha256'), hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Evidence changed / checksum mismatch');
        }

        return $path;
    }

    private function verifyFiles(array $record): void
    {
        foreach ($record['supporting_files'] as $file) {
            $this->file($file);
        }
    }

    public function receive(mixed $input, ?string $at = null): array
    {
        $at ??= now()->utc()->format('Y-m-d\TH:i:s.v\Z');

        return $this->locked(function () use ($input, $at) {
            $record = app(IntakePolicy::class)->receiveEvidence($input, $at);
            if (collect($this->history())->contains(fn ($row) => data_get($row, 'event.record.intake_id') === $record['intake_id'])) {
                throw new \InvalidArgumentException('Duplicate intake ID');
            }
            $this->verifyFiles($record);
            $this->append(['kind' => 'RECEIVED', 'record' => $record, 'audit' => ['previous_state' => null, 'new_state' => 'RECEIVED', 'action_id' => $record['action_id'], 'evidence_id' => $record['intake_id'], 'actor' => 'UNVERIFIED_SUBMISSION', 'timestamp' => $at, 'scope' => $record['scope'], 'reason' => 'Receipt only; self-declared identity is not authority']]);

            return $record;
        });
    }

    public function review(string $id, array $action, array $review, array $allActions, bool $allRequirementsVerified): array
    {
        return $this->locked(function () use ($id, $action, $review, $allActions, $allRequirementsVerified) {
            $rows = $this->history();
            $receipt = collect($rows)->first(fn ($r) => data_get($r, 'event.kind') === 'RECEIVED' && data_get($r, 'event.record.intake_id') === $id);
            if (! $receipt) {
                throw new \InvalidArgumentException('Unknown intake');
            }
            if (collect($rows)->contains(fn ($r) => data_get($r, 'event.kind') === 'REVIEWED' && data_get($r, 'event.record.intake_id') === $id)) {
                throw new \InvalidArgumentException('Review is immutable; supply a new intake for revised evidence');
            }
            $original = (array) $receipt->event->record;
            $this->verifyFiles($original);
            $policy = app(IntakePolicy::class);
            $result = $policy->assessEvidence($original, $action, $review);
            $state = function ($a) use ($rows) {
                $prior = collect($rows)->filter(fn ($r) => data_get($r, 'event.effect.action_id') === $a['action_id'] && (data_get($r, 'event.workflow_mode') ?? 'DEPLOYMENT_PREPARATION') === $this->workflowMode)->last();

                return data_get($prior, 'event.effect.new_state') ?? $a['status'];
            };
            $dependencies = $this->workflowMode === 'LOCAL_DEVELOPMENT_COMPLETION' ? array_values(array_filter($action['dependencies'], fn ($id) => $id !== 'production-library')) : $action['dependencies'];
            $effect = $policy->actionEffect($result, $action, ['complete' => $allRequirementsVerified && $original['evidence_type'] !== 'PRODUCTION_EXPORT', 'dependenciesResolved' => collect($dependencies)->every(function ($id) use ($allActions, $state) {
                $a = collect($allActions)->firstWhere('action_id', $id);

                return $a && $state($a) === 'RESOLVED';
            }), 'allCandidatesCovered' => count($action['candidate_ids']) === count($original['candidate_ids']) && ! array_diff($action['candidate_ids'], $original['candidate_ids'])]);
            $this->append(['kind' => 'REVIEWED', ...$result, 'effect' => $effect, 'workflow_mode' => $this->workflowMode, 'deferred_dependencies' => $this->workflowMode === 'LOCAL_DEVELOPMENT_COMPLETION' ? array_values(array_filter($action['dependencies'], fn ($id) => $id === 'production-library')) : []]);

            return ['result' => $result, 'effect' => $effect];
        });
    }

    public function reconcileExport(string $id, array $local): array
    {
        return $this->locked(function () use ($id, $local) {
            $review = collect($this->history())->filter(fn ($r) => data_get($r, 'event.kind') === 'REVIEWED' && data_get($r, 'event.record.intake_id') === $id)->last();
            $approved = data_get($review, 'event.record');
            if (! $approved || $approved->verification_status !== 'APPROVED_FOR_USE' || $approved->evidence_type !== 'PRODUCTION_EXPORT') {
                throw new \InvalidArgumentException('Reviewed export required');
            }
            $this->verifyFiles((array) $approved);
            $file = collect($approved->supporting_files)->first(fn ($f) => $f->format === 'JSON');
            if (! $file) {
                throw new \InvalidArgumentException('Read-only normalized JSON derivative required; never execute SQL/dump/documents');
            }
            $raw = file_get_contents($this->file($file));
            $snapshot = app(IntakePolicy::class)->reconciliationSnapshot(json_decode($raw, false, 512, JSON_THROW_ON_ERROR), $local, $this->digest($raw));
            $this->append(['kind' => 'PRODUCTION_RECONCILIATION_SNAPSHOT', 'intake_id' => $id, 'snapshot' => $snapshot, 'timestamp' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'operational_mutations' => false]);

            return $snapshot;
        });
    }
}
