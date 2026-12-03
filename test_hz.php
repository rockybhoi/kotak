<?php
// test_hz.php - 10-Second Dry Test for Hero-Zero Strike Scanner
require_once __DIR__ . '/bootstrap.php';

$config = loadConfig();
$diagnosticLock = acquireRuntimeLock($config, 'trading');
$api = new KotakNeoAPI($config);

echo "=====================================================\n";
echo "  TESTING HERO-ZERO EXPIRY STRIKE SCANNER\n";
echo "=====================================================\n";

$api->login();
echo "✅ Login Successful!\n";

$csv = $api->downloadMasterCsv('nse_fo');
$nifty = $api->getNiftyIndexLTP();
if ($csv === null || $nifty === null || $nifty <= 0) {
    fwrite(STDERR, "NIFTY scrip master or price unavailable.\n");
    exit(1);
}
$scan = ['index' => 'NIFTY', 'segment' => 'nse_fo', 'step' => 50, 'csv' => $csv];
echo "📊 Live Nifty Price: {$nifty}\n\n";

echo "🔍 Scanning ₹12 - ₹25 CALL (CE) Strikes...\n";
$ce = $api->getUniversalHeroZeroOption($scan, $nifty, 'CE', 12, 25, $config['hz_max_budget']);
if ($ce) {
    echo "   ✅ FOUND CALL: {$ce['symbol']} | Token: {$ce['token']} | Live LTP: ₹{$ce['ltp']} | Lot: {$ce['lotSize']}\n\n";
} else {
    echo "   ⚠️ No ₹12-₹25 CE strike found right now (Premia might be higher at 11 AM).\n\n";
}

echo "🔍 Scanning ₹12 - ₹25 PUT (PE) Strikes...\n";
$pe = $api->getUniversalHeroZeroOption($scan, $nifty, 'PE', 12, 25, $config['hz_max_budget']);
if ($pe) {
    echo "   ✅ FOUND PUT : {$pe['symbol']} | Token: {$pe['token']} | Live LTP: ₹{$pe['ltp']} | Lot: {$pe['lotSize']}\n\n";
} else {
    echo "   ⚠️ No ₹12-₹25 PE strike found right now (Premia might be higher at 11 AM).\n\n";
}
