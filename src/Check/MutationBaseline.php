<?php

declare(strict_types=1);

namespace Pollora\Harness\Check;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * The scores of the source files of a branch, measured one file at a time, that `changed-relative` compares a change with
 * instead of measuring the base again.
 *
 * Measuring the base is half the cost of the relative gate: about seven minutes for a file of 46 mutants on the
 * framework. A scheduled job (`pollora-qa mutation-baseline`) measures each file of the branch a pull request targets
 * with the same Pest run the gate uses (`MutationRun::run($cwd, [$file])`, guards included) and stores the result; the
 * gate then measures only the change.
 *
 * Each entry is tied to the git blob of the file it measured. The gate uses a score only when the file on the base of
 * the change is that very blob: the tip of the branch is nearly always ahead of the cache, and a file edited since was
 * not measured. What a file's entry says:
 *
 * - `measured`: a score, with the mutants it rests on. Only a score `MutationMeasure` believed is stored as one.
 * - `empty`: Pest created no mutation in it (an interface).
 * - `unmeasured`: the run gave no score to believe (the tests fail, a guard refused it); the reason is kept.
 * - `pending`: listed, not measured yet (the job ran out of time before it).
 *
 * The file also lists every source file of the measured commit, measured or not. A file a change touches that the list
 * does not name did not exist when the cache was written: it is new, and held to `mutation.min`. A file the list names
 * without a usable score (`pending`, `unmeasured`, another blob) is measured on the base as before.
 */
final readonly class MutationBaseline
{
    /** Bumped when the meaning of a stored score changes: a file of another format is not used. */
    public const int FORMAT = 1;

    /** The branch the scheduled job pushes the file to, so that a pull request reads it from the repository, not from itself. */
    public const string STORE_BRANCH = 'harness/mutation-baseline';

    /** The name of the file on that branch. */
    public const string FILE = 'mutation-baseline.json';

    public const string MEASURED = 'measured';

    public const string EMPTY = 'empty';

    public const string UNMEASURED = 'unmeasured';

    public const string PENDING = 'pending';

    /**
     * @param  string  $commit  The commit whose files were listed
     * @param  string  $updated  When the job last wrote the file (ISO 8601, UTC)
     * @param  array<string, array{blob: string, state: string, score?: float, killed?: int, survived?: int, why?: string, measured_at?: string, seconds?: int}>  $files  By path, relative to the repository
     * @param  string|null  $started  When the run that listed these files began (ISO 8601, UTC): of two caches, the one whose run began last lists the files of the newest commit
     */
    public function __construct(
        public string $commit,
        public string $updated,
        public array $files,
        public ?string $started = null,
    ) {}

    /**
     * Reads a cache file.
     *
     * @return self|string The cache, or why it cannot be used
     */
    public static function read(string $path): self|string
    {
        if (! is_file($path)) {
            return sprintf('%s does not exist', $path);
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data)) {
            return sprintf('%s is not JSON', $path);
        }

        if (($data['format'] ?? null) !== self::FORMAT) {
            return sprintf('%s has format %s, this harness reads format %d', $path, json_encode($data['format'] ?? null), self::FORMAT);
        }

        if (! is_string($data['commit'] ?? null) || ! is_string($data['updated_at'] ?? null) || ! is_array($data['files'] ?? null)) {
            return sprintf('%s lacks commit, updated_at or files', $path);
        }

        $files = [];

        foreach ($data['files'] as $file => $entry) {
            if (! is_string($file) || ! is_array($entry) || ! is_string($entry['blob'] ?? null) || ! in_array($entry['state'] ?? null, [self::MEASURED, self::EMPTY, self::UNMEASURED, self::PENDING], true)) {
                return sprintf('%s has a malformed entry for %s', $path, is_string($file) ? $file : '?');
            }

            if ($entry['state'] === self::MEASURED && (! is_numeric($entry['score'] ?? null) || ! is_int($entry['killed'] ?? null) || ! is_int($entry['survived'] ?? null))) {
                return sprintf('%s has a measured entry without score, killed and survived for %s', $path, $file);
            }

            $files[$file] = array_filter([
                'blob' => $entry['blob'],
                'state' => $entry['state'],
                'score' => is_numeric($entry['score'] ?? null) ? (float) $entry['score'] : null,
                'killed' => is_int($entry['killed'] ?? null) ? $entry['killed'] : null,
                'survived' => is_int($entry['survived'] ?? null) ? $entry['survived'] : null,
                'why' => is_string($entry['why'] ?? null) ? $entry['why'] : null,
                'measured_at' => is_string($entry['measured_at'] ?? null) ? $entry['measured_at'] : null,
                'seconds' => is_int($entry['seconds'] ?? null) ? $entry['seconds'] : null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return new self($data['commit'], $data['updated_at'], $files, is_string($data['started_at'] ?? null) ? $data['started_at'] : null);
    }

    /**
     * Joins the caches several jobs, or several runs, wrote into one that loses no measure.
     *
     * The jobs of a sharded run each measure their own files and push as they go; a run that overlaps another (a manual
     * run next to the nightly one) may have measured the same files. So a push never replaces the cache with its own: it
     * is merged into what the branch holds, and the rule is the same whichever order the pushes arrive in.
     *
     * - The list of files and the commit are those of the cache whose run began last: its commit is the newest, and a
     *   file added since is listed. A file the others list and it does not (deleted since) is dropped.
     * - A file keeps the best entry any cache holds for the blob of that list: measured (or without mutant, or found
     *   unmeasurable) beats `pending`, and between two the more recent `measured_at` wins. An entry for another blob
     *   (the file was edited) is never used: a score belongs to the blob it measured.
     * - The date of the file is the latest of all.
     *
     * Nothing here shrinks the cache: for any file and blob, the result holds an entry at least as measured as every
     * input did.
     *
     * @param  list<self>  $caches  At least one
     */
    public static function merge(array $caches): self
    {
        $base = $caches[0];

        foreach ($caches as $cache) {
            if (strcmp($cache->started ?? $cache->updated, $base->started ?? $base->updated) > 0) {
                $base = $cache;
            }
        }

        $files = [];

        foreach ($base->files as $file => $entry) {
            $best = $entry;

            foreach ($caches as $cache) {
                $other = $cache->files[$file] ?? null;

                if ($other === null || $other['blob'] !== $entry['blob']) {
                    continue;
                }

                if (self::moreMeasured($other, $best)) {
                    $best = $other;
                }
            }

            $files[$file] = $best;
        }

        $updated = $base->updated;

        foreach ($caches as $cache) {
            if (strcmp($cache->updated, $updated) > 0) {
                $updated = $cache->updated;
            }
        }

        return new self($base->commit, $updated, $files, $base->started);
    }

    /**
     * Whether the cache lists the file at all, measured or not.
     */
    public function lists(string $file): bool
    {
        return isset($this->files[$file]);
    }

    /**
     * What the cache knows of a file whose blob on the base is `$blob`, as a measure the gate can judge with.
     *
     * @return MutationMeasure|null null when it has no usable score: not listed, pending, unmeasured, or another blob
     */
    public function measure(string $file, string $blob): ?MutationMeasure
    {
        $entry = $this->files[$file] ?? null;

        if ($entry === null || $entry['blob'] !== $blob) {
            return null;
        }

        return match ($entry['state']) {
            self::MEASURED => new MutationMeasure(MutationMeasure::MEASURED, (float) ($entry['score'] ?? 0.0), $entry['killed'] ?? 0, $entry['survived'] ?? 0),
            self::EMPTY => new MutationMeasure(MutationMeasure::EMPTY),
            default => null,
        };
    }

    /**
     * Why a listed file has no usable score, for the gate's line.
     */
    public function missReason(string $file, string $blob): string
    {
        $entry = $this->files[$file] ?? null;

        return match (true) {
            $entry === null => 'not in the cache',
            $entry['blob'] !== $blob => 'edited since the cache measured it',
            $entry['state'] === self::PENDING => 'not measured yet by the cache',
            default => 'the cache could not measure it ('.($entry['why'] ?? 'no reason').')',
        };
    }

    /**
     * Days since the job last wrote the file, null when its date cannot be read.
     */
    public function ageInDays(?DateTimeImmutable $now = null): ?float
    {
        $updated = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $this->updated);

        if (! $updated instanceof DateTimeImmutable) {
            return null;
        }

        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return ($now->getTimestamp() - $updated->getTimestamp()) / 86400;
    }

    /**
     * Counts of entries by state, for the job's summary.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [self::MEASURED => 0, self::EMPTY => 0, self::UNMEASURED => 0, self::PENDING => 0];

        foreach ($this->files as $entry) {
            $counts[$entry['state']]++;
        }

        return $counts;
    }

    /**
     * The file as written on the store branch.
     */
    public function toJson(): string
    {
        $files = $this->files;
        ksort($files);

        $header = ['format' => self::FORMAT, 'commit' => $this->commit, 'updated_at' => $this->updated];

        if ($this->started !== null) {
            $header['started_at'] = $this->started;
        }

        return json_encode([...$header, 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Whether an entry is better evidence than another for the same blob: a pending one is the worst, and between two
     * measured ones the latest wins.
     *
     * @param  array{blob: string, state: string, measured_at?: string}  $entry
     * @param  array{blob: string, state: string, measured_at?: string}  $than
     */
    private static function moreMeasured(array $entry, array $than): bool
    {
        if ($entry['state'] === self::PENDING) {
            return false;
        }

        if ($than['state'] === self::PENDING) {
            return true;
        }

        return strcmp($entry['measured_at'] ?? '', $than['measured_at'] ?? '') > 0;
    }
}
