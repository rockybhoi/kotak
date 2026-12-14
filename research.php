<?php
require __DIR__ . '/bootstrap.php';

if (PHP_SAPI !== 'cli') exit(1);
$cfg = loadConfig(false);
$opt = getopt('', ['dir:', 'from:', 'to:', 'stream:', 'capital:', 'forward-report:']);
if (isset($opt['capital'])) {
    $capital = filter_var($opt['capital'], FILTER_VALIDATE_FLOAT);
    if ($capital === false || !is_finite($capital) || $capital <= 0 || $capital > $cfg['total_capital']) {
        fwrite(STDERR, "Research capital must be positive and within the paper capital limit.\n");
        exit(1);
    }
    $cfg = PositionSizingEngine::withCapital($cfg, $capital);
}

if (isset($opt['stream'])) {
    $path = $opt['forward-report'] ?? null;
    $lastPending = null;
    $publishedAt = null;
    $progress = $path === null ? null : static function (int $ts, int $rows, array $portfolios) use ($path, &$lastPending, &$publishedAt): void {
        if (abs(time() - $ts) > 30) return;
        $watch = array_values(array_unique(array_filter(array_map(fn($p) => $p->watchKey(), $portfolios))));
        $pending = $portfolios['combined_new']->pendingWatch();
        if ($pending !== $lastPending) {
            $lastPending = $pending;
            $publishedAt = microtime(true);
        }
        atomicWrite($path, json_encode(['as_of' => $ts, 'stream_rows' => $rows, 'watch' => $watch,
            'pending' => $pending, 'published_at' => $publishedAt,
            'available_capital' => $portfolios['combined_new']->availableCapital($ts)],
            JSON_THROW_ON_ERROR));
    };
    $stream = ResearchReplay::stream($opt['stream']);
    if ($path !== null) {
        $snapshots = $cfg['data_folder'] . '/snapshots/' . date('Y-m-d') . '.jsonl';
        $stream = ResearchReplay::withPriorWarmup($stream, ResearchReplay::priorWarmups($snapshots));
    }
    $result = ResearchReplay::runDay($cfg, $stream, $progress);
    if ($path !== null) atomicWrite($path . '.final', json_encode($result, JSON_THROW_ON_ERROR));
    else echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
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
