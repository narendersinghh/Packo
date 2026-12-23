#!/usr/bin/env bash
# Runs all tests in groups side by side. Each group has its own database (packo_test, packo_test2, ... and packo_test_race), built once.
# The databases must exist, and the account in .env must be allowed to use them. JOBS=2 runs fewer groups at once.
cd "$(dirname "$0")/.." || exit 1
php="${PHP:-php}"; jobs="${JOBS:-4}"; out=$(mktemp -d); trap 'rm -rf "$out"' EXIT
files=(tests/Feature/*Test.php); pids=()
show() { grep -vE '^#[0-9]+ |/vendor/|^\.|^$' "$1" | cut -c1-600; }
for g in $(seq 1 "$jobs"); do
  list=(); for i in "${!files[@]}"; do [ $((i % jobs + 1)) = "$g" ] && list+=("${files[$i]}"); done
  # The token keeps the pretend file storage of the groups apart.
  TEST_TOKEN=$g DB_DATABASE="packo_test$([ "$g" = 1 ] || echo "$g")" $php vendor/bin/phpunit "${list[@]}" > "$out/$g" 2>&1 & pids+=($!)
done
bad=0; for p in "${pids[@]}"; do wait "$p" || bad=1; done
$php vendor/bin/phpunit --testsuite Unit > "$out/unit" 2>&1 & unit=$!
# Many programs at once, as on a busy day: numbers, payments and trucks must never be given out twice.
export DB_DATABASE=packo_test_race
for f in race race-payments race-assign; do $php "tests/$f.php" > "$out/$f" 2>&1 || { bad=1; echo "FAILED $f"; }; done
wait "$unit" || bad=1
for f in "$out"/*; do show "$f"; done
[ $bad = 0 ] && echo 'All tests passed.' || echo 'SOME TESTS FAILED.'
exit $bad
