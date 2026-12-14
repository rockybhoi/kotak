<?php
class ResearchReplay
{
    public static function dailyReport(array $cfg, string $day): array
    {
        $path = $cfg['data_folder'] . "/snapshots/$day.jsonl";
        if (!is_file($path)) $path .= '.gz';
        $baseline = BacktestingEngine::loadDay($path);
        if (!$baseline) throw new RuntimeException('No market snapshots for the research report.');
        $stream = $cfg['data_folder'] . "/research_$day.jsonl";
        if (!is_file($stream)) $stream .= '.gz';
        $report = null;
        $status = 'no stream messages';
        if (is_file($stream) && filesize($stream) > 0) {
            try {
                $report = self::runDay($cfg, self::withPriorWarmup(self::stream($stream), $baseline));
                if ($report['coverage']['stream_rows'] > 0) $status = 'messages recorded';
            } catch (Throwable $e) {
                $status = 'stream capture unreadable';
            }
        }
        if ($status !== 'messages recorded') $report = self::runDay($cfg, $baseline);
        $report['coverage']['websocket'] = $status;
        $captureStatus = $cfg['data_folder'] . "/research-capture-$day.json";
        if (is_file($captureStatus)) {
            $report['coverage']['stream_archive'] = json_decode((string)file_get_contents($captureStatus), true);
        }
        $forwardFile = $cfg['data_folder'] . "/research-forward-$day.json.final";
        $forward = is_file($forwardFile) ? json_decode((string)file_get_contents($forwardFile), true) : null;
        $report['coverage']['forward_rows'] = (int)($forward['coverage']['stream_rows'] ?? 0);
        $report['forward_unified'] = $forward['profiles']['combined_new'] ?? null;
        $scans = BacktestingEngine::withRecordedScans($baseline, $cfg['log_folder'] . "/decisions_$day.jsonl", $day);
        foreach (['affordable', 'price', 'oi', 'premium', 'combined', 'allocation'] as $profile) {
            $result = BacktestingEngine::runDay(self::comparisonConfig($cfg, $profile), $scans);
            $report['existing_replay'][$profile] = ['metrics' => BacktestingEngine::metrics($result['trades']),
                'unresolved' => $result['unresolved'], 'missing_execution_observations' => $result['missing_quotes'],
                'rejections' => array_slice($result['skips'], 0, 5, true)];
        }
        return $report;
    }

    public static function comparisonConfig(array $cfg, string $profile): array
    {
        $cfg['replay_strategy'] = $profile;
        if ($profile === 'allocation') {
            $cfg['eng_max_trades_session'] = null;
            $cfg['eng_premium_budget'] = min($cfg['total_capital'] * $cfg['eng_max_exposure_pct'],
                $cfg['eng_premium_budget'] + $cfg['eng_risk_per_trade']);
        }
        return $cfg;
    }

    public static function summary(array $report): string
    {
        $coverage = $report['coverage'];
        $lines = ['EXPERIMENTAL SIMULATION | ' . $coverage['chain_rows'] . ' chain rows, ' . $coverage['stream_rows'] . ' stream rows'
            . (isset($coverage['websocket']) ? ' | ' . $coverage['websocket'] . ' | forward ' . $coverage['forward_rows'] : '')];
        if (isset($coverage['stream_futures_by_index'])) {
            $counts = $coverage['stream_futures_by_index'];
            $lines[] = 'Fresh WebSocket futures observations: ' . implode(', ', array_map(
                fn($index) => $index . ' ' . $counts[$index], array_keys($counts)));
        }
        if (!empty($coverage['stream_capture_incomplete'])) $lines[] = 'WebSocket archive incomplete | further experimental entries blocked';
        if (isset($coverage['stream_archive'])) {
            $archive = $coverage['stream_archive'];
            $phases = $archive['phases'] ?? [];
            $gap = count($phases) === 2 ? max(0, $phases[1]['start'] - ($phases[0]['end'] ?? $phases[0]['cutoff'])) : null;
            $incomplete = empty($archive['sealed']) || count($phases) !== 2 ||
                array_filter($phases, fn($phase) => !empty($phase['incomplete']));
            $lines[] = sprintf('WebSocket archive %s | %d bytes | handover gap %s',
                $incomplete ? 'incomplete' : 'both phases sealed', $archive['bytes'] ?? 0,
                $gap === null ? 'unverified' : $gap . 's between recorder processes');
        }
        if (array_key_exists('forward_unified', $report)) {
            $forward = $report['forward_unified'];
            if ($forward === null) {
                $lines[] = 'Unified forward paper report unavailable';
            } else {
                $m = $forward['metrics'];
                $attribution = array_count_values(array_column($forward['trades'], 'profile'));
                $lines[] = sprintf('Unified forward paper | net %.2f | return %.2f%% | DD %.2f | peak committed %.2f / %.2f | n %d | duplicates %d',
                    $m['total_net'] ?? 0, ($m['total_net'] ?? 0) * 100 / $forward['capital'], $m['max_drawdown'] ?? 0,
                    $forward['peak_committed'], $forward['capital'], $m['n'],
                    $forward['rejections']['duplicate same-contract signal'] ?? 0);
                $lines[] = isset($forward['brokerage'])
                    ? sprintf('Modeled brokerage %.2f | taxes and other fees %.2f', $forward['brokerage'], $forward['other_charges'])
                    : sprintf('Modeled charges %.2f', $m['charges'] ?? 0);
                $pins = array_count_values(array_column($coverage['stream_pending_quotes'] ?? [], 'stage'));
                $lines[] = sprintf('Unified pending watch | requested %d | already subscribed %d | sent %d | fresh %d | expired %d',
                    $pins['watch_seen'] ?? 0, $pins['already_subscribed'] ?? 0, $pins['subscription_sent'] ?? 0,
                    $pins['fresh_quote'] ?? 0, count($forward['expired_entries'] ?? []));
                if ($attribution) $lines[] = 'Forward fills by strategy ' . implode(', ', array_map(
                    fn($name) => $name . ' ' . $attribution[$name], array_keys($attribution)));
                if (isset($forward['remaining_daily_risk'])) {
                    $lines[] = sprintf('Unified INR | configured %.2f | available %.2f | pending %.2f | open premium %.2f | daily risk left %.2f',
                        $forward['capital'], $forward['available_capital'], $forward['pending_reservation'],
                        $forward['open_exposure'], $forward['remaining_daily_risk']);
                }
                if ($trade = end($forward['trades'])) {
                    $lines[] = sprintf('Last unified paper exit | %s %s %s x%d | %.2f to %.2f | SL %.2f | target %.2f | gross %.2f | fees %.2f | net %.2f',
                        $trade['profile'], $trade['index'], $trade['symbol'], $trade['qty'], $trade['entry'], $trade['exit'],
                        $trade['sl0'], $trade['target'], $trade['gross'], $trade['charges'], $trade['net']);
                }
                if ($reason = array_key_first($forward['rejections'])) {
                    $lines[] = "Unified top rejection: $reason ({$forward['rejections'][$reason]})";
                }
            }
            $lines[] = 'Archive replays use separate virtual ledgers';
        }
        foreach (($report['profiles'] + ($report['existing_replay'] ?? [])) as $name => $profile) {
            $m = $profile['metrics'];
            $top = array_key_first($profile['rejections']);
            $lines[] = sprintf('%s | net %.2f | fees %.2f | DD %.2f | n %d | unresolved %d | missing %d%s%s',
                $name === 'combined_new' ? 'Unified archive replay' : $name,
                $m['total_net'] ?? 0, $m['charges'] ?? 0, $m['max_drawdown'] ?? 0, $m['n'],
                $profile['unresolved'] ? 1 : 0, $profile['missing_execution_observations'],
                isset($profile['signals']) ? ' | offers ' . $profile['signals'] : '',
                $top === null ? '' : " | $top (" . $profile['rejections'][$top] . ')');
        }
        return implode("\n", $lines);
    }

    public static function writeInstrumentPlan(InstrumentMasterService $master, string $path, string $day, float $premiumBudget = 8500): void
    {
        $indices = [];
        foreach ($master->indices() as $name) {
            $indices[$name] = ['segment' => $master->segmentOf($name), 'future' => $master->nearestFuture($name)['token'],
                'options' => array_map(fn($option) => [
                    'tk' => $option['token'], 's' => $option['symbol'], 'k' => $option['strike'], 't' => $option['type'],
                    'l' => $option['lot'], 'e' => $option['expiry'], 'tick' => $option['tick'],
                ], $master->options($name))];
        }
        atomicWrite($path, json_encode(['day' => $day, 'indices' => $indices, 'premium_budget' => $premiumBudget], JSON_THROW_ON_ERROR));
    }

    public static function stream(string $path): Generator
    {
        $gzip = str_ends_with($path, '.gz');
        $source = $gzip ? gzopen($path, 'rb') : fopen($path, 'rb');
        if ($source === false) throw new RuntimeException('Research recording is unreadable.');
        try {
            while (($line = $gzip ? gzgets($source) : fgets($source)) !== false) {
                $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_int($row['ts'] ?? null) || !is_array($row['idx'] ?? null)) {
                    throw new RuntimeException('Invalid research recording row.');
                }
                yield $row;
            }
        } finally {
            if ($gzip) gzclose($source);
            else fclose($source);
        }
    }

    public static function withPriorWarmup(iterable $stream, array $snapshots): Generator
    {
        $warmups = array_values(array_filter($snapshots, fn($row) => !empty($row['warmup']['prior_session'])));
        $next = 0;
        foreach ($stream as $row) {
            while (isset($warmups[$next]) && $warmups[$next]['ts'] <= $row['ts']) yield $warmups[$next++];
            yield $row;
        }
    }

    public static function priorWarmups(string $path): array
    {
        $file = is_file($path) ? fopen($path, 'rb') : false;
        if ($file === false) return [];
        $warmups = [];
        try {
            while (($line = fgets($file)) !== false) {
                if (!str_contains($line, '"prior_session":true')) continue;
                $row = json_decode($line, true);
                if (is_int($row['ts'] ?? null) && !empty($row['warmup']['prior_session'])) $warmups[] = $row;
            }
        } finally {
            fclose($file);
        }
        return $warmups;
    }

    public static function runDay(array $cfg, iterable $lines, ?callable $progress = null): array
    {
        $cfg['research_quote_age_sec'] ??= min(15, $cfg['quote_max_age_sec']);
        $cfg['research_pair_skew_sec'] ??= 2;
        $cfg['research_stream_gap_sec'] ??= 15;
        $portfolios = [];
        $policies = [];
        foreach (ResearchSignals::PROFILES as $profile) {
            $policies[$profile] = ResearchSignals::policy($cfg, $profile);
            $portfolios[$profile] = new ResearchPortfolio($policies[$profile]);
        }
        $combined = array_replace($cfg, ['eng_entry_start' => ResearchSignals::OPEN, 'eng_entry_end' => ResearchSignals::HERO_EXIT,
            'eng_max_trades_session' => null]);
        $portfolios['combined_new'] = new ResearchPortfolio($combined);
        $pnl = new PnLCalculator($cfg, false);
        $indices = array_unique([...$cfg['eng_indices'], ...$cfg['research_additional_indices']]);
        $legacyMd = new MarketDataService($cfg);
        foreach ($indices as $index) $legacyMd->register($index, $cfg['eng_index_segment'][$index] ?? 'nse_fo');
        $legacyAccess = new ReplayMarketAccess($cfg['eng_index_segment'], $cfg['research_quote_age_sec']);
        $legacy = [];
        foreach (['baseline', 'affordable', 'allocation', 'premium'] as $name) {
            $policy = self::comparisonConfig($cfg, $name);
            $policy['eng_premium_budget'] = $cfg['eng_premium_budget'];
            $policy['eng_require_book_fill'] = true;
            $logger = new TradingLogger($policy, 'unified-research', true);
            $risk = new RiskManagementEngine($policy, $pnl);
            $legacy[$name] = [$policy, new TradingEngine($policy, $legacyMd, $legacyAccess,
                new OrderExecutionService($policy, null, $logger), $risk, $pnl, $logger, $indices)];
        }
        $bars = $premiums = $underlying = $chains = $books = $lastScan = $lastStream = $dense = $previousClose = [];
        $indexOi = $contractOi = $prior = [];
        $streamFutures = array_fill_keys([...$cfg['eng_indices'], ...$cfg['research_additional_indices']], 0);
        $streamDiagnostics = [];
        $pinDiagnostics = [];
        $rows = $streamRows = $chainRows = $duplicates = $lastTs = 0;
        $dates = [];
        $paused = false;
        $captureIncomplete = false;
        $nextProgress = 0;
        $lastWatch = [[], null];
        $publishProgress = static function (int $ts, int $rows, bool $marketRow) use (
            $progress, $portfolios, &$lastWatch, &$nextProgress
        ): void {
            if ($progress === null) return;
            $watch = array_map(fn(ResearchPortfolio $portfolio) => $portfolio->watchKey(), $portfolios);
            $watch = array_values(array_unique(array_filter($watch)));
            $state = [$watch, $portfolios['combined_new']->pendingWatch()];
            if ($state !== $lastWatch || ($marketRow && $ts >= $nextProgress)) {
                $lastWatch = $state;
                $nextProgress = $ts + 5;
                $progress($ts, $rows, $portfolios);
            }
        };
        foreach ($lines as $row) {
            $ts = $row['ts'];
            if ($ts < $lastTs) throw new InvalidArgumentException('Research recordings must be in receipt order.');
            $lastTs = $ts;
            $rows++;
            $dates[date('Y-m-d', $ts)] = true;
            if (count($dates) > 1) throw new InvalidArgumentException('Research runDay requires one trading date.');
            if (!empty($row['warmup']['prior_session'])) {
                $warmup = $row['warmup'];
                $prior[$warmup['index']] = MarketDataService::priorSessionTail($cfg, $warmup['candles'] ?? [], $ts);
                if ($legacyMd->has($warmup['index'])) $legacyMd->idx[$warmup['index']]['prior_candles'] = $prior[$warmup['index']];
                continue;
            }
            $stream = ($row['research_stream'] ?? null) === 'kotak-sfeed';
            if ($stream && $row['idx']) $streamRows++;
            if ($stream && is_array($row['research_future_diagnostics'] ?? null)) {
                $streamDiagnostics[] = ['ts' => $ts, 'indices' => $row['research_future_diagnostics']];
            }
            if ($stream && is_array($row['research_pending_quote'] ?? null)) {
                $pinDiagnostics[] = $row['research_pending_quote'];
            }
            if ($stream && !empty($row['research_capture_incomplete'])) {
                $captureIncomplete = true;
                foreach ($portfolios as $portfolio) $portfolio->feedReset();
                $publishProgress($ts, $streamRows, false);
                continue;
            }
            if ($stream && array_key_exists('research_paused', $row)) {
                $paused = $row['research_paused'] === true;
                if ($paused) {
                    foreach ($portfolios as $portfolio) {
                        $portfolio->feedReset();
                        if (!empty($row['research_kill'])) $portfolio->emergencyExit();
                    }
                }
                $publishProgress($ts, $streamRows, false);
                continue;
            }
            if ($stream && !empty($row['research_reset'])) {
                $premiums = $underlying = $chains = $books = $lastScan = $lastStream = $dense = [];
                $indexOi = $contractOi = [];
                foreach ($portfolios as $portfolio) $portfolio->feedReset();
                $publishProgress($ts, $streamRows, false);
                continue;
            }
            $changed = [];
            $closed = false;
            $open = strtotime(date('Y-m-d', $ts) . ' ' . ResearchSignals::OPEN);
            foreach ($row['idx'] as $index => $market) {
                if (!in_array($index, [...$cfg['eng_indices'], ...$cfg['research_additional_indices']], true)) continue;
                if (isset($market['pc'])) $previousClose[$index] = $market['pc'];
                $bar = $market['c'] ?? null;
                if ($bar !== null && $bar['t'] >= $open && $bar['t'] + 60 <= $ts &&
                    (!isset($bars[$index]) || $bar['t'] > array_key_last($bars[$index]))) {
                    $bars[$index][$bar['t']] = $bar + ['v' => null];
                    $changed[$index] = true;
                    $closed = true;
                    $legacyMd->ingestCandle($index, $bars[$index][$bar['t']], $previousClose[$index] ?? null);
                    $legacyMd->setPrevDayLevels($index, $market['pdh'] ?? null, $market['pdl'] ?? null);
                }
                $future = $market['fq'] ?? [];
                if (QuoteParser::fresh($future, $ts, $cfg['research_quote_age_sec']) &&
                    $future['quote_ts'] > ($underlying[$index]['quote_ts'] ?? 0)) {
                    $underlying[$index] = $future;
                    $indexOi[$index] = OpenInterest::observe($indexOi[$index] ?? [], $future);
                    if ($stream && $future['quote_ts'] >= $open) $streamFutures[$index]++;
                }
                if (isset($market['ch'])) $chainRows++;
                if (!$stream && isset($market['ch'])) $chains[$index] = [];
                foreach ($market['ch'] ?? [] as $contract) {
                    $q = $contract['q'];
                    if (!QuoteParser::fresh($q, $ts, $cfg['research_quote_age_sec'])) continue;
                    $key = $index . '|' . $contract['tk'];
                    if ($q['quote_ts'] < ($books[$key]['quote_ts'] ?? 0)) continue;
                    $chains[$index][$key] = $contract;
                    if ($q === ($books[$key] ?? null)) { $duplicates++; continue; }
                    $books[$key] = $q;
                    $contractOi[$key] = OpenInterest::observe($contractOi[$key] ?? [], $q);
                    if (!ResearchPricing::book($q)) continue;
                    if ($stream && $q['quote_ts'] > ($lastStream[$key] ?? 0)) {
                        $gap = $q['quote_ts'] - ($lastStream[$key] ?? 0);
                        $dense[$key] = $gap <= $cfg['research_stream_gap_sec'] ? ($dense[$key] ?? 0) + 1 : 1;
                        $lastStream[$key] = $q['quote_ts'];
                    }
                    $series = $premiums[$key] ?? [];
                    $series[$q['quote_ts']] = ['ts' => $q['quote_ts'], 'mid' => ($q['ask'] + $q['bid']) / 2];
                    $premiums[$key] = array_slice($series, -4, null, true);
                    if ($stream) $changed[$index] = true;
                }
            }
            if (isset($row['position_quote'])) {
                $sample = $row['position_quote'];
                $key = $sample['index'] . '|' . $sample['token'];
                $q = $sample['q'];
                if (QuoteParser::fresh($q, $ts, $cfg['research_quote_age_sec']) &&
                    $q['quote_ts'] >= ($books[$key]['quote_ts'] ?? 0)) $books[$key] = $q;
            }
            foreach ($portfolios as $portfolio) $portfolio->observe($books, $underlying, $ts);
            if ($paused || $captureIncomplete) {
                if ($stream) $publishProgress($ts, $streamRows, (bool)$row['idx']);
                continue;
            }
            $best = $candidates = [];
            if ($closed) {
                $markets = [];
                $legacyReferences = [];
                foreach ($indices as $index) {
                    $legacyMd->idx[$index]['quote_ts'] = $underlying[$index]['quote_ts'] ?? null;
                    $legacyMd->idx[$index]['ltp'] = $underlying[$index]['ltp'] ?? null;
                    $legacyMd->idx[$index]['future_samples'] = $indexOi[$index] ?? [];
                    $markets[$index] = ['ch' => array_values($chains[$index] ?? [])];
                }
                $legacyAccess->setSnapshot(['idx' => $markets]);
                foreach ($legacy as $profile => [$policy, $engine]) {
                    $engine->onCandleClose($ts, researchSignal: function (array $winner) use (
                        &$candidates, &$legacyReferences, $profile, $policy, $ts, $legacyAccess, $chains, $cfg, $portfolios
                    ): void {
                        $c = $winner['candidate'];
                        $row = $winner['row'];
                        if (!$c['spread_known'] || !$c['tick'] || $c['lot'] <= 0 ||
                            min($c['bid_qty'], $c['ask_qty']) < $c['lot'] || $c['quote_ts'] === null || $c['quote_ts'] > $ts) return;
                        $index = $row['index'];
                        $key = $index . '|' . $c['token'];
                        $contract = $chains[$index][$key];
                        $reference = $legacyReferences[$key] ??= ResearchPricing::reference($chains[$index], $contract, $ts,
                            $cfg['eng_risk_free_rate'], $cfg['research_quote_age_sec'], $cfg['research_pair_skew_sec']) ?: false;
                        if ($reference === false) {
                            $portfolios['combined_new']->reject('no valid synchronized expiry-specific pricing reference');
                            return;
                        }
                        $g = $reference['greeks'];
                        $exp = $c['exp'];
                        $move = $exp['move'];
                        $gain = min($exp['gain'] - $exp['decay'], abs($g['delta']) * $move
                            + 0.5 * $g['gamma'] * $move ** 2 - max(0, $g['theta_min']) * $exp['hold_min']);
                        if ($gain < $policy['eng_min_edge_multiple'] * $exp['friction'] ||
                            $gain - $exp['friction'] < $policy['eng_min_rr'] * $winner['review']['distance']) {
                            $portfolios['combined_new']->reject('modeled edge below trading costs threshold');
                            return;
                        }
                        $candidates[] = ['key' => $key, 'index' => $index, 'symbol' => $c['symbol'],
                            'strike' => $c['strike'], 'expiry' => $c['expiry'], 'lot' => $c['lot'], 'tick' => $c['tick'],
                            'dir' => $row['regime']['direction'], 'profile' => $profile, 'exchange' => $legacyAccess->exchange($index),
                            'policy' => $policy, 'quote_ts' => $c['quote_ts'], 'limit' => $c['ask'] * (1 + $policy['eng_entry_limit_buffer']),
                            'gain' => $gain, 'invalidation' => $winner['invalidation'],
                            'delta' => $c['greeks']['delta'], 'atr_u' => $row['m']['atr'],
                            'score' => $winner['review']['ev']['confidence'] * ($gain - $exp['friction']) / $winner['review']['distance']];
                    });
                }
            }
            foreach ($changed as $index => $_) {
                $scanInterval = $stream ? 5 : 60;
                if ($ts - ($lastScan[$index] ?? 0) < $scanInterval) continue;
                $lastScan[$index] = $ts;
                if (!QuoteParser::fresh($underlying[$index] ?? [], $ts, $cfg['research_quote_age_sec'])) continue;
                $chain = array_filter($chains[$index] ?? [],
                    fn($contract) => QuoteParser::fresh($contract['q'], $ts, $cfg['research_quote_age_sec']));
                foreach ($chain as $key => $contract) {
                    $series = array_filter($premiums[$key] ?? [], fn($sample) => $sample['ts'] >= $open && $ts - $sample['ts'] <= 240);
                    $price = null;
                    foreach ($policies as $profile => $policy) {
                        $clock = date('H:i:s', $ts);
                        if ($clock < $policy['eng_entry_start'] || $clock > $policy['eng_entry_end']) continue;
                        $expiryDay = date('Y-m-d', $contract['e']) === date('Y-m-d', $ts);
                        if (($profile === 'hero_zero' && (!$expiryDay || $index !== 'SENSEX')) ||
                            ($profile !== 'hero_zero' && $expiryDay &&
                             OptionGreeksEngine::yearsToExpiry($contract['e'], $ts) * 8760 < $cfg['eng_min_expiry_hours'])) continue;
                        if (in_array($profile, ['scalping', 'hero_zero'], true) &&
                            (!$stream || ($dense[$key] ?? 0) < 4 || $lastStream[$key] !== $contract['q']['quote_ts'])) {
                            $portfolios[$profile]->reject('insufficient continuous stream coverage');
                            continue;
                        }
                        $dir = $contract['t'] === 'CE' ? 1 : -1;
                        $setup = ResearchSignals::setup($profile, array_values($bars[$index] ?? []),
                            array_values($series), $dir, $ts, $previousClose[$index] ?? null,
                            $ts < $open + 900 ? ($prior[$index] ?? []) : []);
                        if ($setup === null) continue;
                        if ($profile === 'oi_momentum') {
                            $flow = OpenInterest::trend($indexOi[$index] ?? [], $ts, $cfg['research_quote_age_sec']);
                            $optionFlow = OpenInterest::trend($contractOi[$key] ?? [], $ts, $cfg['research_quote_age_sec']);
                            if ($flow['status'] !== 'changed' || $flow['price_change'] * $dir <= 0 ||
                                $optionFlow['status'] !== 'changed' || $optionFlow['price_change'] <= 0) {
                                $portfolios[$profile]->reject('fresh futures and option OI not aligned');
                                continue;
                            }
                        }
                        $future = $underlying[$index]['ltp'];
                        if (($future - $setup['invalidation']) * $dir <= 0) continue;
                        $q = $contract['q'];
                        if (!ResearchPricing::book($q) || QuoteParser::spreadPct($q) > $cfg['eng_max_spread_pct'] ||
                            min($q['ask_qty'], $q['bid_qty']) < $contract['l'] || $contract['l'] <= 0 || empty($contract['tick'])) {
                            $portfolios[$profile]->reject('missing or unaffordable executable book');
                            continue;
                        }
                        $price ??= ResearchPricing::reference($chain, $contract, $ts, $cfg['eng_risk_free_rate'],
                            $cfg['research_quote_age_sec'], $cfg['research_pair_skew_sec']) ?: false;
                        if ($price === false) {
                            $portfolios[$profile]->reject('no valid synchronized expiry-specific pricing reference');
                            continue;
                        }
                        $g = $price['greeks'];
                        $move = $setup['atr'] * sqrt($policy['eng_expected_hold_min']) * $policy['eng_move_mult'];
                        $gain = abs($g['delta']) * $move + 0.5 * $g['gamma'] * $move ** 2 -
                            max(0, $g['theta_min']) * $policy['eng_expected_hold_min'];
                        $exchange = ($cfg['eng_index_segment'][$index] ?? 'nse_fo') === 'bse_fo' ? 'BSE' : 'NSE';
                        $friction = $q['ask'] - $q['bid'] +
                            $pnl->costPerUnit($q['ask'], $contract['l'], $exchange, $ts) +
                            ($q['ask'] + $q['bid'] + max(0, $gain)) * $cfg['eng_paper_slippage_pct'] / 100;
                        if ($gain < $cfg['eng_min_edge_multiple'] * $friction) {
                            $portfolios[$profile]->reject('modeled edge below trading costs threshold');
                            continue;
                        }
                        $riskUnit = $profile === 'hero_zero' ? $q['ask'] :
                            PositionSizingEngine::stopDistance($policy, $q['ask'], $g['delta'], $setup['atr']);
                        $score = $setup['score'] * ($gain - $friction) / $riskUnit;
                        $candidate = ['key' => $key, 'index' => $index, 'symbol' => $contract['s'], 'expiry' => $contract['e'],
                            'strike' => $contract['k'], 'lot' => $contract['l'], 'tick' => $contract['tick'], 'dir' => $dir, 'profile' => $profile,
                            'exchange' => $exchange, 'policy' => $policy, 'quote_ts' => $q['quote_ts'],
                            'limit' => $q['ask'] * (1 + $cfg['eng_entry_limit_buffer']), 'gain' => $gain,
                            'invalidation' => $setup['invalidation'], 'delta' => $g['delta'], 'atr_u' => $setup['atr'], 'score' => $score];
                        if ($score > ($best[$profile]['score'] ?? 0)) $best[$profile] = $candidate;
                        $candidates[] = $candidate;
                    }
                }
            }
            foreach ($best as $profile => $candidate) $portfolios[$profile]->offer($candidate, $ts);
            $portfolios['combined_new']->offerRanked($candidates, $ts);
            if ($stream) $publishProgress($ts, $streamRows, (bool)$row['idx']);
        }
        return ['coverage' => ['rows' => $rows, 'chain_rows' => $chainRows,
            'stream_rows' => $streamRows, 'stream_futures_by_index' => $streamFutures, 'repeated_quotes' => $duplicates,
            'stream_capture_incomplete' => $captureIncomplete, 'stream_future_diagnostics' => $streamDiagnostics,
            'stream_pending_quotes' => $pinDiagnostics],
            'profiles' => array_map(fn($portfolio) => $portfolio->report(), $portfolios)];
    }
}
