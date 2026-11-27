<?php
// Live-path logic test: FakeApi (Kotak order book jaisa) ke saath OrderExecutionService + TradeMonitor
require __DIR__ . '/../bootstrap.php';
$cfg = loadConfig(false);
$cfg['paper_trade'] = false; $cfg['eng_fill_timeout_sec'] = 1;
$cfg['data_folder'] = sys_get_temp_dir() . '/t_exec_' . getmypid(); $cfg['log_folder'] = $cfg['data_folder']; @mkdir($cfg['data_folder']);

class FakeApi extends KotakNeoAPI {
    public array $orders = []; public array $script = []; public array $calls = []; public bool $failPost = false; private int $n = 100;
    public function __construct($c) { parent::__construct($c); }
    public function placeOrder($sym, $qty, $tt, $ot = 'MKT', $pr = '0', $tp = '0', $seg = 'nse_cm') {
        $this->calls[] = "place $tt $ot $qty @$pr trig$tp $seg";
        if ($this->failPost) throw new Exception('cURL Error: timeout');
        $id = (string)(++$this->n);
        $beh = array_shift($this->script) ?? ['ordSt' => 'complete', 'fldQty' => $qty, 'avgPrc' => $pr ?: '100'];
        if (isset($beh['reject'])) return ['stat' => 'Not_Ok', 'emsg' => 'rejected'];
        $this->orders[$id] = $beh + ['nOrdNo' => $id];
        return ['nOrdNo' => $id, 'stat' => 'Ok'];
    }
    public function getOrderDetail($id) { return $this->orders[(string)$id] ?? null; }
    public function cancelOrder($id) { $this->calls[] = "cancel $id"; if (isset($this->orders[(string)$id]) && !in_array($this->orders[(string)$id]['ordSt'], ['complete'], true)) $this->orders[(string)$id]['ordSt'] = 'cancelled'; return ['stat' => 'Ok']; }
    public function modifyOrder($id, $s, $q, $t, $o = 'SL-M', $seg = 'nse_cm', $tt = 'S', $pr = '0') { $this->calls[] = "modify $id trig$t pr$pr"; return ['nOrdNo' => $id]; }
}
$ok = 0; $bad = 0;
function check($name, $cond) { global $ok, $bad; echo ($cond ? 'PASS' : 'FAIL') . "  $name\n"; $cond ? $ok++ : $bad++; }
$log = new TradingLogger($cfg, 't', true);
$c = ['symbol' => 'NIFTY26NOV24000CE', 'token' => '1'];

// 1. full fill, broker avg price use hota he
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '101.35']];
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k1', 1);
check('full fill uses broker avg price (101.35)', $r['ok'] && abs($r['price'] - 101.35) < 1e-9 && !$r['estimated']);
// 2. duplicate guard
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k1', 1);
$p = json_decode(file_get_contents($cfg['data_folder'] . '/pending_orders.json'), true);
check('pending cleared after fill (no stale lock)', !isset($p['k1']));
// 3. partial fill after timeout -> cancel, qty=30
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'open', 'fldQty' => 30, 'avgPrc' => '100.2']];
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k2', 2);
check('partial fill: cancelled remainder, qty=30', $r['ok'] && $r['qty'] === 30 && !empty($r['partial']) && in_array('cancel 101', $api->calls));
// 4. rejected
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'rejected', 'fldQty' => 0, 'rejRsn' => 'margin']];
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k3', 3);
check('rejected order => ok=false', !$r['ok']);
// 5. post failure => uncertain => trading halted
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log); $api->failPost = true;
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k4', 4); $api->failPost = false;
$r2 = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k5', 5);
check('POST failure => uncertain flag, next entry blocked', !$r['ok'] && $ex->uncertain && !$r2['ok']);
// 6. no status at all (order book empty) => cancel => uncertain
$api = new class($cfg) extends FakeApi { public function getOrderDetail($id) { return null; } };
$ex = new OrderExecutionService($cfg, $api, $log);
$r = $ex->enter($c, 65, 100.0, 100.5, 'nse_fo', 'k6', 6);
check('unknown status => halt (no blind assumption)', !$r['ok'] && $ex->uncertain);
// 7. SL rejected => placeStop ok=false
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'rejected', 'rejRsn' => 'SL not allowed']];
$s = $ex->placeStop($c, 65, 90.0, 'nse_fo');
check('SL rejected detected', !$s['ok']);
$api->script = [['ordSt' => 'trigger pending']];
$s = $ex->placeStop($c, 65, 90.0, 'nse_fo');
check('SL placed as SL-limit with trigger', $s['ok'] && strpos(implode('|', $api->calls), 'S SL 65 @85.5 trig90') !== false);
// 8. exit race: SL already filled when we try to exit
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$api->orders['77'] = ['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '88.9', 'nOrdNo' => '77'];
$pos = ['symbol' => $c['symbol'], 'qty' => 65, 'sl_order_id' => '77', 'sl' => 90.0];
$n0 = count($api->calls);
$r = $ex->exit($pos, 95.0, 94.5, 'nse_fo', 9);
check('exit: SL filled in race => no extra sell order', $r['ok'] && abs($r['price'] - 88.9) < 1e-9 && count(array_filter($api->calls, fn($x) => strpos($x, 'place S') === 0)) === 0);
// 9. exit retry ladder
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$api->script = [['ordSt' => 'open', 'fldQty' => 0], ['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '93.0']];
$pos = ['symbol' => $c['symbol'], 'qty' => 65, 'sl_order_id' => null, 'sl' => 90.0];
$r = $ex->exit($pos, 95.0, 94.5, 'nse_fo', 10);
$sells = array_values(array_filter($api->calls, fn($x) => strpos($x, 'place S') === 0));
check('exit retry: 1st limit unfilled->cancel->2nd lower limit fills', $r['ok'] && count($sells) === 2 && abs($r['price'] - 93.0) < 1e-9);

// 10. TradeMonitor live: broker SL fill => trade closed with broker-fill source + P&L + risk state
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$pnl = new PnLCalculator($cfg, false); $risk = new RiskManagementEngine($cfg, $pnl, $cfg['data_folder'] . '/state.json');
$acc = new class { public function optionQuote($n, $c, $t) { return ['ltp' => 91.0, 'bid' => 90.5, 'ask' => 91.5]; } public function exchange($n) { return 'NSE'; } };
$mon = new TradeMonitor($cfg, $acc, $ex, $pnl, $risk, $log);
$md = new MarketDataService($cfg); $md->register('NIFTY', 'nse_fo'); $md->ingest('NIFTY', 1000, 24000.0);
$api->orders['88'] = ['ordSt' => 'complete', 'fldQty' => 65, 'avgPrc' => '89.0', 'nOrdNo' => '88'];
$pos = ['index' => 'NIFTY', 'symbol' => 'X', 'token' => '1', 'qty' => 65, 'entry' => 100.0, 'sl' => 90.0, 'sl_order_id' => '88', 'segment' => 'nse_fo', 'exchange' => 'NSE', 'regime' => 'strong_bullish', 'confidence' => 0.8, 'entry_ts' => 0, 'expiry' => 0, 'peak' => 100, 'dir' => 1, 'delta' => 0.5, 'atr_u' => 5, 'move_u' => 20, 'risk_unit' => 10, 'activated' => false, 'und_inval' => 23900, 'target' => 130];
$risk->onEntry($pos);
$t = $mon->manage($md, [], 600);
check('monitor: broker SL fill recorded (exit 89.0, loss, source=broker-fill)', $t !== null && $t['exit'] == 89.0 && $t['net'] < 0 && $risk->st['position'] === null && $risk->st['consec_losses'] === 1);
// 11. kill switch => exits position
$api = new FakeApi($cfg); $ex = new OrderExecutionService($cfg, $api, $log);
$pnl = new PnLCalculator($cfg, false); $risk = new RiskManagementEngine($cfg, $pnl, $cfg['data_folder'] . '/state2.json');
$mon = new TradeMonitor($cfg, $acc, $ex, $pnl, $risk, $log);
$pos['sl_order_id'] = null; $risk->onEntry($pos);
file_put_contents($cfg['data_folder'] . '/KILL', '1');
$t = $mon->manage($md, [], 600);
check('kill switch => position closed', $t !== null && $t['reason'] === 'kill switch (Telegram)');
list($okc) = $risk->canEnter(strtotime('today 10:30'), 0);
check('kill switch blocks new entries', $okc === false);
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
