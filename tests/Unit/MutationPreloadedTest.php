<?php

declare(strict_types=1);

use Pollora\Harness\Check\MutationCanary;
use Pollora\Harness\Check\Plan;
use Pollora\Harness\Check\Step;
use Pollora\Harness\Check\StepResult;
use Pollora\Harness\Config\HarnessConfig;
use Pollora\Harness\Console\Commands\CheckCommand;
use Pollora\Harness\Console\Io;

/*
 * A source file PHP includes before a mutant can replace it is never mutated: its mutants survive whatever the tests
 * assert. The canary of the whole repository probed only a file of its own, and said nothing of those.
 */

/**
 * A real project run by the installed Pest and its mutation plugin, with `src/Early.php`, which declares a class, and
 * `src/Answer.php`, which only its test reads. No coverage driver is needed.
 *
 * @param  string  $autoload  PHP run by `vendor/autoload.php`, as an `autoload.files` entry is
 * @param  string  $bootstrap  PHP run by the test bootstrap, after the autoloader
 * @param  array<string, string>  $files  Further files of the project
 * @param  string  $option  The `check` option to run
 * @return array{int, string} The exit code of `check --mutation-canary` and everything it printed
 */
function preloadingProject(string $autoload = '', string $bootstrap = '', array $files = [], string $option = '--mutation-canary'): array
{
    $harness = dirname(__DIR__, 2);
    // Under /tmp for the reason `contractProject()` does
    $root = '/tmp/pollora-harness-preload-'.bin2hex(random_bytes(5));

    $files += [
        'composer.json' => '{"autoload":{"psr-4":{"App\\\\":"src/"}}}',
        'vendor/bin/pest' => "<?php\nrequire __DIR__.'/../pestphp/pest/bin/pest';\n",
        'vendor/autoload.php' => "<?php\n\$loader = require '{$harness}/vendor/autoload.php';\n{$autoload}\nreturn \$loader;\n",
        'src/Early.php' => "<?php\n\nfinal class PreloadedEarly\n{\n    public static function answer(): int\n    {\n        return 42;\n    }\n}\n",
        'src/Answer.php' => "<?php\n\nreturn 42;\n",
        'tests/bootstrap.php' => "<?php\nrequire __DIR__.'/../vendor/autoload.php';\n{$bootstrap}\n",
        'tests/AnswerTest.php' => "<?php\n\ntest('answers', function (): void {\n    require_once __DIR__.'/../src/Early.php';\n    expect(require __DIR__.'/../src/Answer.php')->toBe(PreloadedEarly::answer());\n});\n",
        'phpunit.xml' => '<?xml version="1.0"?><phpunit bootstrap="tests/bootstrap.php"><testsuites><testsuite name="Unit"><directory>tests</directory></testsuite></testsuites><source><include><directory>src</directory></include></source></phpunit>',
    ];

    foreach (['vendor/pestphp/pest/bin', 'vendor/pestphp/pest-plugin-mutate'] as $directory) {
        mkdir("{$root}/{$directory}", 0o755, true);
    }

    copy($harness.'/vendor/pestphp/pest/bin/pest', $root.'/vendor/pestphp/pest/bin/pest');
    copy($harness.'/vendor/pest-plugins.json', $root.'/vendor/pest-plugins.json');

    foreach ($files as $path => $contents) {
        if (! is_dir(dirname("{$root}/{$path}"))) {
            mkdir(dirname("{$root}/{$path}"), 0o755, true);
        }

        file_put_contents("{$root}/{$path}", $contents);
    }

    try {
        return canaryCommand($root, $option);
    } finally {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($entries as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($root);
    }
}

/** @return array{int, string} */
function canaryCommand(string $root, string $option = '--mutation-canary'): array
{
    [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
    $code = (new CheckCommand)->run(Io::fromArgv($root, [$option], $out, $err));
    rewind($out);
    rewind($err);

    return [$code, stream_get_contents($out).stream_get_contents($err)];
}

/** What an `autoload.files` entry that loads a class does. */
const LOADS_EARLY = "require_once __DIR__.'/../src/Early.php';";

/** A bootstrap that gives `file` back and loads the mutant itself, whatever PHP has already included. */
const UNGUARDED_BOOTSTRAP = "if (is_string(getenv('PEST_MUTATION_TESTING'))) {\n    \\Pest\\Mutate\\Support\\StreamWrapper::disable();\n    require (string) getenv('PEST_MUTATION_FILE');\n}";

/** The same, leaving alone an original PHP has already included, as the README shows. */
const GUARDED_BOOTSTRAP = "if (is_string(getenv('PEST_MUTATION_TESTING'))) {\n    \\Pest\\Mutate\\Support\\StreamWrapper::disable();\n    if (! in_array(realpath((string) getenv('PEST_MUTATION_TESTING')), get_included_files(), true)) {\n        require (string) getenv('PEST_MUTATION_FILE');\n    }\n}";

describe('a source file included before Pest serves mutants', function (): void {
    it('is listed for the whole repository, without failing', function (string $autoload, array $files): void {
        [$code, $output] = preloadingProject($autoload, files: $files);

        expect($code)->toBe(0)->and($output)->toContain('Never mutated (1)')->toContain("\n    src/Early.php");
    })->with([
        'loaded at startup by Composer' => [LOADS_EARLY, []],
        'loaded by tests/Pest.php' => ['', ['tests/Pest.php' => "<?php\nrequire_once __DIR__.'/../src/Early.php';\n"]],
    ]);

    it('is not confused with a file only the tests read', function (): void {
        [$code, $output] = preloadingProject();

        expect($code)->toBe(0)->and($output)->toContain('No score was measured')->not->toContain('Never mutated');
    });

    it('fails a run limited to it, saying that it is loaded at startup', function (): void {
        [$code, $output] = preloadingProject(LOADS_EARLY, option: '--mutation-canary=src/Early.php');

        expect($code)->toBe(1)
            ->and($output)->toContain('src/Early.php is already included when Pest starts to serve mutants')
            ->not->toContain('Patchwork');
    });
});

describe('a bootstrap that loads the mutant itself', function (): void {
    it('refuses the score when it loads the mutant of a file already included, whose processes all die', function (): void {
        [$code, $output] = preloadingProject(LOADS_EARLY, UNGUARDED_BOOTSTRAP);

        expect($code)->toBe(1)
            ->and($output)->toContain('src/Early.php is already included when a mutant would replace it')
            ->toContain('counts each of its mutants as caught');
    });

    it('is accepted when it leaves that file alone, which is listed', function (): void {
        [$code, $output] = preloadingProject(LOADS_EARLY, GUARDED_BOOTSTRAP);

        expect($code)->toBe(0)->and($output)->toContain("\n    src/Early.php");
    });

    it('has what it includes before the mutant listed too', function (): void {
        [$code, $output] = preloadingProject('', "require_once __DIR__.'/../src/Early.php';\n".GUARDED_BOOTSTRAP);

        expect($code)->toBe(0)->and($output)->toContain("\n    src/Early.php");
    });
});

/** A fake Pest whose mutant's process includes src/Early.php before its mutant. */
function fakePreloadingProject(): string
{
    $root = harnessTempDir();
    mkdir($root.'/src');
    mkdir($root.'/vendor/bin', 0o777, true);
    mkdir($root.'/vendor/pestphp/pest-plugin-mutate', 0o777, true);
    file_put_contents($root.'/src/Answer.php', "<?php\n");
    file_put_contents($root.'/src/Early.php', "<?php\n");
    $mutant = "if (! str_ends_with((string) getenv('PEST_MUTATION_TESTING'), 'Early.php')) { require 'src/Early.php'; }\n    require getenv('PEST_MUTATION_FILE');";
    file_put_contents($root.'/vendor/bin/pest', "<?php\nif (getenv('PEST_MUTATION_FILE') !== false) {\n    {$mutant}\n    exit(0);\n}\necho \"  Mutations: 4 untested, 8 tested\\n  Score:     66.67%\\n\";\n");

    return $root;
}

describe('what is said about the files never mutated', function (): void {
    it('goes beside the score of the mutation step, which is not changed', function (): void {
        $steps = (new Plan(HarnessConfig::fromArray(['profile' => 'core']), fakePreloadingProject()))->full(null, null, true);
        $result = (array_values(array_filter($steps, static fn (Step $step): bool => $step->name === Plan::MUTATION))[0]->action)();

        expect($result->status)->toBe(StepResult::PASSED)
            ->and($result->detail)->toContain('Mutation score 66.67 %')
            ->and($result->detail)->toContain('Never mutated (1)')
            ->and($result->detail)->toContain("\n    src/Early.php");
    });

    it('is printed by check --mutation-canary', function (): void {
        [$code, $output] = canaryCommand(fakePreloadingProject());

        expect($code)->toBe(0)->and($output)->toContain('Never mutated (1)')->toContain('src/Early.php');
    });

    it('names only files a test covers, the ones Pest mutates', function (): void {
        $root = fakePreloadingProject();

        expect(MutationCanary::inspect($root, [])['preloaded'])->toBe([])
            ->and(MutationCanary::inspect($root, [(string) realpath($root.'/src/Early.php')])['preloaded'])->toBe(['src/Early.php']);
    });

    it('is nothing without such a file, and counts those a long list leaves out', function (): void {
        $many = array_map(static fn (int $number): string => "src/F{$number}.php", range(1, 25));

        expect(MutationCanary::preloadedNotice([]))->toBe('')
            ->and(MutationCanary::preloadedNotice($many))->toContain('Never mutated (25)')->toContain('and 5 more')->not->toContain('src/F21.php');
    });
});
