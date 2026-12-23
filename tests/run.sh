#!/usr/bin/env bash
# Runs all tests side by side, each file on its own database (packo_test, packo_test2, ...).
# The databases must exist, and the account in .env must be allowed to use them.
cd "$(dirname "$0")/.." || exit 1
out=$(mktemp -d); trap 'rm -rf "$out"' EXIT
php="${PHP:-php}"; n=1; names=(Unit); pids=()
$php vendor/bin/phpunit --testsuite Unit > "$out/Unit" 2>&1 & pids+=($!)
for f in tests/Feature/*Test.php; do
  name=$(basename "$f" .php); names+=("$name")
  DB_DATABASE="packo_test$([ $n = 1 ] || echo $n)" $php vendor/bin/phpunit "$f" > "$out/$name" 2>&1 & pids+=($!)
  n=$((n + 1))
done
names+=(race); DB_DATABASE=packo_test9 $php tests/race.php > "$out/race" 2>&1 & pids+=($!)
failed=0
for i in "${!pids[@]}"; do
  if wait "${pids[$i]}"; then echo "ok      ${names[$i]}  $(grep -oE '\([0-9]+ .*\)' "$out/${names[$i]}")"
  else failed=1; echo "FAILED  ${names[$i]}"; cat "$out/${names[$i]}"; fi
done
exit $failed
