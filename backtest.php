<?php
// backtest.php - recorded snapshots par replay.  Usage:
//   php backtest.php [--dir=data/snapshots] [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--set=eng_min_confidence=0.75]
require __DIR__ . '/bootstrap.php';
$cfg = loadConfig(false);
$cfg['eng_require_book_fill'] = true;
$opt = getopt('', ['dir::', 'from::', 'to::', 'set::', 'json::', 'compare', 'symbol:', 'decision-dir:', 'edge-multipliers:']);
$dir = $opt['dir'] ?? $cfg['data_folder'] . '/snapshots';
foreach ((array)($opt['set'] ?? []) as $kv) { // config override: --set=key=value (numbers/bool auto)
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    $cfg[$k] = is_numeric($v) ? $v + 0 : ($v === 'true' ? true : ($v === 'false' ? false : $v));
}
if (isset($opt['symbol'])) $cfg['replay_symbol'] = (string)$opt['symbol'];
$files = array_merge(glob("$dir/*.jsonl") ?: [], glob("$dir/*.jsonl.gz") ?: []);
$days = [];
foreach ($files as $f) {
    $d = substr(basename($f), 0, 10);
    if (isset($opt['from']) && $d < $opt['from']) continue;
    if (isset($opt['to']) && $d > $opt['to']) continue;
    if (isset($days[$d]) && str_ends_with($f, '.gz')) continue; // plain file ko prefer
    $lines = BacktestingEngine::loadDay($f);
    if (!array_filter($lines, fn($line) => !empty($line['idx']))) continue;
    if (isset($opt['decision-dir'])) {
        $file = rtrim($opt['decision-dir'], '/\\') . "/decisions_{$d}.jsonl";
        if (!is_readable($file)) { fwrite(STDERR, "Missing scan diagnostics for $d.\n"); exit(1); }
        $lines = BacktestingEngine::withRecordedScans($lines, $file, $d);
    }
    $days[$d] = $lines;
}
if (!$days) {
    echo "Insufficient data: no usable market snapshots in $dir. Start the paper system to record a session.\n";
    exit(1);
}
if (isset($opt['compare'])) {
    $reports = [];
    $profiles = [];
    foreach (['baseline', 'affordable', 'price', 'oi', 'premium', 'combined', 'allocation'] as $mode) {
        $profiles[$mode] = ResearchReplay::comparisonConfig($cfg, $mode);
    }
    foreach (isset($opt['edge-multipliers']) ? explode(',', $opt['edge-multipliers']) : [] as $edge) {
        if (!is_numeric($edge) || (float)$edge < 1 || !is_finite((float)$edge)) {
            fwrite(STDERR, "Edge multipliers must be finite numbers >= 1.\n"); exit(1);
        }
        $profiles['baseline edge ' . (float)$edge] = ['replay_strategy' => 'baseline', 'eng_min_edge_multiple' => (float)$edge];
    }
    foreach ($profiles as $label => $profile) {
        $reports[$label] = BacktestingEngine::run(array_replace($cfg, $profile), $days);
        $r = $reports[$label];
        echo $label . ' ' . json_encode(['overall' => $r['overall'], 'out_of_sample' => $r['out_of_sample'],
            'unresolved' => $r['unresolved'], 'missing_quotes' => $r['missing_quotes'],
            'trades_per_day' => round($r['overall']['n'] / $r['days'], 2), 'verdict' => $r['verdict_oos']]) . "\n";
    }
    if (isset($opt['json'])) file_put_contents($opt['json'], json_encode($reports, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    exit(0);
}
$rep = BacktestingEngine::run($cfg, $days);
if (isset($opt['symbol'])) {
    foreach ($rep['candidate_trace'] as $row) echo json_encode($row, JSON_THROW_ON_ERROR) . "\n";
    if (!$rep['candidate_trace']) echo "Insufficient evidence: symbol absent from evaluated candidates.\n";
}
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
