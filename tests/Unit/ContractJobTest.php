<?php

declare(strict_types=1);

/*
 * The "PHP API compatibility (QA-05)" job of php-package.yml, run with a stand-in for roave-backward-compatibility-check.
 *
 * The step pipes the tool through `tee`. GitHub runs a `run:` step with no `shell:` as `bash -e {0}`, which has no
 * pipefail: the status of the pipeline is then that of `tee`, so a tool that failed on its own (a dependency it cannot
 * read, an unsupported composer.json) read as success and the job compared nothing, green.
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
     * Runs that script in a directory whose `git`, `composer` and tool are stand-ins.
     *
     * @param  string  $toolOutput  What the tool prints
     * @param  int  $toolStatus  The exit status of the tool
     * @param  bool  $tagged  Whether the repository has a release tag
     * @return array{int, string}
     */
    function contractJobRun(string $toolOutput, int $toolStatus, bool $tagged = true): array
    {
        $bin = harnessTempDir();
        $tag = $tagged ? 'echo v1.0.0' : 'exit 128';

        file_put_contents($bin.'/git', "#!/bin/bash\n{$tag}\n");
        file_put_contents($bin.'/composer', "#!/bin/bash\n[ \"\$2\" = config ] && echo '{$bin}'\nexit 0\n");
        file_put_contents($bin.'/roave-backward-compatibility-check', "#!/bin/bash\ncat <<'OUTPUT'\n{$toolOutput}\nOUTPUT\nexit {$toolStatus}\n");
        chmod($bin.'/git', 0o755);
        chmod($bin.'/composer', 0o755);
        chmod($bin.'/roave-backward-compatibility-check', 0o755);

        // The shell GitHub gives a `run:` step that names none: no pipefail
        $process = proc_open(['bash', '--noprofile', '--norc', '-e', '-c', contractJobScript()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $bin.':'.getenv('PATH')]);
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
    [$code, $output] = contractJobRun('must not run', 1, tagged: false);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('No release tag yet')
        ->and($output)->not->toContain('must not run');
});
