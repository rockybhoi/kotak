<?php
// KotakNeoAPI.php - Multi-Segment (EQ, Index Options, Stock Options, Hero-Zero) Wrapper

if (!function_exists('roundToTick')) {
    function roundToTick($price, $tick = 0.05)
    {
        return round(round($price / $tick) * $tick, 8);
    }
}

require_once __DIR__ . '/src/OrderBroker.php';
require_once __DIR__ . '/src/MarketDataBroker.php';

class KotakNeoAPI implements OrderBroker, MarketDataBroker
{
    private $config;
    private $loginBaseUrl    = 'https://mis.kotaksecurities.com/login/1.0/tradeApiLogin';
    private $validateBaseUrl = 'https://mis.kotaksecurities.com/login/1.0/tradeApiValidate';

    public $tradingToken = '';
    public $tradingSid   = '';
    public $baseUrl      = '';

    private $niftyProxyToken   = null;
    private $niftyProxySegment = 'nse_cm';
    private $activeIndexToken  = null;
    private int $authenticatedAt = 0;
    private ?string $feedUrl = null;
    private float $nextRequestAt = 0;

    public function __construct($config)
    {
        ini_set('zend.exception_ignore_args', '1');
        $this->config = $config;
        if (($config['paper_trade'] ?? null) !== true) throw new RuntimeException('This build is paper-only.');
        $csvDir = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        $logDir = $this->config['log_folder'] ?? (__DIR__ . '/logs');
        if (!is_dir($csvDir)) mkdir($csvDir, 0777, true);
        if (!is_dir($logDir)) mkdir($logDir, 0777, true);
    }

    // 1. Dynamic TOTP Generator
    public function generateTOTP($secret)
    {
        $secret = strtoupper(trim($secret));
        $base32chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        for ($i = 0; $i < strlen($secret); $i++) {
            $val = strpos($base32chars, $secret[$i]);
            if ($val === false) continue;
            $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $key .= chr(bindec(substr($bits, $i, 8)));
        }
        $time = pack('N*', 0) . pack('N*', floor(time() / 30));
        $hash = hash_hmac('sha1', $time, $key, true);
        $offset = ord($hash[19]) & 0xf;

        $otp = (
            ((ord($hash[$offset]) & 0x7f) << 24) |
            ((ord($hash[$offset + 1]) & 0xff) << 16) |
            ((ord($hash[$offset + 2]) & 0xff) << 8) |
            (ord($hash[$offset + 3]) & 0xff)
        ) % 1000000;
        return str_pad($otp, 6, '0', STR_PAD_LEFT);
    }

    // 2. Two-Step TOTP + MPIN Login
    public function login()
    {
        foreach (['access_token', 'mobile_number', 'ucc', 'mpin', 'totp_secret'] as $key) {
            if (empty($this->config[$key])) throw new RuntimeException('Missing credential: ' . $key);
        }
        $stateDir = $this->config['data_folder'] ?? (__DIR__ . '/data');
        $lock = @fopen($stateDir . '/login.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Another authentication is in progress.');
        try {
            return $this->authenticate();
        } finally {
            fclose($lock);
        }
    }

    private function authenticate(): bool
    {
        $totp = $this->generateTOTP($this->config['totp_secret']);

        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];
        $payload = json_encode([
            'mobileNumber' => $this->config['mobile_number'],
            'ucc'          => $this->config['ucc'],
            'totp'         => $totp
        ]);

        $res1 = $this->request('POST', $this->loginBaseUrl, $headers, $payload);
        if (empty($res1['data']['token']) || empty($res1['data']['sid'])) {
            throw new RuntimeException("Kotak TOTP login failed.");
        }

        $headers2 = [
            'Authorization: ' . $this->config['access_token'],
            'neo-fin-key: neotradeapi',
            'sid: ' . $res1['data']['sid'],
            'Auth: ' . $res1['data']['token'],
            'Content-Type: application/json'
        ];
        $payload2 = json_encode(['mpin' => $this->config['mpin']]);

        $res2 = $this->request('POST', $this->validateBaseUrl, $headers2, $payload2);
        if (empty($res2['data']['token']) || empty($res2['data']['sid']) || !$this->validBrokerUrl($res2['data']['baseUrl'] ?? '')) {
            throw new RuntimeException("Kotak MPIN validation failed.");
        }

        $this->tradingToken = $res2['data']['token'];
        $this->tradingSid   = $res2['data']['sid'];
        $this->baseUrl      = rtrim($res2['data']['baseUrl'], '/');
        $feedUrl = $res2['data']['feedUrl'] ?? null;
        $this->feedUrl = is_string($feedUrl) && str_starts_with($feedUrl, 'wss://') &&
            $this->validBrokerUrl('https://' . substr($feedUrl, 6)) ? $feedUrl : null;
        $this->authenticatedAt = time();

        return true;
    }

    public function writeResearchFeedSession($pipe): void
    {
        if (!$this->feedUrl || !$this->tradingSid) throw new RuntimeException('No validated Kotak SFeed session.');
        $data = json_encode(['url' => $this->feedUrl, 'user' => $this->config['ucc'], 'auth' => $this->tradingSid],
            JSON_THROW_ON_ERROR) . "\n";
        if (@fwrite($pipe, $data) !== strlen($data)) throw new RuntimeException('Could not initialize SFeed recorder.');
    }

    public function relogin()
    {
        $this->authenticatedAt = 0;
        $this->tradingToken = $this->tradingSid = $this->baseUrl = '';
        return $this->login();
    }

    public function refreshSessionIfNeeded(): void
    {
        if (time() - $this->authenticatedAt >= (int)($this->config['session_max_age'] ?? 21600)) {
            $this->relogin();
        }
    }

    private function validBrokerUrl($url): bool
    {
        if (!is_string($url)) return false;
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        return ($parts['scheme'] ?? '') === 'https' && str_ends_with($host, '.kotaksecurities.com')
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] === 443);
    }

    // 3. Shared Daily P&L Ledger + Realistic Indian Charges Calculator
    public function recordTradePnL($botName, $symbol, $segment, $qty, $entry, $exit)
    {
        $grossPnl = round(($exit - $entry) * $qty, 2);
        $turnover = ($entry + $exit) * $qty;

        if ($segment === 'nse_cm') {
            // Equity Intraday: ₹0 brokerage (Kotak Trade Free) + STT 0.025% sell + Txn/SEBI/Stamp/GST
            $brokerage = 0.0;
            $stt       = ($exit * $qty) * 0.00025;
            $other     = $turnover * 0.00012;
            $charges   = round($brokerage + $stt + $other, 2);
        } else {
            // F&O Options: ₹20/order (₹40 round-trip) + STT 0.1% sell + Txn + 18% GST + Stamp
            $brokerage = 40.0;
            $stt       = ($exit * $qty) * 0.001;
            $txn       = $turnover * 0.00035;
            $gst       = ($brokerage + $txn) * 0.18;
            $stamp     = ($entry * $qty) * 0.00003;
            $charges   = round($brokerage + $stt + $txn + $gst + $stamp, 2);
        }

        $netPnl = round($grossPnl - $charges, 2);

        $logDir = $this->config['log_folder'] ?? (__DIR__ . '/logs');
        $ledgerFile = "{$logDir}/daily_ledger_" . date('Y-m-d') . ".json";
        $fp = fopen($ledgerFile, 'c+');
        if ($fp && flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            $data = $raw ? json_decode($raw, true) : ['net_pnl' => 0.0, 'gross_pnl' => 0.0, 'charges' => 0.0, 'trades' => []];
            $data['gross_pnl'] = round(($data['gross_pnl'] ?? 0) + $grossPnl, 2);
            $data['charges']   = round(($data['charges'] ?? 0) + $charges, 2);
            $data['net_pnl']   = round(($data['net_pnl'] ?? 0) + $netPnl, 2);
            $data['trades'][]  = [
                'time'    => date('H:i:s'),
                'bot'     => $botName,
                'symbol'  => $symbol,
                'segment' => $segment,
                'qty'     => $qty,
                'entry'   => $entry,
                'exit'    => $exit,
                'gross'   => $grossPnl,
                'charges' => $charges,
                'net'     => $netPnl
            ];
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
        }

        return ['gross' => $grossPnl, 'charges' => $charges, 'net' => $netPnl];
    }

    public function isDailyLossLimitHit()
    {
        $dataDir = $this->config['data_folder'] ?? (__DIR__ . '/data');
        if (is_file($dataDir . '/KILL') || is_file($dataDir . '/PAUSE')) return true;

        $maxLoss = (float)($this->config['max_daily_loss'] ?? 1500);
        $logDir = $this->config['log_folder'] ?? (__DIR__ . '/logs');
        $ledgerFile = "{$logDir}/daily_ledger_" . date('Y-m-d') . ".json";
        if (!file_exists($ledgerFile)) return false;

        $data = json_decode(file_get_contents($ledgerFile), true);
        $netPnl = (float)($data['net_pnl'] ?? 0);
        return ($netPnl <= -$maxLoss);
    }

    // 4. Master CSV Downloader (nse_cm, nse_fo, bse_fo)
    public function downloadMasterCsv($segName)
    {
        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) mkdir($folder, 0777, true);
        $csvFile = "{$folder}/{$segName}_" . date('Y-m-d') . ".csv";

        if ($this->hasMasterHeader($csvFile)) return $csvFile;

        $url = $this->baseUrl . "/script-details/1.0/masterscrip/file-paths";
        $headers = ['Authorization: ' . $this->config['access_token']];
        $res = $this->retryMasterTransport(fn() => $this->request('GET', $url, $headers));
        $paths = $res['data']['filesPaths'] ?? ($res['filesPaths'] ?? []);

        if (!is_array($paths)) throw new RuntimeException('Kotak returned an invalid master-path list.');
        foreach ($paths as $p) {
            if (is_string($p) && preg_match('~(?:^|/)' . preg_quote($segName, '~') . '(?:\.csv|_[^/]+\.csv)$~i', parse_url($p, PHP_URL_PATH) ?? '')) {
                $this->retryMasterTransport(fn() => $this->downloadFileViaCurl($p, $csvFile));
                return $csvFile;
            }
        }
        return null;
    }

    private function retryMasterTransport(callable $read): mixed
    {
        try {
            return $read();
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code !== 0 && ($code < 500 || $code > 599)) throw $e;
            sleep(2);
        }
        return $read();
    }

    private function hasMasterHeader(string $path): bool
    {
        if (!is_file($path) || ($fp = @fopen($path, 'rb')) === false) return false;
        try {
            $header = array_map(static fn($name) => trim((string)$name), fgetcsv($fp, 0, ',', '"', '') ?: []);
            if (isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            return !array_diff(['pSymbol', 'pTrdSymbol', 'pExchSeg'], $header)
                && fgetcsv($fp, 0, ',', '"', '') !== false;
        } finally {
            fclose($fp);
        }
    }

    private function downloadFileViaCurl($fileUrl, $savePath)
    {
        $tmp = $savePath . '.tmp' . getmypid();
        if (parse_url($fileUrl, PHP_URL_SCHEME) !== 'https') throw new RuntimeException('Instrument master URL requires HTTPS.');
        $fp = @fopen($tmp, 'wb');
        if ($fp === false) throw new RuntimeException('Cannot create temporary instrument master.');
        try {
            $ch = curl_init($fileUrl);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
            ]);
            $downloaded = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fp);
            if (!$downloaded || $status !== 200) throw new RuntimeException('Instrument master download failed.', $status);
            if (!$this->hasMasterHeader($tmp) || !@rename($tmp, $savePath)) {
                throw new RuntimeException('Instrument master body was invalid or could not be saved.');
            }
        } finally {
            if (is_resource($fp)) fclose($fp);
            if (is_file($tmp)) @unlink($tmp);
        }
    }

    // 5. Watchlist Token Resolver (nse_cm)
    public function getWatchlistTokens(array $symbols)
    {
        $todayFile = $this->downloadMasterCsv('nse_cm');
        if (!$todayFile) throw new Exception("NSE Cash CSV download failed.");

        $tokens = [];
        $targetSet = array_flip($symbols);

        if (($handle = fopen($todayFile, "r")) !== false) {
            $cleanHeader = array_map('trim', fgetcsv($handle));
            $symbolIdx = array_search('pSymbol', $cleanHeader);
            $trdSymIdx = array_search('pTrdSymbol', $cleanHeader);
            if ($symbolIdx === false || $trdSymIdx === false) {
                $symbolIdx = 0;
                $trdSymIdx = 2;
            }
            while (($row = fgetcsv($handle)) !== false) {
                if (!isset($row[$trdSymIdx], $row[$symbolIdx])) continue;
                $trdSym = trim($row[$trdSymIdx]);
                if (isset($targetSet[$trdSym])) {
                    $tokens[$trdSym] = trim($row[$symbolIdx]);
                }
            }
            fclose($handle);
        }
        return $tokens;
    }

    // 6. Universal LTP Fetch (Any Segment)
    public function getSegmentLTP($segment, $token)
    {
        $quotes = $this->getBatchLTP([$token], $segment);
        return $quotes[(string)$token] ?? null;
    }

    public function getLTP($pSymbol)
    {
        return $this->getSegmentLTP('nse_cm', $pSymbol);
    }

    public function getOptionLTP($token)
    {
        return $this->getSegmentLTP('nse_fo', $token);
    }

    public function getUniversalOptionLTP($segment, $token)
    {
        return $this->getSegmentLTP($segment, $token);
    }

    public function getMCXLTP($token)
    {
        return $this->getSegmentLTP('mcx_fo', $token);
    }

    public function getMCXCrudeMini(): ?array
    {
        $file = $this->downloadMasterCsv('mcx_fo');
        if ($file === null || ($csv = fopen($file, 'r')) === false) return null;

        try {
            $header = fgetcsv($csv);
            if ($header === false) return null;
            $cols = array_flip(array_map('trim', $header));
            $fields = ['pSymbol', 'pTrdSymbol', 'pSymbolName', 'pInstType', 'lExpiryDate', 'lLotSize'];
            if (array_diff($fields, array_keys($cols))) return null;

            $today = strtotime('today');
            $nearest = null;
            while (($row = fgetcsv($csv)) !== false) {
                if (trim($row[$cols['pSymbolName']] ?? '') !== 'CRUDEOILM' ||
                    trim($row[$cols['pInstType']] ?? '') !== 'FUTCOM') continue;

                $expiry = (int)($row[$cols['lExpiryDate']] ?? 0);
                if ($expiry > 0 && $expiry < 1700000000) $expiry += 315532800;
                $token = trim($row[$cols['pSymbol']] ?? '');
                $symbol = trim($row[$cols['pTrdSymbol']] ?? '');
                $lotSize = (int)($row[$cols['lLotSize']] ?? 0);
                if ($expiry < $today || $token === '' || $symbol === '' || $lotSize <= 0) continue;
                if ($nearest === null || $expiry < $nearest['expiry']) {
                    $nearest = ['token' => $token, 'symbol' => $symbol, 'lotSize' => $lotSize, 'expiry' => $expiry];
                }
            }
            return $nearest;
        } finally {
            fclose($csv);
        }
    }

    // 7. Batch LTP Fetch (Multi-Segment Support)
    public function getBatchLTP(array $tokens, $segment = 'nse_cm')
    {
        $ltp = [];
        foreach ($this->getQuotes($segment, $tokens) as $token => $quote) {
            if (isset($quote['ltp']) && is_numeric($quote['ltp'])) $ltp[$token] = (float)$quote['ltp'];
        }
        return $ltp;
    }

    public function historicalMinuteCandles(string $segment, string $token, int $asOf, ?string $sessionDay = null): array
    {
        if (!in_array($segment, ['nse_fo', 'bse_fo'], true) || !ctype_digit($token) || (int)$token <= 0) {
            throw new InvalidArgumentException('Historical futures identifier is invalid.');
        }
        $day = $sessionDay ?? date('Y-m-d', $asOf);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || $day > date('Y-m-d', $asOf)) {
            throw new InvalidArgumentException('Historical session date is invalid.');
        }
        $query = ['neosymbol' => "$segment|$token", 'fromdate' => $day, 'todate' => $day, 'interval' => '1min'];
        $response = $this->request('GET', $this->baseUrl . '/market-data/1.0/historical/details',
            ['Authorization: ' . $this->config['access_token'], 'Content-Type: application/json'], query: $query);
        if (strtolower((string)($response['status'] ?? '')) !== 'success' || ($response['interval'] ?? '1min') !== '1min' ||
            !is_array($response['data']['candles'] ?? null)) {
            throw new RuntimeException('Kotak historical candle response unavailable.', (int)($response['fault']['code'] ?? 0));
        }
        $open = strtotime("$day 09:15:00");
        $end = min($asOf, strtotime("$day 15:30:00"));
        $candles = [];
        foreach ($response['data']['candles'] as $row) {
            if (!is_array($row) || !is_string($row[0] ?? null) ||
                !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:?\d{2})$/D', $row[0])) continue;
            $t = strtotime($row[0]);
            if ($t === false || $t % 60 !== 0 || $t < $open || $t + 60 > $end) continue;
            $prices = array_slice($row, 1, 4);
            if (count($prices) !== 4 || count(array_filter($prices, fn($v) => is_numeric($v) && is_finite((float)$v) && $v > 0)) !== 4) continue;
            [$o, $h, $l, $c] = array_map('floatval', $prices);
            if ($h < max($o, $l, $c) || $l > min($o, $h, $c)) continue;
            $volume = $row[5] ?? null;
            $v = is_numeric($volume) && is_finite((float)$volume) && $volume >= 0 ? (float)$volume : null;
            $candles[$t] = compact('t', 'o', 'h', 'l', 'c', 'v');
        }
        ksort($candles, SORT_NUMERIC);
        return array_values($candles);
    }

    public function retryDelay(int $fallback): int
    {
        return $this->retryAfter ?? $fallback;
    }

    private ?int $retryAfter = null;

    public function getQuotes($segment, array $tokens, $kind = 'ltp'): array
    {
        $quotes = [];
        $headers = ['Authorization: ' . $this->config['access_token'], 'Content-Type: application/json'];
        foreach (array_chunk($tokens, 30) as $chunk) {
            $parts = [];
            foreach ($chunk as $token) $parts[] = rawurlencode($segment) . '|' . rawurlencode((string)$token);
            $url = $this->baseUrl . '/script-details/1.0/quotes/neosymbol/' . implode(',', $parts) . '/' . rawurlencode($kind);
            $response = $this->request('GET', $url, $headers);
            if (($response['stat'] ?? '') === 'Not_Ok') {
                $code = (int)($response['stCode'] ?? 0);
                throw new RuntimeException('Kotak quote request rejected (code ' . $code . ').', $code);
            }
            $items = $response['data'] ?? $response;
            if (!is_array($items)) continue;
            if (isset($items['exchange_token']) || isset($items['instrument_token']) || isset($items['ltp'])) $items = [$items];
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $token = $item['exchange_token'] ?? $item['instrument_token'] ?? null;
                if ($token === null && count($chunk) === 1 && count($items) === 1 && isset($item['ltp'])) $token = $chunk[0];
                if ($token !== null) $quotes[(string)$token] = $item;
            }
        }
        return $quotes;
    }

    // 8. FIXED Multi-Segment Order Placement ('nse_cm', 'nse_fo', 'bse_fo')
    public function placeOrder($tradingSymbol, $qty, $transactionType, $orderType = 'MKT', $price = '0', $triggerPrice = '0', $segment = 'nse_cm')
    {
        $product = ($segment === 'nse_cm') ? 'MIS' : ($this->config['fo_product'] ?? 'MIS');

        if ($this->config['paper_trade']) {
            $fakeId = 'PAPER_' . rand(100000, 999999);
            echo "[PAPER {$segment}] {$transactionType} {$qty} {$tradingSymbol} ({$orderType}/{$product}) | Pr: {$price}, Trig: {$triggerPrice} -> ID: {$fakeId}\n";
            return ['stat' => 'Ok', 'nOrdNo' => $fakeId];
        }

        $url = $this->baseUrl . "/quick/order/rule/ms/place";
        $headers = [
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/x-www-form-urlencoded'
        ];

        $jData = json_encode([
            'am' => 'NO',
            'dq' => '0',
            'es' => $segment,
            'mp' => '0',
            'pc' => $product,
            'pf' => 'N',
            'pr' => (string)$price,
            'pt' => $orderType,
            'qt' => (string)$qty,
            'rt' => 'DAY',
            'tp' => (string)$triggerPrice,
            'ts' => $tradingSymbol,
            'tt' => $transactionType
        ]);

        return $this->request('POST', $url, $headers, 'jData=' . urlencode($jData));
    }

    // 9. Order Status Check
    public function getOrderStatus($orderId)
    {
        if ($this->config['paper_trade']) {
            return 'trigger pending';
        }

        $order = $this->getOrderDetail($orderId);
        return isset($order['ordSt']) ? strtolower(trim((string)$order['ordSt'])) : null;
    }

    public function getFnoLimits(): ?array
    {
        $response = $this->request('POST', $this->baseUrl . '/quick/user/limits', [
            'Auth: ' . $this->tradingToken, 'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi', 'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query(['jData' => json_encode(['seg' => 'FO', 'exch' => 'ALL', 'prod' => $this->config['fo_product']], JSON_THROW_ON_ERROR)]));
        if (($response['stat'] ?? null) !== 'Ok' || (string)($response['stCode'] ?? '') !== '200' ||
            !is_numeric($response['Net'] ?? null) || !is_finite((float)$response['Net'])) return null;
        $cash = $response['NotionalCash'] ?? null;
        return ['net' => (float)$response['Net'], 'notional_cash' => is_numeric($cash) && is_finite((float)$cash) ? (float)$cash : null];
    }

    public function getOrderBook(): ?array
    {
        if (!empty($this->config['paper_trade'])) return [];
        $res = $this->request('GET', $this->baseUrl . '/quick/user/orders', [
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/x-www-form-urlencoded'
        ]);
        if (isset($res['data']) && is_array($res['data'])) return $res['data'];
        return null;
    }

    public function getOrderDetail($orderId): ?array
    {
        $book = $this->getOrderBook();
        if ($book === null) return null;
        foreach ($book as $o) {
            if (isset($o['nOrdNo']) && (string)$o['nOrdNo'] === (string)$orderId) return $o;
        }
        return null;
    }

    // 10. Cancel Pending Order
    public function cancelOrder($orderId)
    {
        if ($this->config['paper_trade']) {
            echo "[PAPER] Cancelled Pending Order ID: {$orderId}\n";
            return ['stat' => 'Ok'];
        }

        $url = $this->baseUrl . "/quick/order/cancel";
        $headers = [
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/x-www-form-urlencoded'
        ];

        $jData = json_encode(['on' => (string)$orderId, 'am' => 'NO']);
        return $this->request('POST', $url, $headers, 'jData=' . urlencode($jData));
    }

    // 11. FIXED Multi-Segment Modify SL Order
    public function modifyOrder($orderId, $tradingSymbol, $qty, $newTriggerPrice, $orderType = 'SL-M', $segment = 'nse_cm', $transactionType = 'S', $price = '0')
    {
        $product = ($segment === 'nse_cm') ? 'MIS' : ($this->config['fo_product'] ?? 'MIS');

        if ($this->config['paper_trade']) {
            echo "[PAPER {$segment}] Modified SL Order {$orderId} -> New SL: ₹{$newTriggerPrice}\n";
            return ['stat' => 'Ok', 'nOrdNo' => $orderId];
        }

        $url = $this->baseUrl . "/quick/order/vr/modify";
        $headers = [
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/x-www-form-urlencoded'
        ];

        $jData = json_encode([
            'tk' => '',
            'mp' => '0',
            'pc' => $product,
            'dd' => 'NA',
            'dq' => '0',
            'vd' => 'DAY',
            'ts' => $tradingSymbol,
            'tt' => $transactionType,
            'pr' => (string)$price,
            'tp' => (string)$newTriggerPrice,
            'qt' => (string)$qty,
            'no' => (string)$orderId,
            'es' => $segment,
            'pt' => $orderType
        ]);

        return $this->request('POST', $url, $headers, 'jData=' . urlencode($jData));
    }

    // 12. HTTP requests are paced. Callers decide whether a failed request may be retried.
    private function request($method, $url, $headers, $body = null, array $query = [])
    {
        if (!$this->validBrokerUrl($url)) throw new RuntimeException('Invalid Kotak API endpoint. Authenticate first.');
        if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $wait = $this->nextRequestAt - microtime(true);
        if ($wait > 0) usleep((int)($wait * 1000000));
        $this->nextRequestAt = microtime(true) + (float)($this->config['min_call_gap'] ?? 0.35);
        $result = $this->sendRequest($method, $url, $headers, $body);
        [$httpCode, $response, $error] = $result;
        $this->retryAfter = null;
        $retry = $result[3] ?? '';
        if ($httpCode === 429 && $retry !== '') {
            $at = ctype_digit($retry) ? null : strtotime($retry);
            $this->retryAfter = ctype_digit($retry) ? (int)$retry : ($at !== false ? max(0, $at - time()) : null);
        }
        if ($error !== 0 || $response === false) throw new RuntimeException("Kotak transport failed (cURL {$error}).");
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException("Kotak returned HTTP {$httpCode}.", $httpCode);
        }
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) throw new RuntimeException('Kotak returned an invalid JSON response.');
        return $decoded;
    }

    protected function sendRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init();
        $retryAfter = '';
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($handle, string $line) use (&$retryAfter): int {
            if (stripos($line, 'HTTP/') === 0) $retryAfter = '';
            if (stripos($line, 'Retry-After:') === 0) $retryAfter = trim(substr($line, 12));
            return strlen($line);
        });
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        $error = curl_errno($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, $response, $error, $retryAfter];
    }

    // 13. Top Liquid Gainers Scanner (With 5x MIS Buying Power Awareness)
    public function getNifty50TopGainers($maxBuyingPower = 7500, $minGain = 0.8, $maxGain = 3.5, $limit = 4)
    {
        $universe = [
            'TATASTEEL-EQ',
            'SBIN-EQ',
            'NTPC-EQ',
            'ONGC-EQ',
            'POWERGRID-EQ',
            'COALINDIA-EQ',
            'ITC-EQ',
            'WIPRO-EQ',
            'HINDALCO-EQ',
            'JSWSTEEL-EQ',
            'BPCL-EQ',
            'TATAMOTORS-EQ',
            'AXISBANK-EQ',
            'ICICIBANK-EQ',
            'BHARTIARTL-EQ',
            'HCLTECH-EQ',
            'INFY-EQ',
            'SUNPHARMA-EQ',
            'ADANIPORTS-EQ',
            'BEL-EQ',
            'RELIANCE-EQ',
            'LT-EQ',
            'M&M-EQ',
            'BAJFINANCE-EQ',
            'TECHM-EQ'
        ];

        $tokenMap = $this->getWatchlistTokens($universe);
        if (empty($tokenMap)) throw new Exception("CSV se universe tokens nahi mile.");

        $queryParts = [];
        $tokenToSymbol = [];
        foreach ($tokenMap as $sym => $tok) {
            $queryParts[] = "nse_cm|{$tok}";
            $tokenToSymbol[$tok] = $sym;
        }

        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode(implode(',', $queryParts)) . "/all";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        $res = $this->request('GET', $url, $headers);
        $quotes = isset($res['data']) ? $res['data'] : (is_array($res) ? $res : []);

        $candidates = [];
        foreach ($quotes as $q) {
            if (!is_array($q)) continue;
            $tok = $q['exchange_token'] ?? ($q['instrument_token'] ?? '');
            $sym = $tokenToSymbol[$tok] ?? ($q['display_symbol'] ?? '');
            if (!$sym) continue;
            if (strpos($sym, '-EQ') === false) $sym .= '-EQ';

            $ltp = (float)($q['ltp'] ?? 0);
            $open = (float)($q['ohlc']['open'] ?? 0);
            $pChange = isset($q['per_change']) ? (float)$q['per_change'] : 0;
            if ($pChange == 0 && isset($q['ohlc']['close']) && (float)$q['ohlc']['close'] > 0) {
                $prevClose = (float)$q['ohlc']['close'];
                $pChange = round((($ltp - $prevClose) / $prevClose) * 100, 2);
            }

            // Green intraday candle (LTP > Open) + fits inside 5x MIS buying power
            if ($ltp > 0 && $ltp <= $maxBuyingPower && $ltp > $open && $pChange >= $minGain && $pChange <= $maxGain) {
                $candidates[] = [
                    'symbol'  => $sym,
                    'ltp'     => $ltp,
                    'pChange' => $pChange
                ];
            }
        }

        usort($candidates, fn($a, $b) => $b['pChange'] <=> $a['pChange']);
        $selected = array_slice($candidates, 0, $limit);

        $symbolsList = [];
        foreach ($selected as $item) {
            echo " -> Selected Momentum Gainer: {$item['symbol']} | LTP: ₹{$item['ltp']} | Gain: +{$item['pChange']}%\n";
            $symbolsList[] = $item['symbol'];
        }

        return $symbolsList;
    }

    // 14. Spot-First Nifty 50 Index LTP (Accurate Strike Selection)
    public function getNiftyIndexLTP()
    {
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        if ($this->niftyProxyToken === null) {
            foreach (['Nifty%2050', '26000'] as $candidate) {
                $testUrl = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/nse_cm%7C{$candidate}/ltp";
                $res = $this->request('GET', $testUrl, $headers);
                if (isset($res[0]['ltp']) && (float)$res[0]['ltp'] > 0) {
                    $this->niftyProxySegment = 'nse_cm';
                    $this->niftyProxyToken = $candidate;
                    return (float)$res[0]['ltp'];
                }
            }

            $futToken = $this->getNiftyCurrentFutureToken();
            if ($futToken) {
                $this->niftyProxySegment = 'nse_fo';
                $this->niftyProxyToken = $futToken;
            }
        }

        if ($this->niftyProxyToken !== null) {
            $sym = ($this->niftyProxySegment === 'nse_cm')
                ? "nse_cm%7C{$this->niftyProxyToken}"
                : rawurlencode("nse_fo|{$this->niftyProxyToken}");
            $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/{$sym}/ltp";
            $res = $this->request('GET', $url, $headers);
            if (isset($res[0]['ltp'])) return (float)$res[0]['ltp'];
        }
        return null;
    }

    private function getNiftyCurrentFutureToken()
    {
        $foCsvFile = $this->downloadMasterCsv('nse_fo');
        if (!$foCsvFile) return null;

        $handle = fopen($foCsvFile, 'r');
        $header = array_map('trim', fgetcsv($handle));
        $colToken  = array_search('pSymbol', $header);
        $colName   = array_search('pSymbolName', $header);
        $colInst   = array_search('pInstType', $header);
        $colExpiry = array_search('lExpiryDate', $header);

        $matches = [];
        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');
        while (($row = fgetcsv($handle)) !== false) {
            if (!isset($row[$colName], $row[$colInst])) continue;
            if (trim($row[$colName]) === 'NIFTY' && trim($row[$colInst]) === 'FUTIDX') {
                $expRaw = (int)$row[$colExpiry];
                $expTs = ($expRaw > 1700000000) ? $expRaw : ($expRaw + 315532800);
                if ($expTs >= $nowTs) {
                    $matches[] = ['token' => trim($row[$colToken]), 'expiry' => $expTs];
                }
            }
        }
        fclose($handle);
        if (empty($matches)) return null;
        usort($matches, fn($a, $b) => $a['expiry'] <=> $b['expiry']);
        return $matches[0]['token'];
    }

    // 15. Budget-Aware Nifty Option Selector (Finds ATM or closest OTM fitting inside ₹8,500 budget)
    public function getBudgetNiftyOption($niftyLtp, $optionType = 'CE', $maxBudget = 8500)
    {
        $strikeStep = 50;
        $atmStrike = (int)(round($niftyLtp / $strikeStep) * $strikeStep);
        $foCsvFile = $this->downloadMasterCsv('nse_fo');
        if (!$foCsvFile) return null;

        // Scan ATM up to 5 strikes OTM so 1 lot always fits inside ₹8,500 budget
        $candidateStrikes = [];
        for ($i = 0; $i <= 5; $i++) {
            $candidateStrikes[] = ($optionType === 'CE') ? ($atmStrike + ($i * 50)) : ($atmStrike - ($i * 50));
        }

        $handle = fopen($foCsvFile, 'r');
        $header = array_map('trim', fgetcsv($handle));
        $colToken   = array_search('pSymbol', $header);
        $colTrdSym  = array_search('pTrdSymbol', $header);
        $colName    = array_search('pSymbolName', $header);
        $colOptType = array_search('pOptionType', $header);
        $colStrike  = array_search('dStrikePrice;', $header) !== false ? array_search('dStrikePrice;', $header) : array_search('dStrikePrice', $header);
        $colExpiry  = array_search('lExpiryDate', $header);
        $colLot     = array_search('lLotSize', $header);

        $byStrike = [];
        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');
        while (($row = fgetcsv($handle)) !== false) {
            if (!isset($row[$colName], $row[$colOptType], $row[$colStrike])) continue;
            if (trim($row[$colName]) === 'NIFTY' && trim($row[$colOptType]) === $optionType) {
                $actualStrike = (int)round((float)$row[$colStrike] / 100);
                if (in_array($actualStrike, $candidateStrikes)) {
                    $expRaw = (int)$row[$colExpiry];
                    $expTs = ($expRaw > 1700000000) ? $expRaw : ($expRaw + 315532800);
                    if ($expTs >= $nowTs) {
                        $byStrike[$actualStrike][] = [
                            'token'   => trim($row[$colToken]),
                            'symbol'  => trim($row[$colTrdSym]),
                            'strike'  => $actualStrike,
                            'type'    => $optionType,
                            'lotSize' => isset($row[$colLot]) ? (int)$row[$colLot] : 75,
                            'expiry'  => $expTs
                        ];
                    }
                }
            }
        }
        fclose($handle);

        $ordered = [];
        $tokens = [];
        foreach ($candidateStrikes as $st) {
            if (!empty($byStrike[$st])) {
                usort($byStrike[$st], fn($a, $b) => $a['expiry'] <=> $b['expiry']);
                $c = $byStrike[$st][0];
                $ordered[] = $c;
                $tokens[] = $c['token'];
            }
        }

        if (empty($tokens)) return null;
        $ltps = $this->getBatchLTP($tokens, 'nse_fo');

        foreach ($ordered as $c) {
            $ltp = $ltps[(string)$c['token']] ?? 0;
            $lotCost = $ltp * $c['lotSize'];
            if ($ltp >= 15 && $lotCost <= $maxBudget) {
                $c['ltp'] = $ltp;
                $c['cost'] = round($lotCost, 2);
                return $c;
            }
        }
        return null;
    }

    // 16. F&O Stock Options Scanner (Picks Liquid Breakout Stock Option fitting <= ₹6,500)
    public function getAffordableStockOption($maxBudget = 6500)
    {
        $foCsvFile = $this->downloadMasterCsv('nse_fo');
        if (!$foCsvFile) return null;

        // Top liquid F&O stocks
        $foStocks = [
            'TATASTEEL',
            'SBIN',
            'NTPC',
            'ONGC',
            'POWERGRID',
            'COALINDIA',
            'ITC',
            'WIPRO',
            'HINDALCO',
            'JSWSTEEL',
            'BPCL',
            'BEL',
            'INFY',
            'ICICIBANK'
        ];

        $eqSymbols = array_map(fn($s) => "{$s}-EQ", $foStocks);
        $eqTokens = $this->getWatchlistTokens($eqSymbols);
        if (empty($eqTokens)) return null;

        $queryParts = [];
        $tokToBase = [];
        foreach ($eqTokens as $sym => $tok) {
            $queryParts[] = "nse_cm|{$tok}";
            $tokToBase[$tok] = str_replace('-EQ', '', $sym);
        }

        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode(implode(',', $queryParts)) . "/all";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];
        $res = $this->request('GET', $url, $headers);
        $quotes = isset($res['data']) ? $res['data'] : (is_array($res) ? $res : []);

        $movers = [];
        foreach ($quotes as $q) {
            if (!is_array($q)) continue;
            $tok = $q['exchange_token'] ?? ($q['instrument_token'] ?? '');
            $base = $tokToBase[$tok] ?? '';
            if (!$base) continue;

            $ltp = (float)($q['ltp'] ?? 0);
            $prevClose = (float)($q['ohlc']['close'] ?? 0);
            if ($ltp <= 0 || $prevClose <= 0) continue;

            $pct = round((($ltp - $prevClose) / $prevClose) * 100, 2);
            if (abs($pct) >= 1.2 && abs($pct) <= 4.0) {
                $movers[] = [
                    'base' => $base,
                    'ltp'  => $ltp,
                    'pct'  => $pct,
                    'type' => ($pct > 0) ? 'CE' : 'PE'
                ];
            }
        }

        if (empty($movers)) return null;
        usort($movers, fn($a, $b) => abs($b['pct']) <=> abs($a['pct']));
        $topMover = $movers[0];

        // Scan nse_fo CSV for nearest monthly expiry option of $topMover
        $h = fopen($foCsvFile, 'r');
        $header = array_map('trim', fgetcsv($h));
        $colToken   = array_search('pSymbol', $header);
        $colTrdSym  = array_search('pTrdSymbol', $header);
        $colName    = array_search('pSymbolName', $header);
        $colInst    = array_search('pInstType', $header);
        $colOptType = array_search('pOptionType', $header);
        $colStrike  = array_search('dStrikePrice;', $header) !== false ? array_search('dStrikePrice;', $header) : array_search('dStrikePrice', $header);
        $colExpiry  = array_search('lExpiryDate', $header);
        $colLot     = array_search('lLotSize', $header);

        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');
        // Block last 4 days before expiry to avoid SEBI physical delivery margin trap
        $safeMinExpiryTs = strtotime(date('Y-m-d') . ' +4 days');
        $contracts = [];

        while (($r = fgetcsv($h)) !== false) {
            if (!isset($r[$colName], $r[$colOptType], $r[$colStrike])) continue;
            if (trim($r[$colName]) === $topMover['base'] && trim($r[$colInst]) === 'OPTSTK' && trim($r[$colOptType]) === $topMover['type']) {
                $expRaw = (int)$r[$colExpiry];
                $expTs = ($expRaw > 1700000000) ? $expRaw : ($expRaw + 315532800);
                if ($expTs >= $safeMinExpiryTs) {
                    $strike = round((float)$r[$colStrike] / 100, 2);
                    // Only ATM or slightly OTM (within 3% of spot)
                    $distPct = ($topMover['type'] === 'CE')
                        ? (($strike - $topMover['ltp']) / $topMover['ltp']) * 100
                        : (($topMover['ltp'] - $strike) / $topMover['ltp']) * 100;

                    if ($distPct >= -0.5 && $distPct <= 3.0) {
                        $contracts[] = [
                            'token'   => trim($r[$colToken]),
                            'symbol'  => trim($r[$colTrdSym]),
                            'base'    => $topMover['base'],
                            'strike'  => $strike,
                            'type'    => $topMover['type'],
                            'lotSize' => (int)($r[$colLot] ?? 0),
                            'expiry'  => $expTs,
                            'dist'    => $distPct,
                            'stkPct'  => $topMover['pct']
                        ];
                    }
                }
            }
        }
        fclose($h);

        if (empty($contracts)) return null;
        usort($contracts, fn($a, $b) => [$a['expiry'], $a['dist']] <=> [$b['expiry'], $b['dist']]);
        $nearestExp = $contracts[0]['expiry'];
        $sameExp = array_filter($contracts, fn($c) => $c['expiry'] === $nearestExp);

        $ltps = $this->getBatchLTP(array_column($sameExp, 'token'), 'nse_fo');
        foreach ($sameExp as $c) {
            $ltp = $ltps[(string)$c['token']] ?? 0;
            $cost = $ltp * $c['lotSize'];
            if ($ltp >= 1.5 && $c['lotSize'] > 0 && $cost <= $maxBudget) {
                $c['ltp'] = $ltp;
                $c['cost'] = round($cost, 2);
                return $c;
            }
        }
        return null;
    }

    // 17. Auto-Detect Today's Expiry Index (NIFTY vs SENSEX)
    public function detectTodaysExpiryIndex()
    {
        $todayStr = date('Y-m-d');
        $todayStart = strtotime($todayStr . ' 00:00:00');
        $todayEnd   = strtotime($todayStr . ' 23:59:59');

        $nseCsv = $this->downloadMasterCsv('nse_fo');
        if ($nseCsv && $this->hasExpiryToday($nseCsv, 'NIFTY', $todayStart, $todayEnd)) {
            return ['index' => 'NIFTY', 'segment' => 'nse_fo', 'spotSeg' => 'nse_cm', 'spotSym' => 'Nifty%2050', 'step' => 50, 'spike' => 12, 'csv' => $nseCsv];
        }

        $bseCsv = $this->downloadMasterCsv('bse_fo');
        if ($bseCsv && $this->hasExpiryToday($bseCsv, 'SENSEX', $todayStart, $todayEnd)) {
            return ['index' => 'SENSEX', 'segment' => 'bse_fo', 'spotSeg' => 'bse_cm', 'spotSym' => 'SENSEX', 'step' => 100, 'spike' => 35, 'csv' => $bseCsv];
        }

        return null;
    }

    private function hasExpiryToday($csvFile, $symbolName, $startTs, $endTs)
    {
        $h = fopen($csvFile, 'r');
        $header = array_map('trim', fgetcsv($h));
        $colName = array_search('pSymbolName', $header);
        $colInst = array_search('pInstType', $header);
        $colExp  = array_search('lExpiryDate', $header);

        while (($r = fgetcsv($h)) !== false) {
            if (!isset($r[$colName], $r[$colExp])) continue;
            if (trim($r[$colName]) === $symbolName && (!isset($r[$colInst]) || in_array(trim($r[$colInst]), ['OPTIDX', 'IO']))) {
                $expRaw = (int)$r[$colExp];
                $expTs = ($expRaw > 1700000000) ? $expRaw : ($expRaw + 315532800);
                if ($expTs >= $startTs && $expTs <= $endTs) {
                    fclose($h);
                    return true;
                }
            }
        }
        fclose($h);
        return false;
    }

    // 18. Universal Index Spot LTP (With Future Fallback)
    public function getUniversalIndexLTP($cfg)
    {
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        if ($this->activeIndexToken === null) {
            // Try Spot Index first
            $spotUrl = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/{$cfg['spotSeg']}%7C{$cfg['spotSym']}/ltp";
            $res = $this->request('GET', $spotUrl, $headers);
            $first = is_array($res) ? reset($res) : null;
            if (isset($first['ltp']) && (float)$first['ltp'] > 0) {
                $this->activeIndexToken = 'SPOT';
                return (float)$first['ltp'];
            }

            // Fallback to Current Future
            $h = fopen($cfg['csv'], 'r');
            $header = array_map('trim', fgetcsv($h));
            $colTok  = array_search('pSymbol', $header);
            $colName = array_search('pSymbolName', $header);
            $colInst = array_search('pInstType', $header);
            $colExp  = array_search('lExpiryDate', $header);
            $nowTs   = strtotime(date('Y-m-d') . ' 00:00:00');
            $futs    = [];

            while (($r = fgetcsv($h)) !== false) {
                if (!isset($r[$colName], $r[$colInst])) continue;
                if (trim($r[$colName]) === $cfg['index'] && in_array(trim($r[$colInst]), ['FUTIDX', 'IF'])) {
                    $expRaw = (int)$r[$colExp];
                    $expTs = ($expRaw > 1700000000) ? $expRaw : ($expRaw + 315532800);
                    if ($expTs >= $nowTs) {
                        $futs[] = ['token' => trim($r[$colTok]), 'expiry' => $expTs];
                    }
                }
            }
            fclose($h);
            if (!empty($futs)) {
                usort($futs, fn($a, $b) => $a['expiry'] <=> $b['expiry']);
                $this->activeIndexToken = $futs[0]['token'];
            }
        }

        if ($this->activeIndexToken === 'SPOT') {
            $spotUrl = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/{$cfg['spotSeg']}%7C{$cfg['spotSym']}/ltp";
            $res = $this->request('GET', $spotUrl, $headers);
            $first = is_array($res) ? reset($res) : null;
            return isset($first['ltp']) ? (float)$first['ltp'] : null;
        }

        if (!$this->activeIndexToken) return null;
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode("{$cfg['segment']}|{$this->activeIndexToken}") . "/ltp";
        $res = $this->request('GET', $url, $headers);
        $firstRes = is_array($res) ? reset($res) : null;
        return isset($firstRes['ltp']) ? (float)$firstRes['ltp'] : null;
    }

    // 19. Budget-Safe Hero-Zero Option Finder (Enforces Max ₹2,000 Lot Cost)
    public function getUniversalHeroZeroOption($cfg, $indexLtp, $optionType = 'CE', $minPrem = 1, $maxPrem = 25, $maxBudget = 2000)
    {
        $step = $cfg['step'];
        $atmStrike = (int)(round($indexLtp / $step) * $step);
        $candidateStrikes = [];
        for ($i = 1; $i <= 18; $i++) {
            $candidateStrikes[] = ($optionType === 'CE') ? ($atmStrike + ($i * $step)) : ($atmStrike - ($i * $step));
        }

        $h = fopen($cfg['csv'], 'r');
        $header = array_map('trim', fgetcsv($h));
        $colToken   = array_search('pSymbol', $header);
        $colTrdSym  = array_search('pTrdSymbol', $header);
        $colName    = array_search('pSymbolName', $header);
        $colOptType = array_search('pOptionType', $header);
        $colStrike  = array_search('dStrikePrice;', $header) !== false ? array_search('dStrikePrice;', $header) : array_search('dStrikePrice', $header);
        $colExpiry  = array_search('lExpiryDate', $header);
        $colLot     = array_search('lLotSize', $header);

        $contractsByStrike = [];
        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');

        while (($r = fgetcsv($h)) !== false) {
            if (!isset($r[$colName], $r[$colOptType], $r[$colStrike])) continue;
            if (trim($r[$colName]) === $cfg['index'] && trim($r[$colOptType]) === $optionType) {
                $actualStrike = (int)round((float)$r[$colStrike] / 100);
                if (in_array($actualStrike, $candidateStrikes)) {
                    $expRaw = (int)$r[$colExpiry];
                    $expTs = ($expRaw > 1700000000) ? $expRaw : ($expRaw + 315532800);
                    if ($expTs >= $nowTs) {
                        $contractsByStrike[$actualStrike][] = [
                            'token'   => trim($r[$colToken]),
                            'symbol'  => trim($r[$colTrdSym]),
                            'strike'  => $actualStrike,
                            'type'    => $optionType,
                            'lotSize' => isset($r[$colLot]) ? (int)$r[$colLot] : ($cfg['index'] === 'NIFTY' ? 75 : 20),
                            'expiry'  => $expTs
                        ];
                    }
                }
            }
        }
        fclose($h);

        $nearestContracts = [];
        $queryParts = [];
        foreach ($candidateStrikes as $st) {
            if (!empty($contractsByStrike[$st])) {
                usort($contractsByStrike[$st], fn($a, $b) => $a['expiry'] <=> $b['expiry']);
                $c = $contractsByStrike[$st][0];
                $tokKey = (string)$c['token'];
                $nearestContracts[$tokKey] = $c;
                $queryParts[] = "{$cfg['segment']}|{$tokKey}";
            }
        }

        if (empty($queryParts)) return null;

        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode(implode(',', $queryParts)) . "/ltp";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];
        $res = $this->request('GET', $url, $headers);
        $items = is_array($res) ? $res : [];

        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $tok = (string)($item['exchange_token'] ?? '');
            $ltp = (float)($item['ltp'] ?? 0);
            if ($tok && isset($nearestContracts[$tok])) {
                $contract = $nearestContracts[$tok];
                $totalCost = $ltp * $contract['lotSize'];
                if ($ltp >= $minPrem && $ltp <= $maxPrem && $totalCost <= $maxBudget) {
                    $contract['ltp'] = $ltp;
                    return $contract;
                }
            }
        }
        return null;
    }
    public function sendDailySummaryTelegram($label = 'DAILY REPORT')
    {
        if (empty($this->config['legacy_paper_strategy'])) return false;
        require_once __DIR__ . '/src/Telegram.php';
        $tg = new Telegram($this->config);
        if (!$tg->enabled()) return false;
        $label = Telegram::esc($label);
        $logDir = $this->config['log_folder'] ?? (__DIR__ . '/logs');
        $file = "{$logDir}/daily_ledger_" . date('Y-m-d') . ".json";
        $d = file_exists($file) ? json_decode((string)file_get_contents($file), true) : null;
        $mode = 'PAPER';
        $msg = "📊 <b>{$label}</b> ({$mode}) " . date('d-M-Y H:i') . "\n";
        if (!is_array($d) || empty($d['trades'])) {
            $msg .= "Aaj koi trade nahi hua.";
        } else {
            $msg .= "Trades: " . count($d['trades']) . " | Gross: ₹" . ($d['gross_pnl'] ?? 0) . " | Charges: ₹" . ($d['charges'] ?? 0) . " | <b>Net: ₹" . ($d['net_pnl'] ?? 0) . "</b>\n";
            foreach (array_slice($d['trades'], -10) as $t) {
                $msg .= "• {$t['time']} {$t['bot']} " . Telegram::esc((string)$t['symbol']) . " net ₹{$t['net']}\n";
            }
        }
        return $tg->send($msg);
    }
}
