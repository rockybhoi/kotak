<?php
// hero_zero_bot.php - Expiry Day Fast Hero-Zero Scalping Bot with Detailed Trade Log & P&L Counter
date_default_timezone_set('Asia/Kolkata');
require_once 'KotakNeoAPI.php';

$config = require 'config.php';
$api = new KotakNeoAPI($config);

// Dedicated Log File Setup
$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) mkdir($logDir, 0777, true);
$logFile = $logDir . '/hero_zero_' . date('Y-m-d') . '.log';

function logMsg(string $message, string $logFile): void
{
    echo $message;
    file_put_contents($logFile, $message, FILE_APPEND);
}

function roundToTick(float $price, float $tick = 0.05): float
{
    return round(round($price / $tick) * $tick, 2);
}

$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL HERO-ZERO)' : 'LIVE REAL MONEY HERO-ZERO';
logMsg("=================================================================\n", $logFile);
logMsg("  NIFTY 50 EXPIRY HERO-ZERO FAST SCALPING BOT\n", $logFile);
logMsg("  Mode: {$modeLabel} | Date: " . date('d-M-Y') . "\n", $logFile);
logMsg("=================================================================\n\n", $logFile);

try {
    $api->login();
    logMsg("[" . date('H:i:s') . "] ✅ Login Successful! Server: {$api->baseUrl}\n", $logFile);
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$currentMin = null;
$liveCandle = null;
$activePos = null;

$tradesCount = 0;
$winsCount   = 0;
$lossCount   = 0;
$netPnl      = 0.0;
$maxTrades   = 3; // Expiry day par max 3 Hero-Zero shots

while (true) {
    $now = date('H:i:s');

    // 1. Sham 03:12 PM par Auto Square-Off
    if ($now >= '15:12:00') {
        logMsg("\n[{$now}] 🔔 Expiry Closing Time (15:12). Closing any active position...\n", $logFile);
        if ($activePos) {
            $exitLtp = $api->getOptionLTP($activePos['token']) ?: $activePos['entry'];
            if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
            $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0');

            $entryPrice = is_numeric($activePos['entry']) ? (float) $activePos['entry'] : 0.0;
            $exitPrice = is_numeric($exitLtp) ? (float) $exitLtp : $entryPrice;
            $quantity = is_numeric($activePos['qty']) ? (int) $activePos['qty'] : 0;
            $pnl = round(($exitPrice - $entryPrice) * $quantity, 2);
            $netPnl += $pnl;
            if ($pnl >= 0) $winsCount++;
            else $lossCount++;

            logMsg("-----------------------------------------------------------------\n", $logFile);
            logMsg("🏁 TRADE #{$tradesCount} CLOSED (EOD AUTO SQUARE-OFF)\n", $logFile);
            logMsg("   Contract     : {$activePos['symbol']}\n", $logFile);
            logMsg("   Buy Price    : ₹{$activePos['entry']} | Sell Price: ₹{$exitLtp} | Qty: {$activePos['qty']}\n", $logFile);
            logMsg("   Exit Reason  : Market Closing Time (03:12 PM Auto Square-Off)\n", $logFile);
            logMsg("   Trade P&L    : ₹{$pnl} | NET DAY P&L: ₹{$netPnl} (Wins: {$winsCount} | Loss: {$lossCount})\n", $logFile);
            logMsg("-----------------------------------------------------------------\n\n", $logFile);
            $activePos = null;
        }
        break;
    }

    // 2. Nifty Live LTP Fetch
    $niftyLtp = $api->getNiftyIndexLTP();
    if (!$niftyLtp) {
        sleep(2);
        continue;
    }

    // 3. 1-Minute Fast Candle Builder
    $minKey = date('H:i');
    if ($currentMin === null) {
        $currentMin = $minKey;
        $liveCandle = ['time' => $minKey, 'open' => $niftyLtp, 'high' => $niftyLtp, 'low' => $niftyLtp, 'close' => $niftyLtp];
        logMsg("[{$now}] 🕯️ Tracking 1-Min Candle [{$minKey}] | Nifty: {$niftyLtp}\n", $logFile);
    } elseif ($minKey !== $currentMin) {
        $closedCandle = $liveCandle;
        $move = round($closedCandle['close'] - $closedCandle['open'], 2);
        $absMove = abs($move);
        $color = ($move >= 0) ? 'GREEN 🟢' : 'RED 🔴';

        logMsg("[{$now}] 🕯️ 1M CLOSED [{$closedCandle['time']}] {$color} | O:{$closedCandle['open']} H:{$closedCandle['high']} L:{$closedCandle['low']} C:{$closedCandle['close']} (Move: {$move} pts)\n", $logFile);

        // Nayi candle start
        $currentMin = $minKey;
        $liveCandle = ['time' => $minKey, 'open' => $niftyLtp, 'high' => $niftyLtp, 'low' => $niftyLtp, 'close' => $niftyLtp];

        // 4. HERO-ZERO ENTRY LOGIC (1:30 PM se 3:05 PM ke beech, 12+ points sudden momentum spike)
        if (!$activePos && $tradesCount < $maxTrades && $now >= '13:30:00' && $now <= '15:05:00') {
            $signal = null;
            $buyReason = '';

            if ($move >= 12) {
                $signal = 'CE';
                $buyReason = "Bullish Expiry Spike (+{$move} pts in 1-Min Candle from {$closedCandle['open']} to {$closedCandle['close']})";
            } elseif ($move <= -12) {
                $signal = 'PE';
                $buyReason = "Bearish Expiry Breakdown ({$move} pts in 1-Min Candle from {$closedCandle['open']} to {$closedCandle['close']})";
            }

            if ($signal) {
                logMsg("[{$now}] ⚡ HERO-ZERO SIGNAL ({$signal})! Scanning ₹12-₹25 expiry strikes...\n", $logFile);
                $opt = $api->getHeroZeroOption($niftyLtp, $signal, 12, 25);

                if ($opt) {
                    $entryLtp = $api->getOptionLTP($opt['token']);
                    if (!$entryLtp) {
                        logMsg("[{$now}] ⚠️ Could not fetch option LTP for {$opt['symbol']}; skipping entry.\n", $logFile);
                        continue;
                    }
                    $qty = $opt['lotSize'];
                    $sl = roundToTick($entryLtp * 0.60);     // 40% Initial Stop-Loss
                    $target = roundToTick($entryLtp * 2.50); // 2.5x Hero Target
                    $totalCost = (float) $entryLtp * (int) $qty;

                    $buyRes = $api->placeOrder($opt['symbol'], $qty, 'B', 'MKT', '0', '0');
                    if (isset($buyRes['nOrdNo'])) {
                        $slRes = $api->placeOrder($opt['symbol'], $qty, 'S', 'SL-M', '0', $sl);
                        $tradesCount++;

                        $activePos = [
                            'symbol'      => $opt['symbol'],
                            'token'       => $opt['token'],
                            'type'        => $signal,
                            'qty'         => $qty,
                            'entry'       => $entryLtp,
                            'highest_ltp' => $entryLtp,
                            'sl'          => $sl,
                            'target'      => $target,
                            'reason'      => $buyReason,
                            'sl_order_id' => $slRes['nOrdNo'] ?? null
                        ];

                        logMsg("\n=================================================================\n", $logFile);
                        logMsg("🚀 TRADE #{$tradesCount} OPENED (HERO-ZERO BUY)\n", $logFile);
                        logMsg("   Time         : {$now}\n", $logFile);
                        logMsg("   Contract     : {$opt['symbol']} ({$signal}) | Qty: {$qty}\n", $logFile);
                        logMsg("   Buy Price    : ₹{$entryLtp} (Total Cost: ₹{$totalCost})\n", $logFile);
                        logMsg("   Initial SL   : ₹{$sl} | Hero Target: ₹{$target}\n", $logFile);
                        logMsg("   Kyun Buy Kiya: {$buyReason}\n", $logFile);
                        logMsg("=================================================================\n\n", $logFile);
                    }
                } else {
                    logMsg("[{$now}] ⚠️ No ₹12-₹25 {$signal} strike found right now, waiting for next setup.\n", $logFile);
                }
            }
        }
    } else {
        if ($niftyLtp > $liveCandle['high']) $liveCandle['high'] = $niftyLtp;
        if ($niftyLtp < $liveCandle['low'])  $liveCandle['low']  = $niftyLtp;
        $liveCandle['close'] = $niftyLtp;
    }

    // 5. FAST 1-SECOND TRAILING STOP-LOSS & TARGET ENGINE
    if ($activePos) {
        $optLtp = $api->getOptionLTP($activePos['token']);
        if ($optLtp) {
            $exitReason = null;
            $exitPrice  = $optLtp;

            // Check Stop-Loss / Trailing SL Hit
            if ($optLtp <= $activePos['sl']) {
                $exitPrice = $activePos['sl'];
                $exitReason = ($exitPrice >= $activePos['entry'])
                    ? "Trailing Stop-Loss Hit (Profit Locked above Buy Price)"
                    : "Initial Stop-Loss Hit (Risk Protected at ₹{$activePos['sl']})";
            }
            // Check 2.5x Hero Target Hit
            elseif ($optLtp >= $activePos['target']) {
                if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
                $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0');
                $exitReason = "🎯 2.5x HERO TARGET HIT at ₹{$optLtp}!";
            }
            // Fast Trailing SL Shift (Har ₹3 option jump par SL upar khiskayein)
            elseif ($optLtp > $activePos['highest_ltp']) {
                $activePos['highest_ltp'] = $optLtp;
                $newSL = roundToTick($activePos['highest_ltp'] - 3.50); // Peak se ₹3.50 peeche trail karega
                if ($newSL >= ($activePos['sl'] + 1.50) && $newSL < $optLtp) {
                    logMsg("[{$now}] 📈 [FAST TSL] {$activePos['symbol']} jumped to ₹{$optLtp} -> SL shifted: ₹{$activePos['sl']} ➔ ₹{$newSL}\n", $logFile);
                    if ($activePos['sl_order_id']) {
                        $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $newSL);
                    }
                    $activePos['sl'] = $newSL;
                }
            }

            if ($exitReason) {
                $entryPrice = is_numeric($activePos['entry']) ? (float) $activePos['entry'] : 0.0;
                $quantity = is_numeric($activePos['qty']) ? (int) $activePos['qty'] : 0;
                $pnl = round(((float) $exitPrice - $entryPrice) * $quantity, 2);
                $netPnl += $pnl;
                if ($pnl >= 0) $winsCount++;
                else $lossCount++;
                $pnlBadge = ($pnl >= 0) ? "🟢 PROFIT: +₹{$pnl}" : "🔴 LOSS: ₹{$pnl}";

                logMsg("\n-----------------------------------------------------------------\n", $logFile);
                logMsg("🏁 TRADE #{$tradesCount} CLOSED | {$pnlBadge}\n", $logFile);
                logMsg("   Time         : {$now}\n", $logFile);
                logMsg("   Contract     : {$activePos['symbol']}\n", $logFile);
                logMsg("   Buy Price    : ₹{$activePos['entry']} -> Sell Price: ₹{$exitPrice} (Max High: ₹{$activePos['highest_ltp']})\n", $logFile);
                logMsg("   Kyun Sell Kiya: {$exitReason}\n", $logFile);
                logMsg("   📊 TOTAL NET P&L: ₹{$netPnl} | Total Trades: {$tradesCount} (Win: {$winsCount} | Loss: {$lossCount})\n", $logFile);
                logMsg("-----------------------------------------------------------------\n\n", $logFile);
                $activePos = null;
            }
        }
        sleep(1); // Active trade mein har 1 second mein super-fast tracking
    } else {
        sleep(2); // Normal candle tracking mein har 2 second
    }
}
