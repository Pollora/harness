<?php

declare(strict_types=1);

use Pollora\Harness\Check\MutationBaseline;
use Pollora\Harness\Check\MutationBaselineUpdate;
use Pollora\Harness\Check\RelativeMutation;
use Pollora\Harness\Check\StepResult;
use Pollora\Harness\Config\HarnessConfig;
use Pollora\Harness\Config\InvalidConfig;
use Pollora\Harness\Config\MutationSettings;

require_once __DIR__.'/../Support/RelativeMutationFixture.php';

/**
 * A Pest run read from the marker of the file (`// killed=4 survived=1`, `// empty`, `// unwritable`, `// failing`),
 * without starting a process.
 *
 * @param  list<string>  $paths
 * @return array{score: float|null, summary: string, output: string, empty: bool, unwritable: bool}
 */
function baselineRun(string $cwd, array $paths): array
{
    $source = (string) @file_get_contents($cwd.'/'.$paths[0]);

    return match (true) {
        str_contains($source, '// empty') => ['score' => null, 'summary' => '0 tested', 'output' => '', 'empty' => true, 'unwritable' => false],
        str_contains($source, '// unwritable') => ['score' => null, 'summary' => '', 'output' => '', 'empty' => false, 'unwritable' => true],
        preg_match('/killed=(\d+) survived=(\d+)/', $source, $counts) === 1 => [
            'score' => round(100 * (int) $counts[1] / max(1, (int) $counts[1] + (int) $counts[2]), 2),
            'summary' => "{$counts[2]} untested, {$counts[1]} tested",
            'output' => '',
            'empty' => false,
            'unwritable' => false,
        ],
        default => ['score' => null, 'summary' => '', 'output' => 'Tests: 1 failed', 'empty' => false, 'unwritable' => false],
    };
}

/**
 * Builds the cache of the base commit (HEAD^1) of a fixture repository, as the scheduled job does on its branch.
 *
 * @param  list<string>|null  $only
 */
function baselineOfBase(string $root, ?array $only = null, ?MutationBaseline $previous = null, ?DateTimeImmutable $now = null): MutationBaseline
{
    $base = sys_get_temp_dir().'/pollora-baseline-'.bin2hex(random_bytes(4));
    relGit($root, ['worktree', 'add', '--detach', '--quiet', $base, 'HEAD^1']);

    try {
        $result = (new MutationBaselineUpdate($base, $previous, 60, 7, $only, baselineRun(...), now: $now === null ? null : static fn (): DateTimeImmutable => $now))->run();
    } finally {
        relGit($root, ['worktree', 'remove', '--force', $base]);
    }

    expect($result['baseline'])->toBeInstanceOf(MutationBaseline::class);

    return $result['baseline'];
}

/**
 * The relative gate with a cache, recording which side each Pest run measured.
 *
 * @param  list<string>|null  $calls
 */
function cachedGate(string $root, MutationBaseline|string|null $cache, ?array &$calls = null, array $options = []): StepResult
{
    $calls = [];
    $settings = MutationSettings::fromArray(['scope' => 'changed-relative', 'min' => 80, 'baseline' => ['branch' => 'develop'], ...$options], 'x.json');
    $runner = static function (string $cwd, array $paths) use (&$calls, $root): array {
        $calls[] = ($cwd === $root ? 'change' : 'base').' '.implode(',', $paths);

        return baselineRun($cwd, $paths);
    };

    return (new RelativeMutation($root, $settings, 'HEAD^1', $runner, cache: $cache))->run();
}

describe('the job that writes the cache', function (): void {
    it('lists every source file with its blob and measures each one alone', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => "<?php // empty\n", 'src/C.php' => "<?php // failing\n"], ['src/A.php' => relMarker(9, 1)]);
        $baseline = baselineOfBase($root);

        expect(array_keys($baseline->files))->toBe(['src/A.php', 'src/B.php', 'src/C.php'])
            ->and($baseline->files['src/A.php'])->toMatchArray(['state' => 'measured', 'score' => 80.0, 'killed' => 8, 'survived' => 2, 'blob' => relGit($root, ['rev-parse', 'HEAD^1:src/A.php'])])
            ->and($baseline->files['src/B.php']['state'])->toBe('empty')
            ->and($baseline->files['src/C.php']['state'])->toBe('unmeasured')
            ->and($baseline->files['src/C.php']['why'])->toContain('tests must pass')
            ->and($baseline->commit)->toBe(relGit($root, ['rev-parse', 'HEAD^1']));
    });

    it('keeps the scores of unchanged files and measures the edited ones again', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(5, 0)], ['src/B.php' => relMarker(4, 1)]);
        $first = baselineOfBase($root);
        // The next run happens on the change: B was edited, A was not
        $runs = [];
        $result = (new MutationBaselineUpdate($root, $first, 60, 7, runner: static function (string $cwd, array $paths) use (&$runs): array {
            $runs[] = $paths[0];

            return baselineRun($cwd, $paths);
        }))->run();

        expect($runs)->toBe(['src/B.php'])
            ->and($result['baseline']?->files['src/A.php'])->toBe($first->files['src/A.php'])
            ->and($result['baseline']?->files['src/B.php']['score'])->toBe(80.0);
    });

    it('measures the oldest scores again once nothing is new', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(5, 0)], ['src/README.md' => 'x']);
        $old = baselineOfBase($root, now: new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $runs = [];
        (new MutationBaselineUpdate($root, $old, 60, 7, runner: static function (string $cwd, array $paths) use (&$runs): array {
            $runs[] = $paths[0];

            return baselineRun($cwd, $paths);
        }))->run();

        expect($runs)->toBe(['src/A.php', 'src/B.php']);
    });

    it('leaves the files it has no time for pending, never scored', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(5, 0)], ['src/README.md' => 'x']);
        $time = 0.0;
        // Each pass takes 50 seconds of a budget of one minute: the second would overrun it
        $result = (new MutationBaselineUpdate($root, null, 1, 7, runner: static function (string $cwd, array $paths) use (&$time): array {
            $time += 50;

            return baselineRun($cwd, $paths);
        }, clock: static function () use (&$time): float {
            return $time;
        }))->run();

        expect($result['baseline']?->files['src/A.php']['state'])->toBe('measured')
            ->and($result['baseline']?->files['src/B.php'])->toBe(['blob' => relGit($root, ['rev-parse', 'HEAD:src/B.php']), 'state' => 'pending'])
            ->and(implode("\n", $result['lines']))->toContain('1 not measured yet');
    });

    it('measures only the files given, and still lists the others', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(5, 0)], ['src/README.md' => 'x']);
        $baseline = baselineOfBase($root, ['src/B.php', 'src/Gone.php']);

        expect($baseline->files['src/A.php']['state'])->toBe('pending')
            ->and($baseline->files['src/B.php']['state'])->toBe('measured')
            ->and($baseline->files)->not->toHaveKey('src/Gone.php');
    });

    it('writes nothing when Pest cannot write its mutants', function (): void {
        $root = relRepository(['src/A.php' => "<?php // unwritable\n"], ['src/README.md' => 'x']);
        $result = (new MutationBaselineUpdate($root, null, 60, 7, runner: baselineRun(...)))->run();

        expect($result['baseline'])->toBeNull()
            ->and(implode("\n", $result['lines']))->toContain('could not write its temporary mutation files');
    });

    it('refuses a suite that loads Patchwork without giving the stream wrapper back', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/README.md' => 'x']);
        relWrite($root, ['vendor/antecedent/patchwork/Patchwork.php' => '<?php']);
        $result = (new MutationBaselineUpdate($root, null, 60, 7, runner: static fn (): never => throw new LogicException('no run expected')))->run();

        expect($result['baseline'])->toBeNull()
            ->and(implode("\n", $result['lines']))->toContain('PEST_MUTATION_TESTING');
    });
});

describe('the cache file', function (): void {
    it('reads back what it writes', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/README.md' => 'x']);
        $baseline = baselineOfBase($root);
        $path = harnessTempDir().'/cache.json';
        file_put_contents($path, $baseline->toJson());

        expect(MutationBaseline::read($path))->toEqual($baseline);
    });

    it('says why a file cannot be used', function (string $contents, string $why): void {
        $path = harnessTempDir().'/cache.json';
        file_put_contents($path, $contents);

        expect(MutationBaseline::read($path))->toBeString()->toContain($why);
    })->with([
        'not JSON' => ['{', 'is not JSON'],
        'another format' => ['{"format": 2, "commit": "a", "updated_at": "b", "files": {}}', 'has format 2'],
        'no commit' => ['{"format": 1, "updated_at": "b", "files": {}}', 'lacks commit'],
        'unknown state' => ['{"format": 1, "commit": "a", "updated_at": "b", "files": {"src/A.php": {"blob": "x", "state": "great"}}}', 'malformed entry for src/A.php'],
        'a score without counts' => ['{"format": 1, "commit": "a", "updated_at": "b", "files": {"src/A.php": {"blob": "x", "state": "measured", "score": 90}}}', 'without score, killed and survived'],
    ]);

    it('says a missing file is missing', function (): void {
        expect(MutationBaseline::read('/nonexistent/cache.json'))->toContain('does not exist');
    });
});

describe('the relative gate with a cache', function (): void {
    it('fails when a changed file loses points against its cached score, without measuring the base', function (): void {
        $root = relRepository(['src/A.php' => relMarker(10, 0)], ['src/A.php' => relMarker(10, 0)."// edited\n"]);
        relWrite($root, ['src/A.php' => relMarker(7, 3)."// edited\n"]);
        relGit($root, ['commit', '-q', '-am', 'weaker', '--amend']);
        $result = cachedGate($root, baselineOfBase($root), $calls);

        expect($result->status)->toBe(StepResult::FAILED)
            ->and($result->detail)->toContain('70.00 % (7 caught of 10) on the change, 100.00 % (10 caught of 10) on the base: down 30 points')
            ->and($result->detail)->toContain('[base from the cache]')
            ->and($calls)->toBe(['change src/A.php']);
    });

    it('passes a change that keeps the cached score, with one pass', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/A.php' => relMarker(8, 2)."// a comment\n"]);
        $result = cachedGate($root, baselineOfBase($root), $calls);

        expect($result->status)->toBe(StepResult::PASSED, $result->detail)
            ->and($result->detail)->toContain('80.00 % (8 caught of 10) on the change, 80.00 % (8 caught of 10) on the base [base from the cache]')
            ->and($calls)->toBe(['change src/A.php']);
    });

    it('counts one pass for a file whose base score comes from the cache', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(8, 2)], ['src/A.php' => relMarker(8, 2)."// a\n", 'src/B.php' => relMarker(8, 2)."// b\n"]);
        $result = cachedGate($root, baselineOfBase($root), $calls, ['max_files' => 1]);

        expect($result->status)->toBe(StepResult::PASSED, $result->detail)
            ->and($calls)->toBe(['change src/A.php', 'change src/B.php']);
    });

    it('refuses a change the cache cannot bring under the cap, and sizes the run by hand without the cache', function (): void {
        $root = relRepository(
            ['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(8, 2), 'src/C.php' => relMarker(8, 2)],
            ['src/A.php' => relMarker(8, 2)."// a\n", 'src/B.php' => relMarker(8, 2)."// b\n", 'src/C.php' => relMarker(8, 2)."// c\n"],
        );
        $result = cachedGate($root, baselineOfBase($root), $calls, ['max_files' => 1]);

        expect($result->status)->toBe(StepResult::FAILED)
            ->and($result->detail)->toContain('they need up to 3 Pest passes (0 measured on the base and on the change, two passes each; 3 on the change only')
            ->and($result->detail)->toContain('  src/B.php (one pass: base from the mutation cache)')
            ->and($result->detail)->toContain('Without the cache every base is measured: 6 passes, so --mutation-max-files=3, and --mutation-max-minutes=45')
            ->and($calls)->toBe([]);
    });

    it('counts one pass for a file the cache does not list', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/README.md' => 'x']);
        $cache = baselineOfBase($root);
        relWrite($root, ['src/B.php' => relMarker(9, 1), 'src/C.php' => relMarker(9, 1)]);
        relGit($root, ['add', '-A']);
        relGit($root, ['commit', '-q', '-m', 'B and C arrive']);
        relWrite($root, ['src/B.php' => relMarker(9, 1)."// b\n", 'src/C.php' => relMarker(9, 1)."// c\n"]);
        relGit($root, ['commit', '-q', '-am', 'change']);
        $result = cachedGate($root, $cache, $calls, ['max_files' => 1]);

        expect($result->status)->toBe(StepResult::PASSED, $result->detail)
            ->and($calls)->toBe(['change src/B.php', 'change src/C.php']);
    });

    it('counts two passes for a file the cache lists without a usable score', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(8, 2)], ['src/A.php' => relMarker(8, 2)."// a\n", 'src/B.php' => relMarker(8, 2)."// b\n"]);
        $result = cachedGate($root, baselineOfBase($root, ['src/A.php']), $calls, ['max_files' => 1]);

        expect($result->status)->toBe(StepResult::FAILED)
            ->and($result->detail)->toContain('they need up to 3 Pest passes (1 measured on the base and on the change')
            ->and($calls)->toBe([]);
    });

    it('measures the base when the file was edited after the cache measured it', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/README.md' => 'x']);
        $cache = baselineOfBase($root, now: null);
        // The base moves on after the cache was written, then the change edits the file again
        relWrite($root, ['src/A.php' => relMarker(9, 1)]);
        relGit($root, ['commit', '-q', '-am', 'base moves']);
        relWrite($root, ['src/A.php' => relMarker(9, 1)."// change\n"]);
        relGit($root, ['commit', '-q', '-am', 'change']);
        $result = cachedGate($root, $cache, $calls);

        expect($calls)->toBe(['change src/A.php', 'base src/A.php'])
            ->and($result->detail)->toContain('[base measured: edited since the cache measured it]')
            ->and($result->status)->toBe(StepResult::PASSED);
    });

    it('measures the base of a file the cache listed but did not reach', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2), 'src/B.php' => relMarker(1, 0)], ['src/A.php' => relMarker(8, 2)."// c\n"]);
        $result = cachedGate($root, baselineOfBase($root, ['src/B.php']), $calls);

        expect($calls)->toBe(['change src/A.php', 'base src/A.php'])
            ->and($result->detail)->toContain('[base measured: not measured yet by the cache]');
    });

    it('holds a file the cache does not list to the minimum, as a new file', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/README.md' => 'x']);
        $cache = baselineOfBase($root);
        // B reaches the base after the cache was written
        relWrite($root, ['src/B.php' => relMarker(6, 4)]);
        relGit($root, ['add', '-A']);
        relGit($root, ['commit', '-q', '-m', 'B arrives']);
        relWrite($root, ['src/B.php' => relMarker(6, 4)."// c\n"]);
        relGit($root, ['commit', '-q', '-am', 'change']);
        $result = cachedGate($root, $cache, $calls);

        expect($result->status)->toBe(StepResult::FAILED)
            ->and($result->detail)->toContain('60.00 % (6 caught of 10) (new since the mutation cache of '.substr($cache->commit, 0, 12).') is below the minimum of 80 %')
            ->and($calls)->toBe(['change src/B.php']);
    });

    it('reports a stale cache and still uses it', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/A.php' => relMarker(8, 2)."// c\n"]);
        $result = cachedGate($root, baselineOfBase($root, now: new DateTimeImmutable('2026-01-01T00:00:00+00:00')), $calls);

        expect($result->status)->toBe(StepResult::PASSED)
            ->and($result->detail)->toMatch('/! The mutation cache is stale: written \d+ days ago, beyond mutation\.baseline\.max_age_days \(7\)/')
            ->and($calls)->toBe(['change src/A.php']);
    });

    it('measures every base when the cache cannot be used, and says why', function (): void {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['src/A.php' => relMarker(8, 2)."// c\n"]);
        $result = cachedGate($root, 'cache.json is not JSON', $calls);

        expect($calls)->toBe(['change src/A.php', 'base src/A.php'])
            ->and($result->detail)->toContain('The mutation cache cannot be used (cache.json is not JSON): every base is measured.');
    });
});

describe('the baseline settings', function (): void {
    it('reads the branch and its defaults, and writes back only what differs', function (): void {
        $settings = MutationSettings::fromArray(['scope' => 'changed-relative', 'baseline' => ['branch' => 'develop']], 'x.json');
        $custom = ['scope' => 'changed-relative', 'min' => 80, 'baseline' => ['branch' => 'develop', 'max_age_days' => 3, 'minutes' => 120]];

        expect([$settings->baselineBranch, $settings->baselineMaxAgeDays, $settings->baselineMinutes])->toBe(['develop', 7, 300])
            ->and($settings->toArray())->toBe(['scope' => 'changed-relative', 'baseline' => ['branch' => 'develop']])
            ->and(HarnessConfig::fromArray(['profile' => 'core', 'mutation' => $custom])->toArray()['mutation'])->toBe($custom)
            ->and($settings->withScope('changed-relative')->baselineBranch)->toBe('develop');
    });

    it('refuses a baseline it cannot use', function (mixed $baseline, string $message): void {
        expect(fn () => MutationSettings::fromArray(['scope' => 'changed-relative', 'baseline' => $baseline], 'x.json'))->toThrow(InvalidConfig::class, $message);
    })->with([
        'no branch' => [['max_age_days' => 3], 'mutation.baseline is'],
        'an option as branch' => [['branch' => '--upload-pack=x'], 'mutation.baseline is'],
        'a space in the branch' => [['branch' => 'my branch'], 'mutation.baseline is'],
        'zero days' => [['branch' => 'develop', 'max_age_days' => 0], 'mutation.baseline.max_age_days is "0"'],
        'beyond a job' => [['branch' => 'develop', 'minutes' => 400], 'mutation.baseline.minutes is "400"'],
    ]);
});
