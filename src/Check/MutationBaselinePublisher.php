<?php

declare(strict_types=1);

namespace Pollora\Harness\Check;

use Closure;

/**
 * Pushes the mutation cache to its branch, without ever replacing what the branch holds.
 *
 * The cache job pushes while it measures (every few minutes, so that a runner stopped in the middle costs a few
 * minutes), and the jobs of a sharded run each push their own share. So a push is never "my file replaces yours": it
 * fetches the branch, merges its cache into the one found there (`MutationBaseline::merge()`, which loses no measure),
 * and pushes the result as a commit on top of the branch's tip, without force. If the branch moved in between (another
 * job pushed), the push is refused by the remote; the publisher fetches again, merges again, and retries.
 *
 * Pushing what the branch already holds writes nothing: the tree of the commit is compared with the tip's first.
 */
final class MutationBaselinePublisher
{
    /** The local ref the store branch is fetched to. */
    private const string REF = 'refs/harness/mutation-baseline';

    /** @var Closure(int): void */
    private readonly Closure $wait;

    /**
     * @param  string  $cwd  A checkout of the repository: the commit is made in its object store and pushed from it
     * @param  string  $store  The branch the cache lives on (`harness/mutation-baseline`)
     * @param  string|null  $token  A token that may write the repository; null pushes without credentials (a local remote)
     * @param  string  $remote  The remote's name
     * @param  int  $attempts  How many times a push the remote refused is retried
     * @param  (callable(int): void)|null  $wait  Called with the seconds to wait before a retry; sleeps by default
     */
    public function __construct(
        private readonly string $cwd,
        private readonly string $store = MutationBaseline::STORE_BRANCH,
        private readonly ?string $token = null,
        private readonly string $remote = 'origin',
        private readonly int $attempts = 5,
        ?callable $wait = null,
    ) {
        $this->wait = $wait === null ? static function (int $seconds): void {
            sleep($seconds);
        } : Closure::fromCallable($wait);
    }

    /**
     * Merges the cache into the branch and pushes it.
     *
     * @return array{pushed: bool, message: string} `pushed` is false (and the message says why) when nothing needed pushing or the push failed; a failure is told apart by the message starting with "Could not"
     */
    public function publish(MutationBaseline $cache, string $message): array
    {
        $reason = 'no attempt was made';

        for ($attempt = 1; $attempt <= $this->attempts; $attempt++) {
            $remote = $this->fetch();

            if ($remote === false) {
                return ['pushed' => false, 'message' => 'Could not fetch '.$this->store.' from '.$this->remote.': the cache was not pushed.'];
            }

            $merged = $remote instanceof MutationBaseline ? MutationBaseline::merge([$remote, $cache]) : $cache;
            $json = $merged->toJson();
            $blob = $this->git(['hash-object', '-w', '--stdin'], $json);
            $tree = $blob === null ? null : $this->git(['mktree'], sprintf("100644 blob %s\t%s\n", $blob, MutationBaseline::FILE));
            $parent = $this->git(['rev-parse', '--verify', '--quiet', self::REF]);

            if ($tree === null) {
                return ['pushed' => false, 'message' => 'Could not write the cache into the repository: nothing was pushed.'];
            }

            if ($parent !== null && $this->git(['rev-parse', $parent.'^{tree}']) === $tree) {
                return ['pushed' => false, 'message' => 'The branch already holds this cache: nothing to push.'];
            }

            $commit = $this->git(['commit-tree', $tree, ...($parent === null ? [] : ['-p', $parent]), '-m', $message], null, [
                'GIT_AUTHOR_NAME' => 'github-actions[bot]',
                'GIT_AUTHOR_EMAIL' => '41898282+github-actions[bot]@users.noreply.github.com',
                'GIT_COMMITTER_NAME' => 'github-actions[bot]',
                'GIT_COMMITTER_EMAIL' => '41898282+github-actions[bot]@users.noreply.github.com',
            ]);

            if ($commit === null) {
                return ['pushed' => false, 'message' => 'Could not make the commit of the cache: nothing was pushed.'];
            }

            // No force: a branch that moved since the fetch refuses the push, and the cache is merged again on the new tip
            $push = $this->run(['push', '--quiet', $this->remote, $commit.':refs/heads/'.$this->store], null, $this->credentials());

            if ($push['code'] === 0) {
                return ['pushed' => true, 'message' => sprintf('Pushed %s to %s: %s.', substr($commit, 0, 12), $this->store, $message)];
            }

            $reason = trim($push['error']);
            ($this->wait)(min(2 ** $attempt, 30));
        }

        return ['pushed' => false, 'message' => sprintf('Could not push the cache to %s after %d attempts (%s).', $this->store, $this->attempts, self::firstLine($reason))];
    }

    private static function firstLine(string $text): string
    {
        $line = strtok($text, "\n");

        return $line === false ? 'no reason given' : $line;
    }

    /**
     * The cache the store branch holds.
     *
     * @return MutationBaseline|false|null null when the branch has none yet, false when it cannot be fetched
     */
    private function fetch(): MutationBaseline|false|null
    {
        $listed = $this->run(['ls-remote', '--exit-code', '--heads', $this->remote, 'refs/heads/'.$this->store], null, $this->credentials());

        // 2 is "no such ref": the first push creates the branch
        if ($listed['code'] === 2) {
            $this->git(['update-ref', '-d', self::REF]);

            return null;
        }

        if ($listed['code'] !== 0) {
            return false;
        }

        $fetch = $this->run(['fetch', '--quiet', '--no-tags', '--depth=1', $this->remote, '+refs/heads/'.$this->store.':'.self::REF], null, $this->credentials());

        if ($fetch['code'] !== 0) {
            return false;
        }

        $json = $this->git(['show', self::REF.':'.MutationBaseline::FILE]);

        if ($json === null) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'pollora-cache-');

        if ($path === false) {
            return false;
        }

        file_put_contents($path, $json);
        $read = MutationBaseline::read($path);
        unlink($path);

        // A branch whose file this harness cannot read (another format) is replaced by the cache, not merged
        return is_string($read) ? null : $read;
    }

    /**
     * The token as git's configuration in the environment: the command line of a process is visible to the others on
     * the machine, its environment is not.
     *
     * @return array<string, string>
     */
    private function credentials(): array
    {
        if ($this->token === null) {
            return [];
        }

        return [
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://github.com/.extraheader',
            'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic '.base64_encode('x-access-token:'.$this->token),
        ];
    }

    /**
     * What a git command prints, trimmed; null when it fails or prints nothing.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    private function git(array $arguments, ?string $input = null, array $environment = []): ?string
    {
        $result = $this->run($arguments, $input, $environment);

        if ($result['code'] !== 0) {
            return null;
        }

        $output = trim($result['output']);

        return $output === '' ? null : $output;
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return array{code: int, output: string, error: string}
     */
    private function run(array $arguments, ?string $input = null, array $environment = []): array
    {
        $process = proc_open(['git', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->cwd, $environment === [] ? null : [...getenv(), ...$environment]);

        if (! is_resource($process)) {
            return ['code' => 1, 'output' => '', 'error' => 'git could not be started'];
        }

        if ($input !== null) {
            fwrite($pipes[0], $input);
        }

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'output' => $output, 'error' => $error];
    }
}
