<?php

declare(strict_types=1);

use Pollora\Harness\Check\Plan;
use Pollora\Harness\Check\Report;
use Pollora\Harness\Check\Runner;
use Pollora\Harness\Check\StepResult;
use Pollora\Harness\Config\HarnessConfig;
use Pollora\Harness\Console\Io;

/*
 * Each gate fails when it must, run the way `pollora-qa check` runs it: the step Plan builds (its real command or
 * in-process check), executed by the Runner and judged by the Report, or the `pollora-qa` binary in a process of its
 * own. The fixtures are written at run time into a temporary project, never committed, so that the harness's own
 * PHPStan, dependency analysis and Semgrep never see them. Nothing here retypes a tool's command line: a test that did
 * would keep passing after the harness drifted from it.
 */

require_once __DIR__.'/../Support/ComposerAuditFake.php';

if (! function_exists('gatesProject')) {
    /**
     * A temporary project that uses the harness the way an installed repository does: `vendor/pollora/harness` is
     * this checkout, the other packages are this checkout's, and its own PSR-4 roots load through `vendor/autoload.php`.
     *
     * @param  array<string, string>  $files  Path => contents
     * @param  array<string, mixed>  $harness  The fixture's own .harness.json
     */
    function gatesProject(array $files, array $harness = []): string
    {
        $self = dirname(__DIR__, 2);
        $root = harnessTempDir();
        $files += ['composer.json' => '{"name":"acme/shop","autoload":{"psr-4":{"Acme\\\\Shop\\\\":"src/"}}}'];

        foreach ([...$files, '.harness.json' => (string) json_encode($harness + ['profile' => 'core', 'mode' => 'enforce'])] as $path => $contents) {
            if (! is_dir(dirname($root.'/'.$path))) {
                mkdir(dirname($root.'/'.$path), 0o755, true);
            }

            file_put_contents($root.'/'.$path, $contents);
        }

        mkdir($root.'/vendor/bin', 0o755, true);
        mkdir($root.'/vendor/pollora/harness/presets/phpstan', 0o755, true);
        mkdir($root.'/vendor/pestphp/pest/bin', 0o755, true);

        // vendor/pollora/harness is this checkout. Its PHPStan presets are copied rather than linked: PHPStan resolves
        // their relative includes (../../../../szepeviktor) from the real path, which must be the project's vendor/.
        foreach (scandir($self) ?: [] as $entry) {
            if (! in_array($entry, ['.', '..', '.git', 'vendor', 'presets'], true)) {
                symlink($self.'/'.$entry, $root.'/vendor/pollora/harness/'.$entry);
            }
        }

        foreach (scandir($self.'/presets') ?: [] as $entry) {
            if (! in_array($entry, ['.', '..', 'phpstan'], true)) {
                symlink($self.'/presets/'.$entry, $root.'/vendor/pollora/harness/presets/'.$entry);
            }
        }

        foreach (glob($self.'/presets/phpstan/*.neon') ?: [] as $preset) {
            copy($preset, $root.'/vendor/pollora/harness/presets/phpstan/'.basename($preset));
        }

        foreach (scandir($self.'/vendor') ?: [] as $entry) {
            if (! in_array($entry, ['.', '..', 'autoload.php', 'bin', 'pestphp', 'pest-plugins.json', 'pollora'], true)) {
                symlink($self.'/vendor/'.$entry, $root.'/vendor/'.$entry);
            }
        }

        foreach (scandir($self.'/vendor/pestphp') ?: [] as $entry) {
            if (! in_array($entry, ['.', '..', 'pest'], true)) {
                symlink($self.'/vendor/pestphp/'.$entry, $root.'/vendor/pestphp/'.$entry);
            }
        }

        foreach (['phpstan', 'composer-dependency-analyser'] as $binary) {
            symlink($self.'/vendor/bin/'.$binary, $root.'/vendor/bin/'.$binary);
        }

        // Pest takes its root from where its binary is (see ArchitectureExemptionTest): a copy makes the project its own root.
        copy($self.'/vendor/pestphp/pest/bin/pest', $root.'/vendor/pestphp/pest/bin/pest');
        copy($self.'/vendor/pest-plugins.json', $root.'/vendor/pest-plugins.json');
        file_put_contents($root.'/vendor/bin/pest', "#!/usr/bin/env php\n<?php\nrequire __DIR__.'/../pestphp/pest/bin/pest';\n");
        chmod($root.'/vendor/bin/pest', 0o755);

        $composer = json_decode($files['composer.json'], true);
        $psr4 = '';

        foreach (array_merge($composer['autoload']['psr-4'] ?? [], $composer['autoload-dev']['psr-4'] ?? []) as $prefix => $directory) {
            $psr4 .= sprintf('$loader->addPsr4(%s, %s); ', var_export($prefix, true), var_export($root.'/'.$directory, true));
        }

        // On one line, the last one before the end, as Composer writes it: pest-plugin-arch evaluates that line to get the loader
        file_put_contents($root.'/vendor/autoload.php', "<?php\n\nreturn (static function () { \$loader = require '{$self}/vendor/autoload.php'; {$psr4}return \$loader; })();\n");

        return $root;
    }
}

if (! function_exists('gatesCheck')) {
    /**
     * Runs the steps of `check` with these names, as `check` builds and runs them, and says whether the run blocks.
     *
     * @param  list<string>  $names  Step names, in the order of the plan
     * @param  string|null  $coverage  The Clover report, as `check --coverage=FILE` gives it
     * @param  string|null  $mutationBaseline  The cache of base scores, as `check --mutation-baseline=FILE` gives it
     * @return array{blocks: bool, results: array<string, StepResult>, output: string}
     */
    function gatesCheck(string $root, array $names, bool $fast = false, bool $mutation = false, ?string $coverage = null, ?string $mutationBaseline = null): array
    {
        $config = HarnessConfig::load($root);
        $plan = new Plan($config, $root);
        $steps = array_values(array_filter(
            $fast ? $plan->fast(null) : $plan->full($coverage, mutation: $mutation, mutationBaseline: $mutationBaseline),
            static fn ($step): bool => in_array($step->name, $names, true),
        ));

        expect(array_map(static fn ($step): string => $step->name, $steps))->toEqualCanonicalizing($names);

        $out = fopen('php://memory', 'w+');
        $results = (new Runner(new Io($root, [], [], $out, $out), $root))->run($steps);
        rewind($out);
        $output = (string) stream_get_contents($out);
        fclose($out);

        $report = new Report($config->profile, $config->mode, $fast, $results, [...$config->observed, ...Plan::OBSERVED_BY_DEFAULT]);
        $byName = [];

        foreach ($results as $entry) {
            $byName[$entry['step']->name] = $entry['result'];
        }

        return ['blocks' => $report->hasBlockingFailures(), 'results' => $byName, 'output' => $output];
    }
}

if (! function_exists('gatesCli')) {
    /**
     * Runs `bin/pollora-qa` in a process of its own, from the project, as CI does.
     *
     * @param  array<string, string>  $env  Variables to add to the environment
     * @return array{int, string} The exit code and everything it printed
     */
    function gatesCli(string $root, array $arguments, array $env = []): array
    {
        $command = [PHP_BINARY, $root.'/vendor/pollora/harness/bin/pollora-qa', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root, [...getenv(), 'NO_COLOR' => '1', 'COLUMNS' => '200', ...$env]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}

it('fails QA-01 when a metric is below its floor, from the ratchet command and the Ratchet step of check', function (): void {
    $root = gatesProject([
        'clover.xml' => '<coverage><project><metrics statements="10" coveredstatements="5"/></project></coverage>',
    ], ['ratchet' => ['coverage' => 90]]);

    [$code, $output] = gatesCli($root, ['ratchet', '--coverage=clover.xml']);
    $check = gatesCheck($root, ['Ratchet'], coverage: 'clover.xml');

    expect($code)->toBe(1)
        ->and($output)->toMatch('/Line coverage \(%\)\s+90\s+50\s+regressed/')
        ->and($check['results']['Ratchet']->isFailed())->toBeTrue()
        ->and($check['results']['Ratchet']->detail)->toMatch('/recorded 90\s+measured 50\s+regressed/')
        ->and($check['blocks'])->toBeTrue();
});

it('fails QA-04 when the public surface gains a hook without the api-change label, from the surface command and the check step', function (): void {
    $root = gatesProject([
        'src/Orders.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop;\n\nfunction place(): void\n{\n    do_action('pollora/orders/placed');\n}\n",
    ]);

    [$recorded] = gatesCli($root, ['surface', '--update']);
    file_put_contents($root.'/src/Totals.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop;\n\nfunction total(): int\n{\n    return apply_filters('pollora/orders/total', 1);\n}\n");

    [$code, $output] = gatesCli($root, ['surface']);
    $check = gatesCheck($root, ['Public surface']);

    expect($recorded)->toBe(0)
        ->and($code)->toBe(1)
        ->and($output)->toContain('QA-04')->toContain('api-change')->toContain('pollora/orders/total')
        ->and($check['results']['Public surface']->isFailed())->toBeTrue()
        ->and($check['results']['Public surface']->detail)->toContain('QA-04')
        ->and($check['blocks'])->toBeTrue();
});

it('fails ARCH-01 when a Domain class imports Illuminate or the Infrastructure layer, by the Architecture step of check --fast', function (string $import, string $call, string $laravel): void {
    // Laravel is not installed in the harness: a stand-in Illuminate\Support\Str, mapped as the Laravel package named in the data set maps it
    $directory = $laravel === 'Illuminate\\' ? 'laravel/Support/' : 'laravel/';
    $root = gatesProject([
        'composer.json' => (string) json_encode(['name' => 'acme/shop', 'autoload' => ['psr-4' => ['Acme\\Shop\\' => 'src/']], 'autoload-dev' => ['psr-4' => [$laravel => 'laravel/']]]),
        $directory.'Str.php' => "<?php\n\nnamespace Illuminate\\Support;\n\nclass Str\n{\n    public static function upper(string \$value): string\n    {\n        return strtoupper(\$value);\n    }\n}\n",
        'src/Domain/Order.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Domain;\n\nuse {$import};\n\nfinal class Order\n{\n    public function reference(): string\n    {\n        return {$call};\n    }\n}\n",
        'src/Infrastructure/Database.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Infrastructure;\n\nfinal class Database\n{\n    public static function next(): string\n    {\n        return 'a1';\n    }\n}\n",
        'tests/Arch.php' => "<?php\n\ndeclare(strict_types=1);\n\nPollora\\Harness\\Pest\\Architecture::for(dirname(__DIR__))->register();\n",
        'phpunit.xml' => '<phpunit cacheDirectory=".phpunit.cache"><testsuites><testsuite name="Arch"><file>tests/Arch.php</file></testsuite></testsuites></phpunit>',
    ]);

    $check = gatesCheck($root, ['Architecture'], fast: true);

    expect($check['results']['Architecture']->isFailed())->toBeTrue()
        ->and($check['output'])->toMatch('/⨯ ARCH-01 Acme\\\\Shop\\\\Domain stays independent/u')
        ->and($check['output'])->toContain("Expecting 'Acme\\Shop\\Domain' not to use '".explode('\\', $import)[0])
        ->and($check['output'])->toMatch('/1 failed, \d+ passed/')
        ->and($check['blocks'])->toBeTrue();
})->with([
    'Illuminate, from laravel/framework' => ['Illuminate\\Support\\Str', "Str::upper('a1')", 'Illuminate\\'],
    'the Infrastructure layer' => ['Acme\\Shop\\Infrastructure\\Database', 'Database::next()', 'Illuminate\\'],
]);

it('fails ARCH-02 when Domain code calls a WordPress function, by the Static analysis step of check with the harness preset', function (): void {
    $root = gatesProject([
        'phpstan.neon' => "includes:\n    - vendor/pollora/harness/presets/phpstan/base.neon\n\nparameters:\n    level: 0\n    paths:\n        - src\n",
        'src/Domain/Greeter.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Domain;\n\nfinal class Greeter\n{\n    public function greet(): string\n    {\n        return (string) get_option('blogname');\n    }\n}\n",
    ]);

    $check = gatesCheck($root, ['Static analysis']);
    $result = $check['results']['Static analysis'];

    expect($result->isFailed())->toBeTrue()
        ->and($check['output'])->toContain('get_option')
        ->and($check['output'])->toContain('pollora.noWordPressCallInDomain')
        ->and($check['blocks'])->toBeTrue();
});

it('fails ARCH-07 when the code uses a package it does not declare, by the Dependency analysis step of check', function (): void {
    $root = gatesProject([
        'composer.json' => '{"name":"acme/shop","require":{"phpstan/phpstan":"^2.1"},"autoload":{"psr-4":{"Acme\\\\Shop\\\\":"src/"}}}',
        'tests/Pest.php' => "<?php\n",
        'src/Names.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop;\n\nuse PhpParser\\Node\\Name;\n\nfinal class Names\n{\n    public function of(string \$name): Name\n    {\n        return new Name(\$name);\n    }\n}\n",
    ]);

    $check = gatesCheck($root, ['Dependency analysis']);
    $result = $check['results']['Dependency analysis'];

    expect($result->isFailed())->toBeTrue()
        ->and($check['output'])->toContain('nikic/php-parser')
        ->and($check['output'])->toMatch('/shadow/i')
        ->and($check['blocks'])->toBeTrue();
});

it('fails PERF-01 when a query budget goes up, by the Performance budgets step of check', function (): void {
    $root = harnessGitRepository(['tests/e2e/budgets.json' => '{"pages":{"home":{"wordpress":24}}}', '.harness.json' => '{"profile":"core","mode":"enforce"}']);
    file_put_contents($root.'/tests/e2e/budgets.json', '{"pages":{"home":{"wordpress":30}}}');
    exec('cd '.escapeshellarg($root).' && git commit -q -am raise 2>&1');

    $check = gatesCheck($root, [Plan::PERFORMANCE]);
    $result = $check['results'][Plan::PERFORMANCE];

    expect($result->isFailed())->toBeTrue()
        ->and($result->detail)->toContain('PERF-01: 1 budget loosened since HEAD^1')
        ->and($result->detail)->toContain('home')
        ->and($check['blocks'])->toBeTrue();
});

it('fails SEC-09 when composer audit reports an advisory, from the composer-audit command and the Dependency audit step of check', function (): void {
    // The only fake is composer itself, at the network boundary: what Packagist would answer for a vulnerable lock
    [, $directory] = fakeComposer([[1, "Found 1 security vulnerability advisory affecting 1 package:\n| Package | acme/leaky |\n| CVE     | CVE-2026-0001 |\n"]]);
    $root = gatesProject([]);
    $path = (string) getenv('PATH');

    [$code, $output] = gatesCli($root, ['composer-audit', '--locked'], ['PATH' => $directory.PATH_SEPARATOR.$path]);
    putenv('PATH='.$directory.PATH_SEPARATOR.$path);

    try {
        $check = gatesCheck($root, ['Dependency audit']);
    } finally {
        putenv('PATH='.$path);
    }

    expect($code)->toBe(1)
        ->and($output)->toContain('CVE-2026-0001')
        ->and($check['results']['Dependency audit']->isFailed())->toBeTrue()
        ->and($check['results']['Dependency audit']->detail)->toContain('CVE-2026-0001')
        ->and($check['blocks'])->toBeTrue();
});

it('fails the mutation ratchet (QA-01) when a real Pest mutation run leaves a mutant alive below the msi floor', function (): void {
    $root = gatesProject([
        'composer.json' => '{"name":"acme/shop","autoload":{"psr-4":{"Acme\\\\Shop\\\\":"src/"}}}',
        'src/Discount.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop;\n\nfinal class Discount\n{\n    public static function of(int \$total): int\n    {\n        if (\$total > 100) {\n            return 10;\n        }\n\n        return 0;\n    }\n}\n",
        // Only the small total is tested: the mutants of the branch above 100 survive
        'tests/DiscountTest.php' => "<?php\n\ndeclare(strict_types=1);\n\nuse Acme\\Shop\\Discount;\n\ncovers(Discount::class);\n\ntest('no discount on a small total', function (): void {\n    expect(Discount::of(5))->toBe(0);\n});\n",
        'phpunit.xml' => '<?xml version="1.0"?><phpunit bootstrap="vendor/autoload.php" cacheDirectory=".phpunit.cache"><testsuites><testsuite name="Unit"><directory>tests</directory></testsuite></testsuites><source><include><directory>src</directory></include></source></phpunit>',
    ], ['ratchet' => ['msi' => 100]]);

    $check = gatesCheck($root, [Plan::MUTATION, 'Ratchet'], mutation: true);
    $mutation = $check['results'][Plan::MUTATION];
    $ratchet = $check['results']['Ratchet'];

    expect($mutation->status)->toBe(StepResult::PASSED, $check['output'])
        ->and($mutation->detail)->toMatch('/Mutation score \d+(\.\d+)? %/')
        ->and($ratchet->isFailed())->toBeTrue()
        ->and($ratchet->detail)->toMatch('/recorded 100\s+measured \d+(\.\d+)?\s+regressed/')
        ->and($check['blocks'])->toBeTrue();
})->skip(
    // Pest mutates only the lines a coverage driver saw run. CI runs this test in the job that loads pcov (Coverage
    // and gates, `pollora-qa check --enforce --coverage`); the test matrix runs with `coverage: none`.
    ! extension_loaded('pcov') && ! extension_loaded('xdebug'),
    'Pest mutation testing needs a coverage driver (pcov or Xdebug), and none is loaded',
);

it('fails the relative mutation gate (QA-01) when a changed file loses points against the cached score of its base', function (bool $weaken): void {
    $git = static function (string $root, string ...$arguments): string {
        exec('git -C '.escapeshellarg($root).' -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false '.implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1', $output, $code);
        expect($code)->toBe(0, implode("\n", $output));

        return implode("\n", $output);
    };
    $test = static fn (bool $strict): string => "<?php\n\ndeclare(strict_types=1);\n\nuse Acme\\Shop\\Discount;\n\ncovers(Discount::class);\n\ntest('no discount on a small total', function (): void {\n    expect(Discount::of(5))->toBe(0);\n});\n"
        ."\ntest('ten off a big total', function (): void {\n    expect(Discount::of(500))->".($strict ? 'toBe(10)' : 'toBeInt()').";\n});\n";
    $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop;\n\nfinal class Discount\n{\n    public static function of(int \$total): int\n    {\n        if (\$total > 100) {\n            return 10;\n        }\n\n        return 0;\n    }\n}\n";
    $root = gatesProject([
        'composer.json' => '{"name":"acme/shop","autoload":{"psr-4":{"Acme\\\\Shop\\\\":"src/"}}}',
        '.gitignore' => "vendor/\n.harness/\n.phpunit.cache/\n",
        'src/Discount.php' => $source,
        'tests/DiscountTest.php' => $test(true),
        'phpunit.xml' => '<?xml version="1.0"?><phpunit bootstrap="vendor/autoload.php" cacheDirectory=".phpunit.cache"><testsuites><testsuite name="Unit"><directory>tests</directory></testsuite></testsuites><source><include><directory>src</directory></include></source></phpunit>',
    ], ['mutation' => ['scope' => 'changed-relative', 'min' => 0, 'baseline' => ['branch' => 'main']]]);
    $git($root, 'init', '-q', '-b', 'main');
    $git($root, 'add', '-A');
    $git($root, 'commit', '-q', '-m', 'base');

    // The boundary (100, 101) is left untested on purpose: the base scores below 98 %, so it needs a base score.
    // The scheduled job, on the base: the real command, the real Pest run
    [$code, $printed] = gatesCli($root, ['mutation-baseline', '--output=.harness/mutation-baseline.json']);
    $cache = json_decode((string) file_get_contents($root.'/.harness/mutation-baseline.json'), true);

    expect($code)->toBe(0, $printed)
        ->and($cache['files']['src/Discount.php']['state'])->toBe('measured', $printed);

    // The pull request edits the source and, in the failing case, weakens the test of the branch above 100: the line
    // still runs (a deleted test would take its mutants out of a --covered-only run), but its value is not checked
    file_put_contents($root.'/src/Discount.php', str_replace('final class', "/** Ten off above one hundred. */\nfinal class", $source));
    file_put_contents($root.'/tests/DiscountTest.php', $test(! $weaken));
    $git($root, 'commit', '-q', '-am', 'change');

    $check = gatesCheck($root, [Plan::MUTATION_RELATIVE], mutation: true, mutationBaseline: '.harness/mutation-baseline.json');
    $gate = $check['results'][Plan::MUTATION_RELATIVE];

    // The base came from the cache: no base checkout was made
    expect($gate->detail)->toContain('src/Discount.php', '[base from the cache]')
        ->and(substr_count($git($root, 'worktree', 'list'), "\n"))->toBe(0);

    if ($weaken) {
        expect($gate->isFailed())->toBeTrue($check['output'])
            ->and($gate->detail)->toMatch('/on the base: down \d+(\.\d+)? points \(tolerance 2\), \d+ mutants survive, was \d+/')
            ->and($check['blocks'])->toBeTrue();
    } else {
        expect($gate->status)->toBe(StepResult::PASSED, $check['output'])
            ->and($check['blocks'])->toBeFalse();
    }
})->with([
    'a test weakened: the file loses points' => [true],
    'a neutral change: the score holds' => [false],
])->skip(
    ! extension_loaded('pcov') && ! extension_loaded('xdebug'),
    'Pest mutation testing needs a coverage driver (pcov or Xdebug), and none is loaded',
);
