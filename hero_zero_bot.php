<?php
// hero_zero_bot.php - Multi-Index Auto-Expiry Hero-Zero Scalping Bot (NIFTY & SENSEX)
date_default_timezone_set('Asia/Kolkata');
require_once 'KotakNeoAPI.php';

$config = require 'config.php';
$api = new KotakNeoAPI($config);

$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) mkdir($logDir, 0777, true);
$logFile = $logDir . '/hero_zero_' . date('Y-m-d') . '.log';

function logMsg($message, $logFile)
{
    echo $message;
    file_put_contents($logFile, $message, FILE_APPEND);
}

function roundToTick($price, $tick = 0.05)
{
    return round(round($price / $tick) * $tick, 2);
}

try {
    $api->login();
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

// AUTO-DETECT TODAY'S EXPIRY INDEX (NIFTY vs SENSEX)
$expiryCfg = $api->detectTodaysExpiryIndex();

if (!$expiryCfg) {
    logMsg("[" . date('H:i:s') . "] ℹ️ Aaj (" . date('d-M-Y l') . ") kisi bhi Index (NIFTY / SENSEX) ki expiry nahi hai. Bot exit ho raha hai.\n", $logFile);
    exit;
}

$idxName = $expiryCfg['index'];
$segName = $expiryCfg['segment'];
$minSpike = $expiryCfg['spike'];
$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL HERO-ZERO)' : 'LIVE REAL MONEY HERO-ZERO';

logMsg("=================================================================\n", $logFile);
logMsg("  {$idxName} EXPIRY HERO-ZERO FAST SCALPING BOT (AUTO-DETECTED)\n", $logFile);
logMsg("  Mode: {$modeLabel} | Date: " . date('d-M-Y l') . "\n", $logFile);
logMsg("=================================================================\n\n", $logFile);
logMsg("[" . date('H:i:s') . "] 🎯 Aaj {$idxName} ({$segName}) ki Expiry hai! Spike Trigger: {$minSpike} pts\n", $logFile);

$currentMin = null;
$liveCandle = null;
$activePos = null;

$tradesCount = 0;
$winsCount   = 0;
$lossCount   = 0;
$netPnl      = 0.0;
$maxTrades   = 3;

while (true) {
    $now = date('H:i:s');

    if ($now >= '15:12:00') {
        logMsg("\n[{$now}] 🔔 Expiry Closing Time (15:12). Closing any active position...\n", $logFile);
        if ($activePos) {
            $exitLtp = $api->getUniversalOptionLTP($segName, $activePos['token']) ?: $activePos['entry'];
            if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
            $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0', $segName);

            $pnl = round(($exitLtp - $activePos['entry']) * $activePos['qty'], 2);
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

    $indexLtp = $api->getUniversalIndexLTP($expiryCfg);
    if (!$indexLtp) {
        sleep(2);
        continue;
    }

    $minKey = date('H:i');
    if ($currentMin === null) {
        $currentMin = $minKey;
        $liveCandle = ['time' => $minKey, 'open' => $indexLtp, 'high' => $indexLtp, 'low' => $indexLtp, 'close' => $indexLtp];
        logMsg("[{$now}] 🕯️ Tracking 1-Min Candle [{$minKey}] | {$idxName}: {$indexLtp}\n", $logFile);
    } elseif ($minKey !== $currentMin) {
        $closedCandle = $liveCandle;
        $move = round($closedCandle['close'] - $closedCandle['open'], 2);
        $color = ($move >= 0) ? 'GREEN 🟢' : 'RED 🔴';

        logMsg("[{$now}] 🕯️ 1M CLOSED [{$closedCandle['time']}] {$color} | O:{$closedCandle['open']} H:{$closedCandle['high']} L:{$closedCandle['low']} C:{$closedCandle['close']} (Move: {$move} pts)\n", $logFile);

        $currentMin = $minKey;
        $liveCandle = ['time' => $minKey, 'open' => $indexLtp, 'high' => $indexLtp, 'low' => $indexLtp, 'close' => $indexLtp];

        if (!$activePos && $tradesCount < $maxTrades && $now >= '13:30:00' && $now <= '15:05:00') {
            $signal = null;
            $buyReason = '';

            if ($move >= $minSpike) {
                $signal = 'CE';
                $buyReason = "{$idxName} Bullish Expiry Spike (+{$move} pts in 1-Min Candle)";
            } elseif ($move <= -$minSpike) {
                $signal = 'PE';
                $buyReason = "{$idxName} Bearish Expiry Breakdown ({$move} pts in 1-Min Candle)";
            }

            if ($signal) {
                $minPrem = ($now >= '14:15:00') ? 1.0 : 10.0;
                $maxPrem = 25.0;

                logMsg("[{$now}] ⚡ HERO-ZERO SIGNAL ({$idxName} {$signal})! Scanning ₹{$minPrem}-₹{$maxPrem} strikes...\n", $logFile);
                $opt = $api->getUniversalHeroZeroOption($expiryCfg, $indexLtp, $signal, $minPrem, $maxPrem);

                if ($opt) {
                    $entryLtp = $opt['ltp'];
                    $qty = $opt['lotSize'];
                    $sl = ($entryLtp <= 3.0) ? roundToTick(max(0.25, $entryLtp * 0.50)) : roundToTick($entryLtp * 0.60);
                    $target = roundToTick($entryLtp * 2.50);

                    $buyRes = $api->placeOrder($opt['symbol'], $qty, 'B', 'MKT', '0', '0', $segName);
                    if (isset($buyRes['nOrdNo'])) {
                        $slRes = $api->placeOrder($opt['symbol'], $qty, 'S', 'SL-M', '0', $sl, $segName);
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
                            'cost_locked' => false,
                            'reason'      => $buyReason,
                            'sl_order_id' => $slRes['nOrdNo'] ?? null
                        ];

                        logMsg("\n=================================================================\n", $logFile);
                        logMsg("🚀 TRADE #{$tradesCount} OPENED ({$idxName} HERO-ZERO BUY)\n", $logFile);
                        logMsg("   Time         : {$now}\n", $logFile);
                        logMsg("   Contract     : {$opt['symbol']} ({$signal}) | Qty: {$qty}\n", $logFile);
                        logMsg("   Buy Price    : ₹{$entryLtp} (Total Cost: ₹" . round($entryLtp * $qty, 2) . ")\n", $logFile);
                        logMsg("   Initial SL   : ₹{$sl} | Hero Target: ₹{$target}\n", $logFile);
                        logMsg("   Kyun Buy Kiya: {$buyReason}\n", $logFile);
                        logMsg("=================================================================\n\n", $logFile);
                    }
                } else {
                    logMsg("[{$now}] ⚠️ No ₹{$minPrem}-₹{$maxPrem} {$signal} strike found right now.\n", $logFile);
                }
            }
        }
    } else {
        if ($indexLtp > $liveCandle['high']) $liveCandle['high'] = $indexLtp;
        if ($indexLtp < $liveCandle['low'])  $liveCandle['low']  = $indexLtp;
        $liveCandle['close'] = $indexLtp;
    }

    if ($activePos) {
        $optLtp = $api->getUniversalOptionLTP($segName, $activePos['token']);
        if ($optLtp) {
            $exitReason = null;
            $exitPrice  = $optLtp;

            if ($optLtp <= $activePos['sl']) {
                $exitPrice = $activePos['sl'];
                $exitReason = ($exitPrice >= $activePos['entry'])
                    ? "🔒 Trailing Stop-Loss Hit (Profit Locked above Buy Price ₹{$activePos['entry']})"
                    : "🛡️ Initial Stop-Loss Hit (Risk Protected at ₹{$activePos['sl']})";
            } elseif ($optLtp >= $activePos['target']) {
                if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
                $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0', $segName);
                $exitReason = "🎯 2.5x HERO TARGET HIT at ₹{$optLtp}!";
            } elseif ($optLtp > $activePos['highest_ltp']) {
                $activePos['highest_ltp'] = $optLtp;
                $gainPct = (($optLtp - $activePos['entry']) / $activePos['entry']) * 100;

                if ($gainPct >= 20 && !$activePos['cost_locked']) {
                    $noLossSL = roundToTick($activePos['entry'] * 1.03);
                    if ($noLossSL > $activePos['sl'] && $noLossSL < $optLtp) {
                        logMsg("[{$now}] 🔒 [NO-LOSS LOCK] {$activePos['symbol']} jumped +" . round($gainPct, 1) . "% (₹{$optLtp}) -> SL locked above Buy Price: ₹{$activePos['sl']} ➔ ₹{$noLossSL}\n", $logFile);
                        if ($activePos['sl_order_id']) {
                            $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $noLossSL);
                        }
                        $activePos['sl'] = $noLossSL;
                        $activePos['cost_locked'] = true;
                    }
                } elseif ($activePos['cost_locked']) {
                    $trailGap = max(0.30, $activePos['highest_ltp'] * 0.18);
                    $newSL = roundToTick($activePos['highest_ltp'] - $trailGap);
                    if ($newSL >= ($activePos['sl'] + 0.25) && $newSL < $optLtp) {
                        logMsg("[{$now}] 📈 [FAST TSL] {$activePos['symbol']} jumped to ₹{$optLtp} -> SL shifted: ₹{$activePos['sl']} ➔ ₹{$newSL}\n", $logFile);
                        if ($activePos['sl_order_id']) {
                            $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $newSL);
                        }
                        $activePos['sl'] = $newSL;
                    }
                }
            }
            if ($exitReason) {
                $pnl = round(($exitPrice - $activePos['entry']) * $activePos['qty'], 2);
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
        sleep(1);
    } else {
        sleep(2);
    }
}
