<?php

declare(strict_types=1);

use Pollora\Harness\Check\MutationBaseline;
use Pollora\Harness\Check\MutationBaselinePublisher;
use Pollora\Harness\Check\MutationBaselineUpdate;
use Pollora\Harness\Check\MutationRun;
use Pollora\Harness\Check\RelativeMutation;
use Pollora\Harness\Check\StepResult;
use Pollora\Harness\Config\HarnessConfig;
use Pollora\Harness\Config\InvalidConfig;
use Pollora\Harness\Config\MutationSettings;
use Pollora\Harness\Console\Commands\MutationBaselineCommand;
use Pollora\Harness\Console\Commands\MutationBaselinePublishCommand;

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

/**
 * A repository of six measurable files, each with a different score, and the cache of its tip written with a given runner.
 */
function sixFiles(): string
{
    $files = [];

    foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $index => $name) {
        $files["src/{$name}.php"] = relMarker(5 + $index, 5 - $index);
    }

    return relRepository($files, ['README.md' => 'x']);
}

describe('a run that is stopped in the middle', function (): void {
    it('has recorded every file it had measured, one at a time', function (): void {
        $root = sixFiles();
        $checkpoints = [];
        $runs = 0;
        $stopped = static function (string $cwd, array $paths) use (&$runs): array {
            if (++$runs === 4) {
                // The runner is stopped while the fourth file is being measured
                throw new RuntimeException('The runner has received a shutdown signal');
            }

            return baselineRun($cwd, $paths);
        };

        expect(function () use ($root, $stopped, &$checkpoints): void {
            (new MutationBaselineUpdate($root, null, 600, 7, runner: $stopped, checkpoint: static function (MutationBaseline $baseline) use (&$checkpoints): void {
                $checkpoints[] = $baseline;
            }))->run();
        })->toThrow(RuntimeException::class);

        // One checkpoint per file measured, the last holding the three files measured before the stop
        expect($checkpoints)->toHaveCount(3);
        $last = $checkpoints[2];
        $states = array_map(static fn (array $entry): string => $entry['state'], $last->files);

        expect(array_values($states))->toBe(['measured', 'measured', 'measured', 'pending', 'pending', 'pending'])
            ->and($checkpoints[0]->counts()['measured'])->toBe(1)
            ->and($last->started)->not->toBeNull();
    });

    it('resumes from the partial cache and measures what is left only', function (): void {
        $root = sixFiles();
        $partial = null;
        $runs = 0;

        try {
            (new MutationBaselineUpdate($root, null, 600, 7, runner: static function (string $cwd, array $paths) use (&$runs): array {
                if (++$runs === 3) {
                    throw new RuntimeException('shutdown');
                }

                return baselineRun($cwd, $paths);
            }, checkpoint: static function (MutationBaseline $baseline) use (&$partial): void {
                $partial = $baseline;
            }))->run();
        } catch (RuntimeException) {
        }

        // The partial file goes through the file the job writes, as the next run reads it
        $path = harnessTempDir().'/partial.json';
        file_put_contents($path, $partial?->toJson());
        $previous = MutationBaseline::read($path);
        expect($previous)->toBeInstanceOf(MutationBaseline::class);

        $measured = [];
        $result = (new MutationBaselineUpdate($root, $previous, 600, 7, runner: static function (string $cwd, array $paths) use (&$measured): array {
            $measured[] = $paths[0];

            return baselineRun($cwd, $paths);
        }))->run();

        expect($measured)->toBe(['src/C.php', 'src/D.php', 'src/E.php', 'src/F.php'])
            ->and($result['baseline']?->counts())->toBe(['measured' => 6, 'empty' => 0, 'unmeasured' => 0, 'pending' => 0])
            ->and($result['baseline']?->files['src/A.php'])->toBe($previous->files['src/A.php']);
    });

    it('tells which file it has measured, what it scored and how long is left', function (): void {
        $root = sixFiles();
        $lines = [];
        (new MutationBaselineUpdate($root, null, 600, 7, runner: baselineRun(...), log: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }))->run();

        expect($lines[0])->toBe('Queue: 6 file(s) to measure, budget 600 min.')
            ->and($lines[1])->toStartWith('[1/6] src/A.php  50.00 % (5 killed, 5 survived)  ')
            ->and($lines[6])->toStartWith('[6/6] src/F.php  100.00 % (10 killed, 0 survived)')
            ->and(implode("\n", $lines))->not->toContain('-- ');
    });

    it('sums up every ten files, with what is left', function (): void {
        $files = [];

        foreach (range(1, 12) as $number) {
            $files[sprintf('src/F%02d.php', $number)] = relMarker(5, 5);
        }

        $root = relRepository($files, ['README.md' => 'x']);
        $lines = [];
        (new MutationBaselineUpdate($root, null, 600, 7, runner: baselineRun(...), log: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }))->run();

        $recap = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, '  -- ')));

        expect($recap)->toHaveCount(1)->and($recap[0])->toStartWith('  -- 10 measured, 2 left in this run, about 0 h 00 min at 0 s a file.');
    });

    it('clears what Pest wrote for a file before the next one starts', function (): void {
        $root = sixFiles();
        $directory = $root.'/vendor/pestphp/pest-plugin-mutate/.temp/mutations';
        mkdir($directory.'/nested', 0o777, true);
        file_put_contents($directory.'/abc.php', '<?php');
        file_put_contents($directory.'/nested/def.php', '<?php');

        MutationRun::clearTemporaryMutants($root);

        expect(is_dir($directory))->toBeTrue()->and(glob($directory.'/*'))->toBe([])
            ->and(MutationRun::temporaryDirectoryWritable($root))->toBeTrue();
    });
});

describe('a run split into shares', function (): void {
    it('gives each file to one share, the same one whatever the order of the queue', function (): void {
        $root = sixFiles();
        $seen = [];

        foreach ([1, 2, 3] as $share) {
            $measured = [];
            $result = (new MutationBaselineUpdate($root, null, 600, 7, runner: static function (string $cwd, array $paths) use (&$measured): array {
                $measured[] = $paths[0];

                return baselineRun($cwd, $paths);
            }, shard: [$share, 3]))->run();
            $seen[$share] = $measured;

            // Every file is listed by every share, measured or not
            expect(array_keys($result['baseline']?->files ?? []))->toHaveCount(6);
        }

        $all = array_merge(...array_values($seen));
        sort($all);

        expect($all)->toBe(['src/A.php', 'src/B.php', 'src/C.php', 'src/D.php', 'src/E.php', 'src/F.php'])
            ->and(array_unique($all))->toHaveCount(6)
            ->and(crc32('src/A.php') % 3 + 1)->toBe(array_search('src/A.php', $seen[1], true) !== false ? 1 : (array_search('src/A.php', $seen[2], true) !== false ? 2 : 3));
    });

    it('also restricts the files named by hand to its share', function (): void {
        $root = sixFiles();
        $measured = [];
        (new MutationBaselineUpdate($root, null, 600, 7, only: ['src/A.php', 'src/B.php', 'src/C.php', 'src/D.php'], runner: static function (string $cwd, array $paths) use (&$measured): array {
            $measured[] = $paths[0];

            return baselineRun($cwd, $paths);
        }, shard: [1, 2]))->run();

        expect($measured)->each->toBeIn(['src/A.php', 'src/B.php', 'src/C.php', 'src/D.php'])
            ->and(count($measured))->toBeLessThan(4);
    });
});

describe('merging the caches several jobs wrote', function (): void {
    function entryOf(string $blob, string $state, ?string $at = null, ?float $score = null): array
    {
        return array_filter(['blob' => $blob, 'state' => $state, 'measured_at' => $at, 'score' => $score, 'killed' => $score === null ? null : 1, 'survived' => $score === null ? null : 1], static fn (mixed $value): bool => $value !== null);
    }

    it('keeps every measure either cache holds for the files of the list', function (): void {
        $one = new MutationBaseline('c1', '2026-12-31T10:00:00+00:00', ['a' => entryOf('x', 'measured', '2026-12-31T10:00:00+00:00', 80.0), 'b' => entryOf('y', 'pending')], '2026-12-31T09:00:00+00:00');
        $two = new MutationBaseline('c1', '2026-12-31T10:30:00+00:00', ['a' => entryOf('x', 'pending'), 'b' => entryOf('y', 'measured', '2026-12-31T10:30:00+00:00', 60.0)], '2026-12-31T09:00:00+00:00');

        $merged = MutationBaseline::merge([$one, $two]);

        expect($merged->files['a']['state'])->toBe('measured')->and($merged->files['a']['score'])->toBe(80.0)
            ->and($merged->files['b']['state'])->toBe('measured')->and($merged->files['b']['score'])->toBe(60.0)
            ->and($merged->updated)->toBe('2026-12-31T10:30:00+00:00');
    });

    it('takes the list of the run that began last, and never a score of another blob', function (): void {
        $older = new MutationBaseline('old', '2026-12-31T12:00:00+00:00', ['a' => entryOf('x1', 'measured', '2026-12-31T12:00:00+00:00', 90.0), 'gone' => entryOf('g', 'measured', '2026-12-31T12:00:00+00:00', 70.0)], '2026-12-31T08:00:00+00:00');
        $newer = new MutationBaseline('new', '2026-12-31T10:00:00+00:00', ['a' => entryOf('x2', 'pending'), 'added' => entryOf('n', 'pending')], '2026-12-31T09:00:00+00:00');

        $merged = MutationBaseline::merge([$older, $newer]);

        // `a` was edited between the two commits: the older run's score belongs to the old blob, not to this one
        expect($merged->commit)->toBe('new')
            ->and(array_keys($merged->files))->toBe(['a', 'added'])
            ->and($merged->files['a'])->toBe(entryOf('x2', 'pending'));
    });

    it('prefers the more recent of two measures of the same blob, and does not depend on the order', function (): void {
        $first = new MutationBaseline('c', '2026-12-31T10:00:00+00:00', ['a' => entryOf('x', 'measured', '2026-12-30T10:00:00+00:00', 50.0)], '2026-12-31T09:00:00+00:00');
        $second = new MutationBaseline('c', '2026-12-31T11:00:00+00:00', ['a' => entryOf('x', 'measured', '2026-12-31T10:30:00+00:00', 55.0)], '2026-12-31T09:00:00+00:00');

        expect(MutationBaseline::merge([$first, $second])->files)->toBe(MutationBaseline::merge([$second, $first])->files)
            ->and(MutationBaseline::merge([$first, $second])->files['a']['score'])->toBe(55.0);
    });
});

describe('pushing the cache to its branch', function (): void {
    /**
     * A repository wired to a bare remote, as the checkout of a job is.
     *
     * @return array{string, string} The checkout and the bare remote
     */
    function publishingRepository(): array
    {
        $root = relRepository(['src/A.php' => relMarker(8, 2)], ['README.md' => 'x']);
        $remote = harnessTempDir().'/remote.git';
        relGit($root, ['init', '-q', '--bare', '-b', 'main', $remote]);
        relGit($root, ['remote', 'add', 'origin', 'file://'.$remote]);

        return [$root, $remote];
    }

    function cacheWith(string $commit, string $at, array $files): MutationBaseline
    {
        return new MutationBaseline($commit, $at, $files, $at);
    }

    it('creates the branch on the first push and holds the file there', function (): void {
        [$root, $remote] = publishingRepository();
        $cache = cacheWith('c1', '2026-12-31T10:00:00+00:00', ['src/A.php' => entryOf('x', 'measured', '2026-12-31T10:00:00+00:00', 80.0)]);

        $result = (new MutationBaselinePublisher($root, wait: static function (int $seconds): void {}))->publish($cache, 'first');

        expect($result['pushed'])->toBeTrue();
        $stored = json_decode(relGit($remote, ['show', 'harness/mutation-baseline:mutation-baseline.json']), true);
        expect($stored['files']['src/A.php']['score'])->toEqual(80)->and($stored['commit'])->toBe('c1');
    });

    it('merges into what the branch holds instead of replacing it, in any order', function (): void {
        [$root, $remote] = publishingRepository();
        $publisher = new MutationBaselinePublisher($root, wait: static function (int $seconds): void {});
        $one = cacheWith('c1', '2026-12-31T10:00:00+00:00', ['a' => entryOf('x', 'measured', '2026-12-31T10:00:00+00:00', 80.0), 'b' => entryOf('y', 'pending')]);
        $two = cacheWith('c1', '2026-12-31T10:05:00+00:00', ['a' => entryOf('x', 'pending'), 'b' => entryOf('y', 'measured', '2026-12-31T10:05:00+00:00', 60.0)]);

        expect($publisher->publish($one, 'one')['pushed'])->toBeTrue()
            ->and($publisher->publish($two, 'two')['pushed'])->toBeTrue();

        $stored = json_decode(relGit($remote, ['show', 'harness/mutation-baseline:mutation-baseline.json']), true);
        expect($stored['files']['a']['score'])->toEqual(80)->and($stored['files']['b']['score'])->toEqual(60)
            ->and(relGit($remote, ['rev-list', '--count', 'harness/mutation-baseline']))->toBe('2');
    });

    it('does not replace a cache written for a newer commit with a stale one', function (): void {
        [$root, $remote] = publishingRepository();
        $publisher = new MutationBaselinePublisher($root, wait: static function (int $seconds): void {});
        $newer = new MutationBaseline('new', '2026-12-31T12:00:00+00:00', ['a' => entryOf('x2', 'pending'), 'added' => entryOf('n', 'pending')], '2026-12-31T11:00:00+00:00');
        $stale = new MutationBaseline('old', '2026-12-31T13:00:00+00:00', ['a' => entryOf('x1', 'measured', '2026-12-31T13:00:00+00:00', 90.0)], '2026-12-31T08:00:00+00:00');

        $publisher->publish($newer, 'newer');
        $publisher->publish($stale, 'stale');

        $stored = json_decode(relGit($remote, ['show', 'harness/mutation-baseline:mutation-baseline.json']), true);
        expect($stored['commit'])->toBe('new')->and(array_keys($stored['files']))->toBe(['a', 'added'])
            ->and($stored['files']['a']['state'])->toBe('pending');
    });

    it('writes nothing when the branch already holds the cache', function (): void {
        [$root, $remote] = publishingRepository();
        $publisher = new MutationBaselinePublisher($root, wait: static function (int $seconds): void {});
        $cache = cacheWith('c1', '2026-12-31T10:00:00+00:00', ['a' => entryOf('x', 'pending')]);

        $publisher->publish($cache, 'once');
        $again = $publisher->publish($cache, 'twice');

        expect($again['pushed'])->toBeFalse()->and($again['message'])->toContain('nothing to push')
            ->and(relGit($remote, ['rev-list', '--count', 'harness/mutation-baseline']))->toBe('1');
    });

    it('retries a push the remote refused because the branch had moved, and says so when it gives up', function (): void {
        [$root, $remote] = publishingRepository();
        $counter = $remote.'/refused-once';
        file_put_contents($remote.'/hooks/pre-receive', "#!/bin/sh\nif [ ! -f '{$counter}' ]; then touch '{$counter}'; echo moved >&2; exit 1; fi\n");
        chmod($remote.'/hooks/pre-receive', 0o755);
        $waits = [];
        $cache = cacheWith('c1', '2026-12-31T10:00:00+00:00', ['a' => entryOf('x', 'pending')]);

        $result = (new MutationBaselinePublisher($root, wait: static function (int $seconds) use (&$waits): void {
            $waits[] = $seconds;
        }))->publish($cache, 'retry');

        expect($result['pushed'])->toBeTrue()->and($waits)->toBe([2]);

        // A remote that always refuses: every attempt is made, then the failure is reported as one
        file_put_contents($remote.'/hooks/pre-receive', "#!/bin/sh\necho no >&2\nexit 1\n");
        $refused = (new MutationBaselinePublisher($root, attempts: 3, wait: static function (int $seconds): void {}))->publish(cacheWith('c2', '2026-12-31T11:00:00+00:00', ['b' => entryOf('y', 'pending')]), 'refused');

        expect($refused['pushed'])->toBeFalse()->and($refused['message'])->toStartWith('Could not push the cache')->toContain('after 3 attempts');
    });
});

describe('the settings of a long or split run', function (): void {
    it('reads shards, processes and the checkpoint interval, and writes back only what differs', function (): void {
        $custom = ['scope' => 'changed-relative', 'baseline' => ['branch' => 'develop', 'processes' => 2, 'shards' => 6, 'checkpoint_minutes' => 10]];
        $settings = MutationSettings::fromArray($custom, 'x.json');

        expect([$settings->baselineProcesses, $settings->baselineShards, $settings->baselineCheckpointMinutes])->toBe([2, 6, 10])
            ->and($settings->toArray())->toBe($custom)
            ->and($settings->withScope('changed-relative')->baselineShards)->toBe(6)
            ->and(MutationSettings::fromArray(['scope' => 'changed-relative', 'baseline' => ['branch' => 'develop']], 'x.json')->toArray()['baseline'])->toBe(['branch' => 'develop']);
    });

    it('refuses what a job cannot do', function (array $option, string $message): void {
        expect(fn () => MutationSettings::fromArray(['scope' => 'changed-relative', 'baseline' => ['branch' => 'develop', ...$option]], 'x.json'))->toThrow(InvalidConfig::class, $message);
    })->with([
        'no shard' => [['shards' => 0], 'mutation.baseline.shards is "0"'],
        'too many shards' => [['shards' => 17], 'mutation.baseline.shards is "17"'],
        'zero workers' => [['processes' => 0], 'mutation.baseline.processes is "0"'],
        'no checkpoint' => [['checkpoint_minutes' => 0], 'mutation.baseline.checkpoint_minutes is "0"'],
    ]);
});

describe('the job reading its settings', function (): void {
    it('applies a value set only on the branch it measures', function (): void {
        if (shell_exec('command -v jq') === null) {
            $this->markTestSkipped('jq is not installed');
        }

        // A default branch that has no budget yet, and a branch that has one: the scheduled run starts from the first
        $origin = harnessTempDir();
        relGit($origin, ['init', '-q', '-b', 'main']);
        file_put_contents($origin.'/.harness.json', json_encode(['mutation' => ['baseline' => ['branch' => 'develop']]], JSON_THROW_ON_ERROR));
        relGit($origin, ['add', '-A']);
        relGit($origin, ['commit', '-q', '-m', 'main']);
        relGit($origin, ['checkout', '-q', '-b', 'develop']);
        file_put_contents($origin.'/.harness.json', json_encode(['services' => ['redis'], 'mutation' => ['baseline' => ['branch' => 'develop', 'minutes' => 120, 'shards' => 4, 'processes' => 2]]], JSON_THROW_ON_ERROR));
        relGit($origin, ['commit', '-q', '-am', 'develop']);
        relGit($origin, ['checkout', '-q', 'main']);

        $work = harnessTempDir();
        relGit($work, ['clone', '-q', $origin, '.']);
        $script = (string) shell_exec('php '.escapeshellarg(dirname(__DIR__).'/ci/workflow-step.php').' '.escapeshellarg(dirname(__DIR__, 2).'/.github/workflows/mutation-baseline.yml').' setup '.escapeshellarg('Read mutation.baseline'));
        file_put_contents($work.'/step.sh', $script);
        $output = $work.'/github-output';
        $process = proc_open(['bash', $work.'/step.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, [...getenv(), 'GITHUB_OUTPUT' => $output, 'TOKEN' => 'unused']);
        $log = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        $code = proc_close($process);

        expect($code)->toBe(0, $log);
        $values = [];

        foreach (explode("\n", trim((string) file_get_contents($output))) as $line) {
            [$key, $value] = explode('=', $line, 2);
            $values[$key] = $value;
        }

        // 300 would be the answer if the job read the default branch's file, as it did
        expect($values)->toMatchArray(['branch' => 'develop', 'minutes' => '120', 'timeout' => '150', 'shards' => '4', 'matrix' => '[1,2,3,4]', 'processes' => '2', 'checkpoint' => '20', 'redis' => 'true']);
    });

    it('keeps the default branch\'s values for what the measured branch does not set', function (): void {
        if (shell_exec('command -v jq') === null) {
            $this->markTestSkipped('jq is not installed');
        }

        $origin = harnessTempDir();
        relGit($origin, ['init', '-q', '-b', 'main']);
        file_put_contents($origin.'/.harness.json', json_encode(['mutation' => ['baseline' => ['branch' => 'develop', 'minutes' => 90]]], JSON_THROW_ON_ERROR));
        relGit($origin, ['add', '-A']);
        relGit($origin, ['commit', '-q', '-m', 'main']);
        relGit($origin, ['checkout', '-q', '-b', 'develop']);
        file_put_contents($origin.'/.harness.json', json_encode(['mutation' => ['baseline' => ['branch' => 'develop', 'shards' => 3]]], JSON_THROW_ON_ERROR));
        relGit($origin, ['commit', '-q', '-am', 'develop']);
        relGit($origin, ['checkout', '-q', 'main']);

        $work = harnessTempDir();
        relGit($work, ['clone', '-q', $origin, '.']);
        $script = (string) shell_exec('php '.escapeshellarg(dirname(__DIR__).'/ci/workflow-step.php').' '.escapeshellarg(dirname(__DIR__, 2).'/.github/workflows/mutation-baseline.yml').' setup '.escapeshellarg('Read mutation.baseline'));
        file_put_contents($work.'/step.sh', $script);
        $process = proc_open(['bash', $work.'/step.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, [...getenv(), 'GITHUB_OUTPUT' => $work.'/out', 'TOKEN' => 'unused']);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        expect((string) file_get_contents($work.'/out'))->toContain("minutes=90\n")->toContain("shards=3\n")->toContain("processes=\n");
    });
});

describe('the command that measures the cache', function (): void {
    it('refuses what it cannot use, and says which option', function (array $arguments, string $message): void {
        $root = sixFiles();
        file_put_contents($root.'/.harness.json', '{"profile": "core"}');

        [$code, , $error] = harnessRun(new MutationBaselineCommand, $root, ...$arguments);

        expect($code)->toBe(1)->and($error)->toContain($message);
    })->with([
        'a budget of zero' => [['--minutes=0'], '--minutes is "0"'],
        'a share out of range' => [['--shard=4/3'], '--shard is "4/3"'],
        'a share without a count' => [['--shard=2'], '--shard is "2"'],
        'no worker' => [['--processes=0'], '--processes is "0"'],
        'a checkpoint of zero' => [['--checkpoint-minutes=0'], '--checkpoint-minutes is "0"'],
    ]);

    it('writes the whole cache after the queue, lists every file and says what it did', function (): void {
        $root = sixFiles();
        file_put_contents($root.'/.harness.json', '{"profile": "core"}');

        // A file that is not in the repository: nothing to measure, every file listed as pending
        [$code, $out] = harnessRun(new MutationBaselineCommand, $root, '--files=src/Nope.php', '--shard=1/2', '--processes=2');
        $written = json_decode((string) file_get_contents($root.'/.harness/mutation-baseline.json'), true);

        expect($code)->toBe(0)
            ->and($out)->toContain('Queue: 0 file(s) to measure (share 1 of 2)', 'Mutation cache written to')
            ->and(array_keys($written['files']))->toHaveCount(6)
            ->and($written)->toHaveKey('started_at')
            ->and(glob($root.'/.harness/*.tmp'))->toBe([]);
    });

    it('pushes the cache to its branch when asked to, taking the token out of the environment', function (): void {
        [$root, $remote] = publishingRepository();
        file_put_contents($root.'/.harness.json', '{"profile": "core"}');
        putenv('HARNESS_PUBLISH_TOKEN=secret-token-for-the-test');

        try {
            [$code, $out] = harnessRun(new MutationBaselineCommand, $root, '--files=src/Nope.php', '--publish');
            $inherited = getenv('HARNESS_PUBLISH_TOKEN');
        } finally {
            putenv('HARNESS_PUBLISH_TOKEN');
        }

        expect($code)->toBe(0)->and($out)->toContain('Pushed')
            // A child process (the tests of the repository) no longer sees it
            ->and($inherited)->toBeFalse()
            ->and(relGit($remote, ['show', 'harness/mutation-baseline:mutation-baseline.json']))->toContain('"src/A.php"');
    });
});

describe('the command that pushes what a run left behind', function (): void {
    it('has nothing to do without a file, and refuses one it cannot read', function (): void {
        $root = sixFiles();

        [$none, $out] = harnessRun(new MutationBaselinePublishCommand, $root);
        mkdir($root.'/.harness');
        file_put_contents($root.'/.harness/mutation-baseline.json', 'not json');
        [$broken, , $error] = harnessRun(new MutationBaselinePublishCommand, $root);

        expect($none)->toBe(0)->and($out)->toContain('nothing to push')
            ->and($broken)->toBe(1)->and($error)->toContain('is not JSON');
    });

    it('merges the file into the branch, and fails when it cannot push', function (): void {
        [$root, $remote] = publishingRepository();
        mkdir($root.'/.harness');
        file_put_contents($root.'/.harness/mutation-baseline.json', cacheWith('c1', '2026-12-31T10:00:00+00:00', ['src/A.php' => entryOf('x', 'measured', '2026-12-31T10:00:00+00:00', 80.0)])->toJson());

        [$pushed, $out] = harnessRun(new MutationBaselinePublishCommand, $root);
        [$again, $outAgain] = harnessRun(new MutationBaselinePublishCommand, $root);
        relGit($root, ['remote', 'set-url', 'origin', 'file:///no/such/remote.git']);
        [$failed, $outFailed] = harnessRun(new MutationBaselinePublishCommand, $root, '--store=other-branch');

        expect($pushed)->toBe(0)->and($out)->toContain('Pushed')
            ->and($again)->toBe(0)->and($outAgain)->toContain('nothing to push')
            ->and($failed)->toBe(1)->and($outFailed)->toContain('Could not fetch other-branch');
        expect(relGit($remote, ['rev-list', '--count', 'harness/mutation-baseline']))->toBe('1');
    });
});
