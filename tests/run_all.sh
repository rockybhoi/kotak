#!/bin/sh
# php tests: syntax + unit + integration. Usage: sh tests/run_all.sh   (PHP CLI chahiye)
cd "$(dirname "$0")/.." || exit 1
PHP=${PHP:-php}
fail=0
for f in *.php src/*.php tests/*.php; do $PHP -l "$f" >/dev/null 2>&1 || { echo "SYNTAX FAIL $f"; fail=1; }; done
for t in t_indicators t_greeks_pnl t_exec t_live_access t_engine_sim; do
  echo "== $t"; $PHP -d memory_limit=1G tests/$t.php | tail -3 || fail=1
done
exit $fail
