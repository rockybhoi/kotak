<?php
// KotakNeoAPI.php

class KotakNeoAPI
{
    private $config;
    // private $loginBaseUrl    = 'https://mis.kotaksecurities.com/login/1.0/tradeApiLogin';

    private $loginBaseUrl    = 'https://mis.kotaksecurities.com/login/1.0/tradeApiLogin';
    private $validateBaseUrl = 'https://mis.kotaksecurities.com/login/1.0/tradeApiValidate';


    public $tradingToken = '';
    public $tradingSid = '';
    public $baseUrl = '';

    public function __construct($config)
    {
        $this->config = $config;
        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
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

        // FIX: Last byte ($hash[19]) ka offset lena zaroori hai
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
        if (!isset($res1['data']['token'])) {
            throw new Exception("TOTP Login Failed: " . json_encode($res1));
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
        if (!isset($res2['data']['token'])) {
            throw new Exception("MPIN Validate Failed: " . json_encode($res2));
        }

        $this->tradingToken = $res2['data']['token'];
        $this->tradingSid   = $res2['data']['sid'];
        $this->baseUrl      = $res2['data']['baseUrl'];

        return true;
    }

    // 3. Scrip Master CSV Auto-Download & Token Parser
    // 3. Auto-Download CSV & Save inside 'csv_files' folder
    public function getWatchlistTokens(array $symbols)
    {
        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }

        $todayFile = $folder . '/nse_cm_' . date('Y-m-d') . '.csv';

        // Purani CSV files delete karein taaki sirf aaj ki file rahe
        foreach (glob($folder . '/nse_cm_*.csv') as $oldFile) {
            if ($oldFile !== $todayFile) {
                @unlink($oldFile);
            }
        }

        // Agar aaj ki CSV file folder mein nahi hai, toh auto-download karein
        if (!file_exists($todayFile) || filesize($todayFile) < 1000) {
            echo "Fetching Scrip Master CSV link from Kotak API...\n";
            $url = $this->baseUrl . "/script-details/1.0/masterscrip/file-paths";
            $headers = [
                'Authorization: ' . $this->config['access_token'],
                'Content-Type: application/json'
            ];
            $res = $this->request('GET', $url, $headers);

            $csvUrl = null;
            if (isset($res['data']['filesPaths'])) {
                foreach ($res['data']['filesPaths'] as $path) {
                    if (strpos($path, 'nse_cm') !== false) {
                        $csvUrl = $path;
                        break;
                    }
                }
            }

            if (!$csvUrl) {
                throw new Exception("NSE Cash CSV URL nahi mila: " . json_encode($res));
            }

            echo "Auto-downloading CSV into folder: {$todayFile}\n";
            $this->downloadFileViaCurl($csvUrl, $todayFile);
            echo "✅ CSV Successfully Saved!\n";
        } else {
            echo "✅ Using today's saved CSV from folder: {$todayFile}\n";
        }

        // CSV Parse karke watchlist symbols ke tokens (pSymbol) nikalna
        $tokens = [];
        $targetSet = array_flip($symbols);

        if (($handle = fopen($todayFile, "r")) !== false) {
            $header = fgetcsv($handle);
            $cleanHeader = array_map('trim', $header);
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

    // Helper: cURL se direct folder mein file download karne ke liye (WAMP64 SSL Safe)
    private function downloadFileViaCurl($fileUrl, $savePath)
    {
        $fp = fopen($savePath, 'w+');
        if ($fp === false) {
            throw new Exception("File create nahi ho pa rahi: {$savePath}");
        }

        $ch = curl_init($fileUrl);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        curl_exec($ch);
        if (curl_errno($ch)) {
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fp);
            @unlink($savePath);
            throw new Exception("CSV Download cURL Error: " . $err);
        }

        curl_close($ch);
        fclose($fp);
    }


    // 4. Live LTP Fetch karna
    // 4. FIXED Live LTP Fetch (Handles Array & Object JSON formats)
    public function getLTP($pSymbol)
    {
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/nse_cm|{$pSymbol}/ltp";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];
        $res = $this->request('GET', $url, $headers);

        // Case 1: Response array ke andar ho -> [{"ltp": "350.25"}]
        if (isset($res[0]['ltp'])) {
            return (float)$res[0]['ltp'];
        }
        // Case 2: Response 'data' key ke andar ho -> {"data": [{"ltp": "350.25"}]}
        if (isset($res['data'][0]['ltp'])) {
            return (float)$res['data'][0]['ltp'];
        }
        // Case 3: Direct root par ho -> {"ltp": "350.25"}
        if (isset($res['ltp'])) {
            return (float)$res['ltp'];
        }

        // Agar structure alag ho toh debug ke liye print karein
        echo "Raw LTP Response: " . json_encode($res) . "\n";
        return null;
    }


    // 5. Order Place karna
    public function placeOrder($tradingSymbol, $qty, $transactionType, $orderType = 'MKT', $price = '0', $triggerPrice = '0')
    {
        if ($this->config['paper_trade']) {
            $fakeId = 'PAPER_' . rand(100000, 999999);
            echo "[PAPER TRADE] {$transactionType} {$qty} {$tradingSymbol} ({$orderType}) | Pr: {$price}, Trig: {$triggerPrice} -> ID: {$fakeId}\n";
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
            'es' => 'nse_cm',
            'mp' => '0',
            'pc' => 'MIS',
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

    // 6. Order Book Fetch karna aur kisi specific Order ID ka status check karna
    public function getOrderStatus($orderId)
    {
        if ($this->config['paper_trade']) {
            // Paper trade mein assume karte hain ki MKT order 'complete' aur SL order 'trigger pending' hai
            return 'trigger pending';
        }

        $url = $this->baseUrl . "/quick/user/orders";
        $headers = [
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/x-www-form-urlencoded'
        ];

        $res = $this->request('GET', $url, $headers);
        if (isset($res['data']) && is_array($res['data'])) {
            foreach ($res['data'] as $order) {
                if (isset($order['nOrdNo']) && $order['nOrdNo'] == $orderId) {
                    // Status lowercase mein return karein (e.g. 'complete', 'rejected', 'trigger pending', 'open')
                    return strtolower(trim($order['ordSt']));
                }
            }
        }
        return null;
    }

    // 7. Pending Order Cancel karna (Target hit hone par SL cancel karne ke liye)
    public function cancelOrder($orderId)
    {
        if ($this->config['paper_trade']) {
            echo "[PAPER TRADE] Cancelled Pending Order ID: {$orderId}\n";
            return ['stat' => 'Ok'];
        }

        $url = $this->baseUrl . "/quick/order/cancel";
        $headers = [
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/x-www-form-urlencoded'
        ];

        $jData = json_encode([
            'on' => (string)$orderId,
            'am' => 'NO'
        ]);

        return $this->request('POST', $url, $headers, 'jData=' . urlencode($jData));
    }
    // 8. Existing SL-M Order ko Modify karke Trail karna
    public function modifyOrder($orderId, $tradingSymbol, $qty, $newTriggerPrice, $orderType = 'SL-M')
    {
        if ($this->config['paper_trade']) {
            echo "[PAPER TRADE] Modified SL Order ID {$orderId} -> New Trigger SL: {$newTriggerPrice}\n";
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
            'tk' => '',                // Optional token
            'mp' => '0',
            'pc' => 'MIS',
            'dd' => 'NA',
            'dq' => '0',
            'vd' => 'DAY',
            'ts' => $tradingSymbol,
            'tt' => 'S',               // Buy position ka SL Sell hota hai
            'pr' => '0',               // SL-M ke liye price 0
            'tp' => (string)$newTriggerPrice,
            'qt' => (string)$qty,
            'no' => (string)$orderId,  // Purana SL Order ID
            'es' => 'nse_cm',
            'pt' => $orderType
        ]);

        return $this->request('POST', $url, $headers, 'jData=' . urlencode($jData));
    }

    private function request($method, $url, $headers, $body = null)
    {
        $ch = curl_init();
        // echo "Calling URL: [{$url}]\n";

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        // WAMP64 OpenSSL & IPv4 Fix
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        if (curl_errno($ch)) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new Exception("cURL Error: " . $err);
        }
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = json_decode($response, true);
        if ($decoded === null) {
            throw new Exception("HTTP {$httpCode} Raw Response: " . $response);
        }
        return $decoded;
    }
    // 9. NSE Live API se Nifty 50 ke Top Gainers Auto-Fetch & Filter karna
    // 9. Kotak Neo Official Quotes API se Top Gainers Auto-Scan & Select karna (Zero NSE Block!)
    public function getNifty50TopGainers($maxCapital = 1400, $minGain = 1.0, $maxGain = 3.5, $limit = 3)
    {
        echo "Scanning liquid Nifty stocks via Kotak Neo Official Quotes API...\n";

        // Nifty 50 ke high-volume liquid stocks (jo intraday ke liye best hain)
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
            'BEL-EQ'
        ];

        // Aaj ki Kotak CSV se in sabhi stocks ke tokens nikal lein
        $tokenMap = $this->getWatchlistTokens($universe);
        if (empty($tokenMap)) {
            throw new Exception("CSV se universe tokens nahi mile.");
        }

        // Kotak Quotes API se ek hi call (ya batch) mein sabhi ke quotes fetch karein
        // Format: nse_cm|token1,nse_cm|token2,...
        $queryParts = [];
        $tokenToSymbol = [];
        foreach ($tokenMap as $sym => $tok) {
            $queryParts[] = "nse_cm|{$tok}";
            $tokenToSymbol[$tok] = $sym;
        }

        $queryString = implode(',', $queryParts);
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode($queryString) . "/all";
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

            // Token aur Symbol match karein
            $tok = $q['exchange_token'] ?? ($q['instrument_token'] ?? '');
            $sym = $tokenToSymbol[$tok] ?? ($q['display_symbol'] ?? '');
            if (!$sym) continue;
            if (strpos($sym, '-EQ') === false) $sym .= '-EQ';

            $ltp = (float)($q['ltp'] ?? 0);
            // % Change ya OHLC se gain calculate karein
            $pChange = isset($q['per_change']) ? (float)$q['per_change'] : 0;
            if ($pChange == 0 && isset($q['ohlc']['close']) && (float)$q['ohlc']['close'] > 0) {
                $prevClose = (float)$q['ohlc']['close'];
                $pChange = round((($ltp - $prevClose) / $prevClose) * 100, 2);
            }

            if ($ltp > 0 && $ltp <= $maxCapital && $pChange >= $minGain && $pChange <= $maxGain) {
                $candidates[] = [
                    'symbol'  => $sym,
                    'ltp'     => $ltp,
                    'pChange' => $pChange
                ];
            }
        }

        // Highest % Gainer ke hisaab se sort karein
        usort($candidates, function ($a, $b) {
            return $b['pChange'] <=> $a['pChange'];
        });

        $selected = array_slice($candidates, 0, $limit);
        $symbolsList = [];
        foreach ($selected as $item) {
            echo " -> Auto-Selected Top Gainer: {$item['symbol']} | LTP: ₹{$item['ltp']} | Gain: +{$item['pChange']}%\n";
            $symbolsList[] = $item['symbol'];
        }

        // Fallback: Agar market flat ho aur koi stock 1% se upar na gaya ho, toh top 3 affordable liquid stocks chunein
        if (empty($symbolsList)) {
            echo "Market is flat (< {$minGain}% gain). Picking top liquid stocks under ₹{$maxCapital}...\n";
            foreach ($tokenMap as $sym => $tok) {
                $ltp = $this->getLTP($tok);
                if ($ltp > 0 && $ltp <= $maxCapital) {
                    echo " -> Fallback Selected: {$sym} | LTP: ₹{$ltp}\n";
                    $symbolsList[] = $sym;
                    if (count($symbolsList) >= $limit) break;
                }
            }
        }

        return $symbolsList;
    }
    // 10. Late-Start Recovery: Aaj subah 09:15-09:30 AM ki pehli 15-min candle ka High/Low fetch karna
    // 10. FIXED Late-Start Recovery: Aaj subah 09:15-09:30 AM ki pehli 15-min candle fetch karna
    public function getFirst15MinCandle($tradingSymbol)
    {
        $tokens = $this->getWatchlistTokens([$tradingSymbol]);
        if (!isset($tokens[$tradingSymbol])) {
            return null;
        }

        $token = $tokens[$tradingSymbol];
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode("nse_cm|{$token}") . "/all";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        $res = $this->request('GET', $url, $headers);
        $q = $res[0] ?? ($res['data'][0] ?? $res);

        if (isset($q['ohlc']['high'], $q['ohlc']['low']) && (float)$q['ohlc']['high'] > 0) {
            return [
                'high' => round((float)$q['ohlc']['high'], 2),
                'low'  => round((float)$q['ohlc']['low'], 2)
            ];
        }

        return null;
    }
    // 4B. Batch LTP Fetch (Ek hi API call mein sabhi stocks ka LTP - Zero Rate Limit!)
    public function getBatchLTP(array $tokens)
    {
        if (empty($tokens)) return [];

        $parts = [];
        foreach ($tokens as $tok) {
            $parts[] = "nse_cm|{$tok}";
        }
        $queryString = implode(',', $parts);

        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode($queryString) . "/ltp";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        $res = $this->request('GET', $url, $headers);
        $items = isset($res['data']) ? $res['data'] : (is_array($res) ? $res : []);

        $ltpMap = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $tok = $item['exchange_token'] ?? ($item['instrument_token'] ?? null);
            $ltp = $item['ltp'] ?? null;
            if ($tok !== null && $ltp !== null) {
                $ltpMap[(string)$tok] = (float)$ltp;
            }
        }

        return $ltpMap;
    }
    // 11. Nifty 50 Index ka Live LTP fetch karna
    // 11. FIXED: Nifty 50 Index ka Live LTP fetch karna (Kotak Index Format)
    // 11. FIXED: Nifty 50 Index ka Live LTP fetch karna (Official Token: 26000)
    // 11. 100% Foolproof Nifty 50 Price (Tries Nifty 50 Index first, falls back to NIFTY Current Future)
    private $niftyProxyToken = null;
    private $niftyProxySegment = 'nse_cm';

    public function getNiftyIndexLTP()
    {
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        // Pehli baar mein valid Nifty token/symbol auto-detect karein
        if ($this->niftyProxyToken === null) {
            // Try 1: Nifty 50 Index string
            $testUrl = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/nse_cm%7CNifty%2050/ltp";
            $res = $this->request('GET', $testUrl, $headers);
            if (isset($res[0]['ltp']) && (float)$res[0]['ltp'] > 0) {
                $this->niftyProxySegment = 'nse_cm';
                $this->niftyProxyToken = 'Nifty%2050';
                return (float)$res[0]['ltp'];
            }

            // Try 2: Auto-pick current month NIFTY Future from nse_fo CSV (100% Reliable)
            $futToken = $this->getNiftyCurrentFutureToken();
            if ($futToken) {
                $this->niftyProxySegment = 'nse_fo';
                $this->niftyProxyToken = $futToken;
                echo "[" . date('H:i:s') . "] 📌 Using NIFTY Current Future (Token: {$futToken}) for Candle Tracking.\n";
            }
        }

        if ($this->niftyProxyToken !== null) {
            $sym = ($this->niftyProxySegment === 'nse_cm') ? "nse_cm%7C{$this->niftyProxyToken}" : rawurlencode("nse_fo|{$this->niftyProxyToken}");
            $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/{$sym}/ltp";
            $res = $this->request('GET', $url, $headers);
            if (isset($res[0]['ltp'])) {
                return (float)$res[0]['ltp'];
            }
        }

        return null;
    }

    // Helper: nse_fo CSV se current month NIFTY FUTIDX ka token nikalna
    private function getNiftyCurrentFutureToken()
    {
        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) mkdir($folder, 0777, true);
        $foCsvFile = "{$folder}/nse_fo_" . date('Y-m-d') . ".csv";

        if (!file_exists($foCsvFile) || filesize($foCsvFile) < 10000) {
            // Trigger CSV download via getNiftyATMOption
            $this->getNiftyATMOption(24000, 'CE');
        }
        if (!file_exists($foCsvFile)) return null;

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
                $expRaw = isset($row[$colExpiry]) ? (int)$row[$colExpiry] : 0;
                $expTs = ($expRaw > 1000000000) ? $expRaw : ($expRaw + 315532800);
                if ($expTs >= $nowTs) {
                    $matches[] = ['token' => trim($row[$colToken]), 'expiry' => $expTs];
                }
            }
        }
        fclose($handle);
        if (empty($matches)) return null;
        usort($matches, fn($a, $b) => $a['expiry'] <=> $b['expiry']);
        $first = reset($matches);
        return $first['token'];
    }




    // 12. Nifty 50 ke current price se nearest Weekly Expiry ATM Call (CE) ya Put (PE) ka Token & Lot Size nikalna
    // 12. FIXED: Nifty 50 Nearest Weekly Expiry ATM Call (CE) ya Put (PE)
    public function getNiftyATMOption($niftyLtp, $optionType = 'CE')
    {
        $strikeStep = 50;
        $atmStrike = (int)(round($niftyLtp / $strikeStep) * $strikeStep);

        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) mkdir($folder, 0777, true);

        $todayStr = date('Y-m-d');
        $foCsvFile = "{$folder}/nse_fo_{$todayStr}.csv";

        if (!file_exists($foCsvFile) || filesize($foCsvFile) < 10000) {
            $url = $this->baseUrl . "/script-details/1.0/masterscrip/file-paths";
            $headers = [
                'Authorization: ' . $this->config['access_token'],
                'neo-fin-key: neotradeapi'
            ];
            $res = $this->request('GET', $url, $headers);
            $paths = $res['data']['filesPaths'] ?? ($res['filesPaths'] ?? []);

            $foUrl = null;
            foreach ($paths as $p) {
                if (stripos($p, 'nse_fo') !== false) {
                    $foUrl = $p;
                    break;
                }
            }
            if (!$foUrl) throw new Exception("Kotak API se nse_fo CSV link nahi mila.");

            $ch = curl_init($foUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $csvContent = curl_exec($ch);
            curl_close($ch);

            if ($csvContent && strlen($csvContent) > 10000) {
                file_put_contents($foCsvFile, $csvContent);
            }
        }

        $handle = fopen($foCsvFile, 'r');
        $header = array_map('trim', fgetcsv($handle));
        $colToken   = array_search('pSymbol', $header);
        $colTrdSym  = array_search('pTrdSymbol', $header);
        $colName    = array_search('pSymbolName', $header);
        $colOptType = array_search('pOptionType', $header);
        $colStrike  = array_search('dStrikePrice;', $header);
        $colExpiry  = array_search('lExpiryDate', $header);
        $colLot     = array_search('lLotSize', $header);

        $matches = [];
        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');

        while (($row = fgetcsv($handle)) !== false) {
            if (!isset($row[$colName], $row[$colOptType], $row[$colStrike])) continue;
            if (trim($row[$colName]) === 'NIFTY' && trim($row[$colOptType]) === $optionType) {
                $actualStrike = (int)round((float)$row[$colStrike] / 100);
                if ($actualStrike === $atmStrike) {
                    $expTs = (int)$row[$colExpiry] + 315532800; // Kotak 1980-epoch to Unix epoch
                    if ($expTs >= $nowTs) {
                        $matches[] = [
                            'token'   => trim($row[$colToken]),
                            'symbol'  => trim($row[$colTrdSym]),
                            'strike'  => $atmStrike,
                            'type'    => $optionType,
                            'lotSize' => isset($row[$colLot]) ? (int)$row[$colLot] : 65,
                            'expiry'  => $expTs
                        ];
                    }
                }
            }
        }
        fclose($handle);

        if (empty($matches)) return null;
        usort($matches, fn($a, $b) => $a['expiry'] <=> $b['expiry']);
        return reset($matches);
    }

    // 13. Option Contract ka Live LTP fetch karna (nse_fo segment)
    // 13. FIXED: Option Contract ka Live LTP fetch karna (nse_fo segment)
    // 13. FIXED: Option Contract ka Live LTP fetch karna (nse_fo segment)
    public function getOptionLTP($token)
    {
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode("nse_fo|{$token}") . "/ltp";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];

        $res = $this->request('GET', $url, $headers);
        if (isset($res[0]['ltp'])) {
            return (float)$res[0]['ltp'];
        }
        return null;
    }


    // 14. MCX Crude Oil Mini (CRUDEOILM) ka Current Active Contract & Live LTP fetch karna
    public function getMCXCrudeMini()
    {
        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) mkdir($folder, 0777, true);

        $todayStr = date('Y-m-d');
        $mcxCsvFile = "{$folder}/mcx_fo_{$todayStr}.csv";

        if (!file_exists($mcxCsvFile) || filesize($mcxCsvFile) < 10000) {
            $url = $this->baseUrl . "/script-details/1.0/masterscrip/file-paths";
            $headers = [
                'Authorization: ' . $this->config['access_token'],
                'neo-fin-key: neotradeapi'
            ];
            $res = $this->request('GET', $url, $headers);
            $paths = $res['data']['filesPaths'] ?? ($res['filesPaths'] ?? []);

            $mcxUrl = null;
            foreach ($paths as $p) {
                if (stripos($p, 'mcx_fo') !== false) {
                    $mcxUrl = $p;
                    break;
                }
            }

            if (!$mcxUrl) throw new Exception("Kotak API se mcx_fo CSV link nahi mila.");

            echo "Downloading today's MCX Scrip Master CSV...\n";
            $ch = curl_init($mcxUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $csvContent = curl_exec($ch);
            curl_close($ch);

            if ($csvContent && strlen($csvContent) > 10000) {
                file_put_contents($mcxCsvFile, $csvContent);
                echo "✅ MCX CSV Saved!\n";
            } else {
                throw new Exception("MCX CSV download fail ho gaya.");
            }
        }

        $handle = fopen($mcxCsvFile, 'r');
        $header = array_map('trim', fgetcsv($handle));
        $colToken  = array_search('pSymbol', $header);
        $colTrdSym = array_search('pTrdSymbol', $header);
        $colName   = array_search('pSymbolName', $header);
        $colInst   = array_search('pInstType', $header);
        $colExpiry = array_search('lExpiryDate', $header);
        $colLot    = array_search('lLotSize', $header);

        $matches = [];
        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');

        while (($row = fgetcsv($handle)) !== false) {
            if (!isset($row[$colName], $row[$colInst])) continue;
            if (trim($row[$colName]) === 'CRUDEOILM' && trim($row[$colInst]) === 'FUTCOM') {
                $expRaw = isset($row[$colExpiry]) ? (int)$row[$colExpiry] : 0;
                $expTs = ($expRaw > 1000000000) ? $expRaw : ($expRaw + 315532800);
                if ($expTs >= $nowTs) {
                    $matches[] = [
                        'token'   => trim($row[$colToken]),
                        'symbol'  => trim($row[$colTrdSym]),
                        'lotSize' => isset($row[$colLot]) ? (int)$row[$colLot] : 10,
                        'expiry'  => $expTs
                    ];
                }
            }
        }
        fclose($handle);

        if (empty($matches)) return null;
        usort($matches, fn($a, $b) => $a['expiry'] <=> $b['expiry']);
        return $matches[0];
    }

    public function getMCXLTP($token)
    {
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode("mcx_fo|{$token}") . "/ltp";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];
        $res = $this->request('GET', $url, $headers);

        if (isset($res[0]['ltp'])) {
            return (float)$res[0]['ltp'];
        }
        return null;
    }
    // 15. HERO-ZERO STRIKE FINDER: Expiry day par ₹12 se ₹25 premium wala CE ya PE strike dhundhna
    // 15. FIXED: HERO-ZERO STRIKE FINDER (₹12 se ₹25 premium wala CE ya PE strike)
    public function getHeroZeroOption($niftyLtp, $optionType = 'CE', $minPrem = 12, $maxPrem = 25)
    {
        $strikeStep = 50;
        $atmStrike = (int)(round($niftyLtp / $strikeStep) * $strikeStep);

        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        $foCsvFile = "{$folder}/nse_fo_" . date('Y-m-d') . ".csv";

        if (!file_exists($foCsvFile) || filesize($foCsvFile) < 10000) {
            $this->getNiftyATMOption($niftyLtp, $optionType);
        }
        if (!file_exists($foCsvFile)) return null;

        // ATM se lekar 12 strikes OTM (600 pts) tak scan karein
        $candidateStrikes = [];
        for ($i = 0; $i <= 12; $i++) {
            $candidateStrikes[] = ($optionType === 'CE') ? ($atmStrike + ($i * 50)) : ($atmStrike - ($i * 50));
        }

        $handle = fopen($foCsvFile, 'r');
        $header = array_map('trim', fgetcsv($handle));
        $colToken   = array_search('pSymbol', $header);
        $colTrdSym  = array_search('pTrdSymbol', $header);
        $colName    = array_search('pSymbolName', $header);
        $colOptType = array_search('pOptionType', $header);
        $colStrike  = array_search('dStrikePrice;', $header);
        $colExpiry  = array_search('lExpiryDate', $header);
        $colLot     = array_search('lLotSize', $header);

        $contractsByStrike = [];
        $nowTs = strtotime(date('Y-m-d') . ' 00:00:00');

        while (($row = fgetcsv($handle)) !== false) {
            if (!isset($row[$colName], $row[$colOptType], $row[$colStrike])) continue;
            if (trim($row[$colName]) === 'NIFTY' && trim($row[$colOptType]) === $optionType) {
                $actualStrike = (int)round((float)$row[$colStrike] / 100);
                if (in_array($actualStrike, $candidateStrikes)) {
                    $expTs = (int)$row[$colExpiry] + 315532800; // Exact Kotak Epoch Offset
                    if ($expTs >= $nowTs) {
                        $contractsByStrike[$actualStrike][] = [
                            'token'   => trim($row[$colToken]),
                            'symbol'  => trim($row[$colTrdSym]),
                            'strike'  => $actualStrike,
                            'type'    => $optionType,
                            'lotSize' => isset($row[$colLot]) ? (int)$row[$colLot] : 65,
                            'expiry'  => $expTs
                        ];
                    }
                }
            }
        }
        fclose($handle);

        $nearestContracts = [];
        $queryParts = [];
        foreach ($candidateStrikes as $st) {
            $stKey = (int)$st;
            if (!empty($contractsByStrike[$stKey])) {
                usort($contractsByStrike[$stKey], fn($a, $b) => $a['expiry'] <=> $b['expiry']);
                $c = reset($contractsByStrike[$stKey]);
                $tokKey = (string)$c['token'];
                $nearestContracts[$tokKey] = $c;
                $queryParts[] = "nse_fo|" . $tokKey;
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
            if ($tok && isset($nearestContracts[$tok]) && $ltp >= $minPrem && $ltp <= $maxPrem) {
                $contract = $nearestContracts[$tok];
                $contract['ltp'] = $ltp;
                return $contract;
            }
        }

        return null;
    }
    // 16. AUTO-DETECT TODAY'S EXPIRY INDEX (NIFTY vs SENSEX)
    public function detectTodaysExpiryIndex()
    {
        $todayStr = date('Y-m-d');
        $todayStart = strtotime($todayStr . ' 00:00:00');
        $todayEnd   = strtotime($todayStr . ' 23:59:59');

        // 1. Check NIFTY in nse_fo CSV
        $nseCsv = $this->downloadMasterCsv('nse_fo');
        if ($nseCsv && $this->hasExpiryToday($nseCsv, 'NIFTY', 'OPTIDX', $todayStart, $todayEnd)) {
            return ['index' => 'NIFTY', 'segment' => 'nse_fo', 'step' => 50, 'spike' => 12, 'csv' => $nseCsv];
        }

        // 2. Check SENSEX in bse_fo CSV
        $bseCsv = $this->downloadMasterCsv('bse_fo');
        if ($bseCsv && $this->hasExpiryToday($bseCsv, 'SENSEX', 'IO', $todayStart, $todayEnd)) {
            return ['index' => 'SENSEX', 'segment' => 'bse_fo', 'step' => 100, 'spike' => 35, 'csv' => $bseCsv];
        }

        return null; // Aaj kisi ki expiry nahi hai
    }

    private function downloadMasterCsv($segName)
    {
        $folder = $this->config['csv_folder'] ?? (__DIR__ . '/csv_files');
        if (!is_dir($folder)) mkdir($folder, 0777, true);
        $csvFile = "{$folder}/{$segName}_" . date('Y-m-d') . ".csv";

        if (file_exists($csvFile) && filesize($csvFile) > 10000) return $csvFile;

        $url = $this->baseUrl . "/script-details/1.0/masterscrip/file-paths";
        $headers = ['Authorization: ' . $this->config['access_token'], 'neo-fin-key: neotradeapi'];
        $res = $this->request('GET', $url, $headers);
        $paths = $res['data']['filesPaths'] ?? ($res['filesPaths'] ?? []);

        foreach ($paths as $p) {
            if (stripos($p, $segName) !== false) {
                $ch = curl_init($p);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                $data = curl_exec($ch);
                curl_close($ch);
                if ($data && strlen($data) > 10000) {
                    file_put_contents($csvFile, $data);
                    return $csvFile;
                }
            }
        }
        return null;
    }

    private function hasExpiryToday($csvFile, $symbolName, $instType, $startTs, $endTs)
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

    // 17. UNIVERSAL INDEX LTP (NIFTY ya SENSEX Current Future se Exact Live Price)
    private $activeIndexToken = null;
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
                $first = reset($futs);
                $this->activeIndexToken = $first['token'];
            }
        }

        if (!$this->activeIndexToken) return null;
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode("{$cfg['segment']}|{$this->activeIndexToken}") . "/ltp";
        $res = $this->request('GET', $url, $headers);
        $firstRes = is_array($res) ? reset($res) : null;
        return isset($firstRes['ltp']) ? (float)$firstRes['ltp'] : null;
    }

    // 18. UNIVERSAL HERO-ZERO STRIKE FINDER (NIFTY & SENSEX Dono Ke Liye)
    public function getUniversalHeroZeroOption($cfg, $indexLtp, $optionType = 'CE', $minPrem = 1, $maxPrem = 25)
    {
        $step = $cfg['step'];
        $atmStrike = (int)(round($indexLtp / $step) * $step);
        $candidateStrikes = [];
        for ($i = 0; $i <= 15; $i++) {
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
                            'lotSize' => isset($r[$colLot]) ? (int)$r[$colLot] : ($cfg['index'] === 'NIFTY' ? 65 : 20),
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
            $stKey = (int)$st;
            if (!empty($contractsByStrike[$stKey])) {
                usort($contractsByStrike[$stKey], fn($a, $b) => $a['expiry'] <=> $b['expiry']);
                $c = reset($contractsByStrike[$stKey]);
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
            if ($tok && isset($nearestContracts[$tok]) && $ltp >= $minPrem && $ltp <= $maxPrem) {
                $contract = $nearestContracts[$tok];
                $contract['ltp'] = $ltp;
                return $contract;
            }
        }
        return null;
    }

    // 19. UNIVERSAL OPTION LTP (nse_fo ya bse_fo)
    public function getUniversalOptionLTP($segment, $token)
    {
        $url = $this->baseUrl . "/script-details/1.0/quotes/neosymbol/" . rawurlencode("{$segment}|{$token}") . "/ltp";
        $headers = [
            'Authorization: ' . $this->config['access_token'],
            'Auth: ' . $this->tradingToken,
            'Sid: ' . $this->tradingSid,
            'neo-fin-key: neotradeapi',
            'Content-Type: application/json'
        ];
        $res = $this->request('GET', $url, $headers);
        $first = is_array($res) ? reset($res) : null;
        return isset($first['ltp']) ? (float)$first['ltp'] : null;
    }
}
