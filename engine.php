<?php
// engine.php - Adaptive multi-index options BUYING engine (paper by default).
//   php engine.php [--until=15:30:30]      (--until=12:12:00 => session handoff: position state save hota he, force-close nahi)
require __DIR__ . '/bootstrap.php';
$cfg = loadConfig(true);
$opt = getopt('', ['until::', 'no-summary']);
$until = $opt['until'] ?? '15:30:30';
$data = $cfg['data_folder'];

$tg  = new Telegram($cfg);
$log = new TradingLogger($cfg, 'engine', false, $tg);
$paper = !empty($cfg['paper_trade']);

// LIVE kabhi chupke se enable nahi hota
if (!$paper) {
    $armed = is_file("$data/LIVE_ARMED") ? trim((string)file_get_contents("$data/LIVE_ARMED")) : '';
    if ($armed !== 'I_UNDERSTAND_REAL_MONEY') {
        $log->alert('LIVE mode refused: paper_trade=false par data/LIVE_ARMED (text: I_UNDERSTAND_REAL_MONEY) nahi mila. Pehle backtest + paper results dekho.');
        exit(1);
    }
}

$api = new KotakNeoAPI($cfg);
try {
    $api->login();
} catch (Throwable $e) {
    $log->alert('Login fail: ' . substr($e->getMessage(), 0, 120));
    exit(1);
}
$log->info('ENGINE start | mode ' . ($paper ? 'PAPER' : 'LIVE') . " | until {$until} | server {$api->baseUrl}");

$master = new InstrumentMasterService($api, $cfg);
$master->load($cfg['eng_indices'], $log);
$names = $master->indices();
if (!$names) {
    $log->alert('Koi index contract nahi mila (master CSV check karo). Exit.');
    exit(1);
}
$log->info('Indices (futures proxy + options mile): ' . implode(', ', $names) . ' | missing: ' . (implode(', ', array_diff($cfg['eng_indices'], $names)) ?: '-'));

$md = new MarketDataService($cfg);
foreach ($names as $n) $md->register($n, $master->segmentOf($n), ['lot' => $master->lot($n)]);
$mdFile = "$data/md_state.json";
if ($md->restore($mdFile)) $log->info('Market data state restore hua (warm-up bacha).');

// Previous-day levels (kal ke recorded high/low se)
$levelsFile = "$data/levels.json";
$levels = is_file($levelsFile) ? (json_decode((string)file_get_contents($levelsFile), true) ?: []) : [];
foreach ($names as $n) {
    if (isset($levels[$n]) && $levels[$n]['date'] < date('Y-m-d')) $md->setPrevDayLevels($n, $levels[$n]['h'], $levels[$n]['l']);
}

$access = new LiveMarketAccess($api, $cfg, $master, $md, $log, $names);
$pnl    = new PnLCalculator($cfg, true);
$risk   = new RiskManagementEngine($cfg, $pnl, "$data/engine_state.json");
$exec   = new OrderExecutionService($cfg, $api, $log);
$engine = new TradingEngine($cfg, $md, $access, $exec, $risk, $pnl, $log, $names);

if ($risk->st['position'] !== null) {
    $p = $risk->st['position'];
    $log->alert("Resume: open position {$p['symbol']} qty {$p['qty']} entry {$p['entry']} SL {$p['sl']}");
}
$tg->send('🤖 <b>Engine started</b> (' . ($paper ? 'PAPER' : 'LIVE') . ")\nIndices: " . implode(', ', $names) . "\nUntil {$until}", true);

$fails = 0;
$lastSave = 0;
while (true) {
    $now = date('H:i:s');
    if ($now >= $until) break;
    if ($now < '09:15:00') {
        sleep(2);
        continue;
    }
    if ($now >= '15:30:00') break;
    try {
        $ts = time();
        $access->refreshIndices($ts);
        if ($md->anyNewClose()) {
            $md->clearFlags();
            $engine->onCandleClose($ts);
            $md->save($mdFile);
        }
        $engine->manage($ts);
        $fails = 0;
    } catch (Throwable $e) {
        $fails++;
        $log->info('Loop error (' . $fails . '): ' . substr($e->getMessage(), 0, 150));
        if ($fails >= 5) {
            try {
                $api->relogin();
                $fails = 0;
                $log->info('Re-login OK');
            } catch (Throwable $e2) {
                $log->alert('Re-login fail: ' . substr($e2->getMessage(), 0, 100));
                sleep(15);
            }
        }
    }
    if ($risk->killRequested() && $engine->position() === null) {
        $log->info('Kill switch active, position nahi: engine so raha he (Telegram /unkill se resume).');
        sleep(5);
    }
    sleep(2);
}

// End: handoff ho to position state me rahegi; warna EOD square-off already ProfitProtection kar chuka hoga
if ($until >= $cfg['eng_squareoff_time'] && $engine->position() !== null) $engine->forceExit('session end', time());
$md->save($mdFile);
foreach ($names as $n) { // kal ke liye levels
    $s = $md->idx[$n];
    if ($s['day_high'] !== null) $levels[$n] = ['date' => date('Y-m-d'), 'h' => $s['day_high'], 'l' => $s['day_low']];
}
atomicWrite($levelsFile, json_encode($levels));
if (!isset($opt['no-summary'])) $api->sendDailySummaryTelegram($until >= '15:00:00' ? 'ENGINE EOD' : 'ENGINE SESSION HANDOFF');
$log->info('ENGINE end | engine P&L today: ' . $risk->st['engine_pnl'] . ' | combined day net: ' . $pnl->dayNet());
