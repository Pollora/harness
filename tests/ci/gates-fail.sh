#!/usr/bin/env bash
# Proves that a gate living only in .github/workflows/php-package.yml fails when it must.
#
#     bash tests/ci/gates-fail.sh qa-05|sec-08
#
# Each case builds a throwaway repository that breaks the rule, then runs the step's own script,
# read from the workflow (never retyped), with the shell GitHub gives a `run:` that names none:
# `bash -e {0}`, without pipefail. The case passes only if the step exits non-zero AND prints
# the finding expected, so a step that fails for another reason does not count.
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

case "${1:-}" in
  qa-05)
    repo=$(mktemp -d)
    cd "$repo"
    "${git[@]}" init -q -b main
    echo '{"name": "acme/greeter", "autoload": {"psr-4": {"Acme\\": "src/"}}}' > composer.json
    mkdir src
    printf '<?php\n\nnamespace Acme;\n\nfinal class Greeter\n{\n    public function greet(string $name): string\n    {\n        return "Hello $name";\n    }\n}\n' > src/Greeter.php
    "${git[@]}" add -A
    "${git[@]}" commit -q -m 'Greeter'
    "${git[@]}" tag -a v1.0.0 -m v1.0.0
    # A second required parameter: every existing caller breaks
    printf '<?php\n\nnamespace Acme;\n\nfinal class Greeter\n{\n    public function greet(string $name, int $times): string\n    {\n        return str_repeat("Hello $name", $times);\n    }\n}\n' > src/Greeter.php
    "${git[@]}" commit -q -am 'Greet several times'
    run_step contract 'Compare the PHP API with the latest release' "$repo"
    expect_failure QA-05 'Comparing the PHP API with v1\.0\.0' 'Acme\\Greeter#greet\(\)' '[0-9]+ backwards-incompatible changes detected'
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
    echo "Usage: $0 qa-05|sec-08" >&2
    exit 2
    ;;
esac
