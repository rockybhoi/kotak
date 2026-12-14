# Kotak Neo adaptive options engine

## Paper trading on GitHub Actions

The workflow is `.github/workflows/main.yml` (**Kotak paper trading**). After deployment to the default `main` branch and one-time setup, GitHub-hosted Linux runners run the paper system while your PC is off. Pull requests and pushes run the offline checks. Market sessions run from the schedule or from a manual dispatch on `main`. Stop any Windows instance before using the cloud runner with the same account or Telegram bot. The local process lock protects each runner, and Actions concurrency keeps one active cloud workflow. A new run does not cancel the active one.

| Event | Asia/Kolkata | UTC |
| --- | --- | --- |
| Weekday schedule | 08:47 | 03:17 |
| Weekday recovery schedule | 09:07 | 03:37 |
| Morning checkpoint | 12:03 | 06:33 |
| Afternoon cutoff and summary | 15:30 | 10:00 |

Each market job has a 250-minute limit to leave time for setup, shutdown, encryption, and upload. The market cutoffs in the table still govern the engine. The afternoon job starts after the morning checkpoint is available and can resume an open paper position from it. Each runner authenticates for its own phase. The engine, recorder, and Telegram handler share that authentication and market-data process on the runner. The earlier dispatch leaves 28 minutes before the regular market open for runner setup, checks, authentication, and the instrument download. Expect a monitoring and recording gap during the handoff. GitHub can delay or drop schedules, and a run queued into another IST day skips. A same-day run that first starts after 12:03 may still run the afternoon phase if prior state is safe. New afternoon starts stop at 15:27. Exchange holidays and calendar coverage are checked before broker login. The checked-in calendar covers December 2026. Verify and update it before January. [GitHub job limits](https://docs.github.com/en/actions/reference/limits) and [Scheduled workflow events](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#schedule)

The recovery schedule and a manual `run` use the same runtime concurrency group and encrypted phase markers. If the first trigger is late, the recovery trigger can start an eligible phase. A queued trigger can skip after a completed phase or once the window has closed. If neither trigger starts on time, use a manual `run` during the eligible window. Offline preflight and encrypted export have independent concurrency groups.

### External scheduler

The optional Cloudflare Worker in `scheduler/` calls the existing workflow. Weekday triggers are 08:46 and 09:04 IST (03:16 and 03:34 UTC). The native 08:47 and 09:07 IST schedules remain enabled. The Worker has no public HTTP route and uses the workflow's existing day, phase and duplicate-run checks. GitHub still controls runner start times.

The baseline control and unified research each start with a separate INR 14,000 simulated allocation. `KOTAK_PAPER_CAPITAL` is an optional local environment or Actions repository variable. The previous INR 20,000 reference is the maximum permitted setting. Daily loss, per-trade risk and premium limits scale with the allocation, giving INR 1,050, INR 700 and INR 5,950 respectively at the default balance. Open premium stays capped at 50% of loss-adjusted capital. The research `--capital` switch can lower the current allocation and applies the same proportional limits. To reproduce the previous configuration offline, run the replay with `KOTAK_PAPER_CAPITAL=20000`.

The cloud morning report may include Kotak's read-only F&O net limit and notional cash, separately from the simulated allocation. Broker net limits can include collateral. Live execution remains disabled. A funding snapshot is one input to a future readiness review and does not establish deposit history or order-specific margin.

Use a dedicated fine-grained GitHub token for `RockyBhoi/kotak` with **Actions: Read and write**. Connect Wrangler to the authorized Cloudflare Workers Free account, deploy `scheduler/wrangler.json` with `PAPER_DISPATCH_MODE=preflight`, and set `GITHUB_DISPATCH_TOKEN` through Wrangler's secret prompt. Verify a Worker event and the corresponding GitHub offline preflight before deploying with `PAPER_DISPATCH_MODE=auto`. Cron updates can take up to 15 minutes to propagate. No Kotak, Telegram or checkpoint secrets are needed by the Worker. [GitHub dispatch permissions](https://docs.github.com/en/rest/actions/workflows#create-a-workflow-dispatch-event) and [Cloudflare Cron Triggers](https://developers.cloudflare.com/workers/configuration/cron-triggers/).

Compare the provider event timestamp with the GitHub workflow run. The optional `dispatch_source` input is supplied by the caller. A GitHub username or that label alone cannot identify the scheduling service. Check any existing scheduler's execution history before changing or retiring it.

On 8 December both cron events arrived after the market closed. The runner started within seconds of GitHub creating those events. Preparation now flags late scheduled starts in the run summary. Recurring `workflow_dispatch` calls at 09:14 IST had been taking the offline preflight path. The default dispatch mode is now `auto`, which applies the same exchange window, single-run lock and checkpoint guards as `run`. Select `preflight` explicitly for offline checks. A dispatcher that explicitly supplies `preflight` continues to run offline checks. An event that arrives after the market windows cannot start the engine, and an unresolved start marker still blocks recovery.

### One-time repository setup

1. Merge the tested changes to the default `main` branch. Confirm there are no older bot workflows or active legacy jobs.
2. In **Settings / Secrets and variables / Actions / Secrets**, set `KOTAK_ACCESS_TOKEN`, `KOTAK_MOBILE`, `KOTAK_UCC`, `KOTAK_MPIN`, `KOTAK_TOTP_SECRET`, `TELEGRAM_BOT_TOKEN`, and `TELEGRAM_CHAT_ID`. Rotate any exposed credentials first. The Telegram chat must be private.
3. Add `KOTAK_PAPER_STATE_KEY` as a separate Actions secret. Generate 32 random bytes and Base64-encode them once. For example, on your PC, `php -r 'echo base64_encode(random_bytes(32));' | Set-Clipboard` copies a new key. Save the key in your password manager before pasting it into GitHub, then clear the clipboard. Restrict who can modify workflow code or read the key.
4. In **Variables**, set `KOTAK_PAPER_STATE_START_DATE` to the intended first regular trading day in IST, as `YYYY-MM-DD`. Only that date can start with empty cloud state. If its run is missed entirely, review Actions and set the variable to the next intended trading day before starting. Keep the date unchanged after the first successful start.
5. In **Actions / Kotak paper trading / Run workflow**, choose `main` and `preflight`. This tests PHP, configured credentials, the checkpoint key, TLS CA settings, paper mode, and local state without contacting Kotak or Telegram. On the first trading day, use `run` for a manual market-hours start if the schedule has not started. The automated schedule takes over on subsequent covered weekdays. An already completed phase is skipped.

### Monitoring and safe shutdown

- The Actions run shows phase status and preflight failures. Use Telegram `/status` for market data and position status, and `/pnl` for realized daily P&L and charges. The afternoon job sends the final summary. Logs, account activity, and P&L stay out of the GitHub console.
- Use `/kill` to block entries while the process attempts a paper exit. Use `/shutdown` to stop today's cloud process and prevent the next phase or a same-day rerun. It attempts an exit with fresh executable data. Wait for **Save encrypted session checkpoint** to succeed in Actions. A saved unresolved position still requires review.
- To stop future schedules, disable **Kotak paper trading** in the Actions tab after today's checkpoint is saved. GitHub's **Cancel workflow** can forcibly end a process before it saves. If a start marker has no matching checkpoint, later sessions block until an operator investigates. [GitHub cancellation behavior](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-cancellation)

### Checkpoints, logs, and backtests

Each started phase publishes a small marker before the engine runs and an authenticated encrypted checkpoint after the engine returns. Checkpoints contain the paper position and risk counters, daily ledger, Telegram control flags and offset, snapshots, and operational logs. The allowlist excludes credentials, session files, and instrument caches. The morning state is restored by the afternoon runner, and the latest usable state is restored on the next trading day. An interrupted runner can lose changes since the previous checkpoint. The unresolved marker prevents fallback to an older position. After a failed morning job, the afternoon checks only the latest finalized morning checkpoint from the same workflow run and IST date. The checkpoint must have been uploaded successfully and must pass decryption and the current-day ledger and risk reconciliation. A missing or invalid checkpoint blocks entry and attempts a Telegram alert. Operator shutdown still blocks the same-day continuation. An older unresolved position is rejected by engine preflight.

Anyone with repository read access may download artifacts. The paper files are uploaded as AES-256-GCM ciphertext. Keep the key outside the repository and do not delete start markers or change the start date to bypass recovery. Keep offline copies of checkpoints needed for long-term backtesting. Actions artifacts expire under repository retention settings, and old data is kept in dated artifacts. Public repositories can have schedules disabled after 60 days of inactivity. Check private-repository minute and storage quotas before enabling a roughly six-hour daily run. [Artifact downloads](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts) and [Actions billing](https://docs.github.com/en/actions/concepts/billing-and-usage)

In the completed run, download and unzip the `kotak-paper-v1-state-...-afternoon-...` artifact for the combined day. On a morning-only day use that morning's state artifact. Replace the identity in the command with the exact artifact name. Use a fresh local destination and enter the saved key at the hidden prompt.

```powershell
$keyInput = Read-Host 'Checkpoint key' -AsSecureString
$env:KOTAK_PAPER_STATE_KEY = [System.Net.NetworkCredential]::new('', $keyInput).Password
try {
    $exportDir = Join-Path $env:TEMP ('kotak-paper-' + [guid]::NewGuid().ToString('N'))
    php .github/scripts/paper_actions.php unpack .\checkpoint.bin 'EXACT_ARTIFACT_NAME' $exportDir
} finally {
    Remove-Item Env:KOTAK_PAPER_STATE_KEY
}
```

The exported `logs/daily_ledger_YYYY-MM-DD.json` contains daily P&L. Export multiple completed days to a private directory and run `php backtest.php --dir=PATH_TO_SNAPSHOTS`. Each export uses a fresh destination. Copy the extracted `data/snapshots` files into one private directory for the backtest.

If the checkpoint key is only configured in Actions, select manual mode `export`. Supply the exact state artifact name and a Base64-encoded PEM **public recipient certificate** generated with a locally held private key. The workflow authenticates the checkpoint and publishes an AES-GCM CMS archive encrypted to that certificate. The workflow logs omit the extracted contents. Download the export and decrypt locally with `openssl cms -decrypt -binary -inform DER -in export.cms -recip recipient.pem -inkey recipient-key.pem -out replay.tar.gz`. Extract the result into a private folder. Never provide the private key as a workflow input.

**Paper only.** Kotak documents static IP validation for place, modify, and cancel order APIs from 1 April 2026. The order session must be created from the whitelisted IP. Kotak lists login and data APIs as exempt from order IP validation. Standard hosted runners use dynamic shared egress. Real-money execution remains disabled, and authenticated hosted market-data access still needs a paper smoke test with the configured account. [Kotak static IP and Algo ID requirements](https://www.kotakneo.com/platform/kotak-neo-trade-api/static-ip-details/) and [GitHub runner networking](https://docs.github.com/en/actions/reference/runners/github-hosted-runners)

## OI and multi-index research

The running paper service uses baseline signals and exits. The comparison modes below are replay-only. The separate experimental research portfolio uses isolated paper ledgers.

```powershell
php backtest.php --dir=PATH_TO_RECORDED_SNAPSHOTS --compare --json=comparison.json
php backtest.php --dir=PATH_TO_RECORDED_SNAPSHOTS --decision-dir=PATH_TO_DECISION_LOGS --compare --edge-multipliers=2,4
php backtest.php --dir=PATH_TO_RECORDED_SNAPSHOTS --from=2026-12-03 --to=2026-12-03 --symbol=SENSEX26D0384100PE
php backtest.php --dir=PATH_TO_RECORDED_SNAPSHOTS --set=replay_strategy=combined --set=replay_exit_confirmed=true
```

The comparison runs the same chronological split and execution assumptions for baseline, accelerating price action, futures OI confirmation, premium acceleration and liquidity, and combined evidence. The research modes evaluate executable candidates across the recorded indices and strike windows. The two-close exit experiment applies only to discretionary momentum deterioration. Hard stops, targets, structural invalidation, holding-time limits, and scheduled exits still run first. Export comparison JSON for per-index and per-regime metrics, trade counts, charges, drawdown and decision latency.

Decisions include the instrument, expiry, market regime, structure levels, modeled Greeks, quote age, candle-close latency, and exact rejection reasons. The end-of-session decision log summarizes rejection frequencies and the highest model-reward rejection per index. Model reward is a scenario estimate.

Baseline can first qualify at 09:20 IST with five consecutive completed current-session one-minute candles and validated prior-session futures history. The startup request uses the same futures instrument and requires all 30 one-minute bars before the configured 15:30 cutoff of the previous trading day. Prior bars are aligned to the current open for indicator calculations and excluded from current-session opening range, structure levels, and volume aggregates. The opening range requires all 15 current-session minutes. If prior history is unavailable, the usual 30 current-session candle requirement applies. Fresh futures and option quotes and all entry and risk checks are required.

In the isolated research portfolio, verified prior history can initialize ATR. Support Reversal can first submit an offer at 09:20, Price Action and OI Momentum at 09:21, and Scalping at 09:25 after two complete current-session five-minute candles. Without prior history those profiles need 15 completed current-session candles. Opening Momentum first qualifies at 09:32 after the full opening range and two completed breakout closes. Its existing window closes before 09:45. Hero Zero remains an expiry-day SENSEX profile from 15:00. Research fills still require a later executable quote.

OI data comes from timestamped quotes when the broker supplies it. The cached quote probe shows `open_int` on one futures quote. Coverage and independent OI update times are unverified across venues. `last_volume` is excluded from cumulative volume because Kotak's REST and SDK descriptions differ. Missing, stale, unchanged, and non-comparable observations are distinguished. Buildup and unwinding labels describe futures price/OI co-movement. Option premium/OI co-movement is separately recorded and cannot identify buyers or sellers. PCR and concentration changes cover matched near-ATM strikes in each sampled expiry. They are partial-chain measures that can vary with coverage. Large call or put concentrations indicate levels to watch. [Kotak REST quotes](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/market-data-apis/quotes.md) and [Kotak SDK quote fields](https://github.com/Kotak-Neo/kotak-neo-python/blob/main/docs/functions/market_data/quotes.md).

### Paper runtime and recording

The paper engine still uses the baseline entry and exit logic. It rechecks both quote timestamps, risk controls, and shutdown state before submitting a simulated entry. Option strike-grid metadata comes from the instrument master, so missing quotes no longer change the inferred spacing of live strikes. Setup labels describe available evidence for review and leave the entry rules intact.

The `affordable` experiment applies the existing strike window, spread, Greeks, quote freshness, top-of-book quantity and filled-price sizing checks across eligible indices. Cloud sessions log its highest-ranked candidate in `shadow_candidate` and keep the same baseline execution decision. The replay option `--decision-dir` uses the archived scan timestamps and index order. It reads only contemporaneous inputs and recalculates entries. Older recordings still lack some live tick aggregates, write times, and exact decision inputs. The archived-recording option leaves the broader strategy comparisons in replay.

Candidate diagnostics include the quote timestamp and top-of-book prices and sizes seen during evaluation, plus the futures token, price and timestamp used to price the option. Missing fields remain null. The `loss_guard_shadow` flag marks a candidate with fresh quotes and enough displayed depth after the cooldown when the loss streak was its only recorded rejection. It records observations without placing or simulating orders. Several strikes or repeat scans can describe the same setup.

### Independent strategy research

`php research.php --from=2026-12-07 --to=2026-12-10` evaluates the locally available snapshots. Use `--dir=PATH` for an exported archive or `--stream=PATH` for one dated SFeed recording. `--capital=10000` applies the same lower virtual starting capital to each ledger. The combined ledger shares one virtual position, one capital allocation and the existing daily and consecutive-loss rules. The model requires a later quote, a complete displayed lot, adverse tick-rounded prices and the existing fee schedule. It expires unfilled entries and reports insufficient exit data as unresolved. Modeled stops can gap, and queue priority and partial-lot fills are outside the simulator.

Opening momentum confirms two completed closes beyond the current session's first 15 minutes. Scalping requires fresh depth and continuous updates plus completed one-minute and five-minute structure. Support reversal evaluates a failed premium breakdown, higher low and reclaim with underlying confirmation. Hero Zero is scoped to expiry-day SENSEX in the 15:00–15:21 research entry window, uses a 15:25 exit objective, and sizes against the full premium plus costs. A late or missing executable bid can leave a position unresolved. The time settings are experimental paper assumptions. [Kotak expiry-position policy](https://www.kotakneo.com/support/what-happens-if-i-do-not-square-off-my-mis-position-by-auto-square-off-time/)

Research pricing estimates an expiry-specific forward from synchronized call/put books at other strikes using discounted put-call parity. It requires a majority and at least two overlapping book intervals, then calls the existing Black-76 IV solver. This inferred forward can be validated against captured cash prices or a matching-maturity forward in a forward recording. A missing or invalid reference rejects the setup.

The optional SFeed recorder uses the official Kotak Python SDK. For local forward collection in a separate approved feed session, set `KOTAK_RESEARCH_PLAN=1` in the paper engine to write `data/research-plan.json` from the current instrument master. Pass the authorized SFeed user, session and optional account endpoint through process environment variables `KOTAK_SFEED_USER`, `KOTAK_SFEED_AUTH`, and `KOTAK_SFEED_URL`. Keep their values out of the command line and plan. Then run:

```text
python research/sfeed.py --plan data/research-plan.json --output data/research_YYYY-MM-DD.jsonl
php research.php --stream=data/research_YYYY-MM-DD.jsonl
```

The recorder maintains a bounded moving strike window and accepts an optional private `--pins` JSON array of `[segment, token]` pairs to keep active contracts subscribed. SDK reconnects invalidate the in-memory book. Missing volume and depth stay unknown. SFeed is opt-in and does not replace the baseline REST feed. Collect and replay an independently verified session before enabling any hosted forward collection. [Kotak SFeed guide](https://github.com/Kotak-Neo/kotak-neo-python/blob/main/docs/guides/websocket.md)

Set `KOTAK_RESEARCH_EOD=1` locally or as a GitHub Actions repository variable to append simulated performance and coverage to the existing final EOD message. The optional daily summary is encrypted with the checkpoint. Large raw SFeed recordings remain separate and should be kept private. The morning phase never runs the EOD comparison, and it can be regenerated from the restored day recordings.

For a hosted forward capture, set the Actions variable `KOTAK_RESEARCH_SFEED=1`. The workflow installs the verified SDK version and passes the existing broker session to the recorder through a private pipe. BANKEX joins the research instrument plan when the BSE master supplies usable contracts. It uses the same fresh-depth checks as the other research indices. The baseline keeps its existing index list and REST feed.

Hosted SFeed appends complete gzip members across the two jobs. The evaluator reads complete members from disk, including the restored morning prefix, while the recorder continues receiving quotes. A lagging evaluator pauses experimental entries. The 64 MiB limit still applies to the baseline checkpoint and logs. The compressed SFeed file is streamed separately in 1 MiB AES-GCM blocks as `sfeed.bin` in the same artifact. The encrypted checkpoint binds its size and identity. Missing, truncated, or modified SFeed blocks prevent same-day restore and export. Older checkpoints with an embedded capture remain readable.

The recording has a 1 GiB compressed disk budget. The December 14 post-open sample consumed about 12 MiB in 11½ minutes, equivalent to roughly 390 MiB if that rate persisted for 6¼ hours. Reaching the budget marks a capture incomplete and blocks further experimental entries. Check `data/research-capture-YYYY-MM-DD.json` for each phase's start, stop, and seal. Runner handover can leave a gap even if both phases are sealed. The report records BSE and NSE futures coverage, timestamp rejections, and unified pending watch publication, SDK subscription submission, and the first observed fresh contract quote. A completed SDK send does not confirm that the exchange sent a quote. When no stream messages are usable, EOD research falls back to the archived REST snapshots. Use `php research.php --stream=data/research_YYYY-MM-DD.jsonl.gz` to replay a recovered capture.

Hosted capture also feeds the isolated PHP research evaluator during the session. The afternoon evaluator rebuilds the day from captured morning rows before consuming new messages. An active position or pending entry requests a pinned subscription, and the existing pause, kill and shutdown markers suspend or exit simulated trading. The baseline still uses REST and runs even if the research child stops. The encrypted checkpoint includes the forward report when the evaluator completes. The final Telegram comparison lists forward row coverage separately from archive replay.

The unified experimental ledger evaluates the forward research profiles alongside read-only baseline, Affordable Strike, Allocation and Premium Momentum scans. All offers share the existing INR 20,000 limit, one pending order or position, the configured premium cap and daily and consecutive-loss guards. The ledger ranks after-cost reward against modeled stop risk, suppresses repeated contracts within a scan and considers the next ranked contract if sizing fails. Executable later quotes, full-lot depth and synchronized expiry-specific pricing still gate fills. The baseline control retains its own orders and ledger. The replay comparisons remain independent and their P&L is reported separately. If the WebSocket archive reaches its size limit, an encrypted capture marker prevents subsequent experimental entries because the forward state can no longer be reconstructed reliably from the recording.

WebSocket capture diagnostics count per-index subscription calls and post-open quotes rejected for missing, future or stale timestamps or missing prices. A subscription call completing shows the SDK accepted the subscription request. Accepted fresh quote counts establish actual data delivery. Sparse REST recordings may contain a valid entry signal without a later executable quote inside the configured timeout.

The order-execution tests use a mock broker. Order intents and confirmed fills awaiting local persistence stay in the journal. The encrypted checkpoint carries this journal if present, and preflight blocks on an unresolved or unreadable journal. A read-only review can query known broker order IDs and compare a verified position report against local state. Unknown acknowledgements still require operator reconciliation. Kotak live order execution remains disabled in this build.

The SFeed planner keeps paired call and put books near the underlying, then explores wider strikes using completed volatility observations and the current expiry grid. It gives preference to fresh affordable books with displayed depth while retaining room to discover unquoted strikes. Broad discovery refreshes every 15 seconds. Forward research publishes pending and open contracts as their watch set changes, and the recorder checks those pins every second under the existing 200-token cap. Research reports include the entry deadline and the last observed quote blocker for each expired reservation. The same pricing, fill, expiry and risk rules apply.

### Optional Oracle Always Free paper host

1. Verify an Always Free-eligible Ubuntu Ampere A1 instance in the tenancy's home region. Oracle documents a shared allowance of 2 OCPUs, 12 GB RAM and 200 GB of boot and block storage. Check tenancy capacity and the cost estimate before creating anything. A paid upgrade is unnecessary for this plan. Free shapes can be unavailable or reclaimed when idle. [Oracle Always Free resources](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm)
2. Assign one regional reserved public IPv4 to the VM on a public subnet with an Internet Gateway and restrict SSH to your administration address. The reservation survives VM replacement and can be reassigned within its region. Verify the VM's outbound IPv4 after setup and reboot. Oracle's published training lists no separate public IPv4 charge. Confirm the current estimate in the tenancy. [Oracle public IP lifecycle](https://docs.oracle.com/en-us/iaas/Content/Network/Tasks/managingpublicIPs.htm) · [Oracle public IPv4 pricing material](https://www.oracle.com/a/ocom/docs/cloud/virtual-cloud-network-100.pdf#page=16)
3. Install PHP CLI with the workflow extensions, Python 3 and the pinned Kotak SDK. Use a dedicated service account, a private checkout, a restricted `0600` systemd environment file, and persistent storage for `data/` and `logs/`. Validate the existing paper runtime with `php engine.php --cloud --check`. Run `engine.php --cloud --until=15:30:00` from a weekday IST systemd timer with the existing exchange calendar, engine lock, stop procedure, and state checks. After an interruption, validate the saved state before resuming. Keep encrypted backups and verify Telegram reporting.
4. Keep GitHub as the only active writer until a paper cutover is approved. Validate read-only Kotak connectivity from the VM before considering a cutover. Kotak requires a registered static IP for order execution. Broker acceptance of a particular address and all live execution requirements require separate verification. [Kotak static IP requirements](https://www.kotakneo.com/platform/kotak-neo-trade-api/static-ip-details/)

`KOTAK_PAPER_OPTION_BROKERAGE` sets modeled brokerage per executed options leg for the main engine and research. Leave it unset to retain the ₹20 paper assumption. Confirm the rate in Kotak Neo under **Profile → Pricing**, or use a redacted API-routed options contract note. The override changes brokerage and its GST component. It leaves the statutory rates intact.

The research portfolios reserve premium and modeled charges at the entry limit. They release the reservation when the trade is closed, cancelled or expires. Realized losses reduce reusable capital, and profits stay outside the sizing base. The shared research portfolio and the `allocation` comparison remove the fixed trade count while keeping the daily loss, loss-streak, cooldown, stop and one-position controls. The `allocation` comparison tests a ₹9,500 premium ceiling at the current configuration, subject to available cash and the existing exposure limit. This is a replay comparison. The baseline retains its ₹8,500 limit and existing stop and trade-count settings.

The recorder saves timestamped futures, closed candles, option-chain data, and separate quotes for any open position, including a strike outside the current scan window. Replay consumes those position quotes for exit handling independently of candidate selection. Decisions and fills remain in the encrypted checkpoint alongside the snapshots. When an index has no restored candle state, the engine can seed indicators from completed candles for the same date and futures token. This does not create a fresh quote or reconstruct VWAP from missing ticks. An offline `--symbol` trace adds later observed premiums under `post_session_only`. Those samples are unavailable to the entry decision and do not establish executable fills.

A late startup with no matching checkpoint candles requests completed 1-minute Kotak futures bars for the current session. These bars seed indicators at their recorded arrival time. They carry no executable quote or reconstructed order book and do not trigger an entry by themselves. The modeled option payoff records underlying ATR, projected move, delta and gamma gain, theta, spread, slippage, and dated fees. To compare the former cost calculation against the same recordings, run replay with `--set=replay_legacy_cost_model=true`. The live paper launcher always uses the corrected model. [Kotak historical data API](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/market-data-apis/historical-data.md)

When historical data returns HTTP 429, the startup queue honors `Retry-After` or uses a five-second fallback. It continues with other indices and puts the throttled index behind them for one retry within a 15-second startup retry budget. Longer waits defer history and retain the normal fresh-candle warm-up. An OI report distinguishes an unsampled chain from a sampled chain with zero recent OI-bearing option quotes. A completed afternoon run sends one daily report with its IST timestamp, process and run identity.

Startup records Telegram private-chat verification, Kotak authentication, available and missing masters, SENSEX status, candle warm-up, recorder writability and reconciled risk counters. During the session, the decision log reports fresh futures and option OI coverage from broker quote timestamps. `/status` shows the last evaluated regimes, and the end-of-session message includes the most frequent rejection by index when available. Fresh market data can arrive late at the open. The process waits without entering while the broker responds and the feed is stale. It reports a failed session if fresh underlying data never arrives. The strategy still requires a completed-candle warm-up. Independently confirmed reversals and new exit parameters need comparable historical or forward paper evidence before activation.

### 4 December 2026 session audit

Both Friday runs used commit `418ea2977f38e210caeb8c45b39094a733d0bbd1` and `.github/workflows/main.yml`. The manual dispatch at 09:14 IST chose offline preflight. The scheduled run was created at 19:17:30 IST, more than 10 hours after the intended start. Both scheduled phases skipped the engine outside the session windows. Neither run produced a start marker, an encrypted checkpoint, or a market recording. After checking the artifact list, the first-session date was moved to 7 December. Leave it unchanged after a session starts. [Manual preflight](https://github.com/RockyBhoi/kotak/actions/runs/47261392627) and [Friday scheduled run](https://github.com/RockyBhoi/kotak/actions/runs/47347239312).

The supplied Telegram wording matches retired launchers. The older engine accepted NSE instrument types only, which excludes the BSE `IF` and `IO` rows used by SENSEX. The old aggregate report included Equity Bot ledger entries. The source process and master response behind those messages could not be traced to a Friday GitHub run. The locally captured Friday Kotak files resolved all five configured indices offline. Master diagnostics now log the segment, matched rows, retained contracts, and rejected-row counts. Fallback requires a validated same-day cache. [Kotak instrument master fields](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/market-data-apis/instruments.md).

At 10:49 IST the hosted engine had no scan, NIFTY contract selection, option quote, or rejection to replay. The reported screenshot describes a spot setup. Timestamped futures, option bid and ask, OI, and costs are needed to measure affordability and candidate quality under the paper rules. There is no Friday evidence for changing the 1-minute execution decisions or the existing 5-minute trend confirmation. The price-action, OI, and premium-momentum alternatives stay in replay pending comparable data.

Startup now reports the hosted commit, runtime entry point, strategy mode, instruments and candle readiness. The encrypted decisions record first fresh data and first completed scan, per-index feed outages, no-candidate reasons, position sizing evidence, and final execution outcomes. Telegram sends phase health every 30 minutes during market polling and separates operational results from per-strategy P&L. Legacy strategies remain disabled by default, and daily risk stays coordinated through the shared ledger.

### 3 December 2026 SENSEX case

The cached 1 December BSE master identifies the contract as `SENSEX26D0384100PE` on `bse_fo`, token `823984`, expiry 3 December 2026 and lot size 20. The older scanner accepted NSE instrument codes only. The BSE file uses `IF` and `IO`, and the old cache contains an empty SENSEX entry. The current parser accepts the BSE codes and aliases, rebuilds the old cache, and reports why a market is unavailable. [BSE derivatives instrument codes](https://www.bseindia.com/markets/MarketInfo/DownloadAttach.aspx?attachedId=e29aaba3-ce0b-437b-b2d6-29992a9f11b3&id=20220812-47#page=2).

Kotak's published quote for the contract shows a 306.15 opening premium and 730.10 at 15:30 IST on **2 December**, the session before expiry. That is evidence of a similar move on 2 December. The documented 3 December Actions dispatch skipped the engine and produced no artifacts. The workspace had no timestamped bid, ask, futures or OI recording for either day's move. Replay could therefore establish neither the first eligible signal nor any simulated fill or net P&L. At a hypothetical premium of 300, one lot would cost 6,000 before friction, within the configured 8,500 premium cap and 10,000 exposure ceiling. Executable price, spread, depth, stop risk, elapsed expiry time, and remaining daily risk still govern eligibility. [Kotak contract snapshot](https://www.kotakneo.com/futures-and-options/index-options/bse-sensex-84100-pe/?expiry=03-DEC-2026) and [3 December Actions run](https://github.com/RockyBhoi/kotak/actions/runs/47029919909).


## Start and stop on Windows

Run these commands from PowerShell in the project folder.

```powershell
Set-Location C:\wamp64\www\kotak
.\start_all_bots.bat --check
.\start_all_bots.bat
```

The batch file runs one foreground PHP process. It authenticates once for the adaptive paper engine and the market data recorder, then refreshes the session when needed. Telegram monitoring starts if both Telegram settings are configured. The process holds local instance locks, shares market data, writes a health heartbeat, and ends at 15:30 Asia/Kolkata. The application uses a conservative 15:30 cutoff even when the exchange continues trading.

Use this command from a second PowerShell window in the project folder.

```powershell
.\start_all_bots.bat --stop
```

Wait for the original console to report that the system stopped. The stop request is tied to the active run. Ctrl+C in the original console also requests shutdown. Shutdown attempts to close an open paper position with fresh executable data. If that fails, the position stays in the state file and the console reports that it needs review. An unresolved position from an earlier session blocks later startup.

Use the master batch file by itself. The older launchers and direct commands for `bot.php`, `options_bot.php`, `hero_zero_bot.php`, `stock_options_bot.php`, `recorder.php`, and `telegram_bot.php` are for isolated use. The legacy trading strategies default to disabled. GitHub Actions runs the offline test suite and hosts the scheduled paper system after configuration.

## Configuration

- Use PHP CLI 8.1 or later with cURL, OpenSSL, mbstring, and zlib. Put PHP on PATH or set `$env:PHP_EXE` to its full path. Use `php --ini` to find the active CLI configuration. On this WAMP installation both `curl.cainfo` and `openssl.cafile` point to `C:/wamp64/cacert.pem`. TLS peer and hostname checks are enabled.
- Rotate all previously exposed credentials before starting. Use `KOTAK_ACCESS_TOKEN`, `KOTAK_MOBILE`, `KOTAK_UCC`, `KOTAK_MPIN`, and `KOTAK_TOTP_SECRET` or the equivalent string values in gitignored `secrets.php`. See the key mapping at the top of `config.php`. Enable Telegram with `TELEGRAM_BOT_TOKEN` and a numeric private `TELEGRAM_CHAT_ID`. Keep the bot token out of URLs you paste into browsers, commands, or logs.
- `--check` validates the local paper configuration, CA files, credentials format, locks, and paper ledger/state. The check uses no broker or Telegram requests. The first authenticated check should use rotated credentials during a regular session.
- The regular-session calendar in `config.php` covers December 2026. It skips weekends and December 25. Update and verify the exchange calendars before extending the date range. Special sessions are excluded. The engine uses option expiries from the instrument master, not weekday arithmetic. [NSE holidays](https://www.nseindia.com/resources/exchange-communication-holidays) · [BSE holiday notice 20251212-8](https://www.bseindia.com/markets/MarketInfo/DispNewNoticesCirculars.aspx?page=20251212-8) · [NSE derivatives specifications](https://www.nseindia.com/static/products-services/equity-derivatives-contract-specifications) · [BSE expiry notice](https://nsearchives.nseindia.com/corporate/BSE1_17062025160524_NSEintimation.pdf)
- The application runs from the command line. The root Apache `.htaccess` denies HTTP access when Apache applies overrides. Verify deployment access and Windows file permissions for the account running PHP.

## Monitor and use the emergency controls

| Where | What to check |
| --- | --- |
| Console and `logs/engine_YYYY-MM-DD.log` | Startup, authentication, indices, quote health, and failures |
| `data/health.json` | Heartbeat timestamp, status, and estimated open-position mark when available |
| `logs/decisions_YYYY-MM-DD.jsonl` | Scan results, reasons, entries, stop movement, and exits |
| `logs/daily_ledger_YYYY-MM-DD.json` | Realized gross P&L, estimated charges, and net P&L |
| `data/engine_state.json` | Position and same-day risk counters |
| `data/snapshots/` | Market snapshots for backtesting |
| `data/field_probe.json` | Fields observed in a broker quote |

Telegram supports `/status`, `/pnl`, `/positions`, and `/why`. `/pause` stops new entries while the system manages the open position. `/resume` clears pause. `/kill` blocks entries and requests a paper exit when price and depth are usable. `/unkill` clears that switch. The polling process checks the private chat ID and persists its update offset. Telegram delivery is best effort.

When Telegram is unavailable, create the local kill switch from PowerShell.

```powershell
New-Item -ItemType File -Path .\data\KILL -Force
```

Check the console or ledger for exit confirmation. The existence of the flag means entries are blocked. Clear it with `/unkill` or `Remove-Item -LiteralPath .\data\KILL` after reviewing state. Shutdown is a separate operation.

## Tests and backtesting

Run the offline tests in Git Bash or another shell with PHP available.

```sh
sh tests/run_all.sh
```

From PowerShell, use the following commands if Git for Windows is installed at its default location.

```powershell
& 'C:\Program Files\Git\bin\bash.exe' tests/run_all.sh
php backtest.php
php backtest.php --from=2026-12-02 --to=2026-12-31
```

The runner lints PHP files and returns a failure code when a test fails. Test fixtures use dummy credentials and the runner disables PHP network functions. `test_connection.php` is a separate authenticated, read-only diagnostic that uses configured index instruments. Run it only with the main process stopped and rotated credentials. `test_hz.php` and `test_mcx.php` are legacy diagnostics.

Backtests report trade count, win rate, average wins/losses, net P&L after modelled costs, profit factor, expectancy, drawdown, maximum loss streak, and breakdowns by index, market regime, hour, and expiry day. They show a chronological sample split and fixed chronological folds. Walk-forward training and parameter selection are manual work. One-minute snapshots cannot establish the intrabar stop/target sequence, execution queue, or partial fills. Missing position quotes leave exits unresolved and the report flags that incomplete result. Verify the broker plan and exchange rates before relying on costs. The current option-sale STT assumption is 0.15% from 1 April 2026. [NSE STT circular](https://nsearchives.nseindia.com/content/circulars/FATAX73524.pdf)

## Troubleshooting

| Symptom | Check |
| --- | --- |
| PHP or certificate preflight fails | Run `php --ini`, verify the CLI extensions and both CA settings, and check that the CA bundle is readable. |
| Trading, recorder, or Telegram lock is held | Stop the existing launcher or standalone process. The operating system releases its lock on exit. |
| Market closed or calendar unavailable | Check the local time in Asia/Kolkata, the configured calendar range, and the exchange calendar. |
| Authentication or quote requests fail | Check rotated credentials, clock synchronization, and broker connectivity. Check quote timestamps and HTTP status in the engine log. |
| Position or ledger blocks startup | Preserve the JSON files and check the prior exit in the ledger before changing state. |
| No paper entries | Check `/why` or the decision log for insufficient warm-up, data freshness, market regime, depth, lot cost, or risk limits. |
| Backtest reports insufficient data | Record market sessions first. Synthetic fixtures only verify software behaviour. |

## Audit findings

| Area and root cause | Changes and remaining evidence |
| --- | --- |
| Multiple batch and CI entry points competed for capital and authentication. | `start_all_bots.bat`, `engine.php`, `bootstrap.php`, the four legacy strategy entry points, and `recorder.php` now enforce single-process ownership on one machine. Daily risk tracking uses one adaptive writer. Simultaneous deployments to separate computers are outside the local lock. |
| Order mocks used the production constructor with paper mode disabled. The stop-fill test used an undefined variable, and the shell runner hid PHP exits. | `OrderBroker.php` and `MarketDataBroker.php` provide test interfaces. The execution tests verify broker fill price, timestamp, quantity, and persisted P&L using fixtures. The live branch stays unavailable from the production constructor. `tests/run_all.sh` reports each PHP exit code. |
| A cash watchlist diagnostic did not match V3 config. SENSEX was filtered out by NSE-specific instrument codes. | `test_connection.php` uses `eng_indices`. `InstrumentMasterService.php` handles NSE `FUTIDX/OPTIDX` with the observed expiry epoch and BSE `IF/IO` with Unix expiry. Local 1 December 2026 broker CSVs resolved all five configured indices. Lot and tick came from contract rows. `test_hz.php` and `test_mcx.php` are guarded diagnostics. |
| Session and quote errors previously led to repeated reauthentication, acceptance of malformed payloads, or reuse of stale data. | `KotakNeoAPI.php` serializes login attempts, validates the returned broker endpoint, paces requests, surfaces HTTP errors, and keeps tokens in process memory. `QuoteParser.php`, `LiveMarketAccess.php`, `MarketDataService.php`, and `MultiIndexScanner.php` gate current quotes and stop a stale or ineligible leader from driving entries. `last_volume` is not cumulative volume according to Kotak. OI and cumulative volume remain unavailable when absent. [Kotak authentication](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/authentication.md) · [Kotak instruments](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/market-data-apis/instruments.md) · [Kotak quotes](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/market-data-apis/quotes.md) |
| Uncertain acknowledgements or unconfirmed protective stops could lead to another order. | `OrderExecutionService.php` preserves unresolved submissions across restart, requires terminal quantity and price for fills, and blocks another sell while protective cancellation or a prior exit is uncertain. Mock scenarios test the order book fields. Live positions, limits, margins, and multi-order reconciliation remain blockers. The dormant modify payload has an empty `tk`; Kotak documents an instrument token. Exact broker quotas and account-specific access remain unverified. [Kotak order reports](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/order-report-apis.md) · [Kotak order APIs](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/trading-apis.md) · [Kotak limits](https://github.com/Kotak-Neo/Kotak-Neo/blob/main/docs/portfolio-and-funds-apis/limits.md) |
| Sizing from LTP and a raw stop underestimated entry cost and projected loss. Separate state and ledger writes could double-count an exit after a crash. | `TradingEngine.php`, `StrikeSelectionEngine.php`, `PositionSizingEngine.php`, `ProfitProtectionEngine.php`, `TradeMonitor.php`, `PnLCalculator.php`, and `RiskManagementEngine.php` account for executable depth, modelled slippage, fees, contract tick/lot, and the remaining budget. Paper exits carry a stable trade ID for restart recovery. Stop losses can exceed the modelled risk when price gaps or executable quotes disappear. |
| Runtime logs could disclose exception arguments and workflows published logs. | `bootstrap.php` and the batch file suppress exception arguments. `TradingLogger.php` masks configured secrets and no longer accumulates operational logs in memory. `.gitignore`, `.htaccess`, and the workflow changes protect local state and stop CI publishing plaintext runtime logs. One JWT-shaped value was found in historical `logs/bot_2026-11-17.log`, added in `4d2eb9d` and removed from the current tree in `96ab5d8`. Rotate the exposed credentials. The pattern scan covered 30 locally reachable commits and does not establish the contents of remote-only references. Git history was preserved. |
| Replay filled missing quotes from old prices and could close at a truncated file boundary. | `DataRecorder.php`, `ReplayMarketAccess.php`, `BacktestingEngine.php`, and `backtest.php` report missing quotes and unresolved positions, reject duplicate/future candles, and avoid carrying an old option quote into a later fill. |

The strategy can choose BUY CE, BUY PE, or skip. It reads KAMA/ADX, volatility, range and structure, breakout/pullback, relative strength, and premium momentum. The nearest index future is a proxy for spot, so futures basis and rollover can change signals. Black-76 Greeks and implied volatility are calculated from model inputs. Score, ADX, spread, ATR, expected movement, Greeks bands, and holding thresholds are configurable assumptions. A high confidence value does not establish a win probability. Volume and open interest may be missing. Entry decisions require fresh futures and option quotes, a valid expiry, a usable bid/ask, and book depth for the order quantity.

The default paper configuration starts with ₹20,000 capital, one open position, one lot, a ₹8,500 premium budget, a 50% exposure cap, ₹1,000 modelled risk per trade, and a ₹1,500 daily loss limit. It caps entries at three per session and stops new entries after two consecutive losses. The cooldown currently applies after any exit. During market data outages, exit confirmation depends on a fresh executable quote. There is no broker-money reservation in paper mode.

**PAPER NOT READY for unattended operation.** The Windows launcher passed preflight and closed-session checks. The mock process verified duplicate prevention and cooperative shutdown. A market-hours run with rotated credentials is still needed to validate actual authentication, market data, Telegram, and end-of-day behaviour. The workspace had no usable market snapshots for a historical performance assessment.

**LIVE NOT READY.** Any future enablement requires a separate approved change. Required evidence includes broker-verified fund and margin rules, contract and order payload behaviour, durable order/trade/position reconciliation with transaction identity, partial fill and cancel races, unknown-submission and restart recovery, actual account/API limits, venue/contract rules, and out-of-sample and forward paper validation.
