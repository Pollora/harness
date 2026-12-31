<?php

declare(strict_types=1);

namespace Pollora\Harness\Console\Commands;

use Pollora\Harness\Check\MutationBaseline;
use Pollora\Harness\Check\MutationBaselinePublisher;
use Pollora\Harness\Console\Command;
use Pollora\Harness\Console\Io;

/**
 * `pollora-qa mutation-baseline-publish`: pushes the cache file a run left behind to its branch.
 *
 * The run pushes as it goes and at its end; this is for the case where it did not get to the end (the job's time
 * limit, a failed step): the last file it wrote is merged into the branch like any other push, so what was measured
 * since the last checkpoint is not lost.
 */
final class MutationBaselinePublishCommand implements Command
{
    public function name(): string
    {
        return 'mutation-baseline-publish';
    }

    public function description(): string
    {
        return 'Merge the cache file a run left behind into the cache branch and push it';
    }

    public function usage(): string
    {
        return <<<'TXT'
              --file=FILE       The cache to push (default .harness/mutation-baseline.json)
              --store=BRANCH    The branch to push to (default harness/mutation-baseline)
            TXT;
    }

    public function run(Io $io): int
    {
        $path = $io->option('file') ?? '.harness/mutation-baseline.json';
        $path = str_starts_with($path, '/') ? $path : $io->cwd.'/'.$path;

        if (! is_file($path)) {
            $io->line('No cache file at '.$path.': nothing to push.');

            return self::SUCCESS;
        }

        $cache = MutationBaseline::read($path);

        if (is_string($cache)) {
            $io->error('The cache file cannot be used ('.$cache.'): nothing was pushed.');

            return self::FAILURE;
        }

        $token = getenv('HARNESS_PUBLISH_TOKEN');
        $result = (new MutationBaselinePublisher($io->cwd, $io->option('store') ?? MutationBaseline::STORE_BRANCH, $token === false || $token === '' ? null : $token))
            ->publish($cache, 'Mutation cache so far at '.substr($cache->commit, 0, 12));
        $io->line($result['message']);

        return ! $result['pushed'] && str_starts_with($result['message'], 'Could not') ? self::FAILURE : self::SUCCESS;
    }
}
