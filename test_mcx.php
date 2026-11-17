<?php
// test_mcx.php - Live MCX CRUDEOILM 1-Minute Candle Paper Test (Abhi Raat 11:30 PM Tak Chalega)
date_default_timezone_set('Asia/Kolkata');
require_once 'KotakNeoAPI.php';

$config = require 'config.php';
$config['paper_trade'] = true; // Force Paper Trade for safe night test
$api = new KotakNeoAPI($config);

echo "==============================================================\n";
echo "  LIVE MCX CRUDEOILM CANDLE TEST (PAPER TRADING)\n";
echo "==============================================================\n";

$api->login();
echo "[" . date('H:i:s') . "] ✅ Login Successful!\n";

$crude = $api->getMCXCrudeMini();
if (!$crude) die("❌ Active CRUDEOILM contract nahi mila.\n");

echo "[" . date('H:i:s') . "] 🛢️ Active Contract: {$crude['symbol']} (Token: {$crude['token']} | Lot: {$crude['lotSize']})\n\n";

$currentMin = null;
$candle = null;
$position = null;

while (date('H:i:s') < '23:25:00') {
    $ltp = $api->getMCXLTP($crude['token']);
    if (!$ltp) {
        sleep(2);
        continue;
    }

    $minKey = date('H:i');

    if ($currentMin === null) {
        $currentMin = $minKey;
        $candle = ['time' => $minKey, 'open' => $ltp, 'high' => $ltp, 'low' => $ltp, 'close' => $ltp];
        echo "[" . date('H:i:s') . "] 🕯️ Tracking 1-Min Candle [{$minKey}] | Open: ₹{$ltp}\n";
    } elseif ($minKey !== $currentMin) {
        $color = ($candle['close'] >= $candle['open']) ? 'GREEN 🟢' : 'RED 🔴';
        echo "[" . date('H:i:s') . "] 🕯️ CANDLE CLOSED [{$candle['time']}] {$color} | O:{$candle['open']} H:{$candle['high']} L:{$candle['low']} C:{$candle['close']}\n";

        // Simple Live Test Signal: Agar candle strong Green close ho toh BUY, Red close ho toh SELL
        if (!$position) {
            if ($candle['close'] > $candle['open']) {
                $position = ['side' => 'BUY', 'entry' => $ltp, 'sl' => $ltp - 5, 'target' => $ltp + 10];
                echo "   🚀 [PAPER TRADE] BUY {$crude['symbol']} @ ₹{$ltp} | SL: ₹{$position['sl']} | Target: ₹{$position['target']}\n";
            } elseif ($candle['close'] < $candle['open']) {
                $position = ['side' => 'SELL', 'entry' => $ltp, 'sl' => $ltp + 5, 'target' => $ltp - 10];
                echo "   🔻 [PAPER TRADE] SELL {$crude['symbol']} @ ₹{$ltp} | SL: ₹{$position['sl']} | Target: ₹{$position['target']}\n";
            }
        }

        $currentMin = $minKey;
        $candle = ['time' => $minKey, 'open' => $ltp, 'high' => $ltp, 'low' => $ltp, 'close' => $ltp];
    } else {
        if ($ltp > $candle['high']) $candle['high'] = $ltp;
        if ($ltp < $candle['low'])  $candle['low']  = $ltp;
        $candle['close'] = $ltp;
    }

    // Active Position Check
    if ($position) {
        if ($position['side'] === 'BUY' && ($ltp <= $position['sl'] || $ltp >= $position['target'])) {
            $pnl = ($ltp - $position['entry']) * $crude['lotSize'];
            echo "   🏁 [PAPER EXIT BUY] @ ₹{$ltp} | Gross P&L: ₹{$pnl}\n\n";
            $position = null;
        } elseif ($position['side'] === 'SELL' && ($ltp >= $position['sl'] || $ltp <= $position['target'])) {
            $pnl = ($position['entry'] - $ltp) * $crude['lotSize'];
            echo "   🏁 [PAPER EXIT SELL] @ ₹{$ltp} | Gross P&L: ₹{$pnl}\n\n";
            $position = null;
        }
    }

    sleep(2);
}
