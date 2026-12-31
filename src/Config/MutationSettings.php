<?php

declare(strict_types=1);

namespace Pollora\Harness\Config;

/**
 * What `.harness.json` says about mutation testing under its `mutation` key.
 *
 * Two shapes exist. By default (`scope: "all"`, or no `mutation` key) `check --mutation` mutates the whole
 * repository and compares its score with the ratchet's `msi`, a number that may only go up. A repository whose
 * mutation run is too long for a pull request's CI (the framework) declares `scope: "changed"` instead: the run
 * mutates only the source files the change touches and the score of those files must reach a fixed `min`.
 *
 * That minimum is a threshold, not a ratchet: the score of some files says nothing about the score of the next
 * pull request's files, so it is never recorded, tightened or compared with `ratchet.msi`.
 *
 * `scope: "added"` goes one step further for a repository whose existing files score unevenly: only the files the
 * change adds are mutated and held to `min`, so a change never fails on a mutant that was already alive in a file it
 * only edits.
 *
 * ```json
 * "mutation": { "scope": "added", "min": 80 }
 * ```
 *
 * `scope: "changed-relative"` is the one that also holds the files a change EDITS: each modified file is measured
 * on the base and on the change, and the change must not lower its score by more than `tolerance` points. A new
 * file is still held to `min`. The run is two Pest passes per file whose base is measured and one per file measured
 * on the change only (added, or whose base score comes from the cache): it may take `2 × max_files` passes, so a
 * change of `max_files` files always fits, and `max_minutes` caps its time. A file with fewer than `min_mutants`
 * mutants is listed, not judged.
 *
 * ```json
 * "mutation": { "scope": "changed-relative", "min": 80, "tolerance": 2, "min_mutants": 5, "max_files": 3, "max_minutes": 15 }
 * ```
 *
 * `baseline` lets `changed-relative` read the score of the base from a cache instead of measuring it: a scheduled job
 * measures the files of `branch` (the branch pull requests target) within `minutes`, the cache is reported stale past
 * `max_age_days`, and scores older than that are measured again first. See `Check\MutationBaseline`.
 *
 * ```json
 * "mutation": { "scope": "changed-relative", "min": 80, "baseline": { "branch": "develop", "max_age_days": 7, "minutes": 300 } }
 * ```
 *
 * The same job can be tuned: `shards` splits a run into that many parallel jobs, each measuring a stable share of the
 * files; `processes` caps the workers of Pest's `--parallel` (Pest uses one per core without it); `checkpoint_minutes`
 * is the interval at which the partial cache is pushed while a job measures.
 */
final readonly class MutationSettings
{
    /** Mutate the whole repository and feed the ratchet's `msi`. */
    public const string ALL = 'all';

    /** Mutate the files a change touches and hold their score to `min`. */
    public const string CHANGED = 'changed';

    /** Mutate only the files a change adds and hold their score to `min`; the files it modifies are not mutated. */
    public const string ADDED = 'added';

    /** Measure each modified file on the base and on the change, and refuse a drop beyond `tolerance`; new files are held to `min`. */
    public const string RELATIVE = 'changed-relative';

    /** Every scope `mutation.scope` and `--mutation-scope` accept. */
    public const array SCOPES = [self::ALL, self::CHANGED, self::ADDED, self::RELATIVE];

    /**
     * Points a file's score may lose between the base and the change before `changed-relative` refuses it.
     *
     * A score moves without any change to the code: a mutant that loops until Pest's timeout counts as killed or not
     * depending on the load of the machine (89.18 % and 90.53 % on the same code, 1.35 points). 2 points absorbs that,
     * and is one mutant out of 50: a file with fewer mutants sees every mutant it loses (1 out of 8 is 12.5 points).
     */
    public const float DEFAULT_TOLERANCE = 2.0;

    /**
     * Mutants a file needs, on the base and on the change, to be judged by `changed-relative`. A file below it is
     * listed as too small to judge and neither fails nor counts as green; 8 mutants are judged, 3 are not.
     */
    public const int DEFAULT_MIN_MUTANTS = 5;

    /**
     * Files `changed-relative` measures on both sides at most: a change may take `2 ×` this many Pest passes, a file
     * measured on the change only (added, or base from the cache) taking one. A change that needs more fails, saying
     * so, instead of measuring some of them.
     */
    public const int DEFAULT_MAX_FILES = 3;

    /** Minutes `changed-relative` may spend measuring; the run stops before a pass it expects to overrun, and fails. */
    public const int DEFAULT_MAX_MINUTES = 15;

    /**
     * The score a limited run (`changed` or `added`) is held to when nothing says otherwise: neither `mutation.min`
     * nor a figure the caller chose. Deliberately low. Mutation scores are measured on whole files and the files of a
     * repository score unevenly (51 % to 100 % in the framework), so a high default would fail pull requests for
     * mutants they did not write; 50 % still catches a file whose tests barely notice a change.
     */
    public const float PULL_REQUEST_MINIMUM = 50.0;

    /** Days after which the cache of base scores is reported stale, and a score in it is measured again. */
    public const int DEFAULT_BASELINE_MAX_AGE_DAYS = 7;

    /** Minutes one run of the cache job may spend measuring (a GitHub job stops at 360). */
    public const int DEFAULT_BASELINE_MINUTES = 300;

    /** Jobs the cache run is split into: one measures every file. */
    public const int DEFAULT_BASELINE_SHARDS = 1;

    /** Most jobs a cache run may be split into (a matrix holds 256; more would only multiply the setup of each). */
    public const int MAX_BASELINE_SHARDS = 16;

    /** Minutes between two pushes of the partial cache while the job measures, so that a stopped runner costs one file and a few minutes. */
    public const int DEFAULT_BASELINE_CHECKPOINT_MINUTES = 20;

    /**
     * @param  'all'|'changed'|'added'|'changed-relative'  $scope  What `check --mutation` mutates
     * @param  float|null  $min  Score (percent, 0 to 100) the changed files must reach; null only reports it. Meaningful for `changed`, `added` and, for new files, `changed-relative`
     * @param  float  $tolerance  `changed-relative`: points a modified file's score may lose (0 to 100)
     * @param  int  $minMutants  `changed-relative`: mutants a file needs on the base and on the change to be judged (at least 1)
     * @param  int  $maxFiles  `changed-relative`: files measured on both sides at most, i.e. `2 ×` this many Pest passes (at least 1)
     * @param  int  $maxMinutes  `changed-relative`: minutes spent measuring at most (at least 1)
     * @param  string|null  $baselineBranch  `changed-relative`: the branch whose per-file scores a scheduled job caches; null without a cache
     * @param  int  $baselineMaxAgeDays  Days after which the cache is reported stale and a score in it is measured again (at least 1)
     * @param  int  $baselineMinutes  Minutes one run of the cache job may spend measuring (1 to 330)
     * @param  int|null  $baselineProcesses  Workers of Pest's `--parallel` while the cache job measures; null leaves Pest's own choice (one per core)
     * @param  int  $baselineShards  Jobs the cache run is split into (1 to 16); each measures a stable share of the files
     * @param  int  $baselineCheckpointMinutes  Minutes between two pushes of the partial cache (1 to 120)
     */
    public function __construct(
        public string $scope = self::ALL,
        public ?float $min = null,
        public float $tolerance = self::DEFAULT_TOLERANCE,
        public int $minMutants = self::DEFAULT_MIN_MUTANTS,
        public int $maxFiles = self::DEFAULT_MAX_FILES,
        public int $maxMinutes = self::DEFAULT_MAX_MINUTES,
        public ?string $baselineBranch = null,
        public int $baselineMaxAgeDays = self::DEFAULT_BASELINE_MAX_AGE_DAYS,
        public int $baselineMinutes = self::DEFAULT_BASELINE_MINUTES,
        public ?int $baselineProcesses = null,
        public int $baselineShards = self::DEFAULT_BASELINE_SHARDS,
        public int $baselineCheckpointMinutes = self::DEFAULT_BASELINE_CHECKPOINT_MINUTES,
    ) {}

    /**
     * @throws InvalidConfig
     */
    public static function fromArray(mixed $data, string $path): self
    {
        if (! is_array($data)) {
            return new self;
        }

        $scope = $data['scope'] ?? self::ALL;

        if (! in_array($scope, self::SCOPES, true)) {
            throw InvalidConfig::unknownMutationScope($path, $scope);
        }

        $min = $data['min'] ?? null;

        if ($min !== null && (! is_int($min) && ! is_float($min) || $min < 0 || $min > 100)) {
            throw InvalidConfig::invalidMutationMinimum($path, $min);
        }

        $tolerance = $data['tolerance'] ?? self::DEFAULT_TOLERANCE;

        if (! is_int($tolerance) && ! is_float($tolerance) || $tolerance < 0 || $tolerance > 100) {
            throw InvalidConfig::invalidMutationOption($path, 'tolerance', $tolerance, 'a number of points between 0 and 100');
        }

        $counts = [];

        foreach (['min_mutants' => self::DEFAULT_MIN_MUTANTS, 'max_files' => self::DEFAULT_MAX_FILES, 'max_minutes' => self::DEFAULT_MAX_MINUTES] as $key => $default) {
            $value = $data[$key] ?? $default;

            if (! is_int($value) || $value < 1) {
                throw InvalidConfig::invalidMutationOption($path, $key, $value, 'a whole number, at least 1');
            }

            $counts[$key] = $value;
        }

        $baseline = $data['baseline'] ?? null;
        $branch = null;
        $maxAge = self::DEFAULT_BASELINE_MAX_AGE_DAYS;
        $minutes = self::DEFAULT_BASELINE_MINUTES;
        $processes = null;
        $shards = self::DEFAULT_BASELINE_SHARDS;
        $checkpoint = self::DEFAULT_BASELINE_CHECKPOINT_MINUTES;

        if ($baseline !== null) {
            if (! is_array($baseline) || ! is_string($baseline['branch'] ?? null) || preg_match('#^[A-Za-z0-9._/-]+$#', $baseline['branch']) !== 1 || str_starts_with($baseline['branch'], '-')) {
                throw InvalidConfig::invalidMutationOption($path, 'baseline', $baseline, 'an object whose "branch" names the branch pull requests target, such as {"branch": "develop"}');
            }

            $branch = $baseline['branch'];
            $maxAge = $baseline['max_age_days'] ?? $maxAge;
            $minutes = $baseline['minutes'] ?? $minutes;

            if (! is_int($maxAge) || $maxAge < 1) {
                throw InvalidConfig::invalidMutationOption($path, 'baseline.max_age_days', $maxAge, 'a whole number of days, at least 1');
            }

            if (! is_int($minutes) || $minutes < 1 || $minutes > 330) {
                throw InvalidConfig::invalidMutationOption($path, 'baseline.minutes', $minutes, 'a whole number of minutes, from 1 to 330 (a GitHub job stops at 360)');
            }

            $processes = $baseline['processes'] ?? null;
            $shards = $baseline['shards'] ?? $shards;
            $checkpoint = $baseline['checkpoint_minutes'] ?? $checkpoint;

            if ($processes !== null && (! is_int($processes) || $processes < 1 || $processes > 64)) {
                throw InvalidConfig::invalidMutationOption($path, 'baseline.processes', $processes, 'a whole number of workers, from 1 to 64');
            }

            if (! is_int($shards) || $shards < 1 || $shards > self::MAX_BASELINE_SHARDS) {
                throw InvalidConfig::invalidMutationOption($path, 'baseline.shards', $shards, 'a whole number of jobs, from 1 to '.self::MAX_BASELINE_SHARDS);
            }

            if (! is_int($checkpoint) || $checkpoint < 1 || $checkpoint > 120) {
                throw InvalidConfig::invalidMutationOption($path, 'baseline.checkpoint_minutes', $checkpoint, 'a whole number of minutes, from 1 to 120');
            }
        }

        return new self($scope, $min === null ? null : (float) $min, (float) $tolerance, $counts['min_mutants'], $counts['max_files'], $counts['max_minutes'], $branch, $maxAge, $minutes, $processes, $shards, $checkpoint);
    }

    /**
     * The settings for one run whose scope the command line chose (`check --mutation-scope=`), which wins over `.harness.json`.
     *
     * A limited scope keeps `mutation.min` when the file sets one and otherwise falls back to
     * `PULL_REQUEST_MINIMUM`, so that choosing the scope never leaves the run without a threshold. `all` keeps
     * the settings as they are: the whole-repository run is compared with the ratchet, not with `min`.
     *
     * @param  'all'|'changed'|'added'|'changed-relative'  $scope
     */
    public function withScope(string $scope): self
    {
        return new self($scope, $scope === self::ALL ? $this->min : ($this->min ?? self::PULL_REQUEST_MINIMUM), $this->tolerance, $this->minMutants, $this->maxFiles, $this->maxMinutes, $this->baselineBranch, $this->baselineMaxAgeDays, $this->baselineMinutes, $this->baselineProcesses, $this->baselineShards, $this->baselineCheckpointMinutes);
    }

    /**
     * The settings for one run by hand whose cost limits the command line lifted (`check --mutation-max-files=`,
     * `--mutation-max-minutes=`), which win over `.harness.json`. A null limit keeps the file's.
     *
     * The reusable workflow never passes them: a pull request cannot raise the cap it is held to.
     */
    public function withLimits(?int $maxFiles, ?int $maxMinutes): self
    {
        return new self($this->scope, $this->min, $this->tolerance, $this->minMutants, $maxFiles ?? $this->maxFiles, $maxMinutes ?? $this->maxMinutes, $this->baselineBranch, $this->baselineMaxAgeDays, $this->baselineMinutes, $this->baselineProcesses, $this->baselineShards, $this->baselineCheckpointMinutes);
    }

    /**
     * Whether a `--mutation-scope` value names a scope.
     *
     * @phpstan-assert-if-true 'all'|'changed'|'added'|'changed-relative' $scope
     */
    public static function isScope(string $scope): bool
    {
        return in_array($scope, self::SCOPES, true);
    }

    /**
     * Whether `check --mutation` is limited to the files the change touches.
     */
    public function changedOnly(): bool
    {
        return $this->scope === self::CHANGED;
    }

    /**
     * Whether `check --mutation` is limited to the files the change adds.
     */
    public function addedOnly(): bool
    {
        return $this->scope === self::ADDED;
    }

    /**
     * Whether `check --mutation` compares the score of each modified file with its score on the base.
     */
    public function relative(): bool
    {
        return $this->scope === self::RELATIVE;
    }

    /**
     * Whether `check --mutation` mutates only some files of the change (`changed`, `added` or `changed-relative`), not the repository.
     */
    public function limited(): bool
    {
        return $this->changedOnly() || $this->addedOnly() || $this->relative();
    }

    /**
     * @return array<string, int|float|string|array<string, int|string>>|null null when nothing differs from the default; the `changed-relative` options only when they differ from their defaults
     */
    public function toArray(): ?array
    {
        if (! $this->limited() && $this->min === null && $this->baselineBranch === null) {
            return null;
        }

        return array_filter([
            'scope' => $this->scope,
            'min' => $this->min === null ? null : self::compact($this->min),
            'tolerance' => $this->tolerance === self::DEFAULT_TOLERANCE ? null : self::compact($this->tolerance),
            'min_mutants' => $this->minMutants === self::DEFAULT_MIN_MUTANTS ? null : $this->minMutants,
            'max_files' => $this->maxFiles === self::DEFAULT_MAX_FILES ? null : $this->maxFiles,
            'max_minutes' => $this->maxMinutes === self::DEFAULT_MAX_MINUTES ? null : $this->maxMinutes,
            'baseline' => $this->baselineBranch === null ? null : array_filter([
                'branch' => $this->baselineBranch,
                'max_age_days' => $this->baselineMaxAgeDays === self::DEFAULT_BASELINE_MAX_AGE_DAYS ? null : $this->baselineMaxAgeDays,
                'minutes' => $this->baselineMinutes === self::DEFAULT_BASELINE_MINUTES ? null : $this->baselineMinutes,
                'processes' => $this->baselineProcesses,
                'shards' => $this->baselineShards === self::DEFAULT_BASELINE_SHARDS ? null : $this->baselineShards,
                'checkpoint_minutes' => $this->baselineCheckpointMinutes === self::DEFAULT_BASELINE_CHECKPOINT_MINUTES ? null : $this->baselineCheckpointMinutes,
            ], static fn (mixed $value): bool => $value !== null),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * A whole number as an int, so that `80.0` is written `80`.
     */
    private static function compact(float $value): int|float
    {
        return $value === floor($value) ? (int) $value : $value;
    }
}
