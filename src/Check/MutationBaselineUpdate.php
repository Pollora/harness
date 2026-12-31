<?php

declare(strict_types=1);

namespace Pollora\Harness\Check;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Pollora\Harness\Support\ChangedSources;

/**
 * One run of the job that keeps the mutation cache of a branch: `pollora-qa mutation-baseline`.
 *
 * A whole repository does not fit in one run (the framework: 666 source files at several minutes each), so the cache
 * fills over several runs, within a time budget, in this order:
 *
 * 1. the files new or edited since the previous cache, and those it never reached (`pending`);
 * 2. the files measured, or found unmeasurable, longer ago than `max_age_days`, oldest first, so that a score follows
 *    the tests and a file whose tests were fixed gets a score (one the tests cannot measure is not retried every run).
 *
 * Every file is measured as the gate measures a change: `MutationRun::run($cwd, [$file])`, with its guards (Pest
 * unable to write its mutants, the tests failing on unchanged code run as a mutant, no mutated source seen executed,
 * every mutant surviving). Only a score `MutationMeasure` believes is stored as a score. A repository that loads
 * Patchwork without giving the stream wrapper back to Pest is refused before any run, and a run Pest cannot write its
 * mutants in stops the job without writing anything.
 */
final class MutationBaselineUpdate
{
    /** @var Closure(string, list<string>): array{score: float|null, summary: string, output: string, empty: bool, unwritable: bool, unloaded?: string} */
    private readonly Closure $runner;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /** @var Closure(string): void */
    private readonly Closure $log;

    /** @var Closure(MutationBaseline): void */
    private readonly Closure $checkpoint;

    /** @var Closure(): void */
    private readonly Closure $cleanup;

    /**
     * @param  string  $cwd  The repository, checked out at the commit to measure (the tip of the branch)
     * @param  MutationBaseline|null  $previous  The cache the last run wrote; its scores are kept for the files whose blob did not change
     * @param  int  $minutes  Time budget: no pass is started that the passes so far say would end after it
     * @param  int  $maxAgeDays  A score older than this is measured again once the new files are done
     * @param  list<string>|null  $only  Measure these files only (a first fill, a pilot); every file is still listed
     * @param  (callable(string, list<string>): array{score: float|null, summary: string, output: string, empty: bool, unwritable: bool, unloaded?: string})|null  $runner  `MutationRun::run()` by default
     * @param  (callable(): float)|null  $clock  Seconds; `microtime(true)` by default
     * @param  (callable(): DateTimeImmutable)|null  $now  The date written in the file; now, in UTC, by default
     * @param  array{int, int}|null  $shard  `[n, of]`: measure only the files whose share is the n-th of `of` (1-based); every file is still listed
     * @param  (callable(string): void)|null  $log  Called with each progress line as it happens (nothing by default)
     * @param  (callable(MutationBaseline): void)|null  $checkpoint  Called with the cache so far after each file: the caller decides when to write and push it
     * @param  (callable(): void)|null  $cleanup  Called after each file: Pest's temporary mutants of a file are of no use to the next
     */
    public function __construct(
        private readonly string $cwd,
        private readonly ?MutationBaseline $previous,
        private readonly int $minutes,
        private readonly int $maxAgeDays,
        private readonly ?array $only = null,
        ?callable $runner = null,
        ?callable $clock = null,
        ?callable $now = null,
        private readonly ?array $shard = null,
        ?callable $log = null,
        ?callable $checkpoint = null,
        ?callable $cleanup = null,
    ) {
        $this->log = $log === null ? static function (string $line): void {} : Closure::fromCallable($log);
        $this->checkpoint = $checkpoint === null ? static function (MutationBaseline $baseline): void {} : Closure::fromCallable($checkpoint);
        $this->cleanup = $cleanup === null ? static function (): void {} : Closure::fromCallable($cleanup);
        $this->runner = $runner === null ? MutationRun::run(...) : Closure::fromCallable($runner);
        $this->clock = $clock === null ? static fn (): float => microtime(true) : Closure::fromCallable($clock);
        $this->now = $now === null ? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')) : Closure::fromCallable($now);
    }

    /**
     * Measures what the budget allows and returns the new cache, or why nothing could be written.
     *
     * @return array{baseline: MutationBaseline|null, lines: list<string>}
     */
    public function run(): array
    {
        $guard = RelativeMutation::patchworkGuard($this->cwd);

        if ($guard !== null) {
            return ['baseline' => null, 'lines' => [$guard]];
        }

        $commit = self::git($this->cwd, ['rev-parse', '--verify', 'HEAD']);
        $tree = self::git($this->cwd, ['ls-tree', '-r', '--full-tree', 'HEAD']);

        if ($commit === null || $tree === null) {
            return ['baseline' => null, 'lines' => ['git cannot read HEAD here: the cache needs the commit it measures.']];
        }

        $blobs = [];

        foreach (explode("\n", $tree) as $line) {
            if (preg_match('/^\d+ blob ([0-9a-f]+)\t(.+)$/', $line, $match) === 1) {
                $blobs[$match[2]] = $match[1];
            }
        }

        $prefix = self::git($this->cwd, ['rev-parse', '--show-prefix']) ?? '';
        $entries = [];

        foreach (ChangedSources::all($this->cwd) as $file) {
            $blob = $blobs[$prefix.$file] ?? null;

            // A file git does not track is not on the branch a pull request compares with
            if ($blob === null) {
                continue;
            }

            $kept = $this->previous?->files[$file] ?? null;
            $entries[$file] = $kept !== null && $kept['blob'] === $blob ? $kept : ['blob' => $blob, 'state' => MutationBaseline::PENDING];
        }

        $queue = $this->queue($entries);
        $startedAt = ($this->now)()->format(DateTimeInterface::ATOM);
        $started = ($this->clock)();
        $seconds = [];
        $measured = 0;
        $total = count($queue);

        ($this->log)(sprintf('Queue: %d file(s) to measure%s, budget %d min.', $total, $this->shard === null ? '' : sprintf(' (share %d of %d)', $this->shard[0], $this->shard[1]), $this->minutes));

        foreach ($queue as $file) {
            $elapsed = ($this->clock)() - $started;
            $average = $seconds === [] ? 0.0 : array_sum($seconds) / count($seconds);

            if ($elapsed + $average > $this->minutes * 60) {
                break;
            }

            $before = ($this->clock)();
            $measure = MutationMeasure::fromRun(($this->runner)($this->cwd, [$file]));
            $took = ($this->clock)() - $before;
            $seconds[] = $took;

            if ($measure->state === MutationMeasure::ENVIRONMENT) {
                return ['baseline' => null, 'lines' => [$measure->why, 'Nothing was written: a score measured here could not be believed.']];
            }

            $entries[$file] = $this->entry($entries[$file]['blob'], $measure, (int) round($took));
            $measured++;

            // The files done so far stay on record whatever happens next, and the next file starts from a clean directory
            ($this->cleanup)();
            ($this->log)(self::progress($measured, $total, $file, $entries[$file], $took));
            ($this->checkpoint)(new MutationBaseline($commit, ($this->now)()->format(DateTimeInterface::ATOM), $entries, $startedAt));

            if ($measured % 10 === 0 && $measured < $total) {
                $average = array_sum($seconds) / count($seconds);
                ($this->log)(sprintf('  -- %d measured, %d left in this run, about %s at %d s a file.', $measured, $total - $measured, self::duration((int) round($average * ($total - $measured))), (int) round($average)));
            }
        }

        $baseline = new MutationBaseline($commit, ($this->now)()->format(DateTimeInterface::ATOM), $entries, $startedAt);
        $counts = $baseline->counts();

        return ['baseline' => $baseline, 'lines' => [
            sprintf('  Measured %d of the %d files queued in %s s (budget %d min), at %s.', $measured, count($queue), number_format(($this->clock)() - $started, 0, '.', ''), $this->minutes, substr($commit, 0, 12)),
            sprintf('  %d source files: %d with a score, %d without mutant, %d unmeasured, %d not measured yet.', count($entries), $counts[MutationBaseline::MEASURED], $counts[MutationBaseline::EMPTY], $counts[MutationBaseline::UNMEASURED], $counts[MutationBaseline::PENDING]),
        ]];
    }

    /**
     * The files to measure, in order.
     *
     * @param  array<string, array{blob: string, state: string, score?: float, killed?: int, survived?: int, why?: string, measured_at?: string, seconds?: int}>  $entries
     * @return list<string>
     */
    private function queue(array $entries): array
    {
        if ($this->only !== null) {
            return array_values(array_filter($this->only, fn (string $file): bool => isset($entries[$file]) && $this->inShare($file)));
        }

        $pending = [];
        $old = [];
        $limit = ($this->now)()->getTimestamp() - $this->maxAgeDays * 86400;

        foreach ($entries as $file => $entry) {
            $at = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $entry['measured_at'] ?? '');
            $timestamp = $at instanceof DateTimeImmutable ? $at->getTimestamp() : 0;

            match (true) {
                $entry['state'] === MutationBaseline::PENDING => $pending[] = $file,
                $timestamp < $limit => $old[$file] = $timestamp,
                default => null,
            };
        }

        asort($old);

        return array_values(array_filter([...$pending, ...array_keys($old)], fn (string $file): bool => $this->inShare($file)));
    }

    /**
     * Whether a file belongs to the share this run measures: a function of its path alone, so that every job of a
     * sharded run takes the same files whatever the order of the queue, and the shares never overlap.
     */
    private function inShare(string $file): bool
    {
        return $this->shard === null || crc32($file) % $this->shard[1] === $this->shard[0] - 1;
    }

    /**
     * One progress line: what was measured, how long it took, what it scored.
     *
     * @param  array{blob: string, state: string, score?: float, killed?: int, survived?: int, why?: string}  $entry
     */
    private static function progress(int $done, int $total, string $file, array $entry, float $took): string
    {
        $what = match ($entry['state']) {
            MutationBaseline::MEASURED => sprintf('%s %% (%d killed, %d survived)', number_format($entry['score'] ?? 0.0, 2, '.', ''), $entry['killed'] ?? 0, $entry['survived'] ?? 0),
            MutationBaseline::EMPTY => 'no mutant',
            default => 'unmeasured: '.strtok($entry['why'] ?? 'no reason', "\n"),
        };

        return sprintf('[%d/%d] %s  %s  %d s', $done, $total, $file, $what, (int) round($took));
    }

    private static function duration(int $seconds): string
    {
        return sprintf('%d h %02d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    /**
     * The cache entry of one measure.
     *
     * @return array{blob: string, state: string, score?: float, killed?: int, survived?: int, why?: string, measured_at?: string, seconds?: int}
     */
    private function entry(string $blob, MutationMeasure $measure, int $seconds): array
    {
        $at = ($this->now)()->format(DateTimeInterface::ATOM);

        return match ($measure->state) {
            MutationMeasure::MEASURED => ['blob' => $blob, 'state' => MutationBaseline::MEASURED, 'score' => $measure->score ?? 0.0, 'killed' => $measure->killed, 'survived' => $measure->survived, 'measured_at' => $at, 'seconds' => $seconds],
            MutationMeasure::EMPTY => ['blob' => $blob, 'state' => MutationBaseline::EMPTY, 'measured_at' => $at, 'seconds' => $seconds],
            default => ['blob' => $blob, 'state' => MutationBaseline::UNMEASURED, 'why' => $measure->why, 'measured_at' => $at, 'seconds' => $seconds],
        };
    }

    /**
     * What a git command prints, trimmed; null when it fails.
     *
     * @param  list<string>  $arguments
     */
    private static function git(string $cwd, array $arguments): ?string
    {
        $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);

        if (! is_resource($process)) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 ? trim($output) : null;
    }
}
