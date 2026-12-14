#!/usr/bin/env bash
set -euo pipefail
umask 077
export TZ=Asia/Kolkata

work="$RUNNER_TEMP/kotak-paper"
mkdir -p "$work"
bundle="${PAPER_CA_BUNDLE:-/etc/ssl/certs/ca-certificates.crt}"
php_cli=(php -d zend.exception_ignore_args=1 -d display_errors=stderr -d log_errors=0
  -d memory_limit=768M -d "curl.cainfo=$bundle" -d "openssl.cafile=$bundle")
helper=.github/scripts/paper_actions.php

case "${1:?missing command}" in
  prepare)
    if [[ "${GITHUB_EVENT_NAME:-}" == workflow_dispatch ]]; then
      case "${PAPER_DISPATCH_SOURCE:-}" in
        cron-job-org|cloudflare-workers) source_label=$PAPER_DISPATCH_SOURCE ;;
        *) source_label=unspecified ;;
      esac
      echo "PAPER $PAPER_PHASE dispatch source (caller label): $source_label"
    fi
    if [[ "$PAPER_MODE" == preflight ]]; then
      "${php_cli[@]}" "$helper" key-check
      echo 'check_only=true' >> "$GITHUB_OUTPUT"
      exit 0
    fi

    # The scheduled timestamp stays fixed for re-runs. A run queued past midnight is stale.
    created_at=$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID" --jq '.created_at')
    echo "PAPER $PAPER_PHASE trigger ${PAPER_TRIGGER:-unknown} | created $created_at UTC | prepared $(date '+%F %T %Z')."
    if [[ "$PAPER_PHASE" == morning && "${GITHUB_EVENT_NAME:-}" == schedule && $(date +%T) > 09:15:00 ]]; then
      message="The scheduled run reached preparation after the 09:15 IST market open. GitHub created it at $created_at UTC. Session and checkpoint guards still apply."
      echo "$message"
      if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then printf '%s\n' "$message" >> "$GITHUB_STEP_SUMMARY"; fi
    fi
    until_time=$("${php_cli[@]}" "$helper" plan "$PAPER_PHASE" "$created_at")
    if [[ -z "$until_time" ]]; then
      message="PAPER $PAPER_PHASE skipped by the exchange calendar or IST window. Run created $created_at UTC. Checked $(date '+%F %T %Z')."
      echo "$message"
      if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then printf '%s\n' "$message" >> "$GITHUB_STEP_SUMMARY"; fi
      exit 0
    fi

    "${php_cli[@]}" "$helper" key-check
    day=$(date +%F)
    recovery=()
    expected=${PAPER_EXPECTED:-}
    if [[ "$PAPER_PHASE" == afternoon && "${PAPER_MORNING_RESULT:-}" == failure ]]; then
      if [[ -z "$expected" ]]; then
        echo 'Failed morning job has no confirmed checkpoint upload. Afternoon blocked.' >&2
        exit 1
      fi
      recovery=("$GITHUB_RUN_ID")
    fi
    # An uploaded checkpoint can take a short time to appear in the artifact listing.
    found=false
    for attempt in 1 2 3; do
      gh api --paginate --slurp "repos/$GITHUB_REPOSITORY/actions/artifacts?per_page=100" > "$work/artifacts.json"
      if previous=$("${php_cli[@]}" "$helper" previous "$PAPER_EPOCH" "$day" "$GITHUB_REPOSITORY_ID" < "$work/artifacts.json") &&
          [[ -z "$expected" || "$previous" == "$expected" ]]; then
        found=true
        break
      fi
      if [[ -z "$expected" ]]; then break; fi
      if (( attempt < 3 )); then sleep 5; fi
    done
    if [[ "$found" != true ]]; then
      echo 'Cannot verify the latest paper checkpoint. Review the previous session.' >&2
      exit 1
    fi
    if [[ -n "$previous" ]]; then
      run_and_attempt=${previous%-*}
      previous_run=${run_and_attempt##*-}
      gh run download "$previous_run" --repo "$GITHUB_REPOSITORY" --name "$previous" --dir "$work/restore"
      resumed=$("${php_cli[@]}" "$helper" restore "$work/restore/checkpoint.bin" "$previous" "$day" "${recovery[@]}")
      if [[ "$resumed" == halted || "$resumed" == afternoon ||
          ( "$resumed" == morning && "$PAPER_PHASE" == morning ) ]]; then
        echo 'A checkpoint already records this session as finished or stopped.'
        exit 0
      fi
      if (( ${#recovery[@]} )); then
        echo 'Failed morning job has a finalized checkpoint. Continuing to the paper risk-state preflight.'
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
    if [[ "$(date +%F)" != "$PAPER_DAY" ]]; then
      echo 'Trading date changed after preflight. Engine start blocked.' >&2
      exit 1
    fi
    echo "Launching engine.php (PAPER $PAPER_PHASE) at $(date '+%F %T %Z'), cutoff $PAPER_UNTIL IST, commit $GITHUB_SHA."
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
  notify)
    "${php_cli[@]}" "$helper" notify
    ;;
  export)
    if [[ ! "$PAPER_ARCHIVE" =~ ^kotak-paper-v1-state-[0-9]{4}-[0-9]{2}-[0-9]{2}-(morning|afternoon)-([0-9]+)-[0-9]+$ ]]; then
      echo 'Invalid paper archive identity.' >&2
      exit 1
    fi
    source_run=${BASH_REMATCH[2]}
    printf '%s' "$PAPER_RECIPIENT" | base64 --decode > "$work/recipient.pem"
    if ! openssl x509 -in "$work/recipient.pem" -noout -checkend 0 > /dev/null; then
      echo 'The export recipient certificate is invalid or expired. Use a current public certificate.' >&2
      exit 1
    fi
    gh run download "$source_run" --repo "$GITHUB_REPOSITORY" --name "$PAPER_ARCHIVE" --dir "$work/archive"
    "${php_cli[@]}" "$helper" unpack "$work/archive/checkpoint.bin" "$PAPER_ARCHIVE" "$work/plain"
    tar -C "$work/plain" -czf - data logs | openssl cms -encrypt -stream -binary -aes-256-gcm -outform DER \
      -out "$work/export.cms" "$work/recipient.pem"
    ;;
  *)
    echo 'Unknown paper launcher command.' >&2
    exit 1
    ;;
esac
