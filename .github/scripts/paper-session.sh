#!/usr/bin/env bash
set -euo pipefail
umask 077

work="$RUNNER_TEMP/kotak-paper"
mkdir -p "$work"
bundle="${PAPER_CA_BUNDLE:-/etc/ssl/certs/ca-certificates.crt}"
php_cli=(php -d zend.exception_ignore_args=1 -d display_errors=stderr -d log_errors=0
  -d memory_limit=768M -d "curl.cainfo=$bundle" -d "openssl.cafile=$bundle")
helper=.github/scripts/paper_actions.php

case "${1:?missing command}" in
  prepare)
    if [[ "$PAPER_MODE" == preflight ]]; then
      "${php_cli[@]}" "$helper" key-check
      echo 'check_only=true' >> "$GITHUB_OUTPUT"
      exit 0
    fi

    # The scheduled timestamp stays fixed for re-runs. A run queued past midnight is stale.
    created_at=$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID" --jq '.created_at')
    until_time=$("${php_cli[@]}" "$helper" plan "$PAPER_PHASE" "$created_at")
    if [[ -z "$until_time" ]]; then
      echo 'Session skipped by the exchange calendar or the current IST window.'
      exit 0
    fi

    "${php_cli[@]}" "$helper" key-check
    day=$(date +%F)
    gh api --paginate --slurp "repos/$GITHUB_REPOSITORY/actions/artifacts?per_page=100" > "$work/artifacts.json"
    previous=$("${php_cli[@]}" "$helper" previous "$PAPER_EPOCH" "$day" "$GITHUB_REPOSITORY_ID" < "$work/artifacts.json")
    if [[ -n "${PAPER_EXPECTED:-}" && "$previous" != "$PAPER_EXPECTED" ]]; then
      echo 'The morning checkpoint is not yet visible as the latest checkpoint.' >&2
      exit 1
    fi
    if [[ -n "$previous" ]]; then
      run_and_attempt=${previous%-*}
      previous_run=${run_and_attempt##*-}
      gh run download "$previous_run" --repo "$GITHUB_REPOSITORY" --name "$previous" --dir "$work/restore"
      resumed=$("${php_cli[@]}" "$helper" restore "$work/restore/checkpoint.bin" "$previous" "$day")
      if [[ "$resumed" == halted || "$resumed" == afternoon ||
          ( "$resumed" == morning && "$PAPER_PHASE" == morning ) ]]; then
        echo 'A checkpoint already records this session as finished or stopped.'
        exit 0
      fi
    fi

    suffix="$day-$PAPER_PHASE-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"
    printf 'Paper session started on runner after checkpoint preflight. No trading data in this marker.\n' > "$work/start.txt"
    {
      printf 'day=%s\nuntil=%s\n' "$day" "$until_time"
      printf 'start=kotak-paper-v1-start-%s\nstate=kotak-paper-v1-state-%s\n' "$suffix" "$suffix"
    } >> "$GITHUB_OUTPUT"
    ;;
  check)
    "${php_cli[@]}" engine.php --cloud --check
    ;;
  run)
    options=(--cloud "--until=$PAPER_UNTIL")
    if [[ "$PAPER_PHASE" == morning ]]; then options+=(--no-summary); fi
    "${php_cli[@]}" engine.php "${options[@]}" >> "logs/console_$PAPER_DAY.log" 2>&1 &
    pid=$!
    forward_stop() {
      kill -TERM "$pid" 2>/dev/null || true
      wait "$pid" || true
      # No terminal result here. A forced GitHub cancellation needs operator review.
      exit 130
    }
    trap forward_stop INT TERM
    status=0
    wait "$pid" || status=$?
    if (( status >= 128 )); then
      echo 'Paper process was interrupted. The start marker remains unresolved.'
      exit "$status"
    fi
    printf '%s\n' "$status" > "$work/exit-code"
    if (( status != 0 )); then
      echo 'Paper engine returned an error. Review the encrypted checkpoint.'
    else
      echo 'Paper engine returned normally.'
    fi
    exit "$status"
    ;;
  checkpoint)
    if [[ ! -s "$work/exit-code" ]]; then
      echo 'No orderly engine result is available. The start marker remains unresolved.' >&2
      exit 1
    fi
    "${php_cli[@]}" "$helper" pack "$work/checkpoint.bin" "$PAPER_ARCHIVE" "$PAPER_DAY" "$(< "$work/exit-code")"
    ;;
  *)
    echo 'Unknown paper launcher command.' >&2
    exit 1
    ;;
esac
