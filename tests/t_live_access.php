<?php
// InstrumentMasterService + LiveMarketAccess + engine loop pieces, FakeApi (Kotak CSV + quote format) ke saath
require __DIR__ . '/test_config.php';
$cfg = testConfig();
$day = date('Y-m-d');
$expTs = strtotime("$day +2 days"); $off = 315532800; // Kotak epoch offset
$hdr = ['pSymbol', 'pTrdSymbol', 'pSymbolName', 'pInstType', 'pOptionType', 'dStrikePrice;', 'lExpiryDate', 'lLotSize'];
$rows = [$hdr];
$rows[] = ['5001', 'NIFTY26NOVFUT', 'NIFTY', 'FUTIDX', 'XX', '-1', $expTs + 20 * 86400 - $off, '65'];
$rows[] = ['5002', 'BANKNIFTY26NOVFUT', 'BANKNIFTY', 'FUTIDX', 'XX', '-1', $expTs + 20 * 86400 - $off, '30'];
$tok = 6000;
foreach (['NIFTY' => [24000, 50, 65], 'BANKNIFTY' => [52000, 100, 30]] as $n => [$atm, $step, $lot]) {
    foreach ([$expTs, $expTs + 7 * 86400] as $e) for ($k = -12; $k <= 12; $k++) foreach (['CE', 'PE'] as $t)
        $rows[] = [(string)(++$tok), "{$n}{$e}" . ($atm + $k * $step) . $t, $n, 'OPTIDX', $t, (string)(($atm + $k * $step) * 100), $e - $off, (string)$lot];
}
$rows[] = ['9999', 'RELIANCE-EQ', 'RELIANCE', 'EQ', '', '0', '0', '1']; // noise row
$fh = fopen("{$cfg['csv_folder']}/nse_fo_$day.csv", 'w'); foreach ($rows as $r) fputcsv($fh, $r); fclose($fh);
$fh = fopen("{$cfg['csv_folder']}/bse_fo_$day.csv", 'w');
fputcsv($fh, [...$hdr, 'dTickSize ']);
fputcsv($fh, ['7000', 'SENSEXFUT', 'SENSEX', 'IF', 'XX', '-1', $expTs, '20', '5']);
fputcsv($fh, ['7001', 'SENSEXCE', 'SENSEX', 'IO', 'CE', '8100000', $expTs, '20', '5']);
fclose($fh);

class FakeApi2 implements MarketDataBroker {
    public int $ts = 0; public float $F = 24000; public float $FB = 52000; public int $calls = 0; private array $cfg2;
    public function __construct($c) { $this->cfg2 = $c; }
    public function downloadMasterCsv($seg) { return $this->cfg2['csv_folder'] . "/{$seg}_" . date('Y-m-d') . '.csv'; }
    public function getQuotes($segment, array $tokens, $kind = 'ltp'): array {
        $this->calls++;
        $out = [];
        foreach ($tokens as $t) {
            if ($t == '5001') $out[$t] = ['exchange_token' => $t, 'ltp' => (string)$this->F, 'volume' => (string)($this->ts / 60 * 1000), 'ohlc' => ['open' => '23950', 'high' => '24100', 'low' => '23900', 'close' => '23980']];
            elseif ($t == '5002') $out[$t] = ['exchange_token' => $t, 'ltp' => (string)$this->FB, 'ohlc' => ['open' => '52000', 'high' => '52300', 'low' => '51900', 'close' => '52010']];
            else $out[$t] = ['exchange_token' => $t, 'ltp' => '120.50', 'depth' => ['buy' => [['price' => '120.0', 'quantity' => '65']], 'sell' => [['price' => '121.0', 'quantity' => '65']]], 'open_int' => '5000'];
        }
        foreach ($out as &$q) $q['lstup_time'] = (string)$this->ts;
        return $out;
    }
}
$ok = 0; $bad = 0; function check($n, $c) { global $ok, $bad; echo ($c ? 'PASS' : 'FAIL') . "  $n\n"; $c ? $ok++ : $bad++; }
$api = new FakeApi2($cfg);
$log = new TradingLogger($cfg, 't', true);
$master = new InstrumentMasterService($api, $cfg);
$master->load(['NIFTY', 'BANKNIFTY', 'FINNIFTY', 'SENSEX'], $log);
check('master finds NSE indices and BSE SENSEX, and ignores unsupported instruments', $master->indices() === ['NIFTY', 'BANKNIFTY', 'SENSEX']);
$sensex = $master->options('SENSEX')[0];
check('BSE IF/IO, Unix expiry and paise tick parse correctly', $sensex['expiry'] === $expTs && $sensex['lot'] === 20 && $sensex['tick'] === 0.05);
check('lot sizes from CSV (65, 30) + future token', $master->lot('NIFTY') === 65 && $master->lot('BANKNIFTY') === 30 && $master->nearestFuture('NIFTY')['token'] === '5001');
check('options parsed: strike /100, expiry epoch fix', count($master->options('NIFTY')) === 2 * 25 * 2 && $master->options('NIFTY')[0]['strike'] % 50 === 0 && $master->options('NIFTY')[0]['expiry'] === $expTs);
$master2 = new InstrumentMasterService($api, $cfg); $master2->load(['NIFTY', 'BANKNIFTY'], $log);
check('cache file reused', count($master2->options('NIFTY')) === count($master->options('NIFTY')));

$md = new MarketDataService($cfg);
foreach (['NIFTY', 'BANKNIFTY'] as $n) $md->register($n, 'nse_fo');
$access = new LiveMarketAccess($api, $cfg, $master, $md, $log, ['NIFTY', 'BANKNIFTY']);
$t0 = strtotime("$day 09:15:00");
$api->ts = $t0; $px = $access->refreshIndices($t0);
check('refreshIndices parses ltp/volume/prev_close for both', $px['NIFTY']['ltp'] == 24000 && $px['NIFTY']['volume'] == $t0 / 60 * 1000 && $px['NIFTY']['prev_close'] == 23980 && $px['BANKNIFTY']['volume'] === null);
check('field probe file written', is_file("{$cfg['data_folder']}/field_probe.json"));
$ch = $access->chain('NIFTY', $t0, 24000.0);
$exps = array_unique(array_column($ch, 'expiry'));
check('chain: 2 expiries, ATM-window strikes, quotes parsed (bid/ask/oi)', count($exps) === 2 && $ch[0]['q']['bid'] === 120.0 && $ch[0]['q']['ask'] === 121.0 && $ch[0]['q']['oi'] === 5000.0 && max(array_column($ch, 'strike')) <= 24000 + 5 * 50);
$sp = QuoteParser::spreadPct($ch[0]['q']);
check('spread pct computed (~0.83%)', abs($sp - 0.8299) < 0.01);

// candles via polling over 3 minutes
for ($i = 1; $i <= 180; $i += 3) { $api->ts = $t0 + $i; $api->F = 24000 + $i * 0.05; $access->refreshIndices($t0 + $i); }
check('1-min candles built from polls (>=2 closed)', count($md->candles('NIFTY')) >= 2 && $md->anyNewClose());
check('volume deltas => true VWAP kind', ($md->vwap('NIFTY')['kind'] ?? '') === 'vwap' && ($md->vwap('BANKNIFTY')['kind'] ?? '') === 'twap');
$md->save("{$cfg['data_folder']}/md.json"); $md2 = new MarketDataService($cfg); foreach (['NIFTY', 'BANKNIFTY'] as $n) $md2->register($n, 'nse_fo');
check('md state save/restore', $md2->restore("{$cfg['data_folder']}/md.json") && count($md2->candles('NIFTY')) === count($md->candles('NIFTY')));
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
