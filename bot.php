<?php
// bot.php
date_default_timezone_set('Asia/Kolkata');
require_once 'KotakNeoAPI.php';

$config = require 'config.php';
$api = new KotakNeoAPI($config);

function roundToTick($price, $tick = 0.05)
{
    return round(round($price / $tick) * $tick, 2);
}

$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL)' : 'LIVE REAL MONEY';
echo "=========================================================\n";
echo "  KOTAK NEO ALGO BOT | MODE: {$modeLabel}\n";
echo "  Date: " . date('d-M-Y') . " | Start Time: " . date('H:i:s') . "\n";
echo "=========================================================\n\n";

try {
    $api->login();
    echo "[" . date('H:i:s') . "] ✅ Login Successful! Server: {$api->baseUrl}\n";
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$stocksSelected = false;
$tradeTakenToday = false; // Ek din mein max 1 trade lock (₹1,500 capital safety)
$rangeData = [];
$eodSummary = [
    'symbol' => 'None',
    'qty'    => 0,
    'entry'  => 0,
    'exit'   => 0,
    'reason' => 'No Breakout Triggered',
    'pnl'    => 0.0
];

while (true) {
     $now = date('H:i:s');

    // Sham 03:15 PM par market band hone se pehle bot ko automatic stop karein
    if ($now >= '15:15:00') {
        echo "[{$now}] 🔔 Market Closing Time (03:15 PM). Stopping Stocks Bot cleanly...\n";
        break;
    }
    $currentTime = date('H:i:s');

    // 1. Subah 09:20:00 AM tak market stabilize hone ka intezar
    if ($currentTime < '09:20:00') {
        sleep(2);
        continue;
    }

    // 2. Stock Selection + Late-Start Recovery Check
    if (!$stocksSelected) {
        echo "\n[{$currentTime}] 🔍 Scanning Top Liquid Gainers...\n";
        try {
            $pickedSymbols = $api->getNifty50TopGainers(
                $config['capital_per_trade'],
                $config['min_gain_percent'],
                $config['max_gain_percent'],
                $config['max_stocks_to_pick']
            );

            if (empty($pickedSymbols)) {
                die("[{$currentTime}] ❌ No suitable stocks found under ₹{$config['capital_per_trade']}. Exiting.\n");
            }

            $tokens = $api->getWatchlistTokens($pickedSymbols);
            echo "[{$currentTime}] 📋 Watchlist Ready: " . implode(', ', array_keys($tokens)) . "\n";

            $isLateStart = ($currentTime >= '09:30:00');
            if ($isLateStart) {
                echo "[{$currentTime}] ⚠️ Late Start Detected! Fetching 09:15-09:30 AM First Candle...\n";
            }

            foreach ($tokens as $symbol => $token) {
                $initHigh = 0;
                $initLow  = PHP_FLOAT_MAX;

                if ($isLateStart) {
                    $firstCandle = $api->getFirst15MinCandle($symbol);
                    if ($firstCandle) {
                        $initHigh = $firstCandle['high'];
                        $initLow  = $firstCandle['low'];
                        echo "   -> {$symbol}: 09:15 High = ₹{$initHigh} | Low = ₹{$initLow}\n";
                    } else {
                        echo "   -> {$symbol}: Could not fetch 09:15 candle, skipped.\n";
                        continue;
                    }
                }

                $rangeData[$symbol] = [
                    'token'       => $token,
                    'high'        => $initHigh,
                    'low'         => $initLow,
                    'traded'      => false,
                    'closed'      => false,
                    'entry'       => 0,
                    'sl'          => 0,
                    'risk_unit'   => 0,
                    'highest_ltp' => 0,
                    'target'      => 0,
                    'qty'         => 0,
                    'sl_order_id' => null
                ];
            }
            $stocksSelected = true;
            echo "\n";
        } catch (Exception $e) {
            echo "[{$currentTime}] Screener Error: " . $e->getMessage() . " | Retrying in 5s...\n";
            sleep(5);
            continue;
        }
    }

    // 3. 3:15 PM par Auto Square-Off & End-of-Day Summary
    if ($currentTime >= '15:15:00') {
        echo "\n[{$currentTime}] 🔔 Market Closing (15:15). Checking open positions...\n";
        foreach ($rangeData as $symbol => &$data) {
            if ($data['traded'] && !$data['closed']) {
                $exitLtp = $api->getLTP($data['token']) ?: $data['entry'];
                if ($data['sl_order_id']) {
                    $api->cancelOrder($data['sl_order_id']);
                }
                $api->placeOrder($symbol, $data['qty'], 'S', 'MKT');

                $pnl = round(($exitLtp - $data['entry']) * $data['qty'], 2);
                $eodSummary = [
                    'symbol' => $symbol,
                    'qty' => $data['qty'],
                    'entry'  => $data['entry'],
                    'exit' => $exitLtp,
                    'reason' => '3:15 PM Auto Square-Off',
                    'pnl' => $pnl
                ];
                $data['closed'] = true;
            }
        }
        break;
    }

    // 4. Live Range Recording, Breakout Entry & Trailing Stop-Loss
    $activeTokens = [];
    foreach ($rangeData as $sym => $d) {
        if (!$d['closed']) $activeTokens[] = $d['token'];
    }
    if (empty($activeTokens)) {
        echo "[" . date('H:i:s') . "] All watchlist stocks closed/completed for today.\n";
        break;
    }

    $livePrices = $api->getBatchLTP($activeTokens);

    foreach ($rangeData as $symbol => &$data) {
        if ($data['closed']) continue;

        $ltp = $livePrices[(string)$data['token']] ?? null;
        if (!$ltp) continue;

        // PHASE A: 09:20 se 09:30 tak Range Recording (Sirf High/Low update hone par log hoga)
        if ($currentTime >= '09:20:00' && $currentTime < '09:30:00') {
            $updated = false;
            if ($ltp > $data['high']) {
                $data['high'] = $ltp;
                $updated = true;
            }
            if ($ltp < $data['low']) {
                $data['low']  = $ltp;
                $updated = true;
            }

            if ($updated) {
                echo "[{$currentTime}] 📊 {$symbol} | LTP: ₹{$ltp} | Range High: ₹{$data['high']} | Low: ₹{$data['low']}\n";
            }
        }

        // PHASE B: 09:30 se 11:15 tak Breakout Entry (Max 1 Trade per day)
        elseif ($currentTime >= '09:30:00' && $currentTime <= '11:15:00' && !$data['traded'] && !$tradeTakenToday) {
            if ($data['high'] > 0 && $ltp > $data['high']) {
                if ($ltp > ($data['high'] * 1.015)) {
                    echo "[{$currentTime}] ⏭️ Skipped {$symbol}: Price ₹{$ltp} already >1.5% above High ₹{$data['high']}.\n";
                    $data['closed'] = true;
                    continue;
                }

                $qty = floor($config['capital_per_trade'] / $ltp);
                if ($qty < 1) $qty = 1;

                $sl = roundToTick($data['low']);
                $riskPerShare = roundToTick($ltp - $sl);
                if ($riskPerShare <= 0) {
                    $riskPerShare = roundToTick($ltp * 0.005);
                    $sl = roundToTick($ltp - $riskPerShare);
                }

                $target = roundToTick($ltp + ($riskPerShare * $config['risk_reward_ratio']));

                echo "\n=========================================================\n";
                echo "[{$currentTime}] 🚀 BREAKOUT TRIGGERED: {$symbol} @ ₹{$ltp}\n";
                echo "   Range High: ₹{$data['high']} | Qty: {$qty} | Capital Used: ₹" . ($qty * $ltp) . "\n";

                $buyRes = $api->placeOrder($symbol, $qty, 'B', 'MKT');
                if (isset($buyRes['nOrdNo'])) {
                    if (!$config['paper_trade']) {
                        usleep(500000);
                        $buyStatus = $api->getOrderStatus($buyRes['nOrdNo']);
                        if ($buyStatus === 'rejected' || $buyStatus === 'cancelled') {
                            echo "[{$currentTime}] ❌ Buy Order Rejected for {$symbol}.\n";
                            $data['closed'] = true;
                            continue;
                        }
                    }

                    $slRes = $api->placeOrder($symbol, $qty, 'S', 'SL-M', '0', $sl);
                    $data['sl_order_id'] = $slRes['nOrdNo'] ?? null;

                    $data['traded']      = true;
                    $tradeTakenToday     = true; // Aaj ke liye 1 trade lock active
                    $data['entry']       = $ltp;
                    $data['highest_ltp'] = $ltp;
                    $data['sl']          = $sl;
                    $data['risk_unit']   = $riskPerShare;
                    $data['target']      = $target;
                    $data['qty']         = $qty;

                    echo "[{$currentTime}] ✅ POSITION OPEN: Entry = ₹{$ltp} | Initial SL = ₹{$sl} | Max Target = ₹{$target}\n";
                    echo "=========================================================\n\n";
                }
            }
        }

        // PHASE C: Trailing Stop-Loss & Target Exit
        elseif ($data['traded'] && !$data['closed']) {
            // Live SL check
            if (!$config['paper_trade'] && $data['sl_order_id']) {
                $slStatus = $api->getOrderStatus($data['sl_order_id']);
                if ($slStatus === 'complete') {
                    $pnl = round(($data['sl'] - $data['entry']) * $data['qty'], 2);
                    echo "\n[{$currentTime}] 🛑 STOP-LOSS HIT on {$symbol} @ ₹{$data['sl']} | Net P&L: ₹{$pnl}\n";
                    $eodSummary = [
                        'symbol' => $symbol,
                        'qty' => $data['qty'],
                        'entry'  => $data['entry'],
                        'exit' => $data['sl'],
                        'reason' => 'Stop-Loss / Trailed SL Hit',
                        'pnl' => $pnl
                    ];
                    $data['closed'] = true;
                    continue;
                }
            }

            // Paper trade SL check
            if ($config['paper_trade'] && $ltp <= $data['sl']) {
                $pnl = round(($data['sl'] - $data['entry']) * $data['qty'], 2);
                $tag = ($pnl >= 0) ? '💰 PROFIT LOCKED (TSL HIT)' : '🛑 INITIAL SL HIT';
                echo "\n[{$currentTime}] {$tag} on {$symbol} @ ₹{$ltp} (Exit SL: ₹{$data['sl']}) | Gross P&L: ₹{$pnl}\n";
                $eodSummary = [
                    'symbol' => $symbol,
                    'qty' => $data['qty'],
                    'entry'  => $data['entry'],
                    'exit' => $data['sl'],
                    'reason' => $tag,
                    'pnl' => $pnl
                ];
                $data['closed'] = true;
                continue;
            }
        }
    }
}
