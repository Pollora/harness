<?php

declare(strict_types=1);

/*
 * The "PHP API compatibility (QA-05)" job of php-package.yml, run with a stand-in for roave-backward-compatibility-check.
 *
 * The step pipes the tool through `tee`. GitHub runs a `run:` step with no `shell:` as `bash -e {0}`, which has no
 * pipefail: the status of the pipeline is then that of `tee`, so a tool that failed on its own (a dependency it cannot
 * read, an unsupported composer.json) read as success and the job compared nothing, green.
 *
 * The tool reports in JSON (`--format=json`, on its standard output) and talks on its standard error. A change it could
 * not check (`"modificationType": "skipped"`: a symbol no package autoloads, an enum case as a constant value) is a
 * limit of the tool, not a break: the job warns, naming it. An error that stops the tool before any report means that
 * nothing was compared: the job fails, naming the cause.
 *
 * `git` is the real one, on throwaway repositories: which release the step compares with depends on the history.
 */

if (! function_exists('contractJobScript')) {
    /** The script of the step that runs the tool, as written in the workflow. */
    function contractJobScript(): string
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/php-package.yml');
        $job = substr($text, (int) strpos($text, "\n  contract:\n"));

        preg_match('/^      - name: Compare the PHP API with the latest release\n(?:        .*\n)*?        run: \|\n((?:          .*\n?|\n)+)/m', $job, $match);

        return rtrim((string) preg_replace('/^ {10}/m', '', $match[1] ?? ''))."\n";
    }

    /**
     * A throwaway repository, built by the given git commands.
     *
     * `commit <message>` makes a commit, empty if nothing is staged; `manifest <json>` stages a composer.json; `file
     * <path> <content>` stages a file (`rm <path>` is passed to git); anything else is passed to git as is.
     *
     * @param  list<string>  $commands
     * @param  array<string, mixed>  $manifest  The composer.json of the first commit
     */
    function contractJobRepository(array $commands, array $manifest = ['name' => 'acme/library']): string
    {
        $dir = harnessTempDir();
        $git = 'git -c user.name=test -c user.email=test@example.invalid -c commit.gpgsign=false -c tag.gpgsign=false';

        file_put_contents($dir.'/composer.json', (string) json_encode($manifest));

        foreach (['init -q -b main', 'add composer.json', ...$commands] as $command) {
            if (str_starts_with($command, 'manifest ')) {
                file_put_contents($dir.'/composer.json', substr($command, 9));
                $command = 'add composer.json';
            }

            if (str_starts_with($command, 'file ')) {
                [, $path, $content] = explode(' ', $command, 3);
                is_dir(dirname($dir.'/'.$path)) || mkdir(dirname($dir.'/'.$path), 0o755, true);
                file_put_contents($dir.'/'.$path, $content);
                $command = 'add '.escapeshellarg($path);
            }

            $command = preg_replace('/^commit (\S+)$/', 'commit -q --allow-empty -m $1', $command);
            exec('cd '.escapeshellarg($dir)." && {$git} {$command} 2>&1", $output, $status);

            if ($status !== 0) {
                throw new RuntimeException("git {$command} failed: ".implode("\n", $output));
            }
        }

        return $dir;
    }

    /**
     * Runs that script in a repository, with stand-ins for `composer` and the tool.
     *
     * The stand-in tool writes on its standard error what it received (the release compared with, its arguments, both
     * manifests, COLUMNS), then `$toolErrors`; on its standard output, `$toolOutput`.
     *
     * @param  string  $toolOutput  What the tool prints on its standard output (the JSON report)
     * @param  int  $toolStatus  The exit status of the tool
     * @param  list<string>|null  $history  The git commands that build the repository; one release tag by default
     * @param  array<string, mixed>  $manifest  The composer.json of the first commit
     * @param  string  $toolErrors  What the tool prints on its standard error
     * @return array{int, string}
     */
    function contractJobRun(string $toolOutput, int $toolStatus, ?array $history = null, array $manifest = ['name' => 'acme/library'], string $toolErrors = ''): array
    {
        $bin = harnessTempDir();
        $repository = contractJobRepository($history ?? ['commit first', 'tag v1.0.0'], $manifest);

        mkdir($bin.'/php-stubs/wordpress-stubs', 0o755, true);
        file_put_contents($bin.'/php-stubs/wordpress-stubs/wordpress-stubs.php', "<?php\n");
        file_put_contents($bin.'/composer', "#!/bin/bash\n[ \"\$2\" = config ] && echo '{$bin}'\nexit 0\n");
        file_put_contents($bin.'/roave-backward-compatibility-check', "#!/bin/bash\n{\nfrom=\${1#--from=}\nto=\${2#--to=}\necho \"compared with \$(git tag --points-at \"\$from^\" --list 'v[0-9]*')\"\necho \"arguments \$*\"\necho \"from \$(git show \"\$from:composer.json\" | jq -c .)\"\necho \"to \$(git show \"\$to:composer.json\" | jq -c .)\"\necho \"from files \$(git ls-tree -r --name-only \"\$from\" | paste -sd' ' -)\"\necho \"to files \$(git ls-tree -r --name-only \"\$to\" | paste -sd' ' -)\"\necho \"columns \$COLUMNS\"\ncat <<'ERRORS'\n{$toolErrors}\nERRORS\n} >&2\ncat <<'OUTPUT'\n{$toolOutput}\nOUTPUT\nexit {$toolStatus}\n");
        chmod($bin.'/composer', 0o755);
        chmod($bin.'/roave-backward-compatibility-check', 0o755);

        // The shell GitHub gives a `run:` step that names none: no pipefail
        $process = proc_open(['bash', '--noprofile', '--norc', '-e', '-c', contractJobScript()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repository, ['PATH' => $bin.':'.getenv('PATH')]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $output];
    }

    /**
     * A report as the tool writes it with `--format=json`.
     *
     * @param  list<array{0: string, 1: string, 2?: string, 3?: int}>  $changes  Each: modification type, description, path, line
     */
    function contractJobReport(array $changes): string
    {
        return (string) json_encode(['errors' => array_map(static fn (array $change): array => [
            'description' => $change[1],
            'path' => $change[2] ?? null,
            'line' => $change[3] ?? null,
            'column' => null,
            'modificationType' => $change[0],
        ], $changes)], JSON_UNESCAPED_SLASHES);
    }
}

it('finds the step that runs the tool, and reads its report in JSON', function (): void {
    expect(contractJobScript())->toContain('roave-backward-compatibility-check', '--format=json');
});

it('fails when the tool fails on its own, instead of reporting a comparison that never ran', function (): void {
    [$code, $output] = contractJobRun('', 1, toolErrors: "\nIn PsrAutoloaderMapping.php line 41:\n\n  An invalid empty string provided as a PSR mapping prefix\n\nroave-backwards-compatibility-check:assert-backwards-compatible [--from [FROM]]");

    expect($code)->toBe(1, $output)
        ->and($output)->toContain('::error::QA-05 could not compare the API with v1.0.0, the tool stopped: An invalid empty string provided as a PSR mapping prefix');
});

/*
 * The tool stops, before any report, when a class it found while listing the sources cannot be reflected by its name.
 * Nothing was compared: a warning would let a release with any break through. The terminal is wide, so that the
 * message the job quotes holds the whole class name (in an 80-column box it was split over two lines).
 */
it('fails, naming the class, when the tool stops on a class it cannot reflect', function (): void {
    $message = 'Roave\BetterReflection\Reflection\ReflectionClass "Acme\QueryMonitor\Data" could not be found in the located source';
    [$code, $output] = contractJobRun('', 1, toolErrors: "\nIn IdentifierNotFound.php line 26:\n\n  {$message}\n\n");

    expect($code)->toBe(1, $output)
        ->and($output)->toContain('columns 4096')
        ->and($output)->toContain("::error::QA-05 could not compare the API with v1.0.0, the tool stopped: {$message}")
        ->and($output)->not->toContain('::warning::');
});

it('fails when the tool finds a break, and annotates it', function (): void {
    [$code, $output] = contractJobRun(contractJobReport([['removed', 'Method Acme\B#run() was removed', 'src/B.php', 9]]), 3, toolErrors: '1 backwards-incompatible changes detected');

    expect($code)->toBe(3, $output)
        ->and($output)->toContain('::error file=src/B.php,line=9::Method Acme\B#run() was removed')
        ->and($output)->toContain('::error::1 backwards-incompatible changes against v1.0.0');
});

it('passes when the tool runs and finds nothing', function (): void {
    [$code, $output] = contractJobRun(contractJobReport([]), 0, toolErrors: 'No backwards-incompatible changes detected');

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('No backwards-incompatible changes detected')
        ->and($output)->not->toContain('::error')
        ->and($output)->not->toContain('::warning');
});

/*
 * What pollora/meilifacets met: a parent class from a package the check does not install (nwidart/laravel-modules), and
 * an enum whose constant is one of its cases (`public const self DEFAULT = self::SideSheet;`), which BetterReflection
 * refuses to evaluate. The tool reports both as changes, of the type "skipped".
 */
it('warns, naming each check the tool could not run, when nothing else is reported', function (): void {
    $report = contractJobReport([
        ['skipped', 'Roave\BetterReflection\Reflection\ReflectionClass "Vendor\Missing\Base" could not be found in the located source', 'src/Provider.php', 7],
        ['skipped', "An enum expression Acme\Mode::Fast is not supported in class Acme\Mode in file /app/src/Mode.php (line 11)\nsecond line 100%"],
    ]);
    // Other output may come before the report on the same stream
    [$code, $output] = contractJobRun("#StandWithUkraine\n{$report}", 3, toolErrors: '2 backwards-incompatible changes detected');

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('::warning file=src/Provider.php,line=7::Not compared, a limit of the tool and not a break: Roave\BetterReflection\Reflection\ReflectionClass "Vendor\Missing\Base" could not be found')
        ->and($output)->toContain('::warning::Not compared, a limit of the tool and not a break: An enum expression Acme\Mode::Fast is not supported in class Acme\Mode in file /app/src/Mode.php (line 11)%0Asecond line 100%25')
        ->and($output)->toContain('::warning::The API could not be compared in full with v1.0.0: 2 checks could not run')
        ->and($output)->not->toContain('::error');
});

it('fails on a break reported beside a check the tool could not run, and warns about that one', function (): void {
    [$code, $output] = contractJobRun(contractJobReport([
        ['skipped', 'Roave\BetterReflection\Reflection\ReflectionClass "Acme\Base" could not be found in the located source', 'src/A.php', 3],
        ['changed', 'The return type of Acme\B#run() changed from string to int', 'src/B.php', 9],
    ]), 3);

    expect($code)->toBe(3, $output)
        ->and($output)->toContain('::warning file=src/A.php,line=3::Not compared')
        ->and($output)->toContain('::error file=src/B.php,line=9::The return type of Acme\B#run() changed')
        ->and($output)->toContain('::error::1 backwards-incompatible changes against v1.0.0');
});

/*
 * The tool lists the classes of a PSR-4 directory by reading every file in it, then looks each one up by its name,
 * where PSR-4 knows only one file per class: a class declared in another class's file (pollora/meiliscout declared
 * QueryMonitor\Data in Collector.php) stopped the tool. Such a file moves to a class map, where a class is found by its
 * name wherever it is declared; moved, not added, or a class listed by both would be compared, and reported, twice.
 * Only such files: the tool looks up every name it meets, those of the dependencies too, in the project first, and a
 * class map directory is read file by file on each lookup. The whole of the framework's src/ as a class map took its
 * comparison from 20 seconds to over 8 minutes (0.1.51).
 */
it('moves to a class map only the files whose classes PSR-4 and PSR-0 do not find, read from each side', function (): void {
    $manifest = ['name' => 'acme/library', 'autoload' => [
        'psr-4' => ['Acme\\' => 'src/', 'Acme\\Extra\\' => ['extra/', 'more']],
        'psr-0' => ['Legacy_' => 'lib/'],
        'classmap' => ['stubs/'],
        'files' => ['helpers.php'],
    ]];
    $history = [
        // Found by PSR-4, though the file names other classes and holds an anonymous one
        'file src/Greeter.php <?php namespace Acme; #[Final] final class Greeter { public function make(): object { return new #[Anonymous] class { }; } public function name(): string { return Greeter::class; } }',
        'file src/Mode.php <?php namespace Acme; enum Mode: string { case Fast = "fast"; }',
        'file extra/Sub/Thing.php <?php namespace Acme\Extra\Sub; interface Thing { }',
        'file more/Other.php <?php namespace Acme\Extra; trait Other { }',
        'file lib/Legacy/Old/Thing.php <?php class Legacy_Old_Thing { }',
        'file src/functions.php <?php namespace Acme; function greet(): void { }',
        'file src/notes.txt class Text { }',
        // Not found: a second class in the file, a class in a file of another name, in another namespace
        'file src/Collector.php <?php namespace Acme; final class Collector { } final class Data { }',
        'file src/Misnamed.php <?php namespace Acme; final class Renamed { }',
        'file extra/Wrong.php <?php namespace Acme\Other; final class Wrong { }',
        'commit first',
        'tag v1.0.0',
        // HEAD has its own: one fixed, one added
        'rm -q src/Misnamed.php',
        'file src/Renamed.php <?php namespace Acme; final class Renamed { }',
        'file lib/Legacy/New.php <?php class Legacy_Newer { }',
        'commit second',
    ];

    [$code, $output] = contractJobRun(contractJobReport([]), 0, $history, $manifest);

    preg_match('/^from (\{.*)$/m', $output, $from);
    preg_match('/^to (\{.*)$/m', $output, $to);
    preg_match('/^from files (.*)$/m', $output, $fromFiles);
    preg_match('/^to files (.*)$/m', $output, $toFiles);

    expect($code)->toBe(0, $output);

    foreach ([$from[1] ?? '', $to[1] ?? ''] as $json) {
        expect(json_decode($json, true)['autoload'])->toBe([
            'psr-4' => ['Acme\\' => 'src/', 'Acme\\Extra\\' => ['extra/', 'more']],
            'psr-0' => ['Legacy_' => 'lib/'],
            'classmap' => ['harness-api-classmap', 'stubs/'],
            'files' => ['helpers.php'],
        ]);
    }

    $common = ['composer.json', 'extra/Sub/Thing.php', 'harness-api-classmap/extra/Wrong.php', 'harness-api-classmap/src/Collector.php', 'lib/Legacy/Old/Thing.php', 'more/Other.php', 'src/Greeter.php', 'src/Mode.php', 'src/functions.php', 'src/notes.txt'];
    $sorted = static function (array $files): array {
        sort($files);

        return $files;
    };

    expect(explode(' ', $fromFiles[1] ?? ''))->toBe($sorted([...$common, 'harness-api-classmap/src/Misnamed.php']))
        ->and(explode(' ', $toFiles[1] ?? ''))->toBe($sorted([...$common, 'harness-api-classmap/lib/Legacy/New.php', 'src/Renamed.php']))
        ->and($output)->toContain("Read as a class map in v1.0.0, the files whose classes PSR-4 and PSR-0 do not find:\nextra/Wrong.php\nsrc/Collector.php\nsrc/Misnamed.php\n");
});

it('leaves the autoloading as it is when no class is outside PSR-4', function (): void {
    $autoload = ['psr-4' => ['Acme\\' => 'src/']];
    [$code, $output] = contractJobRun(contractJobReport([]), 0, ['file src/Greeter.php <?php namespace Acme; final class Greeter { }', 'commit first', 'tag v1.0.0'], ['name' => 'acme/library', 'autoload' => $autoload]);

    preg_match('/^to (\{.*)$/m', $output, $to);

    expect($code)->toBe(0, $output)
        ->and(json_decode($to[1] ?? '', true)['autoload'])->toBe($autoload)
        ->and($output)->not->toContain('Read as a class map');
});

it('names a change in a file moved to the class map where the repository has it', function (): void {
    [$code, $output] = contractJobRun(contractJobReport([
        ['changed', 'The number of required arguments for Acme\Data#count() increased from 0 to 1', 'harness-api-classmap/src/Collector.php', 9],
        ['skipped', 'An enum expression Acme\Mode::Fast is not supported in class Acme\Mode in file /tmp/to/harness-api-classmap/src/Mode.php (line 3)', '/harness-api-classmap/src/Mode.php', 3],
    ]), 3);

    expect($code)->toBe(3, $output)
        ->and($output)->toContain('::error file=src/Collector.php,line=9::The number of required arguments for Acme\Data#count() increased')
        ->and($output)->toContain('::warning file=/src/Mode.php,line=3::Not compared, a limit of the tool and not a break: An enum expression Acme\Mode::Fast is not supported in class Acme\Mode in file /tmp/to/src/Mode.php (line 3)');
});

it('leaves the autoloading as it is when a namespace maps the root of the repository', function (): void {
    // A class map of the root would read vendor/, where the tool installs the dependencies
    $autoload = ['psr-4' => ['Acme\\' => '']];
    [$code, $output] = contractJobRun(contractJobReport([]), 0, null, ['name' => 'acme/library', 'autoload' => $autoload]);

    preg_match('/^to (.*)$/m', $output, $to);

    expect($code)->toBe(0, $output)
        ->and(json_decode($to[1] ?? '', true)['autoload'])->toBe($autoload);
});

it('requires, on both sides, what the project suggests and develops against, and no other development tool', function (): void {
    $old = ['name' => 'acme/library', 'require' => ['acme/runtime' => '^1.0'], 'require-dev' => ['acme/optional' => '^1.0']];
    $new = [
        'name' => 'acme/library',
        'require' => ['acme/runtime' => '^1.0'],
        'require-dev' => ['acme/optional' => '^2.0', 'acme/added' => '^3.0', 'acme/linter' => '^1.0'],
        'suggest' => ['acme/optional' => 'why', 'acme/added' => 'why', 'acme/never-installed' => 'why'],
    ];

    [$code, $output] = contractJobRun(contractJobReport([]), 0, ['commit first', 'tag v1.0.0', 'manifest '.json_encode($new), 'commit second'], $old);

    preg_match('/^from (.*)$/m', $output, $from);
    preg_match('/^to (.*)$/m', $output, $to);
    $from = json_decode($from[1] ?? '', true);
    $to = json_decode($to[1] ?? '', true);

    expect($code)->toBe(0, $output)
        ->and($from['require'])->toEqual(['acme/runtime' => '^1.0', 'acme/optional' => '^1.0', 'acme/added' => '^3.0'])
        ->and($to['require'])->toEqual(['acme/runtime' => '^1.0', 'acme/optional' => '^2.0', 'acme/added' => '^3.0'])
        // The other development dependencies stay: they weigh on what Composer resolves for the runtime ones
        ->and($from)->not->toHaveKey('require-dev.acme/optional')
        ->and($to['require-dev'])->toBe(['acme/linter' => '^1.0'])
        ->and($output)->not->toContain('--install-development-dependencies');
});

it('requires, on both sides, the packages a project names for this check only', function (): void {
    $manifest = ['name' => 'acme/library', 'extra' => ['pollora-qa' => ['api-check-require' => ['acme/parent' => '^2.0']]]];

    [$code, $output] = contractJobRun(contractJobReport([]), 0, ['commit first', 'tag v1.0.0', 'manifest '.json_encode($manifest), 'commit second']);

    preg_match('/^from (.*)$/m', $output, $from);
    preg_match('/^to (.*)$/m', $output, $to);

    expect($code)->toBe(0, $output)
        ->and(json_decode($from[1] ?? '', true)['require'])->toBe(['acme/parent' => '^2.0'])
        ->and(json_decode($to[1] ?? '', true)['require'])->toBe(['acme/parent' => '^2.0']);
});

it('serves the WordPress classes as a package to a repository analysed against WordPress, and to no other', function (): void {
    [, $without] = contractJobRun(contractJobReport([]), 0);
    [$code, $with] = contractJobRun(contractJobReport([]), 0, null, ['name' => 'acme/plugin', 'require-dev' => ['szepeviktor/phpstan-wordpress' => '^2.0']]);

    preg_match('/^from (.*)$/m', $with, $from);
    preg_match('/^to (.*)$/m', $with, $to);

    expect($code)->toBe(0, $with)
        ->and($without)->not->toContain('harness/wordpress-classes');

    foreach ([$from[1] ?? '', $to[1] ?? ''] as $json) {
        $manifest = json_decode($json, true);

        expect($manifest['require'])->toHaveKey('harness/wordpress-classes')
            ->and($manifest['repositories'][0]['type'])->toBe('path');
    }
});

it('has nothing to compare before the first release', function (): void {
    [$code, $output] = contractJobRun('must not run', 1, ['commit first']);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('No release tag yet')
        ->and($output)->not->toContain('must not run');
});

/*
 * Gitflow: the release is the merge of `develop` into `main`, and the tag sits on that merge commit, which `develop`
 * does not contain. `git describe` on `develop` therefore answers an older release.
 */
it('compares with the release made by merging the branch, though the branch does not contain its tag', function (): void {
    [$code, $output] = contractJobRun(contractJobReport([]), 0, [
        'commit first', 'tag v1.0.0', 'switch -q -c develop', 'commit feature',
        'switch -q main', 'merge -q --no-ff -m release develop', 'tag -a -m v1.1.0 v1.1.0',
        'switch -q develop', 'commit next',
    ]);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('compared with v1.1.0');
});

it('ignores a newer release that took nothing from a maintenance branch', function (): void {
    [, $output] = contractJobRun(contractJobReport([]), 0, [
        'commit first', 'tag v1.0.0', 'switch -q -c 1.x', 'commit fix', 'tag v1.0.1',
        'switch -q main', 'switch -q -c next', 'commit rewrite',
        'switch -q main', 'merge -q --no-ff -m release next', 'tag v2.0.0',
        'switch -q 1.x', 'commit more',
    ]);

    expect($output)->toContain('compared with v1.0.1');
});

it('takes a release over its own pre-releases, and skips tags that are not versions', function (): void {
    [, $output] = contractJobRun(contractJobReport([]), 0, [
        'commit first', 'tag v1.1.0-beta.2', 'commit second', 'tag v1.1.0', 'tag zz-marker', 'commit third',
    ]);

    expect($output)->toContain('compared with v1.1.0'.PHP_EOL);
});

it('keeps its own last release when the history carries higher tags of another package', function (): void {
    // A package extracted from a repository keeps that repository's tags, release merges included
    [, $output] = contractJobRun(contractJobReport([]), 0, [
        'commit first', 'switch -q -c develop', 'commit feature', 'switch -q main', 'merge -q --no-ff -m release develop', 'tag v13.0.0',
        'commit extracted', 'tag v0.1.0', 'commit next',
    ]);

    expect($output)->toContain('compared with v0.1.0'.PHP_EOL);
});
