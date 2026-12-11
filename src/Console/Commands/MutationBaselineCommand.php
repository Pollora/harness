<?php

declare(strict_types=1);

namespace Pollora\Harness\Console\Commands;

use Pollora\Harness\Check\MutationBaseline;
use Pollora\Harness\Check\MutationBaselineUpdate;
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
        $update = new MutationBaselineUpdate($io->cwd, $previous, (int) $minutes, $settings->baselineMaxAgeDays, $only);
        ['baseline' => $baseline, 'lines' => $lines] = $update->run();

        if (! $baseline instanceof MutationBaseline) {
            foreach ($lines as $line) {
                $io->error($line);
            }

            return self::FAILURE;
        }

        $output = $this->path($io, $io->option('output') ?? '.harness/mutation-baseline.json');

        if (! is_dir(dirname($output))) {
            mkdir(dirname($output), 0o755, true);
        }

        file_put_contents($output, $baseline->toJson());

        foreach ($lines as $line) {
            $io->line($line);
        }

        $io->line($io->success('✔ ').'Mutation cache written to '.$output);

        return self::SUCCESS;
    }

    private function path(Io $io, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $io->cwd.'/'.$path;
    }
}
