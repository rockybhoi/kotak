<?php
// BacktestingEngine.php - recorded snapshots par same TradingEngine replay + metrics + calibration + OOS/fold split.
// LIMITATION: 1-minute resolution (intrabar SL/target path nahi pata); SL fills conservative (min(sl, ltp) - slippage).
class BacktestingEngine
{
    public static function loadDay(string $file): array
    {
        $raw = str_ends_with($file, '.gz') ? gzdecode((string)file_get_contents($file)) : file_get_contents($file);
        $lines = [];
        foreach (explode("\n", (string)$raw) as $l) {
            if ($l === '') continue;
            $j = json_decode($l, true);
            if (is_array($j) && isset($j['ts'], $j['idx'])) $lines[] = $j;
        }
        usort($lines, fn($a, $b) => $a['ts'] <=> $b['ts']);
        return $lines;
    }

    public static function withRecordedScans(array $lines, string $file, string $day): array
    {
        $count = 0;
        $stream = fopen($file, 'rb');
        try {
            while (($line = fgets($stream)) !== false) {
                $scan = json_decode($line, true);
                if (($scan['type'] ?? '') !== 'scan' || !is_int($scan['ts'] ?? null) ||
                    date('Y-m-d', $scan['ts']) !== $day || empty($scan['indices'])) continue;
                $lines[] = ['ts' => $scan['ts'], 'idx' => [], 'recorded_scan' => [
                    'indices' => $scan['indices'], 'market_context' => $scan['market_context'] ?? [],
                ]];
                $count++;
            }
        } finally {
            fclose($stream);
        }
        if (!$count) throw new RuntimeException('No dated scan diagnostics found for ' . $day);
        usort($lines, fn($a, $b) => ($a['ts'] <=> $b['ts']) ?: (isset($a['recorded_scan']) <=> isset($b['recorded_scan'])));
        return $lines;
    }

    // Ek din replay. Return [trades, skips(reason=>count), candlesSeen]
    public static function runDay(array $cfg, array $lines): array
    {
        if (!$lines) return ['trades' => [], 'skips' => [], 'minutes' => 0, 'unresolved' => 0, 'missing_quotes' => 0, 'candidate_trace' => []];
        $cfg['paper_trade'] = true;
        $cfg['data_folder'] = sys_get_temp_dir() . '/bt_' . getmypid();
        $cfg['log_folder'] = $cfg['data_folder'];
        @mkdir($cfg['data_folder'], 0777, true);
        $log = new TradingLogger($cfg, 'bt', true);
        $pnl = new PnLCalculator($cfg, false);
        $risk = new RiskManagementEngine($cfg, $pnl, null);
        $exec = new OrderExecutionService($cfg, null, $log);
        $md = new MarketDataService($cfg);
        $names = array_unique(array_merge(...array_map(fn($line) => array_keys($line['idx']), $lines)));
        foreach ($names as $n) $md->register($n, $cfg['eng_index_segment'][$n] ?? 'nse_fo');
        $access = new ReplayMarketAccess($cfg['eng_index_segment'], !empty($cfg['eng_require_book_fill']) ? $cfg['quote_max_age_sec'] : null);
        $engine = new TradingEngine($cfg, $md, $access, $exec, $risk, $pnl, $log, $names);

        $lastCandle = [];
        $recordedScans = (bool)array_filter($lines, fn($line) => isset($line['recorded_scan']));
        foreach ($lines as $line) {
            $ts = (int)$line['ts'];
            if (isset($line['recorded_scan'])) {
                $engine->onCandleClose($ts, $access->chains($ts), fn() => $ts, $line['recorded_scan']);
                continue;
            }
            if (isset($line['warmup'])) {
                $name = $line['warmup']['index'] ?? '';
                if (!empty($line['warmup']['prior_session'])) {
                    if ($md->has($name) && is_array($line['warmup']['candles'] ?? null)) {
                        $md->idx[$name]['prior_candles'] = MarketDataService::priorSessionTail($cfg, $line['warmup']['candles'], $ts);
                    }
                    continue;
                }
                if ($md->has($name) && !$md->candles($name) && is_array($line['warmup']['candles'] ?? null)) {
                    $candles = array_filter($line['warmup']['candles'], fn($c) => is_int($c['t'] ?? null) && $c['t'] + 60 <= $ts);
                    $md->seedWarmup($name, $candles);
                    if ($candles) $lastCandle[$name] = end($candles)['t'];
                }
                continue;
            }
            $closed = false;
            foreach ($line['idx'] as $n => $x) {
                if (!isset($x['c']['t']) || $x['c']['t'] + 60 > $ts || $x['c']['t'] <= ($lastCandle[$n] ?? 0)) continue;
                $lastCandle[$n] = $x['c']['t'];
                $closed = true;
                if (!$md->has($n)) $md->register($n, $cfg['eng_index_segment'][$n] ?? 'nse_fo');
                $lastQuote = $md->idx[$n]['quote_ts'];
                $lastPrice = $md->idx[$n]['ltp'];
                $md->ingestCandle($n, $x['c'], $x['pc'] ?? null);
                // A completed bar is indicator evidence, never a new quote.
                $md->idx[$n]['quote_ts'] = $lastQuote;
                $md->idx[$n]['ltp'] = $lastPrice;
                $md->setPrevDayLevels($n, $x['pdh'] ?? null, $x['pdl'] ?? null);
                if (isset($x['fq']) && QuoteParser::fresh($x['fq'], $ts, $cfg['quote_max_age_sec']) &&
                    $x['fq']['quote_ts'] >= ($lastQuote ?? 0)) {
                    $md->observeFuture($n, $x['fq']);
                    $md->idx[$n]['quote_ts'] = $x['fq']['quote_ts'];
                    $md->idx[$n]['ltp'] = $x['fq']['ltp'];
                }
            }
            $md->clearFlags();
            $access->setSnapshot($line);
            $engine->manage($ts);
            if ($closed && !$recordedScans) $engine->onCandleClose($ts, isset($cfg['replay_symbol']) ? $access->chains($ts) : null);
        }
        $last = end($lines);
        // End-of-file can be caused by a recorder outage. Preserve unresolved positions in the report.
        if (date('H:i:s', (int)$last['ts']) >= $cfg['eng_squareoff_time']) {
            $engine->forceExit('end of session', (int)$last['ts']);
        }

        $skips = $trace = $rejections = [];
        $peakCommitted = 0.0;
        foreach ($log->mem as $m) {
            if ($m[0] !== '{') continue;
            $j = json_decode($m, true);
            if (($j['type'] ?? '') === 'entry') $peakCommitted = max($peakCommitted, $j['committed'] ?? 0);
            if (($j['type'] ?? '') === 'candidate' && ($j['decision'] ?? '') === 'NO TRADE') {
                foreach ($j['reasons'] ?? [] as $reason) $rejections[$reason] = ($rejections[$reason] ?? 0) + 1;
            }
            if (isset($cfg['replay_symbol']) && ($j['type'] ?? '') === 'candidate' && ($j['symbol'] ?? '') === $cfg['replay_symbol']) $trace[] = $j;
            if (($j['type'] ?? '') === 'skip') {
                $k = explode(':', (string)$j['WHY_SKIP'])[0] . (isset(explode(':', (string)$j['WHY_SKIP'])[1]) ? ':' . trim(explode(':', (string)$j['WHY_SKIP'])[1]) : '');
                $k = preg_replace('/[0-9.]+/', '#', substr($k, 0, 70));
                $skips[$k] = ($skips[$k] ?? 0) + 1;
            }
        }
        arsort($skips);
        if ($trace) $trace = self::annotateAfterSession($trace, $lines, (int)$cfg['eng_expected_hold_min'] * 60, $cfg['quote_max_age_sec']);
        $trades = $engine->trades;
        foreach ($trades as &$t) $t['date'] = date('Y-m-d', $t['entry_ts']);
        unset($t);
        return ['trades' => $trades, 'skips' => $skips, 'candidate_rejections' => $rejections,
            'peak_committed' => round($peakCommitted, 2), 'minutes' => count(array_filter($lines, fn($line) => !empty($line['idx']))),
            'unresolved' => (int)($engine->position() !== null), 'missing_quotes' => $access->missingQuotes, 'candidate_trace' => $trace];
    }

    private static function annotateAfterSession(array $trace, array $lines, int $horizon, int $maxAge): array
    {
        $symbol = $trace[0]['symbol'];
        $laterQuotes = [];
        foreach ($lines as $line) {
            foreach ($line['idx'] as $name => $index) {
                foreach ($index['ch'] ?? [] as $contract) {
                    if ($contract['s'] !== $symbol || !QuoteParser::fresh($contract['q'], $line['ts'], $maxAge)) continue;
                    $laterQuotes[$name][$contract['e']][$line['ts']] = $contract['q']['ltp'];
                }
            }
        }
        foreach ($trace as &$row) {
            $later = [];
            foreach ($laterQuotes[$row['index']] ?? [] as $expiry => $quotes) {
                if (date('Y-m-d', $expiry) !== $row['expiry']) continue;
                foreach ($quotes as $receivedAt => $price) {
                    if ($receivedAt > $row['ts'] && $receivedAt <= $row['ts'] + $horizon) $later[$receivedAt] = $price;
                }
            }
            $row['post_session_only'] = $later ? ['samples' => count($later), 'first_observed_ts' => min(array_keys($later)),
                'last_observed_ts' => max(array_keys($later)), 'min_observed_premium' => min($later),
                'max_observed_premium' => max($later)] : null;
        }
        unset($row);
        return $trace;
    }

    public static function metrics(array $trades): array
    {
        $n = count($trades);
        if ($n === 0) return ['n' => 0];
        $nets = array_column($trades, 'net');
        $wins = array_filter($nets, fn($x) => $x > 0);
        $loss = array_filter($nets, fn($x) => $x <= 0);
        $gw = array_sum($wins);
        $gl = abs(array_sum($loss));
        $cum = 0;
        $peak = 0;
        $dd = 0;
        $consec = 0;
        $maxConsec = 0;
        foreach ($nets as $x) {
            $cum += $x;
            $peak = max($peak, $cum);
            $dd = max($dd, $peak - $cum);
            $consec = $x <= 0 ? $consec + 1 : 0;
            $maxConsec = max($maxConsec, $consec);
        }
        return [
            'n' => $n, 'win_rate' => round(count($wins) / $n, 3), 'loss_rate' => round(count($loss) / $n, 3),
            'avg_win' => count($wins) ? round($gw / count($wins), 2) : 0, 'avg_loss' => count($loss) ? round(-$gl / count($loss), 2) : 0,
            'profit_factor' => $gl > 0 ? round($gw / $gl, 2) : null, 'expectancy' => round(array_sum($nets) / $n, 2),
            'total_net' => round(array_sum($nets), 2), 'gross' => round(array_sum(array_column($trades, 'gross')), 2), 'charges' => round(array_sum(array_column($trades, 'charges')), 2),
            'max_drawdown' => round($dd, 2), 'max_consec_losses' => $maxConsec,
            'avg_signal_latency_sec' => count(array_column($trades, 'signal_latency_sec'))
                ? round(array_sum(array_column($trades, 'signal_latency_sec')) / count(array_column($trades, 'signal_latency_sec')), 2) : null,
            'avg_hold_min' => round(array_sum(array_map(fn($t) => ($t['exit_ts'] - $t['entry_ts']) / 60, $trades)) / $n, 1),
        ];
    }

    public static function breakdown(array $trades, callable $keyFn): array
    {
        $g = [];
        foreach ($trades as $t) $g[$keyFn($t)][] = $t;
        ksort($g);
        return array_map(fn($x) => self::metrics($x), $g);
    }

    public static function calibration(array $trades): array
    {
        $b = [];
        foreach ($trades as $t) {
            $k = number_format(floor($t['confidence'] * 10) / 10, 1);
            $b[$k][] = $t;
        }
        ksort($b);
        return array_map(function ($x) {
            $m = self::metrics($x);
            return ['n' => $m['n'], 'win_rate' => $m['win_rate'], 'expectancy' => $m['expectancy']];
        }, $b);
    }

    public static function verdict(array $m): string
    {
        if (($m['n'] ?? 0) < 30) return 'INSUFFICIENT SAMPLE (n=' . ($m['n'] ?? 0) . ' < 30): koi conclusion nahi nikal sakte.';
        if ($m['expectancy'] <= 0) return 'NEGATIVE/ZERO expectancy after costs: live ke layak nahi.';
        if (($m['profit_factor'] ?? 0) < 1.2) return 'Expectancy positive par profit factor < 1.2: marginal, noise ho sakta he.';
        return 'Candidate: positive OOS expectancy. Phir bhi paper-forward test (4+ hafte) zaroori; live nahi.';
    }

    // Poora run: days => IS/OOS + folds. $days: date => lines
    public static function run(array $cfg, array $days): array
    {
        ksort($days);
        $dates = array_keys($days);
        $all = $trace = [];
        $skips = [];
        $unresolved = $missingQuotes = 0;
        foreach ($days as $d => $lines) {
            $r = self::runDay($cfg, $lines);
            $unresolved += $r['unresolved'];
            $missingQuotes += $r['missing_quotes'];
            $all = array_merge($all, $r['trades']);
            $trace = array_merge($trace, $r['candidate_trace']);
            foreach ($r['skips'] as $k => $v) $skips[$k] = ($skips[$k] ?? 0) + $v;
        }
        arsort($skips);
        $nd = count($dates);
        $cut = (int)floor($nd * (1 - $cfg['bt_oos_fraction']));
        $isDates = array_slice($dates, 0, max(1, $cut));
        $oosDates = array_slice($dates, max(1, $cut));
        $is = array_values(array_filter($all, fn($t) => in_array($t['date'], $isDates, true)));
        $oos = array_values(array_filter($all, fn($t) => in_array($t['date'], $oosDates, true)));
        $folds = [];
        $k = min(3, $nd);
        for ($i = 0; $i < $k; $i++) {
            $fd = array_slice($dates, (int)floor($i * $nd / $k), (int)(floor(($i + 1) * $nd / $k) - floor($i * $nd / $k)));
            $folds[] = ['days' => $fd, 'm' => self::metrics(array_values(array_filter($all, fn($t) => in_array($t['date'], $fd, true))))];
        }
        return [
            'days' => $nd, 'candidate_trace' => $trace, 'unresolved' => $unresolved, 'missing_quotes' => $missingQuotes, 'overall' => self::metrics($all), 'in_sample' => ['days' => $isDates, 'm' => self::metrics($is)], 'out_of_sample' => ['days' => $oosDates, 'm' => self::metrics($oos)],
            'folds' => $folds,
            'by_index' => self::breakdown($all, fn($t) => $t['index']), 'by_regime' => self::breakdown($all, fn($t) => $t['regime']),
            'by_hour' => self::breakdown($all, fn($t) => date('H', $t['entry_ts']) . 'h'),
            'by_expiry_type' => self::breakdown($all, fn($t) => date('Y-m-d', $t['expiry']) === date('Y-m-d', $t['entry_ts']) ? 'expiry_day' : 'normal_day'),
            'confidence_calibration' => self::calibration($all), 'top_skip_reasons' => array_slice($skips, 0, 12, true),
            'verdict_oos' => $unresolved ? 'INCOMPLETE: unresolved positions excluded from metrics.' : self::verdict(self::metrics($oos)), 'trades' => $all,
        ];
    }
}
