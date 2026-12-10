<?php

declare(strict_types=1);

dataset('secret scanning workflows', ['php-package.yml', 'template.yml']);

it('scans the history of the change only, not every branch', function (string $workflow): void {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/'.$workflow);

    preg_match_all('/^\s+run: docker run .*gitleaks.*$/m', $text, $runs);

    expect($runs[0])->toHaveCount(1)
        ->and($runs[0][0])->toContain(' git /repo ')
        ->and($runs[0][0])->toEndWith('--log-opts=HEAD');
})->with('secret scanning workflows');

it('checks out the full history, so the scan still reads every commit of the change', function (string $workflow): void {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/'.$workflow);
    $job = substr($text, (int) strpos($text, 'name: Secrets (SEC-08)'));
    $job = substr($job, 0, (int) strpos($job, 'Scan the history with gitleaks'));

    expect($job)->toContain('fetch-depth: 0');
})->with('secret scanning workflows');
