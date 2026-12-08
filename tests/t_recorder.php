<?php
require __DIR__ . '/test_config.php';

$cfg = testConfig();
$open = strtotime('2026-12-04 09:15:00');
$recorder = new DataRecorder($cfg, $open);
$candle = ['t' => $open, 'o' => 100, 'h' => 103, 'l' => 98, 'c' => 102, 'v' => 150];
$recorder->record($open + 60, ['SENSEX' => $candle], ['SENSEX' => 98], [], ['SENSEX' => ['future_token' => '400']]);
$recorder->record($open + 65, ['SENSEX' => $candle], [], [], ['SENSEX' => ['future_token' => '400']]);
$recorder->record($open + 75, ['SENSEX' => array_replace($candle, ['t' => $open + 60])], [], [],
    ['SENSEX' => ['future_token' => '400']]);
$quote = ['index' => 'SENSEX', 'token' => '521', 'q' => ['quote_ts' => $open + 80, 'ltp' => 20, 'bid' => 19, 'ask' => 21, 'bid_qty' => 20]];
$recorder->recordPositionQuote($open + 80, $quote);
$recorder->recordPositionQuote($open + 81, $quote);

$md = new MarketDataService($cfg);
$md->register('SENSEX', 'bse_fo', ['future_token' => '401']);
if ($recorder->restoreCandles($md, $open + 90) !== 0) throw new RuntimeException('Incorrect futures contract seeded candles.');
$md->register('SENSEX', 'bse_fo', ['future_token' => '400']);
if ($recorder->restoreCandles($md, $open + 90) !== 1 || $md->candles('SENSEX')[0]['v'] !== null ||
    $md->idx['SENSEX']['quote_ts'] !== null || $md->popClosed('SENSEX')) {
    throw new RuntimeException('Warm-up used a duplicate or premature candle, reconstructed volume, or marked the quote fresh.');
}
echo "PASS warm-up recovers only completed, matching futures candles without creating a fresh quote\n";

$path = $cfg['data_folder'] . '/snapshots/2026-12-04.jsonl';
$lines = BacktestingEngine::loadDay($path);
if (count($lines) !== 4) throw new RuntimeException('An identical position quote was recorded more than once.');
$access = new ReplayMarketAccess(['SENSEX' => 'bse_fo'], 30);
$access->setSnapshot($lines[3]);
$access->setSnapshot(['ts' => $open + 85, 'idx' => ['NIFTY' => ['ch' => []]]]);
if ($access->chain('SENSEX', $open + 80, 100) !== [] ||
    $access->optionQuote('SENSEX', ['token' => '521'], $open + 85)['bid'] !== 19 ||
    $access->optionQuote('SENSEX', ['token' => '521'], $open + 79) !== null ||
    $access->optionQuote('SENSEX', ['token' => '521'], $open + 111) !== null) {
    throw new RuntimeException('Replay failed to keep position quotes fresh and separate from candidate quotes.');
}
echo "PASS position quotes remain available outside the strike scan and expire normally\n";

$scans = $cfg['log_folder'] . '/scans.jsonl';
file_put_contents($scans, json_encode(['type' => 'scan', 'ts' => $open + 80,
    'indices' => ['NIFTY' => ['eligible' => true]], 'selected' => 'SENSEX']) . "\n");
$anchored = BacktestingEngine::withRecordedScans($lines, $scans, '2026-12-04');
if (!isset($anchored[3]['position_quote'], $anchored[4]['recorded_scan']['indices']['NIFTY']) ||
    isset($anchored[4]['recorded_scan']['selected'])) throw new RuntimeException('Replay must apply contemporaneous inputs before a scan and discard its outcome.');
echo "PASS replay anchors ordered scans without copying outcomes\n";

file_put_contents($path, '{"partial"', FILE_APPEND);
$before = file_get_contents($path);
try {
    $recorder->record($open + 180, ['SENSEX' => $candle], [], []);
    throw new LogicException('Recorder appended after a partial record.');
} catch (RuntimeException $e) {
    if (file_get_contents($path) !== $before) throw new RuntimeException('Recorder changed the damaged snapshot.');
}
echo "PASS recorder blocks append after an incomplete trailing row\n";
