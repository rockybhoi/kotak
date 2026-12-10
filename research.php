<?php
require __DIR__ . '/bootstrap.php';

if (PHP_SAPI !== 'cli') exit(1);
$cfg = loadConfig(false);
$opt = getopt('', ['dir:', 'from:', 'to:', 'stream:', 'capital:']);
if (isset($opt['capital'])) {
    $capital = filter_var($opt['capital'], FILTER_VALIDATE_FLOAT);
    if ($capital === false || !is_finite($capital) || $capital <= 0 || $capital > $cfg['total_capital']) {
        fwrite(STDERR, "Research capital must be positive and within the paper capital limit.\n");
        exit(1);
    }
    $cfg['total_capital'] = $capital;
}

if (isset($opt['stream'])) {
    echo json_encode(ResearchReplay::runDay($cfg, ResearchReplay::stream($opt['stream'])),
        JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
}

$dir = $opt['dir'] ?? $cfg['data_folder'] . '/snapshots';
$days = [];
foreach (array_merge(glob("$dir/*.jsonl.gz") ?: [], glob("$dir/*.jsonl") ?: []) as $path) {
    $date = substr(basename($path), 0, 10);
    if ($date < ($opt['from'] ?? '') || $date > ($opt['to'] ?? '9999-12-31')) continue;
    $days[$date] = $path;
}
if (!$days) {
    fwrite(STDERR, "No research recordings match the date filter.\n");
    exit(1);
}
ksort($days);
$reports = [];
foreach ($days as $date => $path) $reports[$date] = ResearchReplay::runDay($cfg, BacktestingEngine::loadDay($path));
echo json_encode($reports, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
