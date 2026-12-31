<?php

declare(strict_types=1);

namespace Pollora\Harness\Console\Commands;

use Pollora\Harness\Check\MutationBaseline;
use Pollora\Harness\Check\MutationBaselinePublisher;
use Pollora\Harness\Check\MutationBaselineUpdate;
use Pollora\Harness\Check\MutationRun;
use Pollora\Harness\Config\HarnessConfig;
use Pollora\Harness\Console\Command;
use Pollora\Harness\Console\Io;

/**
 * `pollora-qa mutation-baseline`: measures the mutation score of the source files of the checkout, one file at a time,
 * and writes the cache `check --mutation --mutation-baseline=FILE` compares a change with. The scheduled job of
 * `mutation-baseline.yml` runs it on the branch pull requests target and pushes the file to its own branch.
 */
final class MutationBaselineCommand implements Command
{
    public function name(): string
    {
        return 'mutation-baseline';
    }

    public function description(): string
    {
        return 'Measure the mutation score of each source file and write the cache the changed-relative gate reads';
    }

    public function usage(): string
    {
        return <<<'TXT'
              --previous=FILE   The cache the last run wrote: its scores are kept for the files that did not change
              --output=FILE     Where to write the cache (default .harness/mutation-baseline.json)
              --minutes=N       Time budget (default mutation.baseline.minutes, 300)
              --files=A,B       Measure these files only (every source file is still listed)
              --shard=N/M       Measure the N-th of M shares of the files (a job of a sharded run); every file is still listed
              --processes=N     Workers of Pest's parallel run (default mutation.baseline.processes, else Pest's own choice)
              --publish         Push the partial cache to its branch as the run goes, and at the end (reads the token in HARNESS_PUBLISH_TOKEN)
              --store=BRANCH    The branch --publish pushes to (default harness/mutation-baseline)
              --checkpoint-minutes=N   Minutes between two pushes (default mutation.baseline.checkpoint_minutes, 20)
            TXT;
    }

    public function run(Io $io): int
    {
        $settings = HarnessConfig::load($io->cwd)->mutation;
        $previous = null;
        $previousPath = $io->option('previous');

        if ($previousPath !== null) {
            $read = MutationBaseline::read($this->path($io, $previousPath));

            if (is_string($read)) {
                $io->line($io->warning(sprintf('! The previous cache cannot be used (%s): every file is measured anew.', $read)));
            } else {
                $previous = $read;
            }
        }

        $minutes = $io->option('minutes') ?? (string) $settings->baselineMinutes;

        if (preg_match('/^[1-9]\d*$/', $minutes) !== 1) {
            $io->error(sprintf('--minutes is "%s": give a whole number of minutes.', $minutes));

            return self::FAILURE;
        }

        $files = $io->option('files');
        $only = $files === null ? null : array_values(array_filter(explode(',', $files), static fn (string $file): bool => $file !== ''));
        $shard = null;
        $shardOption = $io->option('shard');

        if ($shardOption !== null) {
            if (preg_match('#^([1-9]\d*)/([1-9]\d*)$#', $shardOption, $parts) !== 1 || (int) $parts[1] > (int) $parts[2]) {
                $io->error(sprintf('--shard is "%s": give N/M, with N from 1 to M (for example 2/6).', $shardOption));

                return self::FAILURE;
            }

            $shard = [(int) $parts[1], (int) $parts[2]];
        }

        $processesOption = $io->option('processes');

        if ($processesOption !== null && preg_match('/^[1-9]\d*$/', $processesOption) !== 1) {
            $io->error(sprintf('--processes is "%s": give a whole number of workers.', $processesOption));

            return self::FAILURE;
        }

        $processes = $processesOption === null ? $settings->baselineProcesses : (int) $processesOption;
        $checkpointOption = $io->option('checkpoint-minutes') ?? (string) $settings->baselineCheckpointMinutes;

        if (preg_match('/^[1-9]\d*$/', $checkpointOption) !== 1) {
            $io->error(sprintf('--checkpoint-minutes is "%s": give a whole number of minutes.', $checkpointOption));

            return self::FAILURE;
        }

        $output = $this->path($io, $io->option('output') ?? '.harness/mutation-baseline.json');
        $publisher = null;

        if ($io->flag('publish')) {
            $token = getenv('HARNESS_PUBLISH_TOKEN');
            // The tests of the repository run in child processes of this one: they must not inherit a token that writes
            putenv('HARNESS_PUBLISH_TOKEN');
            $publisher = new MutationBaselinePublisher($io->cwd, $io->option('store') ?? MutationBaseline::STORE_BRANCH, $token === false || $token === '' ? null : $token);
        }

        $lastPush = time();
        $checkpoint = function (MutationBaseline $baseline) use ($output, $publisher, $io, &$lastPush, $checkpointOption): void {
            self::write($output, $baseline);

            if ($publisher instanceof MutationBaselinePublisher && time() - $lastPush >= (int) $checkpointOption * 60) {
                $lastPush = time();
                $io->line('  '.$publisher->publish($baseline, 'Mutation cache so far at '.substr($baseline->commit, 0, 12))['message']);
            }
        };
        $update = new MutationBaselineUpdate(
            $io->cwd,
            $previous,
            (int) $minutes,
            $settings->baselineMaxAgeDays,
            $only,
            static fn (string $cwd, array $paths): array => MutationRun::run($cwd, $paths, $processes),
            shard: $shard,
            log: static function (string $line) use ($io): void {
                $io->line($line);
            },
            checkpoint: $checkpoint,
            cleanup: static function () use ($io): void {
                MutationRun::clearTemporaryMutants($io->cwd);
            },
        );
        ['baseline' => $baseline, 'lines' => $lines] = $update->run();

        if (! $baseline instanceof MutationBaseline) {
            foreach ($lines as $line) {
                $io->error($line);
            }

            return self::FAILURE;
        }

        self::write($output, $baseline);

        foreach ($lines as $line) {
            $io->line($line);
        }

        $io->line($io->success('✔ ').'Mutation cache written to '.$output);

        if ($publisher instanceof MutationBaselinePublisher) {
            $result = $publisher->publish($baseline, 'Mutation cache of '.($settings->baselineBranch ?? 'the branch').' at '.substr($baseline->commit, 0, 12));
            $io->line('  '.$result['message']);

            if (! $result['pushed'] && str_starts_with($result['message'], 'Could not')) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * Writes the cache whole or not at all: a job stopped in the middle of a write leaves the previous file, not half of one.
     */
    private static function write(string $path, MutationBaseline $baseline): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($temporary, $baseline->toJson());
        rename($temporary, $path);
    }

    private function path(Io $io, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $io->cwd.'/'.$path;
    }
}
