#!/usr/bin/env bash
# Proves that a gate living only in .github/workflows/php-package.yml fails when it must.
#
#     bash tests/ci/gates-fail.sh qa-05|qa-05-limits|sec-08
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

# Runs a step of the workflow in the given directory; sets $status and leaves the output in $log.
run_step() {
  local job=$1 step=$2 dir=$3 script
  script=$(mktemp)
  php "$root/tests/ci/workflow-step.php" "$workflow" "$job" "$step" > "$script"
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
  *)
    echo "Usage: $0 qa-05|qa-05-limits|sec-08" >&2
    exit 2
    ;;
esac
