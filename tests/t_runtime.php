<?php

require __DIR__ . '/test_config.php';
require_once __DIR__ . '/../engine.php';

class RuntimeFakeApi extends KotakNeoAPI
{
    public array $responses = [];
    public array $methods = [];
    public array $requestPaths = [];

    protected function sendRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $this->methods[] = $method;
        $this->requestPaths[] = parse_url($url, PHP_URL_PATH);
        if (!$this->responses) throw new LogicException('Unexpected request.');
        return array_shift($this->responses);
    }

    public static function loginResponses(): array
    {
        return [
            [200, '{"data":{"token":"dummy-view","sid":"dummy-sid"}}', 0],
            [200, '{"data":{"token":"dummy-trade","sid":"dummy-trade-sid","baseUrl":"https://cis.kotaksecurities.com","feedUrl":"wss://sfeed.kotaksecurities.com/apifeed"}}', 0],
        ];
    }

    public function downloadMasterCsv($segName)
    {
        return $this->fixture;
    }

    public string $fixture = '';

    public function getQuotes($segment, array $tokens, $kind = 'ltp'): array
    {
        if ($this->fixture === '') return parent::getQuotes($segment, $tokens, $kind);
        return array_fill_keys($tokens, ['ltp' => '24000', 'lstup_time' => (string)time()]);
    }
}

if (($argv[1] ?? '') === '--child') {
    $cfg = json_decode((string)file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $api = new RuntimeFakeApi($cfg);
    $api->responses = RuntimeFakeApi::loginResponses();
    $api->responses[] = [200, '{"status":"success","interval":"1min","data":{"candles":[]}}', 0];
    $api->fixture = $cfg['csv_folder'] . '/fixture.csv';
    exit(runPaperSystem(['no-summary' => true], $cfg, $api));
}

function checkRuntime(string $name, bool $passed): void
{
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$passed) $GLOBALS['failed']++;
}

$failed = 0;
$previousCapital = getenv('KOTAK_PAPER_CAPITAL');
putenv('KOTAK_PAPER_CAPITAL');
$capitalCfg = testConfig();
putenv('KOTAK_PAPER_CAPITAL=20000');
$referenceCfg = testConfig();
putenv($previousCapital === false ? 'KOTAK_PAPER_CAPITAL' : 'KOTAK_PAPER_CAPITAL=' . $previousCapital);
checkRuntime('default 14000 paper capital preserves prior risk proportions',
    $capitalCfg['total_capital'] === 14000.0 && $capitalCfg['max_daily_loss'] === 1050.0 &&
    $capitalCfg['eng_risk_per_trade'] === 700.0 && $capitalCfg['eng_premium_budget'] === 5950.0 &&
    $capitalCfg['eng_max_exposure_pct'] === 0.5 && PositionSizingEngine::withCapital($referenceCfg, 14000)['eng_premium_budget'] === 5950.0);
$paperLedger = new PnLCalculator($capitalCfg, false);
$at = strtotime('2026-12-15 10:00:00');
$size = PositionSizingEngine::size($capitalCfg, 90, 8, 65, 14000, 0, $paperLedger, 'NSE', 82, $at);
checkRuntime('one actual 65-unit lot fits only after including premium and estimated stop charges',
    $size['qty'] === 65 && $size['cost'] === 5850.0 &&
    $size['risk_rs'] === round(520 + $paperLedger->charges(5850, 5330, 'NSE', 'opt', $at), 2));
$thinCash = PositionSizingEngine::size(array_replace($capitalCfg, ['eng_max_exposure_pct' => 1]),
    90, 8, 65, 5851, 0, $paperLedger, 'NSE', 82, $at);
checkRuntime('premium that fits by itself is rejected when the estimated fees exceed available cash',
    $thinCash['qty'] === 0 && in_array('one lot and charges exceed available capital', $thinCash['reject'], true));
$loss = $paperLedger->record(['entry' => 100, 'exit' => 95, 'qty' => 65, 'ts' => $at]);
checkRuntime('realized loss and outstanding reservation reduce available cash and daily risk',
    abs($paperLedger->availablePaperCapital($at, 1000) - (13000 + $loss['net'])) < 0.001 &&
    abs($paperLedger->remainingDailyRisk($at) - (1050 + $loss['net'])) < 0.001);
try {
    PositionSizingEngine::withCapital($referenceCfg, 20001);
    checkRuntime('paper allocation above the reference ceiling is blocked', false);
} catch (InvalidArgumentException $e) {
    checkRuntime('paper allocation above the reference ceiling is blocked', true);
}
$previousMode = getenv('KOTAK_EXECUTION_MODE');
putenv('KOTAK_EXECUTION_MODE=live');
try {
    testConfig();
    throw new LogicException('Live execution selection should have been rejected');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'KOTAK_EXECUTION_MODE must be paper. Live execution is disabled.') throw $error;
    echo "PASS centralized configuration rejects live activation\n";
} finally {
    putenv($previousMode === false ? 'KOTAK_EXECUTION_MODE' : 'KOTAK_EXECUTION_MODE=' . $previousMode);
}
$cfg = testConfig();
$cfg['totp_secret'] = 'JBSWY3DPEHPK3PXP';
$cfg['min_call_gap'] = 0;
$fundsApi = new RuntimeFakeApi($cfg);
$fundsApi->responses = [...RuntimeFakeApi::loginResponses(),
    [200, '{"stat":"Ok","stCode":200,"Net":"5432.10","NotionalCash":"1000","EntityId":"account-private"}', 0],
    [200, '{"stat":"Not_Ok","Net":"14000"}', 0]];
$fundsApi->login();
checkRuntime('read-only F&O limits expose verified numerical fields and do not assume a deposit amount',
    $fundsApi->getFnoLimits() === ['net' => 5432.1, 'notional_cash' => 1000.0] &&
    $fundsApi->getFnoLimits() === null && array_slice($fundsApi->requestPaths, -2) === ['/quick/user/limits', '/quick/user/limits']);
try {
    new KotakNeoAPI(array_replace($cfg, ['paper_trade' => false]));
    checkRuntime('verified funds cannot enable live execution', false);
} catch (RuntimeException $e) {
    checkRuntime('verified funds cannot enable live execution', str_contains($e->getMessage(), 'paper'));
}
validateBrokerCredentials($cfg);
validatePaperRuntime($cfg);
checkRuntime('default configuration requires no watchlist', !isset($cfg['watchlist']) && in_array('NIFTY', $cfg['eng_indices'], true));
try {
    validateBrokerCredentials(array_replace($cfg, ['mpin' => '']));
    checkRuntime('missing credential fails', false);
} catch (RuntimeException $e) {
    checkRuntime('missing credential fails', str_contains($e->getMessage(), 'mpin'));
}
try {
    validatePaperRuntime(array_replace($cfg, ['total_capital' => 0]));
    checkRuntime('zero capital does not pass preflight', false);
} catch (RuntimeException $e) {
    checkRuntime('zero capital does not pass preflight', str_contains($e->getMessage(), 'total_capital'));
}
checkRuntime('holiday, weekend and unknown calendar fail closed',
    !regularMarketDay($cfg, strtotime('2026-12-25')) &&
    !regularMarketDay($cfg, strtotime('2026-12-26')) &&
    !regularMarketDay($cfg, strtotime('2027-01-04')) &&
    regularMarketDay($cfg, strtotime('2026-12-24')));

$api = new RuntimeFakeApi(array_replace($cfg, ['session_max_age' => 0]));
$api->responses = RuntimeFakeApi::loginResponses();
$api->login();
checkRuntime('mock TOTP then MPIN establish the trade session', $api->methods === ['POST', 'POST'] && $api->tradingToken === 'dummy-trade');
$pipe = fopen('php://memory', 'w+');
$api->writeResearchFeedSession($pipe);
rewind($pipe);
$feed = json_decode(stream_get_contents($pipe), true, 512, JSON_THROW_ON_ERROR);
fclose($pipe);
checkRuntime('SFeed uses the validated session and a private pipe',
    $feed['url'] === 'wss://sfeed.kotaksecurities.com/apifeed' &&
    $feed['auth'] === 'dummy-trade-sid' && !isset($feed['token']));
$api->responses = RuntimeFakeApi::loginResponses();
$api->refreshSessionIfNeeded();
checkRuntime('expired local session reauthenticates', count($api->methods) === 4);
$asOf = strtotime('2026-12-07 10:41:15');
$api->responses = [[200, json_encode(['status' => 'SUCCESS', 'data' => ['candles' => [
    ['2026-12-07T10:41:00+0530', 100, 105, 99, 103, 10],
    ['2026-12-07T05:10:00Z', 100, 105, 99, 104, 9],
    ['2026-12-07T10:39:00+05:30', 100, 98, 97, 105, 8],
    ['2026-12-06T10:40:00+0530', 100, 106, 99, 103, 9],
]]]), 0]];
$bars = $api->historicalMinuteCandles('nse_fo', '22', $asOf);
checkRuntime('historical bars accept only valid closed IST-session OHLC', count($bars) === 1
    && $bars[0]['t'] === strtotime('2026-12-07 10:40:00') && $bars[0]['v'] === 9.0);
$warmup = new MarketDataService($cfg);
$warmup->register('NIFTY', 'nse_fo');
$warmup->seedWarmup('NIFTY', $bars);
checkRuntime('historical warm-up generates no tradeable quote or live close flag', count($warmup->candles('NIFTY')) === 1
    && $warmup->ltp('NIFTY') === null && $warmup->idx['NIFTY']['quote_ts'] === null && !$warmup->anyNewClose());
$monday = strtotime('2026-12-14 08:50:00');
$friday = '2026-12-11';
$fridayClose = strtotime("$friday 15:30:00");
$rows = [];
for ($i = 30; $i >= 0; $i--) {
    $rows[] = [date(DATE_ATOM, $fridayClose - $i * 60), 100, 105, 99, 104, 9];
}
$rows[] = ['2026-12-14T09:15:00+05:30', 100, 106, 99, 104, 9];
$api->responses = [[200, json_encode(['status' => 'SUCCESS', 'data' => ['candles' => $rows]]), 0]];
$prior = $api->historicalMinuteCandles('nse_fo', '22', $monday, $friday);
checkRuntime('pre-open history accepts only the complete prior trading-session tail across a weekend',
    MarketDataService::previousSession($cfg, $monday) === $friday && count($prior) === 30 &&
    MarketDataService::priorSessionTail($cfg, $prior, $monday) === $prior &&
    MarketDataService::priorSessionTail($cfg, array_slice($prior, 1), $monday) === []);
$api->responses = [[429, '{}', 0, '12'], [200, '{"status":"SUCCESS","data":{"candles":[]}}', 0]];
try {
    $api->historicalMinuteCandles('nse_fo', '22', $asOf);
    checkRuntime('historical 429 exposes Retry-After', false);
} catch (RuntimeException $e) {
    checkRuntime('historical 429 exposes Retry-After', $e->getCode() === 429 && $api->retryDelay(5) === 12);
}
$api->historicalMinuteCandles('bse_fo', '23', $asOf);
checkRuntime('successful history clears the previous Retry-After', $api->retryDelay(5) === 5);
foreach ([[401, '{}', 0], [429, '{}', 0], [0, false, 28], [200, '{"stat":"Not_Ok","stCode":1009}', 0]] as $response) {
    $before = count($api->methods);
    $api->responses = [$response];
    try {
        $api->getQuotes('nse_fo', ['bad']);
        checkRuntime('failed quote returns a safe error', false);
    } catch (RuntimeException $e) {
        checkRuntime('one quote attempt handles ' . ($response[2] ? 'timeout' : $response[0] . ' or broker error'), count($api->methods) === $before + 1);
    }
}

$log = new TradingLogger($cfg, 't', true);
$maskLog = new TradingLogger(array_replace($cfg, ['mpin' => '123456']), 't', true);
$maskLog->decision('audit', ['price' => 123456.7, 'message' => 'credential=123456']);
$audit = json_decode($maskLog->mem[0], true, 512, JSON_THROW_ON_ERROR);
checkRuntime('decision redaction preserves numeric market data and masks credential text',
    $audit['price'] === 123456.7 && $audit['message'] === 'credential=***');
$pnl = new PnLCalculator($cfg);
$ts = strtotime('today 10:30:00');
$riskFile = $cfg['data_folder'] . '/recovery.json';
$risk = new RiskManagementEngine($cfg, $pnl, $riskFile);
$trade = ['segment' => 'nse_fo', 'symbol' => 'NIFTYCE', 'entry_ts' => $ts - 300,
    'index' => 'NIFTY', 'token' => '101', 'entry' => 100, 'qty' => 65, 'sl' => 90,
    'target' => 130, 'expiry' => strtotime('+1 day', $ts), 'exchange' => 'NSE', 'regime' => 'trend',
    'confidence' => .8, 'dir' => 1, 'delta' => .5, 'atr_u' => 1, 'move_u' => 5, 'risk_unit' => 10,
    'peak' => 100, 'activated' => false, 'und_inval' => 23900];
$risk->onEntry($trade);
$exit = $trade + ['exit' => 70, 'ts' => $ts, 'trade_id' => PnLCalculator::tradeId($trade)];
$pnl->record($exit);
$pnl->record($exit);
$recovered = new RiskManagementEngine($cfg, $pnl, $riskFile);
checkRuntime('crash after writing ledger reconciles once and trips loss limit',
    $recovered->st['position'] === null && count($pnl->readLedger($ts)['trades']) === 1 &&
    str_contains($recovered->canEnter($ts, 0)[1], 'daily loss'));
$emptyPnl = new PnLCalculator($cfg, false);
checkRuntime('insufficient capital rejects one exchange lot',
    PositionSizingEngine::size($cfg, 100, 10, 65, 2000, 0, $emptyPnl, 'NSE', 90, $ts)['qty'] === 0);
checkRuntime('old, missing, and future quote timestamps are unavailable',
    !QuoteParser::fresh(QuoteParser::parse(['ltp' => 12, 'lstup_time' => $ts - 31]), $ts, 30) &&
    !QuoteParser::fresh(QuoteParser::parse(['ltp' => 12]), $ts, 30) &&
    !QuoteParser::fresh(QuoteParser::parse(['ltp' => 12, 'lstup_time' => $ts + 1]), $ts, 30));

$telegram = new class(['telegram_token' => '123:dummy', 'telegram_chat_id' => '42']) extends Telegram {
    public array $chat = ['id' => 42, 'type' => 'private'];
    public array $updates = [];
    public array $messages = [];
    protected function call(string $method, array $params, int $timeout = 10): ?array
    {
        if ($method === 'getChat') return ['ok' => true, 'result' => $this->chat];
        if ($method === 'getUpdates') return ['ok' => true, 'result' => $this->updates];
        $this->messages[] = $params['text'];
        return ['ok' => true];
    }
};
checkRuntime('Telegram readiness verifies the configured private chat', $telegram->verifyPrivateChat());
$telegram->chat['type'] = 'group';
checkRuntime('Telegram readiness rejects a group chat', !$telegram->verifyPrivateChat());
$offset = 0;
$message = static fn(int $id, string $type, string $cmd, int $update): array => ['update_id' => $update, 'message' => [
    'chat' => ['id' => $id, 'type' => $type], 'text' => $cmd,
]];
$telegram->updates = [$message(41, 'private', '/kill', 1), $message(42, 'group', '/kill', 2)];
pollTelegramCommands($telegram, $cfg, $pnl, $offset);
checkRuntime('Telegram rejects unauthorized and group commands', !is_file($cfg['data_folder'] . '/KILL') && $offset === 3);
$telegram->updates = [$message(42, 'private', '/kill', 3), $message(42, 'private', '/pause', 4)];
pollTelegramCommands($telegram, $cfg, $pnl, $offset);
checkRuntime('authorized Telegram kill and pause are persisted',
    is_file($cfg['data_folder'] . '/KILL') && is_file($cfg['data_folder'] . '/PAUSE'));
$telegram->updates = [$message(42, 'private', '/unkill', 5), $message(42, 'private', '/resume', 6),
    $message(42, 'private', '/status', 7), $message(42, 'private', '/positions', 8),
    $message(42, 'private', '/why', 9), $message(42, 'private', '/pnl', 10)];
pollTelegramCommands($telegram, $cfg, $pnl, $offset);
checkRuntime('authorized Telegram resumes and serves monitoring commands', !is_file($cfg['data_folder'] . '/KILL')
    && !is_file($cfg['data_folder'] . '/PAUSE') && count($telegram->messages) === 8 && $offset === 11);
$telegram->updates = [$message(42, 'private', '/shutdown', 11)];
pollTelegramCommands($telegram, $cfg, $pnl, $offset);
checkRuntime('Telegram shutdown is disabled for local operation', !is_file($cfg['data_folder'] . '/cloud_shutdown'));
$telegram->updates = [$message(42, 'private', '/shutdown', 12)];
pollTelegramCommands($telegram, array_replace($cfg, ['cloud_shutdown_enabled' => true]), $pnl, $offset);
checkRuntime('authorized cloud shutdown is scoped to today',
    file_get_contents($cfg['data_folder'] . '/cloud_shutdown') === date('Y-m-d'));

$cfg['eng_indices'] = ['NIFTY'];
$cfg['calendar_from'] = $cfg['calendar_through'] = date('Y-m-d');
$cfg['market_holidays'] = [];
checkRuntime('closed launcher releases lock and skips authentication', runPaperSystem(['until' => '00:00:00'], $cfg, $api) === 0);
if (function_exists('proc_open') && (int)date('N') <= 5 && date('H:i:s') < '15:29:30') {
    $fixture = $cfg['csv_folder'] . '/fixture.csv';
    $exp = strtotime('+2 days midnight') - 315511200;
    file_put_contents($fixture, "pSymbol,pTrdSymbol,pSymbolName,pInstType,pOptionType,dStrikePrice;,lExpiryDate,lLotSize,dTickSize,pExchSeg\n"
        . "100,NIFTYFUT,NIFTY,FUTIDX,XX,-1,$exp,65,5,nse_fo\n101,NIFTYCE,NIFTY,OPTIDX,CE,2400000,$exp,65,5,nse_fo\n");
    $state = $cfg['data_folder'];
    $cfgFile = "$state/test-launch.json";
    file_put_contents($cfgFile, json_encode($cfg));
    $child = proc_open([PHP_BINARY, '-d', 'disable_functions=curl_init', __FILE__, '--child', $cfgFile],
        [0 => ['pipe', 'r'], 1 => ['file', "$state/child.out", 'w'], 2 => ['file', "$state/child.err", 'w']], $pipes);
    if (is_resource($child)) {
        fclose($pipes[0]);
        $health = null;
        try {
            for ($i = 0; $i < 50 && proc_get_status($child)['running']; $i++) {
                if (is_file("$state/health.json")) {
                    $health = json_decode((string)@file_get_contents("$state/health.json"), true);
                    if (in_array($health['status'] ?? '', ['waiting for regular session', 'market data available'], true)) break;
                }
                usleep(100000);
            }
            try {
                runPaperSystem(['check' => true], $cfg);
                checkRuntime('second launcher is rejected', false);
            } catch (RuntimeException $e) {
                checkRuntime('second launcher is rejected', str_contains($e->getMessage(), 'trading lock'));
                if (!str_contains($e->getMessage(), 'trading lock')) echo $e->getMessage() . "\n";
            }
            if ($health && runPaperSystem(['stop' => true], $cfg) === 0) {
                for ($i = 0; $i < 80 && proc_get_status($child)['running']; $i++) usleep(100000);
            }
        } catch (RuntimeException $e) {
            echo $e->getMessage() . "\n";
        } finally {
            if (proc_get_status($child)['running']) proc_terminate($child);
            proc_close($child);
        }
        $health = is_file("$state/health.json") ? json_decode((string)file_get_contents("$state/health.json"), true) : [];
        checkRuntime('mock master process accepts cooperative stop and marks stopped', ($health['status'] ?? null) === 'stopped');
        if (($health['status'] ?? null) !== 'stopped') echo file_get_contents("$state/child.err");
        $lock = acquireRuntimeLock($cfg, 'trading');
        fclose($lock);
    } else {
        checkRuntime('mock launcher child could start', false);
    }
} else {
    echo "SKIP active launch fixture outside the supported weekday window\n";
}
exit($failed ? 1 : 0);
