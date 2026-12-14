<?php
// One foreground paper process owns trading, snapshots, and Telegram control.
require_once __DIR__ . '/bootstrap.php';
require __DIR__ . '/telegram_bot.php';

function runPaperSystem(array $opt, array $cfg, ?KotakNeoAPI $api = null): int
{
    $data = $cfg['data_folder'];
    $healthFile = "$data/health.json";
    $stopFile = "$data/stop_request";
    if (isset($opt['stop'])) {
        $health = is_file($healthFile) ? json_decode((string)file_get_contents($healthFile), true) : null;
        if (empty($health['run_id'])) throw new RuntimeException('No running paper service reported.');
        // Confirm a process holds the run lock before issuing a cooperative stop request.
        $lock = @fopen("$data/trading.lock", 'c');
        if ($lock === false) throw new RuntimeException('Cannot open trading lock.');
        if (flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('No paper service holds the trading lock.');
        }
        fclose($lock);
        atomicWrite($stopFile, $health['run_id']);
        echo "Shutdown requested. Wait for PAPER stopped in the original console.\n";
        return 0;
    }
    validateBrokerCredentials($cfg);
    validatePaperRuntime($cfg);
    $cloud = isset($opt['cloud']);
    if ($cloud) {
        $cfg['cloud_shutdown_enabled'] = true;
        if (!extension_loaded('pcntl') || !extension_loaded('posix') || empty($cfg['telegram_token']) || empty($cfg['telegram_chat_id'])) {
            throw new RuntimeException('Cloud paper operation requires PHP pcntl, posix and Telegram credentials.');
        }
        foreach (['curl.cainfo', 'openssl.cafile'] as $setting) {
            $path = (string)ini_get($setting);
            if (!is_file($path) || !is_readable($path)) throw new RuntimeException("Cloud CA bundle missing for {$setting}.");
        }
    }
    $sha = (string)getenv('GITHUB_SHA');
    $revision = preg_match('/^[a-f0-9]{40}$/D', $sha) ? $sha : 'local checkout';
    $strategyVersion = 'adaptive-options-v3/baseline';
    $jobId = (string)getenv('GITHUB_RUN_ID');
    $phase = (string)getenv('PAPER_PHASE');
    $cfg['paper_report_source'] = 'engine.php | ' . $strategyVersion
        . (ctype_digit($jobId) && in_array($phase, ['morning', 'afternoon'], true) ? " | Actions $jobId/$phase" : ' | local');
    $cfg['eng_require_book_fill'] = true;
    $cfg['replay_strategy'] = 'baseline';
    $cfg['replay_exit_confirmed'] = false;
    $cfg['replay_legacy_cost_model'] = false;
    $cfg['shadow_affordable_selection'] = true;
    $until = $opt['until'] ?? '15:30:00';
    if (!is_string($until) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $until)) {
        throw new RuntimeException('Use --until=HH:MM:SS.');
    }
    $until = min($until, '15:30:00');
    $tradingLock = acquireRuntimeLock($cfg, 'trading');
    $recorderLock = acquireRuntimeLock($cfg, 'recorder');
    $tg = new Telegram($cfg);
    $telegramLock = $tg->enabled() ? acquireRuntimeLock($cfg, 'telegram') : null;
    $pnl = new PnLCalculator($cfg);
    $risk = new RiskManagementEngine($cfg, $pnl, "$data/engine_state.json");
    $ledger = $pnl->readLedger();
    $completed = count(array_filter($ledger['trades'], fn($trade) => ($trade['bot'] ?? '') === 'ENGINE'));
    if ($cloud && $completed + (int)($risk->st['position'] !== null) !== $risk->st['trades']) {
        throw new RuntimeException('Paper risk counters and current-day ledger disagree. Restore verified state before starting.');
    }
    $recorder = new DataRecorder($cfg);
    $execLog = new TradingLogger($cfg, 'engine', false, $tg);
    $exec = new OrderExecutionService($cfg, null, $execLog);
    $day = date('Y-m-d');
    if ($day < $cfg['calendar_from'] || $day > $cfg['calendar_through']) {
        throw new RuntimeException('Exchange calendar does not cover today. Update the verified calendar before startup.');
    }
    $calendarOpen = regularMarketDay($cfg, time());
    $scheduled = $calendarOpen && date('H:i:s') < $until;
    $services = 'adaptive engine, snapshot recorder, Telegram ' . ($tg->enabled() ? 'enabled' : 'disabled');
    $execLog->info("Build {$revision} | {$strategyVersion} | engine.php | entry mode paper only");
    $execLog->info("PAPER | {$day} Asia/Kolkata | {$services} | end {$until}");
    if (isset($opt['check'])) {
        $execLog->info('Offline preflight passed for paper mode, risk state, snapshot storage and credential format. Session today: ' . ($scheduled ? 'scheduled' : 'closed') . '.');
        $execLog->info(sprintf('PAPER | capital INR %.2f | premium cap INR %.2f | trade risk INR %.2f | daily loss cap INR %.2f | live disabled',
            $cfg['total_capital'], $cfg['eng_premium_budget'], $cfg['eng_risk_per_trade'], $cfg['max_daily_loss']));
        return 0;
    }
    if (!$scheduled) {
        $execLog->info('Market session closed.');
        return $risk->st['position'] === null ? 0 : 1;
    }

    $startedAt = date('c');
    $stop = false;
    if (PHP_OS_FAMILY === 'Windows') {
        if (!sapi_windows_set_ctrl_handler(static function () use (&$stop): void { $stop = true; })) {
            throw new RuntimeException('Could not register console shutdown handler.');
        }
    } elseif (extension_loaded('pcntl')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static function () use (&$stop): void { $stop = true; });
        pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
    }

    $runId = bin2hex(random_bytes(16));
    $stopRequested = static function () use (&$stop, $stopFile, $runId, $cloud, $data, $day): bool {
        return $stop = $stop || (is_file($stopFile) && @file_get_contents($stopFile) === $runId)
            || ($cloud && is_file("$data/cloud_shutdown") && @file_get_contents("$data/cloud_shutdown") === $day);
    };
    $heartbeat = static function (string $status, ?array $mark = null, array $regimes = [], bool $checkpointReady = false) use ($healthFile, $runId): void {
        atomicWrite($healthFile, json_encode(['pid' => getmypid(), 'run_id' => $runId, 'time' => date('c'), 'status' => $status, 'mark' => $mark, 'regimes' => $regimes, 'checkpoint_ready' => $checkpointReady], JSON_THROW_ON_ERROR));
    };
    if ($cloud && !$tg->verifyPrivateChat()) {
        $heartbeat('Telegram connectivity check failed', checkpointReady: true);
        throw new RuntimeException('Telegram private chat is unavailable. Paper startup blocked.');
    }
    if ($cloud) $execLog->info('Telegram private chat verified.');
    $heartbeat('authenticating');
    $api = $api ?? new KotakNeoAPI($cfg);
    try {
        $loginStart = microtime(true);
        $api->login();
        $execLog->info('Broker login milliseconds: ' . (int)((microtime(true) - $loginStart) * 1000));
    } catch (Throwable $e) {
        $heartbeat('authentication failed', checkpointReady: true);
        $execLog->alert('PAPER startup failed during Kotak authentication.');
        throw $e;
    }
    if ($stopRequested()) {
        $heartbeat('stopped');
        return 0;
    }
    $execLog->alert('PAPER authentication succeeded.', true);

    $master = new InstrumentMasterService($api, $cfg);
    $heartbeat('loading instrument master');
    try {
        $masterStart = microtime(true);
        $master->load(array_values(array_unique([...$cfg['eng_indices'], ...$cfg['research_additional_indices']])), $execLog);
        $execLog->info('Instrument master milliseconds: ' . (int)((microtime(true) - $masterStart) * 1000));
    } catch (Throwable $e) {
        $heartbeat('instrument master failed', checkpointReady: true);
        $execLog->alert('PAPER startup failed while loading the instrument master.');
        throw $e;
    }
    $names = array_values(array_intersect($master->indices(), $cfg['eng_indices']));
    if (!$names) {
        $heartbeat('instrument master unavailable', checkpointReady: true);
        $execLog->alert('PAPER startup failed. No usable index contracts were found.');
        throw new RuntimeException('No indices with a usable future and option master.');
    }
    $missing = array_diff($cfg['eng_indices'], $names);
    if (getenv('KOTAK_RESEARCH_PLAN') === '1') {
        try {
            ResearchReplay::writeInstrumentPlan($master, "$data/research-plan.json", $day, $cfg['eng_premium_budget']);
        } catch (Throwable $e) {
            $execLog->info('Experimental SFeed instrument plan could not be written.');
        }
    }
    if ($missing) $execLog->info('Skipped indices with incomplete masters: ' . implode(', ', $missing));
    $position = $risk->st['position'];
    if ($position !== null && !in_array($position['index'], $names, true)) {
        throw new RuntimeException('Persisted paper position is missing from the available indices. Review engine_state.json.');
    }
    $md = new MarketDataService($cfg);
    foreach ($names as $n) $md->register($n, $master->segmentOf($n), ['future_token' => $master->nearestFuture($n)['token']]);
    $mdFile = "$data/md_state.json";
    if ($md->restore($mdFile)) $execLog->info('Restored market data state.');
    $levelsFile = "$data/levels.json";
    $levels = is_file($levelsFile) ? (json_decode((string)file_get_contents($levelsFile), true) ?: []) : [];
    foreach ($names as $n) {
        if (isset($levels[$n]) && $levels[$n]['date'] < $day) $md->setPrevDayLevels($n, $levels[$n]['h'], $levels[$n]['l']);
    }

    $access = new LiveMarketAccess($api, $cfg, $master, $md, $execLog, $names);
    $engine = new TradingEngine($cfg, $md, $access, $exec, $risk, $pnl, $execLog, $names);
    $seeded = $recorder->restoreCandles($md, time());
    if ($seeded) $execLog->info("Restored {$seeded} completed candles from today's matching futures recordings.");
    $warmupAt = time();
    $historySource = [];
    $pendingHistory = [];
    $previousDay = MarketDataService::previousSession($cfg, $warmupAt);
    $open = strtotime("$day 09:15:00");
    foreach ($names as $name) {
        if ($warmupAt >= $open + 60 && !$md->candles($name)) $pendingHistory[] = [$name, $day];
        if ($previousDay !== null && $warmupAt < $open + $cfg['eng_min_candles'] * 60
            && !$md->idx[$name]['prior_candles']) $pendingHistory[] = [$name, $previousDay];
    }
    $historyRetries = [];
    $historyBudget = $warmupAt + 15;
    while ($pendingHistory) {
        [$name, $historyDay] = array_shift($pendingHistory);
        if (time() >= $historyBudget || $stopRequested() || date('H:i:s') >= $until) break;
        $prior = $historyDay !== $day;
        $key = "$name/$historyDay";
        $token = $md->idx[$name]['future_token'];
        try {
            $bars = $api->historicalMinuteCandles($master->segmentOf($name), $token, $warmupAt, $historyDay);
        } catch (RuntimeException $e) {
            $historySource[$key] = 'historical request failed (code ' . $e->getCode() . ')';
            if ($e->getCode() === 429) {
                $delay = max(1, $api->retryDelay(5));
                if ($delay >= $historyBudget - time()) {
                    $historyBudget = time();
                } else {
                    for ($i = 0; $i < $delay && !$stopRequested(); $i++) sleep(1);
                    if (!isset($historyRetries[$key])) {
                        $historyRetries[$key] = true;
                        $pendingHistory[] = [$name, $historyDay];
                    }
                }
            }
            continue;
        }
        if ($prior) $bars = MarketDataService::priorSessionTail($cfg, $bars, $warmupAt);
        $historySource[$key] = $bars ? 'kotak historical 1min' : 'historical response lacked usable completed candles';
        if ($bars) {
            $recorder->recordWarmup(time(), $name, $token, $bars, $prior);
            if ($prior) $md->idx[$name]['prior_candles'] = $bars;
            else $md->seedWarmup($name, $bars);
        }
    }
    foreach ($names as $name) {
        $execLog->decision('candle_warmup', ['index' => $name, 'timeframe' => '1min',
            'source' => $historySource["$name/$day"] ?? ($md->candles($name) ? 'local checkpoint or snapshots' : null),
            'prior_source' => $historySource["$name/$previousDay"] ?? null,
            'prior_count' => count($md->idx[$name]['prior_candles']),
            'retried' => isset($historyRetries["$name/$day"]) || isset($historyRetries["$name/$previousDay"]),
            'count' => count($md->candles($name)), 'latest_completed_at' => $md->idx[$name]['last_close_ts']]);
    }
    $entryTime = static function () use ($stopRequested, $day, $until): ?int {
        $now = time();
        return $stopRequested() || date('Y-m-d', $now) !== $day || date('H:i:s', $now) >= $until ? null : $now;
    };
    $offsetFile = "$data/telegram_offset";
    $offset = is_file($offsetFile) ? (int)file_get_contents($offsetFile) : 0;
    $nextPoll = 0;
    $failures = 0;
    $lastHealth = '';
    $exitCode = 0;
    $sawFresh = $recordedCandles = false;
    $lastOiCoverage = null;
    $warmup = [];
    $priorWarmup = [];
    foreach ($names as $name) {
        $warmup[$name] = count($md->candles($name));
        $priorWarmup[$name] = count($md->idx[$name]['prior_candles']);
    }
    $earliestEntry = [
        'baseline' => max($cfg['eng_entry_start'], '09:20:00'),
        'reversal' => max($cfg['eng_entry_start'], '09:20:00'),
        'price_action' => max($cfg['eng_entry_start'], '09:21:00'),
        'oi_momentum' => max($cfg['eng_entry_start'], '09:21:00'),
        'scalping' => max($cfg['eng_entry_start'], '09:25:00'),
        'opening' => '09:32:00',
        'hero_zero' => ResearchSignals::policy($cfg, 'hero_zero')['eng_entry_start'],
    ];
    $exposure = $position === null ? 0 : $position['entry'] * $position['qty'];
    $committed = $exposure + ($position === null ? 0 : $pnl->charges($exposure, $position['target'] * $position['qty'], $position['exchange']));
    $capital = $pnl->availablePaperCapital(null, $committed);
    $nextHealth = time() + 1800;
    $firstQuote = $firstEvaluation = $lastQuote = null;
    $execLog->decision('runtime_readiness', ['paper' => true, 'commit' => $revision, 'strategy' => $strategyVersion,
        'entry_point' => 'engine.php', 'process_started' => $startedAt, 'broker_authenticated' => true,
        'telegram_chat_verified' => $cloud ? true : null, 'indices' => $names,
        'unavailable_indices' => array_values($missing), 'sensex' => in_array('SENSEX', $names, true),
        'completed_candles_by_index' => $warmup, 'configured_warmup' => $cfg['eng_min_candles'],
        'prior_candles_by_index' => $priorWarmup, 'earliest_eligible_ist_with_data' => $earliestEntry,
        'oi_status' => 'awaiting first market sample', 'recorder' => 'writable', 'risk_state_loaded' => true,
        'risk_reconciled' => $cloud ? true : null, 'resumed_position' => $position !== null,
        'configured_capital' => $cfg['total_capital'], 'available_paper_capital' => $capital,
        'open_exposure' => $exposure, 'committed_capital' => $committed, 'daily_risk_remaining' => $pnl->remainingDailyRisk(),
        'verified_broker_funds' => null, 'live_readiness' => 'FAIL']);
    $execLog->decision('strategy_config', array_filter($cfg, static fn($key) => str_starts_with($key, 'eng_') ||
        in_array($key, ['total_capital', 'max_daily_loss', 'quote_max_age_sec', 'charges', 'shadow_affordable_selection'], true), ARRAY_FILTER_USE_KEY));
    $execLog->notify(Telegram::esc("PAPER started at " . date('H:i:s', strtotime($startedAt))
        . " IST | ready at " . date('H:i:s') . " IST | {$strategyVersion}\n"
        . "Commit {$revision} | engine.php only\nKotak authenticated | master: " . implode(', ', $names)
        . ($missing ? ' | excluded: ' . implode(', ', $missing) : '')
        . "\nCompleted candles (warm-up {$cfg['eng_min_candles']}): " . implode(', ', array_map(
            fn($name) => $name . ' ' . $warmup[$name], $names))
        . "\nValidated prior candles: " . implode(', ', array_map(fn($name) => $name . ' ' . $priorWarmup[$name], $names))
        . "\nEarliest with sufficient data (IST): " . implode(', ', array_map(
            fn($profile) => str_replace('_', ' ', $profile) . ' ' . substr($earliestEntry[$profile], 0, 5), array_keys($earliestEntry)))
        . "\nOI awaiting market data | recorder writable | risk " . ($cloud ? 'reconciled' : 'loaded')
        . sprintf("\nPaper capital INR %.2f | available INR %.2f | reserved/pending INR 0.00 | open premium INR %.2f | committed incl. fees INR %.2f"
            . "\nDaily risk remaining INR %.2f | LIVE DISABLED (readiness FAIL) | broker funds unverified",
            $cfg['total_capital'], $capital, $exposure, $committed, $pnl->remainingDailyRisk())));

    $feed = null;
    $feedStop = "$data/research-stop-$runId";
    if (getenv('KOTAK_RESEARCH_SFEED') === '1') {
        try {
            $plan = "$data/research-plan.json";
            ResearchReplay::writeInstrumentPlan($master, $plan, $day, $cfg['eng_premium_budget']);
            $feed = proc_open(['python3', '-B', __DIR__ . '/research/sfeed.py', '--plan', $plan,
                '--output', "$data/research_$day.jsonl.gz", '--session-stdin', '--stop-file', $feedStop, '--until', $until,
                '--forward-report', "$data/research-forward-$day.json"],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__,
                ['PATH' => getenv('PATH'), 'HOME' => getenv('HOME'),
                    'KOTAK_PAPER_CAPITAL' => (string)$cfg['total_capital'],
                    'KOTAK_PAPER_OPTION_BROKERAGE' => (string)$cfg['charges']['brokerage_opt']]);
            if (!is_resource($feed)) throw new RuntimeException('SFeed recorder could not start.');
            try {
                $api->writeResearchFeedSession($pipes[0]);
            } finally {
                fclose($pipes[0]);
            }
            $execLog->info('Experimental SFeed recorder launched. Coverage awaits fresh messages.');
        } catch (Throwable $e) {
            if (is_resource($feed)) {
                proc_terminate($feed);
                proc_close($feed);
            }
            $feed = null;
            $execLog->info('Experimental SFeed startup unavailable. REST remains active.');
        }
    }
    if ($cloud && $phase === 'morning' && $tg->enabled()) {
        try {
            $funds = $api->getFnoLimits();
        } catch (Throwable $e) {
            $funds = null;
        }
        $execLog->notify(Telegram::esc($funds === null
            ? 'Broker F&O limits unavailable | PAPER | LIVE DISABLED'
            : sprintf('Broker-reported F&O net limit INR %.2f%s | PAPER uses INR %.2f simulated | LIVE DISABLED',
                $funds['net'], $funds['notional_cash'] === null ? '' : sprintf(' | notional cash INR %.2f', $funds['notional_cash']),
                $cfg['total_capital'])));
    }
    try {
        while (!$stopRequested() && date('Y-m-d') === $day && date('H:i:s') < $until) {
            if ($tg->enabled() && time() >= $nextPoll) {
                $previous = $offset;
                pollTelegramCommands($tg, $cfg, $pnl, $offset);
                if ($previous !== $offset) atomicWrite($offsetFile, (string)$offset);
                $nextPoll = time() + 5;
            }
            if ($stopRequested()) break;
            if (date('H:i:s') < '09:15:00') {
                $heartbeat('waiting for regular session');
                sleep(2);
                continue;
            }
            try {
                $api->refreshSessionIfNeeded();
                $ts = time();
                $quoteStart = microtime(true);
                $fresh = $access->refreshIndices($ts);
                $quoteMs = (int)((microtime(true) - $quoteStart) * 1000);
                $ts = time();
                if ($fresh) {
                    $lastQuote = max(array_column($fresh, 'quote_ts'));
                    if ($firstQuote === null) {
                        $firstQuote = $lastQuote;
                        $execLog->decision('first_market_data', ['source' => 'kotak REST', 'broker_quote_ts' => $firstQuote, 'indices' => array_keys($fresh)], $ts);
                    }
                }
                $status = $fresh ? 'market data available' : 'no fresh market data';
                if ($lastHealth !== $status) $execLog->alert($status, true);
                $lastHealth = $status;
                if (date('H:i:s', $ts) >= $until) break;
                $engine->manage($ts);
                $recorder->recordPositionQuote(time(), $engine->positionQuote());
                $heartbeat($status, $engine->positionMark(), $engine->regimes);
                if ($ts >= $nextHealth) {
                    $coverageText = [];
                    foreach (($lastOiCoverage ?? []) as $name => $coverage) {
                        $coverageText[] = $name . ' futures ' . ($coverage['fresh_futures_oi'] ? 'yes' : 'no')
                            . ', options ' . ($coverage['fresh_option_oi_quotes'] ?? 'not sampled');
                    }
                    $execLog->notify(Telegram::esc('PAPER running | REST ' . $status . ' | last broker quote '
                        . ($lastQuote !== null ? date('H:i:s', $lastQuote) . ' IST' : 'unavailable')
                        . "\n" . $execLog->phaseStatistics()
                        . "\nLast observed fresh OI: " . ($coverageText ? implode(' | ', $coverageText) : 'awaiting samples')));
                    $nextHealth = $ts + 1800;
                }
                if (!$fresh) {
                    // The endpoint responded. Wait for the feed, with entries gated off.
                    $failures = 0;
                    if (!$stop) sleep(2);
                    continue;
                }
                $sawFresh = true;
                if ($md->anyNewClose() && !$stop) {
                    $scanStart = microtime(true);
                    $candles = $chains = $previousCloses = $features = [];
                    foreach ($fresh as $name => $quote) {
                        if (!$md->idx[$name]['closed_flag']) continue;
                        $series = $md->candles($name);
                        $candles[$name] = end($series);
                        $previousCloses[$name] = $md->idx[$name]['prev_close'];
                        $chains[$name] = $access->chain($name, time(), $quote['ltp'], $cfg['rec_offsets']);
                        $features[$name] = ['future_token' => $md->idx[$name]['future_token'], 'fq' => array_intersect_key($quote, array_flip(['ltp', 'oi', 'volume', 'quote_ts'])),
                            'pdh' => $md->idx[$name]['pdh'], 'pdl' => $md->idx[$name]['pdl']];
                    }
                    if ($candles) {
                        $recorder->record(time(), $candles, $previousCloses, $chains, $features);
                        $recordedCandles = true;
                        $coverage = [];
                        $observed = time();
                        foreach ($fresh as $name => $quote) {
                            $coverage[$name] = [
                                'fresh_futures_oi' => $quote['oi'] !== null && QuoteParser::fresh($quote, $observed, $cfg['quote_max_age_sec']),
                                'fresh_option_oi_quotes' => isset($chains[$name]) ? count(array_filter($chains[$name],
                                    fn($contract) => $contract['q']['oi'] !== null && QuoteParser::fresh($contract['q'], $observed, $cfg['quote_max_age_sec']))) : null,
                            ];
                        }
                        if ($lastOiCoverage !== $coverage) {
                            $execLog->decision('oi_coverage', ['by_index' => $coverage, 'freshness_basis' => 'quote timestamp']);
                            $lastOiCoverage = $coverage;
                        }
                    }
                    $ts = time();
                    if (!$stopRequested() && date('H:i:s', $ts) < $until) {
                        $engine->onCandleClose($ts, $chains, $entryTime);
                        if ($firstEvaluation === null) {
                            $firstEvaluation = $ts;
                            $execLog->decision('first_market_evaluation', ['completed_candle_indices' => array_keys($candles)]);
                        }
                    }
                    $execLog->decision('timing', ['futures_poll_ms' => $quoteMs, 'chain_record_and_scan_ms' => (int)((microtime(true) - $scanStart) * 1000)], $ts);
                    $md->clearFlags();
                    $md->save($mdFile);
                }
                $failures = 0;
            } catch (RuntimeException $e) {
                $heartbeat('degraded');
                $execLog->info('Cycle failed: ' . $e->getMessage());
                if (++$failures >= 5) {
                    $execLog->alert('PAPER halted after five consecutive failures. Saved state requires review.');
                    $exitCode = 1;
                    break;
                }
                if (in_array($e->getCode(), [401, 403], true) && !$stopRequested()) $api->relogin();
                if ($e->getCode() === 429) {
                    for ($i = 0; $i < 5 && !$stop; $i++) sleep(1);
                }
            }
            if (!$stop) sleep(2);
        }
    } finally {
        if (is_resource($feed)) {
            @touch($feedStop);
            for ($attempt = 0; $attempt < 250; $attempt++) {
                $status = proc_get_status($feed);
                if (!$status['running']) break;
                usleep(100000);
            }
            if ($status['running']) proc_terminate($feed);
            proc_close($feed);
            @unlink($feedStop);
            $capturePath = "$data/research-capture-$day.json";
            $captureStatus = is_file($capturePath) ? json_decode((string)file_get_contents($capturePath), true) : null;
            $execLog->decision('research_capture_status', ['archive' => $captureStatus, 'recorder_exit' => $status['exitcode']]);
            $phaseCapture = $captureStatus['phases'][array_key_last($captureStatus['phases'] ?? [])] ?? [];
            if (empty($captureStatus['sealed']) || !empty($phaseCapture['incomplete']) || $status['running'] || $status['exitcode'] > 0) {
                $execLog->alert('Experimental SFeed recording incomplete. Review the encrypted archive and capture status.');
            }
        }
        $ts = time();
        if ($engine->position() !== null && date('Y-m-d', $ts) === $day && date('H:i:s', $ts) >= '09:15:00' && date('H:i:s', $ts) < '15:30:00' && ($stop || date('H:i:s', $ts) >= $cfg['eng_squareoff_time'])) {
            $engine->forceExit($stop ? 'operator shutdown' : 'session end', $ts);
        }
        if ($engine->position() !== null) {
            $execLog->alert('Open paper position saved. Review it before the next session.');
            if ($stop || $until >= $cfg['eng_squareoff_time']) $exitCode = 1;
        }
        if (!$sawFresh && !$stop && $ts >= strtotime("$day $until") && $until > '09:15:00') {
            $execLog->alert('PAPER session ended without fresh futures data. No entries were evaluated.');
            $exitCode = 1;
        }
        $md->save($mdFile);
        foreach ($names as $n) {
            $s = $md->idx[$n];
            if ($s['day_high'] !== null) $levels[$n] = ['date' => $day, 'h' => $s['day_high'], 'l' => $s['day_low']];
        }
        atomicWrite($levelsFile, json_encode($levels, JSON_THROW_ON_ERROR));
        $recorder->gzipDay();
        if ($sawFresh && !$recordedCandles && !$stop && $ts >= strtotime("$day $until")) {
            $execLog->alert('PAPER received fresh quotes but recorded no completed candle during this phase.');
            $exitCode = 1;
        }
        $heartbeat($exitCode ? 'failed; review logs' : 'stopped', checkpointReady: true);
        $opportunities = $execLog->opportunitySummary();
        $ledger = $pnl->readLedger();
        $performance = 'PAPER trading performance' . "\n" . PnLCalculator::strategySummary($ledger)
            . "\n" . PnLCalculator::portfolioSummary($ledger, $cfg['total_capital']);
        $operational = 'PAPER operations | ' . ($exitCode ? 'phase failed' : 'phase finished')
            . ' | first evaluation ' . ($firstEvaluation !== null ? date('H:i:s', $firstEvaluation) . ' IST' : 'none')
            . "\n" . $execLog->phaseStatistics() . ($opportunities !== '' ? "\n" . $opportunities : '');
        $execLog->info($operational);
        $execLog->info($performance);
        if (!isset($opt['no-summary']) && !$stop && $until === '15:30:00' && $ts >= strtotime("$day $until")) {
            if (getenv('KOTAK_RESEARCH_EOD') === '1') {
                try {
                    $research = ResearchReplay::dailyReport($cfg, $day);
                    atomicWrite($cfg['log_folder'] . "/research_$day.json", json_encode($research, JSON_THROW_ON_ERROR));
                    $performance .= "\n\n" . ResearchReplay::summary($research);
                } catch (Throwable $e) {
                    $performance .= "\n\nExperimental simulation report unavailable.";
                }
            }
            $execLog->notify(Telegram::esc($operational . "\n\n" . $performance));
        } elseif ($stop || $exitCode) {
            $execLog->notify(Telegram::esc($operational));
        }
    }
    return $exitCode;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        $opt = getopt('', ['check', 'stop', 'until:', 'no-summary', 'cloud'], $argsEnd);
        if ($argsEnd !== $_SERVER['argc']) throw new RuntimeException('Usage: start_all_bots.bat [--check | --stop | --until=HH:MM:SS] [--no-summary]');
        exit(runPaperSystem($opt, loadConfig(false)));
    } catch (Throwable $e) {
        fwrite(STDERR, 'PAPER stopped: ' . ($e instanceof RuntimeException ? $e->getMessage() : 'unexpected application error') . "\n");
        exit(1);
    }
}
