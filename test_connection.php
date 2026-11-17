<?php
// test_connection.php
require_once 'KotakNeoAPI.php';
$config = require 'config.php';

$api = new KotakNeoAPI($config);

echo "1. Testing TOTP & MPIN Login...\n";
try {
    $api->login();
    echo "✅ Login Success!\n";
    echo "Base URL: " . $api->baseUrl . "\n";
    echo "Trading Token: " . substr($api->tradingToken, 0, 15) . "...\n\n";

    echo "2. Testing Scrip Master CSV Download & Token Parser...\n";
    $tokens = $api->getWatchlistTokens($config['watchlist']);
    print_r($tokens);

    echo "\n3. Testing Last Traded Price (LTP) Fetch...\n";
    foreach ($tokens as $sym => $tok) {
        $ltp = $api->getLTP($tok);
        echo "{$sym} ({$tok}) -> Last Closing LTP: {$ltp}\n";
    }
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
}
