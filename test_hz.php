<?php
// test_hz.php - 10-Second Dry Test for Hero-Zero Strike Scanner
date_default_timezone_set('Asia/Kolkata');
require_once 'KotakNeoAPI.php';

$config = require 'config.php';
$api = new KotakNeoAPI($config);

echo "=====================================================\n";
echo "  TESTING HERO-ZERO EXPIRY STRIKE SCANNER\n";
echo "=====================================================\n";

$api->login();
echo "✅ Login Successful!\n";

$nifty = $api->getNiftyIndexLTP();
echo "📊 Live Nifty Price: {$nifty}\n\n";

echo "🔍 Scanning ₹12 - ₹25 CALL (CE) Strikes...\n";
$ce = $api->getHeroZeroOption($nifty, 'CE', 12, 25);
if ($ce) {
    echo "   ✅ FOUND CALL: {$ce['symbol']} | Token: {$ce['token']} | Live LTP: ₹{$ce['ltp']} | Lot: {$ce['lotSize']}\n\n";
} else {
    echo "   ⚠️ No ₹12-₹25 CE strike found right now (Premia might be higher at 11 AM).\n\n";
}

echo "🔍 Scanning ₹12 - ₹25 PUT (PE) Strikes...\n";
$pe = $api->getHeroZeroOption($nifty, 'PE', 12, 25);
if ($pe) {
    echo "   ✅ FOUND PUT : {$pe['symbol']} | Token: {$pe['token']} | Live LTP: ₹{$pe['ltp']} | Lot: {$pe['lotSize']}\n\n";
} else {
    echo "   ⚠️ No ₹12-₹25 PE strike found right now (Premia might be higher at 11 AM).\n\n";
}

$f = fopen('csv_files/nse_fo_2026-11-17.csv', 'r');
$h = array_map('trim', fgetcsv($f));
while (($r = fgetcsv($f)) !== false) {
    if (in_array('NIFTY', $r) && (in_array('CE', $r) || in_array('PE', $r))) {
        print_r(array_combine($h, $r));
        break;
    }
}
fclose($f);
