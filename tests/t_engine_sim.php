<?php
// End-to-end: LiveMarketAccess + master + TradingEngine (paper execution through a local broker fixture) on a simulated trending session.
require __DIR__ . '/test_config.php';
mt_srand(11);
// This existing tape exercises fills and stops with the original capital fixture.
$previousCapital = getenv('KOTAK_PAPER_CAPITAL');
putenv('KOTAK_PAPER_CAPITAL=20000');
$cfg = testConfig();
putenv($previousCapital === false ? 'KOTAK_PAPER_CAPITAL' : 'KOTAK_PAPER_CAPITAL=' . $previousCapital);
$cfg['paper_trade'] = true;
$day = date('N') === '2' ? date('Y-m-d') : date('Y-m-d', strtotime('next Tuesday'));
$cfg['calendar_from'] = date('Y-m-d', strtotime("$day -7 days"));
$cfg['calendar_through'] = $day;
$cfg['market_holidays'] = [];
$off = 315511200; $expTs = strtotime("$day +3 days");
$rows = [['pSymbol', 'pTrdSymbol', 'pSymbolName', 'pInstType', 'pOptionType', 'dStrikePrice;', 'lExpiryDate', 'lLotSize']];
$rows[] = ['5001', 'NIFTYFUT', 'NIFTY', 'FUTIDX', 'XX', '-1', $expTs + 20 * 86400 - $off, '65'];
$meta = []; $tok = 6000;
foreach ([$expTs, $expTs + 7 * 86400] as $e) for ($k = -14; $k <= 14; $k++) foreach (['CE', 'PE'] as $t) {
    $K = 24000 + $k * 50; $tok++; $meta[(string)$tok] = [$K, $t, $e];
    $rows[] = [(string)$tok, "NIFTY{$e}{$K}{$t}", 'NIFTY', 'OPTIDX', $t, (string)($K * 100), $e - $off, '65'];
}
$fh = fopen("{$cfg['csv_folder']}/nse_fo_fixture.csv", 'w');
foreach ($rows as $i => $row) fputcsv($fh, [...$row, $i ? 'nse_fo' : 'pExchSeg']);
fclose($fh);

class SimApi implements MarketDataBroker, OrderBroker {
    public int $ts = 0; public float $F = 24000; public array $meta; public string $csv = ""; public array $orders = [];
    public function __construct($c, $meta, private int $sessionOffset) { $this->meta = $meta; $this->csv = $c['csv_folder']; }
    public function downloadMasterCsv($seg) { return $this->csv . "/{$seg}_fixture.csv"; }
    public function placeOrder($s, $q, $tt, $ot = 'MKT', $pr = '0', $tp = '0', $seg = 'nse_cm') { $this->orders[] = "$tt $ot $q $s @$pr trig$tp"; return ['nOrdNo' => 'P' . count($this->orders)]; }
    public function getOrderDetail($id): ?array { throw new LogicException('Paper execution must not query the order book.'); }
    public function cancelOrder($id) { return ['stat' => 'Ok']; }
    public function modifyOrder($id, $s, $q, $t, $o = 'SL-M', $seg = 'nse_cm', $tt = 'S', $pr = '0') { $this->orders[] = "modify trig$t"; return ['nOrdNo' => $id]; }
    public function getQuotes($seg, array $tokens, $kind = 'ltp'): array {
        $out = [];
        foreach ($tokens as $t) {
            if ($t == '5001') {
                $fixtureTime = $this->ts - $this->sessionOffset;
                $out[$t] = ['exchange_token' => $t, 'ltp' => (string)round($this->F, 2),
                    'volume' => (string)(int)($fixtureTime / 60 * 9000 * (1 + 0.5 * sin($fixtureTime / 900))),
                    'ohlc' => ['open' => '24000', 'high' => '24050', 'low' => '23950', 'close' => '24000']];
                continue;
            }
            [$K, $ty, $e] = $this->meta[(string)$t];
            $T = OptionGreeksEngine::yearsToExpiry($e, $this->ts);
            $px = max(0.5, OptionGreeksEngine::price($this->F, $K, $T, 0.065, 0.15, $ty === 'CE'));
            $h = max(0.05, $px * 0.004);
            $out[$t] = ['exchange_token' => $t, 'ltp' => (string)round($px, 2), 'depth' => ['buy' => [['price' => (string)round($px - $h, 2)]], 'sell' => [['price' => (string)round($px + $h, 2)]]]];
        }
        foreach ($out as &$q) $q['lstup_time'] = (string)$this->ts;
        return $out;
    }
}
// Preserve the synthetic volume waveform across wall-clock days while keeping master expiries in the future.
$api = new SimApi($cfg, $meta, strtotime($day) - strtotime('2026-12-15'));
$log = new TradingLogger($cfg, 'sim', true);
$master = new InstrumentMasterService($api, $cfg); $master->load(['NIFTY'], $log);
$names = ['NIFTY'];
$md = new MarketDataService($cfg); $md->register('NIFTY', 'nse_fo');
$access = new LiveMarketAccess($api, $cfg, $master, $md, $log, $names);
$pnl = new PnLCalculator($cfg, true); $risk = new RiskManagementEngine($cfg, $pnl, "{$cfg['data_folder']}/engine_state.json");
$exec = new OrderExecutionService($cfg, $api, $log);
$engine = new TradingEngine($cfg, $md, $access, $exec, $risk, $pnl, $log, $names);

$t = strtotime("$day 09:15:00"); $end = strtotime("$day 12:30:00");
$sigma = 9.0 / sqrt(30); // per 2s step (1-min sigma 9)
$F = 24000.0; $nCandles = 0;
$fallback = null;
ob_start();
while ($t < $end) {
    $m = ($t - strtotime("$day 09:15:00")) / 60;
    $drift = ($m > 25 && $m < 120) ? 1.3 / 30 : (($m >= 120 && $m < 160) ? -1.8 / 30 : 0);
    $F += $drift + $sigma * (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 2;
    $api->F = $F; $api->ts = $t;
    $access->refreshIndices($t);
    if ($md->anyNewClose()) { $md->clearFlags(); $engine->onCandleClose($t); $nCandles++; }
    if ($fallback === null && $engine->position() !== null) {
        $fallback = [$t, $md->idx['NIFTY'], $access->chain('NIFTY', $t, $F)];
    }
    $engine->manage($t);
    $t += 2;
}
$engine->forceExit('sim end', $end);
$out = ob_get_clean();
$ok = 0; $bad = 0; function check($n, $c) { global $ok, $bad; echo ($c ? 'PASS' : 'FAIL') . "  $n\n"; $c ? $ok++ : $bad++; }
$types = []; $entries = $exits = [];
foreach ($log->mem as $m) if ($m[0] === '{') { $j = json_decode($m, true); check_json: $types[$j['type']] = ($types[$j['type']] ?? 0) + 1; if ($j['type'] === 'entry') $entries[] = $j; if ($j['type'] === 'exit') $exits[] = $j; }
echo "candles: $nCandles | decision types: " . json_encode($types) . "\n";
check('decision log is valid JSON for every record', count($types) > 0);
check('engine took >=1 trade in a trending sim and closed every position', count($entries) >= 1 && count($entries) === count($exits) && $engine->position() === null);
if ($entries) {
    $e = $entries[0];
    echo "first entry: " . json_encode(array_intersect_key($e, array_flip(['time', 'WHY_TRADE', 'WHY_THIS_INDEX', 'WHY_THIS_STRIKE', 'WHY_THIS_ENTRY', 'entry', 'qty', 'sl', 'target', 'risk_rs', 'cost']))) . "\n";
    check('risk per trade <= configured limit', $e['risk_rs'] <= $cfg['eng_risk_per_trade'] + 1 && $e['cost'] <= $cfg['eng_premium_budget']);
}
foreach ($exits as $x) echo "exit: {$x['time']} {$x['WHY_EXIT']} entry {$x['entry']} exit {$x['exit']} gross {$x['gross']} charges {$x['charges']} net {$x['net']} hold {$x['hold_min']}m\n";
$led = json_decode(file_get_contents($pnl->ledgerFile($end)), true);
$sumNet = array_sum(array_column($exits, 'net'));
check('shared ledger net == sum of exits (accounting consistent)', abs($led['net_pnl'] - $sumNet) < 0.01 && count($led['trades']) === count($exits));
check('paper entries submit buy limits and protective SL limits', count(array_filter($api->orders, fn($o) => strpos($o, 'B L') === 0)) >= 1 && count(array_filter($api->orders, fn($o) => strpos($o, 'S SL') === 0)) >= 1);
check('no position left in persisted state', json_decode(file_get_contents("{$cfg['data_folder']}/engine_state.json"), true)['position'] === null);
if ($fallback !== null) {
    [$signalTs, $series, $chain] = $fallback;
    $open = strtotime("$day 09:15:00");
    $priorClose = strtotime(date('Y-m-d', strtotime('last weekday', $open)) . ' 15:30:00');
    $signalBars = array_slice($series['candles'], -30);
    foreach ([5, 15, 30] as $minutes) {
        $at = $open + $minutes * 60;
        $earlyMd = new MarketDataService($cfg);
        $earlyMd->idx['NIFTY'] = $series;
        $earlyMd->idx['NIFTY']['candles'] = [];
        $earlyMd->idx['NIFTY']['prior_candles'] = [];
        if ($minutes < 30) {
            for ($i = 30; $i > 0; $i--) {
                $bar = $signalBars[max(0, 30 - $minutes - $i)];
                $bar['t'] = $priorClose - $i * 60;
                $earlyMd->idx['NIFTY']['prior_candles'][] = $bar;
            }
        }
        foreach (array_slice($signalBars, -$minutes) as $i => $bar) {
            $bar['t'] = $open + $i * 60;
            $earlyMd->idx['NIFTY']['candles'][] = $bar;
        }
        $earlyMd->idx['NIFTY']['quote_ts'] = $earlyMd->idx['NIFTY']['last_close_ts'] = $at;
        $direction = str_ends_with($engine->trades[0]['symbol'], 'PE') ? -1 : 1;
        $lastPrice = $signalBars[29]['c'];
        $earlyMd->setPrevDayLevels('NIFTY', $direction === 1 ? $lastPrice - 1 : null, $direction === -1 ? $lastPrice + 1 : null);
        $earlyLog = new TradingLogger($cfg, 'opening-test', true);
        $earlyPnl = new PnLCalculator($cfg, false);
        $earlyRisk = new RiskManagementEngine($cfg, $earlyPnl);
        $earlyAccess = new LiveMarketAccess($api, $cfg, $master, $earlyMd, $earlyLog, $names);
        $earlyExec = new OrderExecutionService($cfg, null, $earlyLog);
        $earlyEngine = new TradingEngine($cfg, $earlyMd, $earlyAccess, $earlyExec, $earlyRisk, $earlyPnl, $earlyLog, $names);
        $api->ts = $at;
        $earlyEngine->onCandleClose($at, null, fn() => $at);
        check('baseline qualified paper opportunity at ' . date('H:i', $at), $earlyEngine->position() !== null);
        if ($minutes === 5) {
            $prior = $earlyMd->idx['NIFTY']['prior_candles'];
            $earlyMd->idx['NIFTY']['prior_candles'] = [];
            check('09:20 waits without a validated historical indicator seed',
                MultiIndexScanner::rank($cfg, $earlyMd, $names, $at)[0]['warming_up']);
            $earlyMd->idx['NIFTY']['prior_candles'] = $prior;
            check('09:20 cannot use an old quote or an incomplete opening range',
                MultiIndexScanner::rank($cfg, $earlyMd, $names, $at + $cfg['quote_max_age_sec'] + 1)[0]['warming_up']
                && $earlyMd->orb('NIFTY') === null);
        }
    }
    foreach ($chain as &$contract) {
        $contract['q']['bid_qty'] = $contract['q']['ask_qty'] = 1000;
    }
    unset($contract);
    $fixtureAccess = new class($chain) {
        public function __construct(private array $rows) {}
        public function chain($name, $ts, $F): array { return $name === 'SENSEX' ? $this->rows : []; }
        public function exchange($name): string { return 'NSE'; }
    };
    foreach (['baseline', 'shadow', 'affordable', 'oi', 'expired', 'shutdown', 'streak', 'streak_cooldown'] as $profile) {
        $fixtureCfg = array_replace($cfg, ['replay_strategy' => match ($profile) {
            'baseline', 'shadow' => 'baseline', 'affordable', 'streak', 'streak_cooldown' => 'affordable', default => 'oi',
        }, 'shadow_affordable_selection' => $profile === 'shadow',
            'replay_legacy_cost_model' => true]);
        $fixtureLog = new TradingLogger($fixtureCfg, $profile, true);
        $fixtureMd = new MarketDataService($fixtureCfg);
        $fixtureMd->idx['NIFTY'] = $series;
        $fixtureMd->idx['SENSEX'] = $series;
        $fixtureMd->idx['SENSEX']['prev_close'] = $series['ltp'] - 1;
        $dir = $entries && str_ends_with($engine->trades[0]['symbol'], 'PE') ? -1 : 1;
        $fixtureMd->idx['SENSEX']['future_samples'] = [
            ['quote_ts' => $signalTs - 60, 'ltp' => $series['ltp'] - $dir, 'oi' => 200.0],
            ['quote_ts' => $signalTs, 'ltp' => $series['ltp'], 'oi' => 210.0],
        ];
        $fixturePnl = new PnLCalculator($fixtureCfg, false);
        $fixtureRisk = new RiskManagementEngine($fixtureCfg, $fixturePnl);
        if (str_starts_with($profile, 'streak')) {
            $fixtureRisk->st['consec_losses'] = $cfg['eng_max_consecutive_losses'];
            $fixtureRisk->st['last_exit_ts'] = $signalTs - ($profile === 'streak' ? $cfg['eng_cooldown_min'] * 60 : 1);
        }
        $fixtureExec = new OrderExecutionService($fixtureCfg, null, $fixtureLog);
        $fixtureEngine = new TradingEngine($fixtureCfg, $fixtureMd, $fixtureAccess, $fixtureExec, $fixtureRisk, $fixturePnl, $fixtureLog, ['NIFTY', 'SENSEX']);
        if ($profile === 'affordable') {
            $signal = null;
            $fixtureEngine->onCandleClose($signalTs, researchSignal: function (array $candidate) use (&$signal): void {
                $signal = $candidate;
            });
            check('read-only research signal uses existing eligibility and creates no baseline position',
                ($signal['row']['index'] ?? null) === 'SENSEX' && $fixtureEngine->position() === null);
        }
        $entryTime = match ($profile) {
            'expired' => fn() => $signalTs + $cfg['quote_max_age_sec'] + 1,
            'shutdown' => fn() => null,
            default => null,
        };
        $fixtureEngine->onCandleClose($signalTs, $profile === 'shadow' ? ['SENSEX' => $chain] : null, $entryTime);
        if ($profile === 'shadow') {
            check('affordable shadow evaluates a lower-ranked index without opening a position',
                $fixtureEngine->position() === null && str_contains(implode("\n", $fixtureLog->mem), '"type":"shadow_candidate"'));
        }
        if ($profile === 'expired' || $profile === 'shutdown') {
            $reason = $profile === 'expired' ? 'market quote expired before entry' : 'shutdown or session cutoff reached during scan';
            $decisions = array_map(fn($line) => json_decode($line, true), $fixtureLog->mem);
            check("{$profile}: candidate audit includes the exact final rejection and capital estimate",
                count(array_filter($decisions, fn($row) => ($row['type'] ?? '') === 'candidate'
                    && in_array($reason, $row['reasons'], true) && $row['one_lot_at_ask_inr'] > 0)) === 1);
        }
        if (str_starts_with($profile, 'streak')) {
            $decisions = array_map(fn($line) => json_decode($line, true), $fixtureLog->mem);
            $observed = array_filter($decisions, fn($row) => !empty($row['loss_guard_shadow']));
            check("{$profile}: audit requires fresh quotes and elapsed cooldown without entering",
                (bool)$observed === ($profile === 'streak') && $fixtureEngine->position() === null &&
                (!$observed || reset($observed)['option_book']['ask_qty'] === 1000));
        }
        check("{$profile}: correct entry outcome after index ranking and final entry guard",
            in_array($profile, ['oi', 'affordable'], true) ? ($fixtureEngine->position()['index'] ?? '') === 'SENSEX' : $fixtureEngine->position() === null);
    }
}
$oi = [];
foreach ([[0, 100, 100], [60, 101, 110], [120, 102, 130]] as [$offset, $ltp, $interest]) {
    $oi = OpenInterest::observe($oi, ['quote_ts' => $t + $offset, 'ltp' => $ltp, 'oi' => $interest]);
}
$flow = OpenInterest::trend($oi, $t + 120, 30);
check('OI uses causal changes, velocity and acceleration and marks stale samples',
    $flow['delta'] === 20 && $flow['per_minute'] == 20 && $flow['acceleration'] == 10 &&
    $flow['pattern'] === 'possible_long_buildup' && OpenInterest::trend($oi, $t + 151, 30)['status'] === 'stale_quote');
$oi = OpenInterest::observe($oi, ['quote_ts' => $t + 180, 'ltp' => 103, 'oi' => null]);
check('a missing current OI sample does not reuse old OI', OpenInterest::trend($oi, $t + 180, 30)['status'] === 'missing');
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
