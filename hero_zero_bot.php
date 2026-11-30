<?php
// hero_zero_bot.php - Multi-Index Expiry Hero-Zero Bot (12:13 PM Handoff & 03:30 PM Final Stop)
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/KotakNeoAPI.php';

$config = require __DIR__ . '/config.php';
$api = new KotakNeoAPI($config);

$logDir = $config['log_folder'] ?? (__DIR__ . '/logs');
if (!is_dir($logDir)) mkdir($logDir, 0777, true);
$logFile = $logDir . '/hero_zero_' . date('Y-m-d') . '.log';

function logMsg($message, $logFile)
{
    echo $message;
    file_put_contents($logFile, $message, FILE_APPEND);
}

function getHzTradesCountToday($config, $botName)
{
    $logDir = $config['log_folder'] ?? (__DIR__ . '/logs');
    $ledgerFile = "{$logDir}/daily_ledger_" . date('Y-m-d') . ".json";
    if (!file_exists($ledgerFile)) return 0;
    $data = json_decode(file_get_contents($ledgerFile), true);
    $count = 0;
    foreach (($data['trades'] ?? []) as $t) {
        if (($t['bot'] ?? '') === $botName) $count++;
    }
    return $count;
}

function getHzDailyNetPnL($config)
{
    $logDir = $config['log_folder'] ?? (__DIR__ . '/logs');
    $ledgerFile = "{$logDir}/daily_ledger_" . date('Y-m-d') . ".json";
    if (!file_exists($ledgerFile)) return 0.0;
    $data = json_decode(file_get_contents($ledgerFile), true);
    return (float)($data['net_pnl'] ?? 0.0);
}

$isMorningSession = (date('H:i:s') < '12:14:00');
// Expiry options NRML me 03:25 PM tak chalte hain (MIS ho toh 03:14 PM par exit karega)
$isNrml           = (strtoupper($config['fo_product'] ?? 'MIS') === 'NRML');
$afternoonSqOff   = $isNrml ? '15:25:00' : '15:14:00';
$squareOffTime    = $isMorningSession ? '12:12:00' : $afternoonSqOff;
$botStopTime      = $isMorningSession ? '12:13:00' : '15:30:00';
$sessionName      = $isMorningSession ? 'SESSION 1 (MORNING)' : 'SESSION 2 (AFTERNOON)';

try {
    $api->login();
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$expiryCfg = $api->detectTodaysExpiryIndex();
if (!$expiryCfg) {
    logMsg("[" . date('H:i:s') . "] ℹ️ Aaj (" . date('d-M-Y l') . ") kisi bhi Index (NIFTY / SENSEX) ki expiry nahi hai. Bot exit ho raha hai.\n", $logFile);
    exit;
}

$idxName        = $expiryCfg['index'];
$segName        = $expiryCfg['segment'];
$minSpike       = $expiryCfg['spike'];
$maxHzBudget    = (float)($config['hz_max_budget'] ?? 2000);
$maxTrades      = (int)($config['hz_max_trades_day'] ?? 3);
$modeLabel      = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL HERO-ZERO)' : 'LIVE REAL MONEY HERO-ZERO';

$currentMin     = null;
$liveCandle     = null;
$activePos      = null;
$squaredOffDone = false;
$tradesCount    = getHzTradesCountToday($config, 'HERO_ZERO_BOT');

logMsg("=================================================================\n", $logFile);
logMsg("  {$idxName} EXPIRY HERO-ZERO BOT | {$sessionName}\n", $logFile);
logMsg("  Mode: {$modeLabel} | Max Risk/Trade: ₹{$maxHzBudget}\n", $logFile);
logMsg("  Square-Off: {$squareOffTime} | Bot Exit: {$botStopTime} | Date: " . date('d-M-Y l') . "\n", $logFile);
logMsg("=================================================================\n\n", $logFile);
logMsg("[" . date('H:i:s') . "] 🎯 Aaj {$idxName} ({$segName}) ki Expiry hai! Spike Trigger: {$minSpike} pts | Trades Today: {$tradesCount}/{$maxTrades}\n", $logFile);

while (true) {
    $now = date('H:i:s');

    // 1. Session Square-Off Check (12:12 PM Handoff ya 03:14/03:25 PM Expiry Exit)
    if ($now >= $squareOffTime && !$squaredOffDone) {
        logMsg("\n[{$now}] 🔔 Square-Off Time ({$squareOffTime}) Reached. Closing active position...\n", $logFile);
        if ($activePos) {
            $exitLtp = $api->getUniversalOptionLTP($segName, $activePos['token']) ?: $activePos['entry'];
            if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
            $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0', $segName);

            $resPnl = $api->recordTradePnL('HERO_ZERO_BOT', $activePos['symbol'], $segName, $activePos['qty'], $activePos['entry'], $exitLtp);
            $dayNet = getHzDailyNetPnL($config);
            logMsg("🏁 TRADE #{$tradesCount} CLOSED (SQUARE-OFF) | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']} | Day Net: ₹{$dayNet}\n", $logFile);
            $activePos = null;
        }
        $squaredOffDone = true;
        logMsg("[{$now}] ⏳ Standing by until {$botStopTime}...\n", $logFile);
    }

    // 2. Session Stop Time (12:13 PM Handoff ya 03:30 PM Final Market Close)
    if ($now >= $botStopTime) {
        $dayNet = getHzDailyNetPnL($config);
        logMsg("\n=================================================================\n", $logFile);
        logMsg("[{$now}] 🛑 HERO-ZERO BOT STOPPED ({$sessionName})\n", $logFile);
        logMsg("   Hero-Zero Trades Today: {$tradesCount}/{$maxTrades}\n", $logFile);
        logMsg("   Combined Day Net P&L  : ₹{$dayNet}\n", $logFile);
        logMsg("=================================================================\n", $logFile);
        break;
    }

    if ($squaredOffDone) {
        sleep(2);
        continue;
    }

    $indexLtp = $api->getUniversalIndexLTP($expiryCfg);
    if (!$indexLtp) {
        sleep(1);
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

        // Hero-Zero Entry Window: 01:30 PM se 03:05 PM (Session 2)
        if (!$activePos && $tradesCount < $maxTrades && $now >= '13:30:00' && $now <= '15:05:00' && !$api->isDailyLossLimitHit()) {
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
                $minPrem = ($now >= '14:15:00') ? 1.5 : 8.0;
                $maxPrem = 25.0;

                logMsg("[{$now}] ⚡ HERO-ZERO SIGNAL ({$idxName} {$signal})! Scanning ₹{$minPrem}-₹{$maxPrem} strikes (Max Budget ₹{$maxHzBudget})...\n", $logFile);
                $opt = $api->getUniversalHeroZeroOption($expiryCfg, $indexLtp, $signal, $minPrem, $maxPrem, $maxHzBudget);

                if ($opt) {
                    $entryLtp = (float)$opt['ltp'];
                    $qty      = (int)$opt['lotSize'];
                    $sl       = ($entryLtp <= 3.5) ? roundToTick(max(0.25, $entryLtp * 0.50)) : roundToTick($entryLtp * 0.60);
                    $target   = roundToTick($entryLtp * 2.50);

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
                        logMsg("   Contract     : {$opt['symbol']} ({$signal}) | Qty: {$qty}\n", $logFile);
                        logMsg("   Buy Price    : ₹{$entryLtp} (Total Cost: ₹" . round($entryLtp * $qty, 2) . ")\n", $logFile);
                        logMsg("   Initial SL   : ₹{$sl} | Hero Target: ₹{$target}\n", $logFile);
                        logMsg("   Reason       : {$buyReason}\n", $logFile);
                        logMsg("=================================================================\n\n", $logFile);
                    }
                } else {
                    logMsg("[{$now}] ⚠️ No ₹{$minPrem}-₹{$maxPrem} {$signal} strike within ₹{$maxHzBudget} budget.\n", $logFile);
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

            if (!$config['paper_trade'] && $activePos['sl_order_id']) {
                if ($api->getOrderStatus($activePos['sl_order_id']) === 'complete') {
                    $exitPrice  = $optLtp;
                    $exitReason = "🛑 Live SL-M Executed on Exchange @ ₹{$exitPrice}";
                }
            }

            if (!$exitReason && $optLtp <= $activePos['sl']) {
                $exitPrice = $optLtp;
                $exitReason = ($exitPrice >= $activePos['entry'])
                    ? "🔒 Trailing Stop-Loss Hit (Profit Locked @ ₹{$exitPrice})"
                    : "🛡️ Initial Stop-Loss Hit (Risk Protected @ ₹{$exitPrice})";
            } elseif (!$exitReason && $optLtp >= $activePos['target']) {
                if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
                $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0', $segName);
                $exitReason = "🎯 2.5x HERO TARGET HIT @ ₹{$optLtp}!";
            } elseif (!$exitReason && $optLtp > $activePos['highest_ltp']) {
                $activePos['highest_ltp'] = $optLtp;
                $gainPct = (($optLtp - $activePos['entry']) / $activePos['entry']) * 100;

                if ($gainPct >= 20 && !$activePos['cost_locked']) {
                    $noLossSL = roundToTick($activePos['entry'] * 1.05);
                    if ($noLossSL > $activePos['sl'] && $noLossSL < $optLtp) {
                        logMsg("[{$now}] 🔒 [NO-LOSS LOCK] {$activePos['symbol']} +" . round($gainPct, 1) . "% -> SL: ₹{$activePos['sl']} ➔ ₹{$noLossSL}\n", $logFile);
                        if ($activePos['sl_order_id']) {
                            $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $noLossSL, 'SL-M', $segName);
                        }
                        $activePos['sl'] = $noLossSL;
                        $activePos['cost_locked'] = true;
                    }
                } elseif ($activePos['cost_locked']) {
                    $trailGap = max(0.30, $activePos['highest_ltp'] * 0.18);
                    $newSL = roundToTick($activePos['highest_ltp'] - $trailGap);
                    if ($newSL >= ($activePos['sl'] + 0.25) && $newSL < $optLtp) {
                        logMsg("[{$now}] 📈 [FAST TSL] {$activePos['symbol']} @ ₹{$optLtp} -> SL: ₹{$activePos['sl']} ➔ ₹{$newSL}\n", $logFile);
                        if ($activePos['sl_order_id']) {
                            $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $newSL, 'SL-M', $segName);
                        }
                        $activePos['sl'] = $newSL;
                    }
                }
            }

            if ($exitReason) {
                $resPnl = $api->recordTradePnL('HERO_ZERO_BOT', $activePos['symbol'], $segName, $activePos['qty'], $activePos['entry'], $exitPrice);
                $dayNet = getHzDailyNetPnL($config);
                logMsg("\n-----------------------------------------------------------------\n", $logFile);
                logMsg("🏁 TRADE #{$tradesCount} CLOSED | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']} | Day Net: ₹{$dayNet}\n", $logFile);
                logMsg("   Contract     : {$activePos['symbol']} | Entry: ₹{$activePos['entry']} -> Exit: ₹{$exitPrice}\n", $logFile);
                logMsg("   Reason       : {$exitReason}\n", $logFile);
                logMsg("-----------------------------------------------------------------\n\n", $logFile);
                $activePos = null;
            }
        }
        sleep(1);
    } else {
        sleep(1);
    }
}
