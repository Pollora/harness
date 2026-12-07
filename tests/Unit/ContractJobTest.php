<?php

declare(strict_types=1);

/*
 * The "PHP API compatibility (QA-05)" job of php-package.yml, run with a stand-in for roave-backward-compatibility-check.
 *
 * The step pipes the tool through `tee`. GitHub runs a `run:` step with no `shell:` as `bash -e {0}`, which has no
 * pipefail: the status of the pipeline is then that of `tee`, so a tool that failed on its own (a dependency it cannot
 * read, an unsupported composer.json) read as success and the job compared nothing, green.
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
     * `commit <message>` makes an empty commit; anything else is passed to git as is.
     *
     * @param  list<string>  $commands
     */
    function contractJobRepository(array $commands): string
    {
        $dir = harnessTempDir();
        $git = 'git -c user.name=test -c user.email=test@example.invalid -c commit.gpgsign=false -c tag.gpgsign=false';

        foreach (['init -q -b main', ...$commands] as $command) {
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
     * @param  string  $toolOutput  What the tool prints
     * @param  int  $toolStatus  The exit status of the tool
     * @param  list<string>|null  $history  The git commands that build the repository; one release tag by default
     * @return array{int, string}
     */
    function contractJobRun(string $toolOutput, int $toolStatus, ?array $history = null): array
    {
        $bin = harnessTempDir();
        $repository = contractJobRepository($history ?? ['commit first', 'tag v1.0.0']);

        file_put_contents($bin.'/composer', "#!/bin/bash\n[ \"\$2\" = config ] && echo '{$bin}'\nexit 0\n");
        file_put_contents($bin.'/roave-backward-compatibility-check', "#!/bin/bash\necho \"called with \$1\"\ncat <<'OUTPUT'\n{$toolOutput}\nOUTPUT\nexit {$toolStatus}\n");
        chmod($bin.'/composer', 0o755);
        chmod($bin.'/roave-backward-compatibility-check', 0o755);

        // The shell GitHub gives a `run:` step that names none: no pipefail
        $process = proc_open(['bash', '--noprofile', '--norc', '-e', '-c', contractJobScript()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repository, ['PATH' => $bin.':'.getenv('PATH')]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $output];
    }
}

it('finds the step that runs the tool', function (): void {
    expect(contractJobScript())->toContain('roave-backward-compatibility-check', 'tee /tmp/bc-check.log');
});

it('fails when the tool fails on its own, instead of reporting a comparison that never ran', function (): void {
    [$code, $output] = contractJobRun('An invalid empty string provided as a PSR mapping prefix', 1);

    expect($code)->toBe(1, $output)
        ->and($output)->toContain('An invalid empty string provided as a PSR mapping prefix');
});

it('fails when the tool finds a break', function (): void {
    [$code] = contractJobRun('1 backwards-incompatible changes detected', 3);

    expect($code)->toBe(3);
});

it('passes, with the same output, when the tool runs and finds nothing', function (): void {
    [$code, $output] = contractJobRun('No backwards-incompatible changes detected', 0);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('No backwards-incompatible changes detected');
});

it('keeps warning, not failing, when a parent class is out of the reach of the autoloader', function (): void {
    [$code, $output] = contractJobRun('Class "WP_CLI_Command" could not be found in the located source', 1);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('::warning::The API could not be compared');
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
    [$code, $output] = contractJobRun('No backwards-incompatible changes detected', 0, [
        'commit first', 'tag v1.0.0', 'switch -q -c develop', 'commit feature',
        'switch -q main', 'merge -q --no-ff -m release develop', 'tag -a -m v1.1.0 v1.1.0',
        'switch -q develop', 'commit next',
    ]);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('called with --from=v1.1.0');
});

it('ignores a newer release that took nothing from a maintenance branch', function (): void {
    [, $output] = contractJobRun('', 0, [
        'commit first', 'tag v1.0.0', 'switch -q -c 1.x', 'commit fix', 'tag v1.0.1',
        'switch -q main', 'switch -q -c next', 'commit rewrite',
        'switch -q main', 'merge -q --no-ff -m release next', 'tag v2.0.0',
        'switch -q 1.x', 'commit more',
    ]);

    expect($output)->toContain('called with --from=v1.0.1');
});

it('takes a release over its own pre-releases, and skips tags that are not versions', function (): void {
    [, $output] = contractJobRun('', 0, [
        'commit first', 'tag v1.1.0-beta.2', 'commit second', 'tag v1.1.0', 'tag zz-marker', 'commit third',
    ]);

    expect($output)->toContain('called with --from=v1.1.0'.PHP_EOL);
});

it('keeps its own last release when the history carries higher tags of another package', function (): void {
    // A package extracted from a repository keeps that repository's tags, release merges included
    [, $output] = contractJobRun('', 0, [
        'commit first', 'switch -q -c develop', 'commit feature', 'switch -q main', 'merge -q --no-ff -m release develop', 'tag v13.0.0',
        'commit extracted', 'tag v0.1.0', 'commit next',
    ]);

    expect($output)->toContain('called with --from=v0.1.0'.PHP_EOL);
});
