#!/usr/bin/env bash
# Proves that a gate living only in .github/workflows/php-package.yml fails when it must.
#
#     bash tests/ci/gates-fail.sh qa-05|qa-05-limits|sec-08|mutation-cache
#
# Each case builds a throwaway repository that breaks the rule, then runs the step's own script,
# read from the workflow (never retyped), with the shell GitHub gives a `run:` that names none:
# `bash -e {0}`, without pipefail. The case passes only if the step exits non-zero AND prints
# the finding expected, so a step that fails for another reason does not count. `qa-05-limits` is the
# other side: what the tool cannot check is reported, as a warning, and does not fail the step.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
workflow="$root/.github/workflows/php-package.yml"
git=(git -c user.name=test -c user.email=test@example.invalid -c commit.gpgsign=false -c tag.gpgsign=false)

# Runs a step of the workflow in the given directory; sets $status and leaves the output in $log. A fourth argument
# names another workflow file of .github/workflows.
run_step() {
  local job=$1 step=$2 dir=$3 file=${4:-$workflow} script
  case "$file" in /*) ;; *) file="$root/.github/workflows/$file" ;; esac
  script=$(mktemp)
  php "$root/tests/ci/workflow-step.php" "$file" "$job" "$step" > "$script"
  echo "::group::Script of \"$step\" ($job), run with bash -e"
  cat "$script"
  echo "::endgroup::"
  log=$(mktemp)
  status=0
  (cd "$dir" && bash -e "$script") > "$log" 2>&1 || status=$?
  cat "$log"
}

# The step must have failed, and said why.
expect_failure() {
  local gate=$1
  shift
  if [ "$status" -eq 0 ]; then
    echo "::error::$gate passed on a repository that breaks it"
    exit 1
  fi
  for pattern in "$@"; do
    if ! grep -qE -- "$pattern" "$log"; then
      echo "::error::$gate failed (exit $status) without the expected finding: $pattern"
      exit 1
    fi
  done
  echo "$gate failed as it must: exit code $status, finding matched: $*"
}

# The step must have passed, and said what it could not check.
expect_success() {
  local gate=$1
  shift
  if [ "$status" -ne 0 ]; then
    echo "::error::$gate failed (exit $status) on a repository that does not break it"
    exit 1
  fi
  for pattern in "$@"; do
    if ! grep -qE -- "$pattern" "$log"; then
      echo "::error::$gate passed without the expected output: $pattern"
      exit 1
    fi
  done
  echo "$gate passed as it must, output matched: $*"
}

# A released library (v1.0.0) the tool must read in full, though it cannot check all of it: a class declared in
# another class's file (outside PSR-4), an enum whose constant is one of its cases (BetterReflection does not evaluate
# it), a class extending one from a package nothing installs (an optional dependency).
qa05_library() {
  repo=$(mktemp -d)
  cd "$repo"
  "${git[@]}" init -q -b main
  echo '{"name": "acme/greeter", "autoload": {"psr-4": {"Acme\\": "src/"}}}' > composer.json
  mkdir src
  printf '<?php\n\nnamespace Acme;\n\nfinal class Greeter\n{\n    public function greet(string $name): string\n    {\n        return "Hello $name";\n    }\n}\n' > src/Greeter.php
  printf '<?php\n\nnamespace Acme;\n\nfinal class Collector\n{\n    public function data(): Data\n    {\n        return new Data();\n    }\n}\n\nfinal class Data\n{\n    public function count(): int\n    {\n        return 0;\n    }\n}\n' > src/Collector.php
  printf '<?php\n\nnamespace Acme;\n\nenum Mode: string\n{\n    case Fast = "fast";\n    case Slow = "slow";\n\n    public const self DEFAULT = self::Fast;\n}\n' > src/Mode.php
  printf '<?php\n\nnamespace Acme;\n\nclass Provider extends \\Optional\\Modules\\ServiceProvider\n{\n    public function boot(): void\n    {\n    }\n}\n' > src/Provider.php
  "${git[@]}" add -A
  "${git[@]}" commit -q -m 'Library'
  "${git[@]}" tag -a v1.0.0 -m v1.0.0
}

case "${1:-}" in
  qa-05)
    qa05_library
    # A second required parameter, in a PSR-4 class and in the class declared in another's file: every caller breaks
    printf '<?php\n\nnamespace Acme;\n\nfinal class Greeter\n{\n    public function greet(string $name, int $times): string\n    {\n        return str_repeat("Hello $name", $times);\n    }\n}\n' > src/Greeter.php
    sed -i 's/public function count(): int/public function count(int $from): int/' src/Collector.php
    "${git[@]}" commit -q -am 'Break two signatures'
    run_step contract 'Compare the PHP API with the latest release' "$repo"
    # Exactly two: each class compared once, though its directory is read as a class map
    expect_failure QA-05 'Comparing the PHP API with v1\.0\.0' 'Acme\\Greeter#greet\(\)' 'Acme\\Data#count\(\)' '::error::2 backwards-incompatible changes against v1\.0\.0'
    ;;
  qa-05-limits)
    qa05_library
    printf '\n// A change that breaks nothing\n' >> src/Greeter.php
    "${git[@]}" commit -q -am 'Comment'
    run_step contract 'Compare the PHP API with the latest release' "$repo"
    expect_success QA-05 'Comparing the PHP API with v1\.0\.0' '::warning.*Optional\\Modules\\ServiceProvider' '::warning.*An enum expression Acme\\Mode::Fast is not supported' '::warning::The API could not be compared in full with v1\.0\.0'
    if grep -q '^::error' "$log"; then
      echo "::error::QA-05 passed but annotated an error"
      exit 1
    fi
    ;;
  sec-08)
    repo=$(mktemp -d)
    cd "$repo"
    "${git[@]}" init -q -b main
    # A token shaped like a GitHub personal access token, made here so that no such string is ever committed
    # to this repository (its own gitleaks gate would report it)
    prefix='gh'
    token="${prefix}p_$(head -c 512 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | head -c 36)"
    printf '<?php\n\nreturn [\n    "token" => "%s",\n];\n' "$token" > config.php
    "${git[@]}" add -A
    "${git[@]}" commit -q -m 'Configuration'
    run_step secrets 'Scan the history with gitleaks' "$repo"
    expect_failure SEC-08 'leaks found: [1-9]'
    ;;
  mutation-cache)
    # The repository: its develop branch, and a bare origin the steps fetch from and push to, as GitHub's would be
    origin=$(mktemp -d)
    git init -q --bare "$origin"
    repo=$(mktemp -d)
    cd "$repo"
    "${git[@]}" init -q -b develop
    echo '{}' > composer.json
    "${git[@]}" add -A
    "${git[@]}" commit -q -m 'Develop'
    "${git[@]}" remote add origin "$origin"
    "${git[@]}" push -q origin develop
    mkdir .harness
    written=$(date -u -d '30 days ago' +%Y-%m-%dT%H:%M:%S+00:00)
    printf '{"format": 1, "commit": "%s", "updated_at": "%s", "files": {}}\n' "$(git rev-parse HEAD)" "$written" > .harness/mutation-baseline.json
    export TOKEN='' STORE=harness/mutation-baseline BRANCH=develop MAX_AGE_DAYS=7

    # The job pushes the cache through the harness's own command, as it does in the workflow
    mkdir -p vendor/bin
    printf '#!/bin/sh\nexec php "%s/bin/pollora-qa" "$@"\n' "$root" > vendor/bin/pollora-qa
    chmod +x vendor/bin/pollora-qa
    export HARNESS_PUBLISH_TOKEN=''

    # The scheduled job publishes the cache on a branch of its own, then finds nothing to push for the same file
    run_step measure 'Publish what was measured' "$repo" mutation-baseline.yml
    expect_success 'Publishing the mutation cache' 'Pushed [0-9a-f]+ to harness/mutation-baseline: Mutation cache so far at'
    git fetch -q origin "+refs/heads/$STORE:refs/harness/mutation-baseline"
    run_step measure 'Publish what was measured' "$repo" mutation-baseline.yml
    expect_success 'Publishing an unchanged mutation cache' 'The branch already holds this cache: nothing to push'

    # A pull request's checkout reads it from origin, and says it is stale
    pull=$(mktemp -d)
    git clone -q -b develop "$origin" "$pull"
    export GITHUB_OUTPUT GITHUB_STEP_SUMMARY
    GITHUB_OUTPUT=$(mktemp)
    GITHUB_STEP_SUMMARY=$(mktemp)
    run_step quality 'Fetch the mutation cache' "$pull"
    expect_success 'Reading the mutation cache' '::warning title=Mutation cache is stale::The mutation cache is stale: written 30 days ago, beyond mutation\.baseline\.max_age_days \(7\)' 'Mutation cache of [0-9a-f]+'
    grep -qx 'file=.harness/mutation-baseline.json' "$GITHUB_OUTPUT" || { echo "::error::The fetch step did not hand the cache to the gate"; exit 1; }
    cmp -s "$pull/.harness/mutation-baseline.json" <(git show "refs/harness/mutation-baseline:mutation-baseline.json") || { echo "::error::The cache read is not the one published"; exit 1; }

    # Without the branch, every base is measured and nothing is handed to the gate
    bare=$(mktemp -d)
    git init -q --bare "$bare"
    git push -q "$bare" develop
    pull=$(mktemp -d)
    git clone -q -b develop "$bare" "$pull"
    GITHUB_OUTPUT=$(mktemp)
    run_step quality 'Fetch the mutation cache' "$pull"
    expect_success 'Reading a missing mutation cache' '::notice title=Mutation cache::No mutation cache'
    if grep -q '^file=' "$GITHUB_OUTPUT"; then
      echo "::error::The fetch step handed a cache to the gate though there is none"
      exit 1
    fi

    # The branch moved while this run measured (another job pushed its share): nothing is forced and nothing is lost, the
    # two caches are merged on top of what the branch holds
    now=$(date -u +%Y-%m-%dT%H:%M:%S+00:00)
    commit=$(git rev-parse HEAD)
    other=$(mktemp -d)
    git clone -q -b "$STORE" "$origin" "$other"
    printf '{"format": 1, "commit": "%s", "updated_at": "%s", "files": {"src/Mine.php": {"blob": "b1", "state": "pending"}, "src/Other.php": {"blob": "b2", "state": "measured", "score": 70, "killed": 7, "survived": 3, "measured_at": "%s"}}}\n' "$commit" "$now" "$now" > "$other/mutation-baseline.json"
    (cd "$other" && "${git[@]}" commit -q -am 'Another job' && git push -q origin "$STORE")
    other_tip=$(git -C "$other" rev-parse HEAD)
    printf '{"format": 1, "commit": "%s", "updated_at": "%s", "files": {"src/Mine.php": {"blob": "b1", "state": "measured", "score": 80, "killed": 8, "survived": 2, "measured_at": "%s"}, "src/Other.php": {"blob": "b2", "state": "pending"}}}\n' "$commit" "$written" "$written" > .harness/mutation-baseline.json
    run_step measure 'Publish what was measured' "$repo" mutation-baseline.yml
    expect_success 'Publishing over a branch that moved' 'Pushed [0-9a-f]+ to harness/mutation-baseline'
    git fetch -q origin "+refs/heads/$STORE:refs/harness/mutation-baseline"
    git show "refs/harness/mutation-baseline:mutation-baseline.json" | jq -e '.files["src/Mine.php"].state == "measured" and .files["src/Other.php"].state == "measured"' > /dev/null \
      || { echo "::error::Publishing over a branch that moved lost a measure"; exit 1; }
    git merge-base --is-ancestor "$other_tip" refs/harness/mutation-baseline \
      || { echo "::error::Publishing over a branch that moved did not build on what the branch held"; exit 1; }
    ;;
  *)
    echo "Usage: $0 qa-05|qa-05-limits|sec-08|mutation-cache" >&2
    exit 2
    ;;
esac
