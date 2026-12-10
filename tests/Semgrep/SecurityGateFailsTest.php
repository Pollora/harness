<?php

declare(strict_types=1);

use Pollora\Harness\Check\Plan;
use Pollora\Harness\Check\Runner;
use Pollora\Harness\Check\Step;
use Pollora\Harness\Check\StepResult;
use Pollora\Harness\Config\HarnessConfig;
use Pollora\Harness\Console\Io;
use Pollora\Harness\Support\Paths;

/*
 * SemgrepRulesTest proves which lines each rule reports. This file proves the gate
 * itself: the "Security patterns" step the plan builds (its command, `--error`, its
 * rule files) fails on the fixtures, and names every rule it should have caught.
 * Semgrep skips tests/ by default, so the fixtures are scanned from a copy.
 */

/**
 * Copies the Semgrep fixtures into a fresh directory, as a project's src/.
 */
function securityGateFixtureCopy(): string
{
    $copy = harnessTempDir();
    $root = (string) realpath(__DIR__.'/../Fixtures/semgrep/src');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $fixture) {
        $target = $copy.'/src/'.substr($fixture->getPathname(), strlen($root) + 1);
        is_dir(dirname($target)) || mkdir(dirname($target), 0o777, true);
        copy($fixture->getPathname(), $target);
    }

    return $copy;
}

it('fails the security gate and names each rule the fixtures break', function (string $profile): void {
    if (Paths::which('semgrep') === null) {
        if (getenv('CI') !== false && getenv('CI') !== '') {
            $this->fail('semgrep is not installed: in CI this gate must be proven, never skipped');
        }

        $this->markTestSkipped('semgrep is not installed (pipx install semgrep)');
    }

    $cwd = securityGateFixtureCopy();
    $plan = new Plan(HarnessConfig::fromArray(['profile' => $profile]), $cwd);
    $steps = array_values(array_filter($plan->full(), static fn (Step $step): bool => $step->name === 'Security patterns'));

    $stdout = fopen('php://memory', 'w+');
    $results = (new Runner(new Io($cwd, [], [], $stdout, $stdout), $cwd))->run($steps);
    rewind($stdout);
    $output = (string) stream_get_contents($stdout);

    expect($steps)->toHaveCount(1)
        ->and($steps[0]->action)->toBeArray()->toContain('--error')
        ->and($results[0]['result']->status)->toBe(StepResult::FAILED);

    foreach (['sec-01', 'sec-02', 'sec-03', 'sec-06', 'sec-07', 'sec-10', 'sec-11', 'sec-12', 'sec-13'] as $rule) {
        expect($output)->toContain('pollora.'.$rule.'.');
    }
})->with(['core', 'framework']);
