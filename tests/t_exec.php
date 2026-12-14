<?php
// Live-path logic test: FakeApi (Kotak order book jaisa) ke saath OrderExecutionService + TradeMonitor
require __DIR__ . '/test_config.php';
$cfg = testConfig();
$cfg['paper_trade'] = false; $cfg['eng_fill_timeout_sec'] = 1;

class FakeApi implements OrderBroker {
    public array $orders = []; public array $script = []; public array $calls = []; public bool $failPost = false; private int $n = 100;
    public function placeOrder($sym, $qty, $tt, $ot = 'MKT', $pr = '0', $tp = '0', $seg = 'nse_cm') {
        $this->calls[] = "place $tt $ot $qty @$pr trig$tp $seg";
        if ($this->failPost) throw new Exception('cURL Error: timeout');
        $id = (string)(++$this->n);
        $beh = array_shift($this->script) ?? ['ordSt' => 'complete', 'fldQty' => $qty, 'avgPrc' => $pr ?: '100'];
        if (isset($beh['reject'])) return ['stat' => 'Not_Ok', 'emsg' => 'rejected'];
        $this->orders[$id] = $beh + ['nOrdNo' => $id];
        return ['nOrdNo' => $id, 'stat' => 'Ok'];
    }
    public function getOrderDetail($id): ?array { return $this->orders[(string)$id] ?? null; }
    public function cancelOrder($id) { $this->calls[] = "cancel $id"; if (isset($this->orders[(string)$id]) && !in_array($this->orders[(string)$id]['ordSt'], ['complete'], true)) $this->orders[(string)$id]['ordSt'] = 'cancelled'; return ['stat' => 'Ok']; }
    public function modifyOrder($id, $s, $q, $t, $o = 'SL-M', $seg = 'nse_cm', $tt = 'S', $pr = '0') { $this->calls[] = "modify $id trig$t pr$pr"; return ['nOrdNo' => $id]; }
}
$ok = 0; $bad = 0;
function check($name, $cond) { global $ok, $bad; echo ($cond ? 'PASS' : 'FAIL') . "  $name\n"; $cond ? $ok++ : $bad++; }
$log = new TradingLogger($cfg, 't', true);
$c = ['symbol' => 'NIFTY26NOV24000CE', 'token' => '1'];

try {
    new KotakNeoAPI($cfg);
    check('production broker rejects non-paper configuration', false);
} catch (RuntimeException $e) {
    check('production broker rejects non-paper configuration', $e->getMessage() === 'This build is paper-only.');
}
$paperApi = new KotakNeoAPI(array_replace($cfg, ['paper_trade' => true]));
check('paper broker order queries are local', $paperApi->getOrderBook() === [] &&
    $paperApi->getOrderDetail('77') === null && $paperApi->getOrderStatus('77') === 'trigger pending');
check('paper broker uses optional SL-limit order arguments locally',
    ($paperApi->modifyOrder('77', 'X', 65, 90.0, 'SL', 'nse_fo', 'S', '85.5')['nOrdNo'] ?? null) === '77');
check('Telegram summary is disabled in tests', $paperApi->sendDailySummaryTelegram() === false);
$paperBroker = new FakeApi();
$paperExecution = new OrderExecutionService(array_replace($cfg, ['paper_trade' => true]), $paperBroker, $log);
$paperExit = $paperExecution->exit(['symbol' => $c['symbol'], 'qty' => 65, 'sl_order_id' => 'PAPER_SL'], 100.0, 100.0, 'nse_fo', 1);
check('explicit paper exit cancels the SL and sends a sell limit only to the fake',
    $paperExit['ok'] && $paperExit['price'] === 99.5 &&
    $paperBroker->calls === ['cancel PAPER_SL', 'place S L 65 @99.5 trig0 nse_fo']);

// 1. full fill, broker avg price use hota he
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '101.35']];
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k1', 1);
check('full fill uses broker avg price (101.35)', $r['ok'] && abs($r['price'] - 101.35) < 1e-9 && !$r['estimated']);
// 2. duplicate guard
$repeated = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k1', 1);
$p = json_decode(file_get_contents($cfg['data_folder'] . '/pending_orders.json'), true);
check('confirmed entry stays journaled through restart until the position is saved',
    !$repeated['ok'] && count($api->calls) === 1 && ($p['k1']['status'] ?? '') === 'entry filled'
    && (new OrderExecutionService($cfg, $api, $log))->uncertain);
check('read-only reconciliation confirms the known broker order and never resubmits',
    $ex->reviewPendingOrders()['k1']['filled'] === 65 && count($api->calls) === 1);
$ex->acknowledgePersisted($r);
check('EOD requires a broker position response and reports broker exposure even when local state is flat',
    $ex->reconcilePositions(null, null) === 'unverified'
    && $ex->reconcilePositions([], null) === 'matched'
    && $ex->reconcilePositions([['exSeg' => 'nse_fo', 'tok' => '9', 'netQty' => '35']], null) === 'position mismatch');
// 3. partial fill after timeout -> cancel, qty=30
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'open', 'fldQty' => 30, 'avgPrc' => '100.2']];
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k2', 2);
check('partial fill: cancelled remainder, qty=30', $r['ok'] && $r['qty'] === 30 && !empty($r['partial']) && in_array('cancel 101', $api->calls));
$ex->acknowledgePersisted($r);
// 4. rejected
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'rejected', 'fldQty' => 0, 'rejRsn' => 'margin']];
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k3', 3);
check('rejected order => ok=false', !$r['ok']);
// 5. post failure => uncertain => trading halted
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log); $api->failPost = true;
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k4', 4); $api->failPost = false;
$r2 = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k5', 5);
check('POST failure => uncertain flag, next entry blocked', !$r['ok'] && $ex->uncertain && !$r2['ok']);
$restarted = new OrderExecutionService($cfg, $api, $log);
check('restart retains uncertain submission and blocks a different signal', $restarted->uncertain && !$restarted->enter($c, 65, 100, 100, 'nse_fo', 'new', 5)['ok']);
unlink($cfg['data_folder'] . '/pending_orders.json');
// 6. no status at all (order book empty) => cancel => uncertain
$api = new class extends FakeApi { public function getOrderDetail($id): ?array { return null; } };
$ex = new OrderExecutionService($cfg, $api, $log);
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k6', 6);
check('unknown status => halt (no blind assumption)', !$r['ok'] && $ex->uncertain);
unlink($cfg['data_folder'] . '/pending_orders.json');
// 7. SL rejected => placeStop ok=false
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'rejected', 'fldQty' => 0, 'rejRsn' => 'SL not allowed']];
$s = $ex->placeStop($c, 65, 90.0, 'nse_fo');
check('SL rejected detected', !$s['ok']);
$api->script = [['ordSt' => 'trigger pending', 'fldQty' => 0, 'qty' => 65, 'trgPrc' => '90']];
$s = $ex->placeStop($c, 65, 90.0, 'nse_fo');
check('SL placed as SL-limit with trigger', $s['ok'] && strpos(implode('|', $api->calls), 'S SL 65 @85.5 trig90') !== false);
$ex->acknowledgePersisted($s);
$api->script = [['ordSt' => 'trigger pending', 'fldQty' => 0, 'qty' => 10, 'trgPrc' => '90']];
$unknownStop = $ex->placeStop($c, 65, 90.0, 'nse_fo');
check('mismatched protective quantity is unconfirmed and blocks a blind emergency sell',
    !$unknownStop['ok'] && $ex->uncertain && !$ex->exit(['symbol' => $c['symbol'], 'qty' => 65], 95, 94.5, 'nse_fo', 8)['ok']
    && count(array_filter($api->calls, fn($c) => str_starts_with($c, 'place S L '))) === 0);
unlink($cfg['data_folder'] . '/pending_orders.json');
// 8. exit race: SL already filled when we try to exit
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$api->orders['77'] = ['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '88.9', 'nOrdNo' => '77'];
$pos = ['symbol' => $c['symbol'], 'qty' => 65, 'sl_order_id' => '77', 'sl' => 90.0];
$r = $ex->exit($pos, 95.0, 94.5, 'nse_fo', 9);
check('exit: SL filled in race => no extra sell order', $r['ok'] && abs($r['price'] - 88.9) < 1e-9 && count(array_filter($api->calls, fn($x) => strpos($x, 'place S') === 0)) === 0);
check('confirmed exit is held until its ledger receipt is persisted', (new OrderExecutionService($cfg, $api, $log))->uncertain);
$ex->acknowledgePersisted($r);
$stuck = new class extends FakeApi {
    public function cancelOrder($id) { return ['stat' => 'Ok']; }
    public function modifyOrder($id, $s, $q, $t, $o = 'SL-M', $seg = 'nse_cm', $tt = 'S', $pr = '0') { return ['stat' => 'Not_Ok']; }
};
$stuck->orders['77'] = ['ordSt' => 'trigger pending', 'fldQty' => 0];
$ex = new OrderExecutionService($cfg, $stuck, $log);
check('SL modification rejection leaves the old trigger in force', !$ex->modifyStop($pos, 92.0, 'nse_fo'));
$r = $ex->exit($pos, 95.0, 94.5, 'nse_fo', 9);
check('cancellation acknowledgement alone cannot permit a second sell', !$r['ok'] && $ex->uncertain && $stuck->calls === []);
unlink($cfg['data_folder'] . '/pending_orders.json');
// 9. exit retry ladder
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'open', 'fldQty' => 0], ['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '93.0']];
$pos = ['symbol' => $c['symbol'], 'qty' => 65, 'sl_order_id' => null, 'sl' => 90.0];
$r = $ex->exit($pos, 95.0, 94.5, 'nse_fo', 10);
$sells = array_values(array_filter($api->calls, fn($x) => strpos($x, 'place S') === 0));
check('exit retry: 1st limit unfilled->cancel->2nd lower limit fills', $r['ok'] && count($sells) === 2 && abs($r['price'] - 93.0) < 1e-9);
$ex->acknowledgePersisted($r);

$api = new FakeApi();
$api->orders['77'] = ['ordSt' => 'open', 'fldQty' => 30, 'avgPrc' => '91'];
$api->script = [['ordSt' => 'complete', 'fldQty' => 35, 'avgPrc' => '89']];
$ex = new OrderExecutionService($cfg, $api, $log);
$r = $ex->exit(array_replace($pos, ['sl_order_id' => '77']), 95, 94.5, 'nse_fo', 11);
check('confirmed stop partial fill exits only the remaining 35 units',
    $r['ok'] && $r['price'] === 89.92 && count(array_filter($api->calls, fn($c) => str_starts_with($c, 'place S L 35 '))) === 1);
$ex->acknowledgePersisted($r);

// 10. TradeMonitor live: broker SL fill => trade closed with broker-fill source + P&L + risk state
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$pnl = new PnLCalculator($cfg, true);
$stateFile = $cfg['data_folder'] . '/state.json';
$risk = new RiskManagementEngine($cfg, $pnl, $stateFile);
$entryTs = strtotime('2026-11-25 10:00:00');
$exitTs = $entryTs + 600;
$acc = new class { public function optionQuote($n, $c, $t) { return ['ltp' => 91.0, 'bid' => 90.5, 'ask' => 91.5]; } public function exchange($n) { return 'NSE'; } };
$mon = new TradeMonitor($cfg, $acc, $ex, $pnl, $risk, $log);
$md = new MarketDataService($cfg); $md->register('NIFTY', 'nse_fo'); $md->ingest('NIFTY', $exitTs, 24000.0);
$api->orders['88'] = ['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '89.0', 'nOrdNo' => '88'];
$pos = ['index' => 'NIFTY', 'symbol' => 'X', 'token' => '1', 'qty' => 65, 'entry' => 100.0, 'sl' => 90.0, 'sl_order_id' => '88', 'segment' => 'nse_fo', 'exchange' => 'NSE', 'regime' => 'strong_bullish', 'confidence' => 0.8, 'entry_ts' => $entryTs, 'expiry' => 0, 'peak' => 100, 'dir' => 1, 'delta' => 0.5, 'atr_u' => 5, 'move_u' => 20, 'risk_unit' => 10, 'activated' => false, 'und_inval' => 23900, 'target' => 130];
$risk->onEntry($pos);
$t = $mon->manage($md, [], $exitTs);
$ledger = json_decode(file_get_contents($pnl->ledgerFile($exitTs)), true);
$persisted = json_decode(file_get_contents($stateFile), true);
$expectedGross = -715.0;
$expectedNet = round($expectedGross - $pnl->charges(100.0 * 65, 89.0 * 65, 'NSE'), 2);
check('monitor: broker SL fill uses 89.00 at the simulated exit time without sending an order',
    $t !== null && $t['exit'] === 89.0 && $t['exit_ts'] === $exitTs && $t['reason'] === 'broker SL filled' && $api->calls === []);
check('monitor: broker-fill ledger records the exact realized loss and timestamp',
    $t !== null && $t['gross'] === $expectedGross && $t['net'] === $expectedNet &&
    count($ledger['trades']) === 1 && $ledger['trades'][0]['source'] === 'broker-fill' &&
    $ledger['trades'][0]['time'] === date('H:i:s', $exitTs) && $pnl->dayNet($exitTs) === $expectedNet);
check('monitor: in-memory and persisted risk state close the position and count the loss',
    $risk->st['position'] === null && $risk->st['last_exit_ts'] === $exitTs &&
    $risk->st['consec_losses'] === 1 && $risk->st['engine_pnl'] === $expectedNet &&
    $persisted['position'] === null && $persisted['last_exit_ts'] === $exitTs &&
    $persisted['consec_losses'] === 1 && $persisted['engine_pnl'] === $expectedNet);
// 11. kill switch => exits position
$api = new FakeApi(); $ex = new OrderExecutionService($cfg, $api, $log);
$pnl = new PnLCalculator($cfg, false); $risk = new RiskManagementEngine($cfg, $pnl, $cfg['data_folder'] . '/state2.json');
$mon = new TradeMonitor($cfg, $acc, $ex, $pnl, $risk, $log);
$pos['sl_order_id'] = null; $risk->onEntry($pos);
file_put_contents($cfg['data_folder'] . '/KILL', '1');
$t = $mon->manage($md, [], $exitTs);
check('kill switch => position closed', $t !== null && $t['reason'] === 'kill switch (Telegram)');
list($okc) = $risk->canEnter(strtotime('today 10:30'), 0);
check('kill switch blocks new entries', $okc === false);
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
