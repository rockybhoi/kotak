<?php
// backtest.php - recorded snapshots par replay.  Usage:
//   php backtest.php [--dir=data/snapshots] [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--set=eng_min_confidence=0.75]
require __DIR__ . '/bootstrap.php';
$cfg = loadConfig(false);
$cfg['eng_require_book_fill'] = true;
$opt = getopt('', ['dir::', 'from::', 'to::', 'set::', 'json::']);
$dir = $opt['dir'] ?? $cfg['data_folder'] . '/snapshots';
foreach ((array)($opt['set'] ?? []) as $kv) { // config override: --set=key=value (numbers/bool auto)
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    $cfg[$k] = is_numeric($v) ? $v + 0 : ($v === 'true' ? true : ($v === 'false' ? false : $v));
}
$files = array_merge(glob("$dir/*.jsonl") ?: [], glob("$dir/*.jsonl.gz") ?: []);
$days = [];
foreach ($files as $f) {
    $d = substr(basename($f), 0, 10);
    if (isset($opt['from']) && $d < $opt['from']) continue;
    if (isset($opt['to']) && $d > $opt['to']) continue;
    if (isset($days[$d]) && str_ends_with($f, '.gz')) continue; // plain file ko prefer
    $lines = BacktestingEngine::loadDay($f);
    if ($lines) $days[$d] = $lines;
}
if (!$days) {
    echo "Insufficient data: no usable market snapshots in $dir. Start the paper system to record a session.\n";
    exit(1);
}
$rep = BacktestingEngine::run($cfg, $days);
$show = function (string $title, array $m) {
    echo str_pad($title, 22) . json_encode($m, JSON_UNESCAPED_UNICODE) . "\n";
};
echo "Unresolved positions: {$rep['unresolved']} | Missing position quotes: {$rep['missing_quotes']}\n";
echo "=== BACKTEST: {$rep['days']} din | costs + slippage included | 1-min resolution ===\n";
$show('OVERALL', $rep['overall']);
$show('IN-SAMPLE', $rep['in_sample']['m']);
$show('OUT-OF-SAMPLE', $rep['out_of_sample']['m']);
foreach ($rep['folds'] as $i => $f) $show('FOLD ' . ($i + 1) . ' (' . count($f['days']) . 'd)', $f['m']);
foreach (['by_index', 'by_regime', 'by_hour', 'by_expiry_type'] as $sec) {
    echo "\n-- $sec --\n";
    foreach ($rep[$sec] as $k => $m) $show((string)$k, $m);
}
echo "\n-- confidence calibration (score vs realized) --\n";
foreach ($rep['confidence_calibration'] as $k => $m) $show("conf >= $k", $m);
echo "\n-- top skip reasons --\n";
foreach ($rep['top_skip_reasons'] as $k => $v) echo str_pad((string)$v, 6) . " $k\n";
echo "\nVERDICT (OOS): {$rep['verdict_oos']}\n";
if (isset($opt['json'])) file_put_contents($opt['json'], json_encode($rep, JSON_PRETTY_PRINT));
