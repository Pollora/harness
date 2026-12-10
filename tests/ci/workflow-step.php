<?php

declare(strict_types=1);

/*
 * Prints the `run:` script of one step of a workflow, as GitHub would run it.
 *
 *     php tests/ci/workflow-step.php <workflow file> <job id> <step name>
 *
 * The same reading as contractJobScript() in tests/Unit/ContractJobTest.php, for any job and for a one-line
 * `run:` too. Exits 1 when the step or its script is not found, so a renamed step cannot make a gate look
 * like it passed.
 */

[, $workflow, $jobId, $stepName] = $argv + [null, '', '', ''];
$text = (string) @file_get_contents($workflow);
$start = strpos($text, "\n  {$jobId}:\n");

if ($start === false) {
    fwrite(STDERR, "No job {$jobId} in {$workflow}\n");
    exit(1);
}

$job = substr($text, $start + 1);

// The job ends where the next one starts
if (preg_match('/\n  [A-Za-z0-9_-]+:\n/', $job, $next, PREG_OFFSET_CAPTURE) === 1) {
    $job = substr($job, 0, $next[0][1] + 1);
}

$step = '/^      - name: '.preg_quote($stepName, '/').'\n(?:        (?!run:).*\n)*?        run: ';
$script = null;

if (preg_match($step.'\|\n((?:          .*\n?|\n)+)/m', $job, $match) === 1) {
    $script = rtrim((string) preg_replace('/^ {10}/m', '', $match[1]))."\n";
} elseif (preg_match($step.'(\S.*)$/m', $job, $match) === 1) {
    $script = $match[1]."\n";
}

if ($script === null || trim($script) === '') {
    fwrite(STDERR, "No run script for the step \"{$stepName}\" of the job {$jobId}\n");
    exit(1);
}

echo $script;
