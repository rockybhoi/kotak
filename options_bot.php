<?php
// options_bot.php - 5-Minute Candle-by-Candle Nifty 50 Call/Put Algo Bot
date_default_timezone_set('Asia/Kolkata');
require_once 'KotakNeoAPI.php';

$config = require 'config.php';
$api = new KotakNeoAPI($config);

function roundToTick($price, $tick = 0.05)
{
    return round(round($price / $tick) * $tick, 2);
}

// EMA Calculation Helper
function calculateEMA($closes, $period)
{
    $count = count($closes);
    if ($count < $period) return end($closes);
    $k = 2 / ($period + 1);
    $ema = array_sum(array_slice($closes, 0, $period)) / $period;
    for ($i = $period; $i < $count; $i++) {
        $ema = ($closes[$i] * $k) + ($ema * (1 - $k));
    }
    return round($ema, 2);
}

$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL OPTIONS)' : 'LIVE REAL MONEY OPTIONS';
echo "==============================================================\n";
echo "  NIFTY 50 CANDLE-BY-CANDLE OPTIONS BOT (CE / PE)\n";
echo "  Mode: {$modeLabel} | Date: " . date('d-M-Y') . "\n";
echo "==============================================================\n\n";

try {
    $api->login();
    echo "[" . date('H:i:s') . "] ✅ Login Successful! Server: {$api->baseUrl}\n";
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$candles = [];           // Completed 5-min candles
$currentBucket = null;   // Current 5-min time slot (e.g., '09:20')
$liveCandle = null;      // Building candle ['open', 'high', 'low', 'close']

$activePosition = null;  // Active CE/PE trade details
$tradesToday = 0;
$maxTradesPerDay = 2;    // Sideways market protection
$totalPnl = 0.0;

while (true) {
    $currentTime = date('H:i:s');

    // 1. Subah 09:15 AM se pehle wait karein
    if ($currentTime < '09:15:00') {
        sleep(2);
        continue;
    }

    // 2. Sham 03:15 PM par Auto Square-Off & Exit
    if ($currentTime >= '15:15:00') {
        echo "\n[{$currentTime}] 🔔 Market Closing (15:15). Squaring off any open option position...\n";
        if ($activePosition) {
            $exitLtp = $api->getOptionLTP($activePosition['token']) ?: $activePosition['entry'];
            if ($activePosition['sl_order_id']) {
                $api->cancelOrder($activePosition['sl_order_id']);
            }
            $api->placeOrder($activePosition['symbol'], $activePosition['qty'], 'S', 'MKT', '0', '0', 'nse_fo');
            $exitPrice = is_numeric($exitLtp) ? (float)$exitLtp : (float)$activePosition['entry'];
            $pnl = round(($exitPrice - (float)$activePosition['entry']) * (int)$activePosition['qty'], 2);
            $totalPnl += $pnl;
            echo "[{$currentTime}] 🏁 EOD Exit {$activePosition['symbol']} @ ₹{$exitLtp} | Trade P&L: ₹{$pnl}\n";
            $activePosition = null;
        }
        break;
    }

    // 3. Nifty 50 Index ka Live LTP fetch karein
    $niftyLtp = $api->getNiftyIndexLTP();
    if (!$niftyLtp) {
        sleep(2);
        continue;
    }

    // 4. 5-Minute Candle Builder Logic
    $minute = (int)date('i');
    $bucketMinute = floor($minute / 5) * 5;
    $bucketKey = date('H:') . str_pad($bucketMinute, 2, '0', STR_PAD_LEFT);

    if ($currentBucket === null) {
        $currentBucket = $bucketKey;
        $liveCandle = ['time' => $bucketKey, 'open' => $niftyLtp, 'high' => $niftyLtp, 'low' => $niftyLtp, 'close' => $niftyLtp];
        echo "[{$currentTime}] 🕯️ Started tracking 5-Min Candle [{$bucketKey}] | Nifty Open: {$niftyLtp}\n";
    } elseif ($bucketKey !== $currentBucket) {
        // Pichhli 5-minute candle close ho gayi!
        $candles[] = $liveCandle;
        $closes = array_column($candles, 'close');
        $ema9  = calculateEMA($closes, 9);
        $ema21 = calculateEMA($closes, 21);

        $color = ($liveCandle['close'] >= $liveCandle['open']) ? 'GREEN 🟢' : 'RED 🔴';
        echo "\n[{$currentTime}] 🕯️ CANDLE CLOSED [{$liveCandle['time']}] {$color} | O:{$liveCandle['open']} H:{$liveCandle['high']} L:{$liveCandle['low']} C:{$liveCandle['close']} | EMA9:{$ema9} EMA21:{$ema21}\n";

        // Nayi candle shuru karein
        $currentBucket = $bucketKey;
        $liveCandle = ['time' => $bucketKey, 'open' => $niftyLtp, 'high' => $niftyLtp, 'low' => $niftyLtp, 'close' => $niftyLtp];

        // 5. SIGNAL DECISION: Call (CE) ya Put (PE) (Kam se kam 3 candles banne ke baad, 09:30 se 14:45 ke beech)
        if (!$activePosition && $tradesToday < $maxTradesPerDay && count($candles) >= 3 && $currentTime >= '09:30:00' && $currentTime <= '14:45:00') {
            $signal = null;
            $bodySize = abs($liveCandle['close'] - $liveCandle['open']);

            // Last closed candle check karein
            $lastClosed = end($candles);
            $lastBody = abs($lastClosed['close'] - $lastClosed['open']);

            // Bullish Signal -> Buy CALL (CE)
            if ($lastClosed['close'] > $lastClosed['open'] && $lastBody >= 8 && $ema9 > $ema21) {
                $signal = 'CE';
            }
            // Bearish Signal -> Buy PUT (PE)
            elseif ($lastClosed['close'] < $lastClosed['open'] && $lastBody >= 8 && $ema9 < $ema21) {
                $signal = 'PE';
            }

            if ($signal) {
                echo "[{$currentTime}] ⚡ SIGNAL DETECTED: BUY NIFTY {$signal} (Nifty @ {$niftyLtp})!\n";
                try {
                    $opt = $api->getNiftyATMOption($niftyLtp, $signal);
                    if (is_array($opt) && isset($opt['token'], $opt['symbol'], $opt['lotSize'])) {
                        $token = (string) $opt['token'];
                        $optLtp = $api->getOptionLTP($token);

                        if (is_numeric($optLtp) && (float) $optLtp > 10) {
                            $optLtp = (float) $optLtp;
                            $qty = (int) $opt['lotSize']; // 1 Lot
                            $sl = roundToTick($optLtp * 0.85);     // 15% Initial Stop-Loss
                            $target = roundToTick($optLtp * 1.35); // 35% Target

                            echo "   -> Selected Contract: {$opt['symbol']} | Lot Qty: {$qty} | Option LTP: ₹{$optLtp}\n";
                            $buyRes = $api->placeOrder($opt['symbol'], $qty, 'B', 'MKT', '0', '0', 'nse_fo');

                            if (isset($buyRes['nOrdNo'])) {
                                $slRes = $api->placeOrder($opt['symbol'], $qty, 'S', 'SL-M', '0', $sl, 'nse_fo');
                                $activePosition = [
                                    'symbol'      => $opt['symbol'],
                                    'token'       => $token,
                                    'type'        => $signal,
                                    'qty'         => $qty,
                                    'entry'       => $optLtp,
                                    'highest_ltp' => $optLtp,
                                    'sl'          => (float) $sl,
                                    'target'      => (float) $target,
                                    'sl_order_id' => $slRes['nOrdNo'] ?? null
                                ];
                                $tradesToday++;
                                echo "[{$currentTime}] ✅ OPTION POSITION OPEN: {$opt['symbol']} | Entry: ₹{$optLtp} | SL: ₹{$sl} | Target: ₹{$target}\n\n";
                            }
                        }
                    }
                } catch (Exception $e) {
                    echo "[{$currentTime}] Option Selection Error: " . $e->getMessage() . "\n";
                }
            }
        }
    } else {
        // Current 5-minute candle update karein
        if ($niftyLtp > $liveCandle['high']) $liveCandle['high'] = $niftyLtp;
        if ($niftyLtp < $liveCandle['low'])  $liveCandle['low']  = $niftyLtp;
        $liveCandle['close'] = $niftyLtp;
    }

    // 6. Active Option Position ka Trailing Stop-Loss aur Target Manage karein
    if ($activePosition) {
        $optLtp = $api->getOptionLTP((string) $activePosition['token']);
        if (is_numeric($optLtp)) {
            $optLtp = (float) $optLtp;

            // Stop-Loss Hit Check
            if ($optLtp <= (float) $activePosition['sl']) {
                $pnl = round(((float) $activePosition['sl'] - (float) $activePosition['entry']) * (int) $activePosition['qty'], 2);
                $totalPnl += $pnl;
                $tag = ($pnl >= 0) ? '💰 PROFIT LOCKED (TSL)' : '🛑 STOP-LOSS HIT';
                echo "\n[{$currentTime}] {$tag}: {$activePosition['symbol']} @ ₹{$optLtp} (SL: ₹{$activePosition['sl']}) | Trade P&L: ₹{$pnl}\n\n";
                $activePosition = null;
            }
            // Trailing SL Shift (Har 10% option jump par SL upar khiskayein)
            elseif ($optLtp > (float) $activePosition['highest_ltp']) {
                $activePosition['highest_ltp'] = $optLtp;
                $newSL = roundToTick((float) $activePosition['highest_ltp'] * 0.88);
                if ($newSL >= ((float) $activePosition['sl'] + 1.0) && $newSL < $optLtp) {
                    echo "[{$currentTime}] 📈 [OPTION TSL] {$activePosition['symbol']} @ ₹{$optLtp} -> SL shifted: ₹{$activePosition['sl']} ➔ ₹{$newSL}\n";
                    if ($activePosition['sl_order_id']) {
                        $api->modifyOrder($activePosition['sl_order_id'], $activePosition['symbol'], $activePosition['qty'], $newSL);
                    }
                    $activePosition['sl'] = $newSL;
                }
            }

            // Target Hit Check
            if ($activePosition && $optLtp >= (float) $activePosition['target']) {
                if ($activePosition['sl_order_id']) {
                    $api->cancelOrder($activePosition['sl_order_id']);
                }
                $api->placeOrder($activePosition['symbol'], $activePosition['qty'], 'S', 'MKT', '0', '0', 'nse_fo');
                $pnl = round(($optLtp - (float) $activePosition['entry']) * (int) $activePosition['qty'], 2);
                $totalPnl += $pnl;
                echo "\n[{$currentTime}] 🎯 OPTION TARGET HIT: {$activePosition['symbol']} @ ₹{$optLtp} | Trade P&L: ₹{$pnl}\n\n";
                $activePosition = null;
            }
        }
    }

    sleep(2);
}

echo "\n==============================================================\n";
echo "  END OF DAY OPTIONS SUMMARY (" . date('d-M-Y') . ")\n";
echo "  Total Trades Taken : {$tradesToday}\n";
echo "  Total Gross P&L    : ₹{$totalPnl}\n";
