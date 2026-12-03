<?php
// recorder.php - market data recorder (backtest ke liye). Orders kabhi nahi daalta.
//   php recorder.php [--until=15:31:00]
require __DIR__ . '/bootstrap.php';
$cfg = loadConfig(true);
$recorderLock = acquireRuntimeLock($cfg, 'recorder');
$opt = getopt('', ['until::']);
$until = $opt['until'] ?? '15:31:00';
$tg = new Telegram($cfg);
$log = new TradingLogger($cfg, 'recorder', false, $tg);
$api = new KotakNeoAPI($cfg);
try {
    $api->login();
} catch (Throwable $e) {
    $log->alert('Recorder login fail: ' . substr($e->getMessage(), 0, 100));
    exit(1);
}
$master = new InstrumentMasterService($api, $cfg);
$master->load($cfg['eng_indices'], $log);
$names = $master->indices();
$md = new MarketDataService($cfg);
foreach ($names as $n) $md->register($n, $master->segmentOf($n));
$access = new LiveMarketAccess($api, $cfg, $master, $md, $log, $names);
$rec = new DataRecorder($cfg);
$log->info('RECORDER start: ' . implode(', ', $names));
$lines = 0;
$fails = 0;
while (true) {
    $now = date('H:i:s');
    if ($now >= $until) break;
    if ($now < '09:15:00') {
        sleep(3);
        continue;
    }
    try {
        $ts = time();
        $px = $access->refreshIndices($ts);
        $closed = [];
        foreach ($names as $n) if ($md->popClosed($n)) $closed[] = $n;
        if ($closed) {
            $candles = $chains = $pc = [];
            foreach ($closed as $n) {
                $cs = $md->candles($n);
                $candles[$n] = end($cs);
                $pc[$n] = $md->idx[$n]['prev_close'];
                $chains[$n] = $access->chain($n, $ts, $md->ltp($n), $cfg['rec_offsets']);
            }
            $rec->record($ts, $candles, $pc, $chains);
            $lines++;
        }
        $fails = 0;
    } catch (Throwable $e) {
        $fails++;
        $log->info('Recorder error: ' . substr($e->getMessage(), 0, 120));
        if ($fails >= 5) {
            try { $api->relogin(); $fails = 0; } catch (Throwable $e2) { sleep(15); }
        }
    }
    sleep(3);
}
$rec->gzipDay();
$log->info("RECORDER end: {$lines} snapshots");
