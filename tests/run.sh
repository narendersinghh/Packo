#!/usr/bin/env bash
# Runs all tests, four files at a time, each on its own database (packo_test, packo_test2, ... and packo_test_race).
# The databases must exist, and the account in .env must be allowed to use them. JOBS=2 runs fewer at once.
cd "$(dirname "$0")/.." || exit 1
export out php="${PHP:-php}"; out=$(mktemp -d); trap 'rm -rf "$out"' EXIT
one() {
  case "$2" in
    Unit) $php vendor/bin/phpunit --testsuite Unit ;;
    race) DB_DATABASE=packo_test_race $php tests/race.php && DB_DATABASE=packo_test_race $php tests/race-payments.php ;;
    *) DB_DATABASE="packo_test$([ "$1" = 1 ] || echo "$1")" $php vendor/bin/phpunit "tests/Feature/$2.php" ;;
  esac > "$out/$2" 2>&1 && echo "ok      $2  $(grep -oE '\([0-9]+ .*\)' "$out/$2")" || { echo "FAILED  $2"; cut -c1-600 "$out/$2"; exit 1; }
}
export -f one
n=0; { echo "0 Unit"; for f in tests/Feature/*Test.php; do n=$((n + 1)); echo "$n $(basename "$f" .php)"; done; echo "0 race"; } | xargs -P "${JOBS:-4}" -L1 bash -c 'one "$@"' _
