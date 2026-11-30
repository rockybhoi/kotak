<?php
// options_bot.php - Every-Second (1s) NIFTY Options Scalper (12:13 PM Handoff & 03:30 PM Final Stop)
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/KotakNeoAPI.php';

$config = require __DIR__ . '/config.php';
$api = new KotakNeoAPI($config);

function getOptTradesCountToday($config, $botName)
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

function getOptDailyNetPnL($config)
{
    $logDir = $config['log_folder'] ?? (__DIR__ . '/logs');
    $ledgerFile = "{$logDir}/daily_ledger_" . date('Y-m-d') . ".json";
    if (!file_exists($ledgerFile)) return 0.0;
    $data = json_decode(file_get_contents($ledgerFile), true);
    return (float)($data['net_pnl'] ?? 0.0);
}

$isMorningSession = (date('H:i:s') < '12:14:00');
$squareOffTime    = $isMorningSession ? '12:12:00' : '15:14:00';
$botStopTime      = $isMorningSession ? '12:13:00' : '15:30:00';
$sessionName      = $isMorningSession ? 'SESSION 1 (MORNING)' : 'SESSION 2 (AFTERNOON)';

$maxBudget      = (float)($config['opt_max_budget'] ?? 8500);
$maxTradesToday = (int)($config['opt_max_trades_day'] ?? 4);
$slPct          = (float)($config['opt_sl_pct'] ?? 0.15);
$targetPct      = (float)($config['opt_target_pct'] ?? 0.28);

$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL OPTIONS)' : 'LIVE REAL MONEY OPTIONS';
echo "=================================================================\n";
echo "  NIFTY 50 EVERY-SECOND (1s) OPTIONS SCALPER | {$sessionName}\n";
echo "  Mode: {$modeLabel} | Budget/Trade: ₹{$maxBudget}\n";
echo "  Square-Off: {$squareOffTime} | Bot Exit: {$botStopTime} | Date: " . date('d-M-Y') . "\n";
echo "=================================================================\n\n";

try {
    $api->login();
    echo "[" . date('H:i:s') . "] ✅ Login Successful! Server: {$api->baseUrl}\n";
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$tickHistory    = [];
$samplePriceSum      = 0.0;
$sampleCount      = 0;
$activePosition = null;
$squaredOffDone = false;
$tradesToday    = getOptTradesCountToday($config, 'NIFTY_OPT_BOT');
$lastExitTs     = 0;

echo "[" . date('H:i:s') . "] 📊 Nifty Option Trades Already Taken Today: {$tradesToday}/{$maxTradesToday}\n";

while (true) {
    $currentTime = date('H:i:s');
    $nowTs = time();

    if ($currentTime < '09:16:00') {
        sleep(1);
        continue;
    }

    // 1. Session Square-Off Check (12:12 PM Handoff ya 03:14 PM Final Square-Off)
    if ($currentTime >= $squareOffTime && !$squaredOffDone) {
        echo "\n[{$currentTime}] 🔔 Square-Off Time ({$squareOffTime}) Reached. Closing active option position...\n";
        if ($activePosition) {
            $exitLtp = $api->getOptionLTP($activePosition['token']) ?: $activePosition['entry'];
            if ($activePosition['sl_order_id']) $api->cancelOrder($activePosition['sl_order_id']);
            $api->placeOrder($activePosition['symbol'], $activePosition['qty'], 'S', 'MKT', '0', '0', 'nse_fo');

            $resPnl = $api->recordTradePnL('NIFTY_OPT_BOT', $activePosition['symbol'], 'nse_fo', $activePosition['qty'], $activePosition['entry'], $exitLtp);
            echo "[{$currentTime}] 🏁 Square-Off Exit {$activePosition['symbol']} @ ₹{$exitLtp} | Net P&L: ₹{$resPnl['net']}\n";
            $activePosition = null;
        }
        $squaredOffDone = true;
        echo "[{$currentTime}] ⏳ Positions Squared Off. Standing by until {$botStopTime}...\n";
    }

    // 2. Session Stop Time (12:13 PM Handoff ya 03:30 PM Final Market Close)
    if ($currentTime >= $botStopTime) {
        $dayNet = getOptDailyNetPnL($config);
        echo "\n=================================================================\n";
        echo "[{$currentTime}] 🛑 NIFTY OPTIONS BOT STOPPED ({$sessionName})\n";
        echo "   Option Trades Today : {$tradesToday}/{$maxTradesToday}\n";
        echo "   Combined Day Net P&L: ₹{$dayNet}\n";
        echo "=================================================================\n";
        break;
    }

    if ($squaredOffDone) {
        sleep(2);
        continue;
    }

    // 3. Fetch Live Nifty Index LTP Every 1 Second
    $niftyLtp = $api->getNiftyIndexLTP();
    if (!$niftyLtp) {
        sleep(1);
        continue;
    }

    $samplePriceSum += $niftyLtp;
    $sampleCount++;
    $sampleMean = round($samplePriceSum / $sampleCount, 2);

    $tickHistory[] = ['ts' => $nowTs, 'ltp' => $niftyLtp];
    while (!empty($tickHistory) && ($nowTs - $tickHistory[0]['ts']) > 180) {
        array_shift($tickHistory);
    }

    // 4. EVERY-SECOND ENTRY ANALYSIS (Pre-handoff 12:05 PM ke baad Session 1 me nayi entry lock)
    $canEnterNow = ($currentTime >= '09:25:00' && $currentTime <= '14:55:00');
    if ($isMorningSession && $currentTime >= '12:05:00') {
        $canEnterNow = false;
    }

    if (!$activePosition && $tradesToday < $maxTradesToday && $canEnterNow) {
        if (($nowTs - $lastExitTs) >= 180 && !$api->isDailyLossLimitHit() && count($tickHistory) >= 30) {
            $ltp20sAgo = null;
            $ltp120sAgo = null;
            foreach ($tickHistory as $t) {
                if ($t['ts'] <= $nowTs - 120) $ltp120sAgo = $t['ltp'];
            }
            foreach ($tickHistory as $t) {
                if (($nowTs - $t['ts']) <= 20) {
                    $ltp20sAgo = $t['ltp'];
                    break;
                }
            }

            if ($ltp20sAgo !== null && $ltp120sAgo !== null) {
                $fastSpike = round($niftyLtp - $ltp20sAgo, 2);
                $trendMove = round($niftyLtp - $ltp120sAgo, 2);
                $signal = null;

                if ($niftyLtp > $sampleMean && $trendMove >= 15 && $fastSpike >= 9) {
                    $signal = 'CE';
                } elseif ($niftyLtp < $sampleMean && $trendMove <= -15 && $fastSpike <= -9) {
                    $signal = 'PE';
                }

                if ($signal) {
                    echo "[{$currentTime}] ⚡ 1s MOMENTUM SIGNAL: NIFTY {$signal} | Nifty: {$niftyLtp} (Sample mean: {$sampleMean} | 20s Spike: {$fastSpike} pts)\n";
                    try {
                        $opt = $api->getBudgetNiftyOption($niftyLtp, $signal, $maxBudget);
                        if ($opt) {
                            $optLtp = (float)$opt['ltp'];
                            $qty    = (int)$opt['lotSize'];
                            $sl     = roundToTick($optLtp * (1 - $slPct));
                            $target = roundToTick($optLtp * (1 + $targetPct));

                            echo "   -> Contract: {$opt['symbol']} | Lot: {$qty} | Entry: ₹{$optLtp} | Cost: ₹{$opt['cost']}\n";
                            $buyRes = $api->placeOrder($opt['symbol'], $qty, 'B', 'MKT', '0', '0', 'nse_fo');

                            if (isset($buyRes['nOrdNo'])) {
                                $slRes = $api->placeOrder($opt['symbol'], $qty, 'S', 'SL-M', '0', $sl, 'nse_fo');
                                $activePosition = [
                                    'symbol'      => $opt['symbol'],
                                    'token'       => (string)$opt['token'],
                                    'type'        => $signal,
                                    'qty'         => $qty,
                                    'entry'       => $optLtp,
                                    'highest_ltp' => $optLtp,
                                    'sl'          => $sl,
                                    'target'      => $target,
                                    'cost_locked' => false,
                                    'sl_order_id' => $slRes['nOrdNo'] ?? null
                                ];
                                $tradesToday++;
                                echo "[{$currentTime}] ✅ SCALP OPEN: {$opt['symbol']} | Entry: ₹{$optLtp} | SL: ₹{$sl} | Target: ₹{$target}\n\n";
                            }
                        } else {
                            echo "[{$currentTime}] ⚠️ No NIFTY {$signal} strike found within ₹{$maxBudget} budget.\n";
                            $lastExitTs = $nowTs - 120;
                        }
                    } catch (Exception $e) {
                        echo "[{$currentTime}] Option Fetch Error: " . $e->getMessage() . "\n";
                    }
                }
            }
        }
    }

    // 5. EVERY-SECOND ACTIVE POSITION PROFIT BOOKING & TRAILING SL
    if ($activePosition) {
        $optLtp = $api->getOptionLTP($activePosition['token']);
        if (is_numeric($optLtp)) {
            $optLtp = (float)$optLtp;
            $exitReason = null;
            $exitPrice  = $optLtp;

            if (!$config['paper_trade'] && $activePosition['sl_order_id']) {
                if ($api->getOrderStatus($activePosition['sl_order_id']) === 'complete') {
                    $exitPrice  = $optLtp;
                    $exitReason = "🛑 Live SL-M Executed on Exchange @ ₹{$exitPrice}";
                }
            }

            if (!$exitReason && $optLtp <= $activePosition['sl']) {
                $exitPrice  = $optLtp;
                $exitReason = ($exitPrice >= $activePosition['entry'])
                    ? "💰 Profit-Lock Trailing SL Hit @ ₹{$exitPrice}"
                    : "🛑 Initial Stop-Loss Hit @ ₹{$exitPrice}";
            }

            if (!$exitReason && $optLtp >= $activePosition['target']) {
                if ($activePosition['sl_order_id']) $api->cancelOrder($activePosition['sl_order_id']);
                $api->placeOrder($activePosition['symbol'], $activePosition['qty'], 'S', 'MKT', '0', '0', 'nse_fo');
                $exitPrice  = $optLtp;
                $exitReason = "🎯 Profit Target Booked @ ₹{$optLtp}";
            }

            if (!$exitReason && $optLtp > $activePosition['highest_ltp']) {
                $activePosition['highest_ltp'] = $optLtp;
                $gainPct = (($optLtp - $activePosition['entry']) / $activePosition['entry']) * 100;

                if ($gainPct >= 10 && !$activePosition['cost_locked']) {
                    $beSl = roundToTick($activePosition['entry'] * 1.02);
                    if ($beSl > $activePosition['sl'] && $beSl < $optLtp) {
                        echo "[{$currentTime}] 🔒 [BREAKEVEN LOCK] {$activePosition['symbol']} +" . round($gainPct, 1) . "% -> SL: ₹{$activePosition['sl']} ➔ ₹{$beSl}\n";
                        if ($activePosition['sl_order_id']) {
                            $api->modifyOrder($activePosition['sl_order_id'], $activePosition['symbol'], $activePosition['qty'], $beSl, 'SL-M', 'nse_fo');
                        }
                        $activePosition['sl'] = $beSl;
                        $activePosition['cost_locked'] = true;
                    }
                } elseif ($activePosition['cost_locked']) {
                    $newSl = roundToTick($activePosition['highest_ltp'] * 0.92);
                    if ($newSl >= ($activePosition['sl'] + 0.50) && $newSl < $optLtp) {
                        echo "[{$currentTime}] 📈 [FAST TSL] {$activePosition['symbol']} @ ₹{$optLtp} -> SL: ₹{$activePosition['sl']} ➔ ₹{$newSl}\n";
                        if ($activePosition['sl_order_id']) {
                            $api->modifyOrder($activePosition['sl_order_id'], $activePosition['symbol'], $activePosition['qty'], $newSl, 'SL-M', 'nse_fo');
                        }
                        $activePosition['sl'] = $newSl;
                    }
                }
            }

            if ($exitReason) {
                $resPnl = $api->recordTradePnL('NIFTY_OPT_BOT', $activePosition['symbol'], 'nse_fo', $activePosition['qty'], $activePosition['entry'], $exitPrice);
                $dayNet = getOptDailyNetPnL($config);
                echo "\n[{$currentTime}] 🏁 {$exitReason} | {$activePosition['symbol']} | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']} | Day Net: ₹{$dayNet}\n\n";
                $activePosition = null;
                $lastExitTs = $nowTs;
            }
        }
    }

    sleep(1);
}
