#!/bin/sh
# Run from any directory. Set PHP to a PHP CLI executable to override the default.
cd "$(dirname "$0")/.." || exit 1
PHP=${PHP:-php}
export XDEBUG_MODE=off

failed=0
passed=0
echo "== PHP syntax"
find . -type d -name .git -prune -o -type f -name '*.php' -exec sh -c '
    php_cli=$1
    shift
    failed=0
    for file do
        if ! output=$("$php_cli" -d zend.exception_ignore_args=1 -l "$file" 2>&1); then
            printf "SYNTAX FAIL %s\n" "$file"
            case "$file" in
                */secrets.php) ;;
                *) printf "%s\n" "$output" ;;
            esac
            failed=1
        fi
    done
    exit "$failed"
' sh "$PHP" {} +
lint_status=$?
if [ "$lint_status" -eq 0 ]; then
    echo "PASS PHP syntax"
else
    echo "FAIL PHP syntax"
fi

for test in t_indicators t_greeks_pnl t_exec t_live_access t_engine_sim t_runtime t_paper_actions t_recorder t_research; do
    printf "\n== %s\n" "$test"
    if "$PHP" -d memory_limit=1G -d zend.exception_ignore_args=1 \
        -d display_errors=stderr -d log_errors=0 -d allow_url_fopen=0 \
        -d disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect \
        "tests/$test.php"; then
        printf "PASS %s\n" "$test"
        passed=$((passed + 1))
    else
        status=$?
        printf "FAIL %s (exit %s)\n" "$test" "$status"
        failed=$((failed + 1))
    fi
done

if [ "$failed" -eq 0 ] && [ "$lint_status" -eq 0 ]; then
    printf "\nPASS (%s tests passed, syntax passed)\n" "$passed"
    exit 0
fi
printf "\nFAIL (%s tests passed, %s tests failed, syntax exit %s)\n" "$passed" "$failed" "$lint_status"
exit 1
