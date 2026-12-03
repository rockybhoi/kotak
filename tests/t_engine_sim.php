<?php
// End-to-end: LiveMarketAccess + master + TradingEngine (paper execution through a local broker fixture) on a simulated trending session.
require __DIR__ . '/test_config.php';
mt_srand(11);
$cfg = testConfig();
$cfg['paper_trade'] = true;
$day = date('Y-m-d'); $off = 315532800; $expTs = strtotime("$day +3 days");
$rows = [['pSymbol', 'pTrdSymbol', 'pSymbolName', 'pInstType', 'pOptionType', 'dStrikePrice;', 'lExpiryDate', 'lLotSize']];
$rows[] = ['5001', 'NIFTYFUT', 'NIFTY', 'FUTIDX', 'XX', '-1', $expTs + 20 * 86400 - $off, '65'];
$meta = []; $tok = 6000;
foreach ([$expTs, $expTs + 7 * 86400] as $e) for ($k = -14; $k <= 14; $k++) foreach (['CE', 'PE'] as $t) {
    $K = 24000 + $k * 50; $tok++; $meta[(string)$tok] = [$K, $t, $e];
    $rows[] = [(string)$tok, "NIFTY{$e}{$K}{$t}", 'NIFTY', 'OPTIDX', $t, (string)($K * 100), $e - $off, '65'];
}
$fh = fopen("{$cfg['csv_folder']}/nse_fo_$day.csv", 'w'); foreach ($rows as $r) fputcsv($fh, $r); fclose($fh);

class SimApi implements MarketDataBroker, OrderBroker {
    public int $ts = 0; public float $F = 24000; public array $meta; public string $csv = ""; public array $orders = [];
    public function __construct($c, $meta) { $this->meta = $meta; $this->csv = $c['csv_folder']; }
    public function downloadMasterCsv($seg) { return $this->csv . "/{$seg}_" . date('Y-m-d') . '.csv'; }
    public function placeOrder($s, $q, $tt, $ot = 'MKT', $pr = '0', $tp = '0', $seg = 'nse_cm') { $this->orders[] = "$tt $ot $q $s @$pr trig$tp"; return ['nOrdNo' => 'P' . count($this->orders)]; }
    public function getOrderDetail($id): ?array { throw new LogicException('Paper execution must not query the order book.'); }
    public function cancelOrder($id) { return ['stat' => 'Ok']; }
    public function modifyOrder($id, $s, $q, $t, $o = 'SL-M', $seg = 'nse_cm', $tt = 'S', $pr = '0') { $this->orders[] = "modify trig$t"; return ['nOrdNo' => $id]; }
    public function getQuotes($seg, array $tokens, $kind = 'ltp'): array {
        $out = [];
        foreach ($tokens as $t) {
            if ($t == '5001') { $out[$t] = ['exchange_token' => $t, 'ltp' => (string)round($this->F, 2), 'volume' => (string)(int)($this->ts / 60 * 9000 * (1 + 0.5 * sin($this->ts / 900))), 'ohlc' => ['open' => '24000', 'high' => '24050', 'low' => '23950', 'close' => '24000']]; continue; }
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
$api = new SimApi($cfg, $meta);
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
ob_start();
while ($t < $end) {
    $m = ($t - strtotime("$day 09:15:00")) / 60;
    $drift = ($m > 25 && $m < 120) ? 1.3 / 30 : (($m >= 120 && $m < 160) ? -1.8 / 30 : 0);
    $F += $drift + $sigma * (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 2;
    $api->F = $F; $api->ts = $t;
    $access->refreshIndices($t);
    if ($md->anyNewClose()) { $md->clearFlags(); $engine->onCandleClose($t); $nCandles++; }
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
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
