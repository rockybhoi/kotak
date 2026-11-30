<?php
// bot.php - Intraday Equity ORB Bot (5x MIS Leverage, 12:13 PM Handoff & 03:30 PM Final Stop)
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/KotakNeoAPI.php';

$config = require __DIR__ . '/config.php';
$api = new KotakNeoAPI($config);

function getBotTradesCountToday($config, $botName)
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

function getDailyNetPnL($config)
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

$marginPerTrade = (float)($config['eq_margin_per_trade'] ?? 1500);
$leverage       = (float)($config['eq_intraday_leverage'] ?? 5);
$buyingPower    = $marginPerTrade * $leverage;
$maxTradesToday = (int)($config['eq_max_trades_day'] ?? 2);

$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL)' : 'LIVE REAL MONEY';
echo "=================================================================\n";
echo "  KOTAK NEO INTRADAY EQUITY BOT | {$sessionName}\n";
echo "  Mode: {$modeLabel} | Margin/Stock: ₹{$marginPerTrade} (5x = ₹{$buyingPower})\n";
echo "  Square-Off: {$squareOffTime} | Bot Exit: {$botStopTime} | Date: " . date('d-M-Y') . "\n";
echo "=================================================================\n\n";

try {
    $api->login();
    echo "[" . date('H:i:s') . "] ✅ Login Successful! Server: {$api->baseUrl}\n";
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$stocksSelected   = false;
$squaredOffDone   = false;
$tradesTakenToday = getBotTradesCountToday($config, 'EQUITY_BOT');
$rangeData        = [];

echo "[" . date('H:i:s') . "] 📊 Equity Trades Already Taken Today: {$tradesTakenToday}/{$maxTradesToday}\n";

while (true) {
    $currentTime = date('H:i:s');
    $nowTs = time();

    // 1. Subah 09:16:00 tak wait karein
    if ($currentTime < '09:16:00') {
        sleep(2);
        continue;
    }

    // 2. Session Square-Off Check (12:12 PM Handoff ya 03:14 PM MIS Safe Exit)
    if ($currentTime >= $squareOffTime && !$squaredOffDone) {
        echo "\n[{$currentTime}] 🔔 Square-Off Time ({$squareOffTime}) Reached. Closing open equity positions...\n";
        foreach ($rangeData as $symbol => &$data) {
            if ($data['traded'] && !$data['closed']) {
                $exitLtp = $api->getLTP($data['token']) ?: $data['entry'];
                if ($data['sl_order_id']) $api->cancelOrder($data['sl_order_id']);
                $api->placeOrder($symbol, $data['qty'], 'S', 'MKT', '0', '0', 'nse_cm');

                $resPnl = $api->recordTradePnL('EQUITY_BOT', $symbol, 'nse_cm', $data['qty'], $data['entry'], $exitLtp);
                echo "[{$currentTime}] 🏁 Square-Off Exit {$symbol} @ ₹{$exitLtp} | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']}\n";
                $data['closed'] = true;
            }
        }
        $squaredOffDone = true;
        echo "[{$currentTime}] ⏳ Positions Squared Off. Standing by until {$botStopTime}...\n";
    }

    // 3. Session Stop Time (12:13 PM Handoff ya 03:30 PM Final Market Close)
    if ($currentTime >= $botStopTime) {
        $dayNet = getDailyNetPnL($config);
        echo "\n=================================================================\n";
        echo "[{$currentTime}] 🛑 EQUITY BOT STOPPED ({$sessionName})\n";
        echo "   Equity Trades Today : {$tradesTakenToday}/{$maxTradesToday}\n";
        echo "   Combined Day Net P&L: ₹{$dayNet}\n";
        echo "=================================================================\n";
        break;
    }

    if ($squaredOffDone) {
        sleep(2);
        continue;
    }

    // 4. Stock Selection
    if (!$stocksSelected) {
        echo "\n[{$currentTime}] 🔍 Scanning Top Liquid Gainers (Max Share Price: ₹{$buyingPower})...\n";
        try {
            $pickedSymbols = $api->getNifty50TopGainers(
                $buyingPower,
                $config['min_gain_percent'],
                $config['max_gain_percent'],
                $config['max_stocks_to_pick']
            );

            if (empty($pickedSymbols)) {
                echo "[{$currentTime}] ⚠️ No suitable stocks found right now. Retrying in 15s...\n";
                sleep(15);
                continue;
            }

            $tokens = $api->getWatchlistTokens($pickedSymbols);
            echo "[{$currentTime}] 📋 Watchlist Ready: " . implode(', ', array_keys($tokens)) . "\n\n";

            foreach ($tokens as $symbol => $token) {
                $rangeData[$symbol] = [
                    'token'       => $token,
                    'high'        => 0.0,
                    'low'         => PHP_FLOAT_MAX,
                    'range_start' => $nowTs,
                    'traded'      => false,
                    'closed'      => false,
                    'entry'       => 0.0,
                    'sl'          => 0.0,
                    'risk_unit'   => 0.0,
                    'highest_ltp' => 0.0,
                    'target'      => 0.0,
                    'qty'         => 0,
                    'sl_order_id' => null
                ];
            }
            $stocksSelected = true;
        } catch (Exception $e) {
            echo "[{$currentTime}] Screener Error: " . $e->getMessage() . " | Retrying in 5s...\n";
            sleep(5);
            continue;
        }
    }

    $activeTokens = [];
    foreach ($rangeData as $d) {
        if (!$d['closed']) $activeTokens[] = $d['token'];
    }

    if (empty($activeTokens)) {
        sleep(2);
        continue;
    }

    $livePrices = $api->getBatchLTP($activeTokens, 'nse_cm');

    foreach ($rangeData as $symbol => &$data) {
        if ($data['closed']) continue;
        $ltp = $livePrices[(string)$data['token']] ?? null;
        if (!$ltp) continue;

        // PHASE A: 09:16 se 09:30 tak Opening Range High/Low Record karein
        if ($currentTime >= '09:16:00' && $currentTime < '09:30:00') {
            $updated = false;
            if ($ltp > $data['high']) {
                $data['high'] = $ltp;
                $updated = true;
            }
            if ($ltp < $data['low']) {
                $data['low'] = $ltp;
                $updated = true;
            }
            if ($updated) {
                echo "[{$currentTime}] 📊 {$symbol} | LTP: ₹{$ltp} | ORB High: ₹{$data['high']} | Low: ₹{$data['low']}\n";
            }
        }

        // PHASE B: Breakout Entry (Pre-handoff 12:00 PM ke baad Session 1 me nayi entry nahi hogi)
        elseif ($currentTime >= '09:30:00' && $currentTime <= '13:30:00' && !$data['traded'] && $tradesTakenToday < $maxTradesToday) {
            if ($isMorningSession && $currentTime >= '12:00:00') {
                continue;
            }

            if ($api->isDailyLossLimitHit()) {
                echo "[{$currentTime}] 🛑 Daily Max Loss Limit Hit! Locking new equity entries.\n";
                $tradesTakenToday = $maxTradesToday;
                continue;
            }

            // Agar Session 2 (12:15 PM) ya late start hua hai toh pehle 2 minute range build karega
            if (($nowTs - $data['range_start']) < 120 && $currentTime >= '09:30:00') {
                if ($ltp > $data['high']) $data['high'] = $ltp;
                if ($ltp < $data['low'])  $data['low']  = $ltp;
                continue;
            }

            if ($data['high'] > 0 && $ltp > $data['high']) {
                if ($ltp > ($data['high'] * 1.015)) {
                    echo "[{$currentTime}] ⏭️ Skipped {$symbol}: Price ₹{$ltp} already >1.5% above High ₹{$data['high']}.\n";
                    $data['closed'] = true;
                    continue;
                }

                $qty = (int)floor($buyingPower / $ltp);
                if ($qty < 1) {
                    $data['closed'] = true;
                    continue;
                }

                $rawSl = roundToTick($data['low']);
                $maxAllowedSl = roundToTick($ltp * 0.992);
                $sl = max($rawSl, $maxAllowedSl);

                $riskPerShare = roundToTick($ltp - $sl);
                if ($riskPerShare <= 0.10) {
                    $riskPerShare = roundToTick($ltp * 0.005);
                    $sl = roundToTick($ltp - $riskPerShare);
                }

                $target = roundToTick($ltp + ($riskPerShare * $config['eq_risk_reward']));
                $marginUsed = round(($qty * $ltp) / $leverage, 2);

                echo "\n=================================================================\n";
                echo "[{$currentTime}] 🚀 BREAKOUT BUY (5x MIS): {$symbol} @ ₹{$ltp}\n";
                echo "   Qty: {$qty} | Total Value: ₹" . ($qty * $ltp) . " | Margin Used: ₹{$marginUsed}\n";

                $buyRes = $api->placeOrder($symbol, $qty, 'B', 'MKT', '0', '0', 'nse_cm');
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

                    $slRes = $api->placeOrder($symbol, $qty, 'S', 'SL-M', '0', $sl, 'nse_cm');
                    $data['sl_order_id'] = $slRes['nOrdNo'] ?? null;
                    $data['traded']      = true;
                    $tradesTakenToday++;
                    $data['entry']       = $ltp;
                    $data['highest_ltp'] = $ltp;
                    $data['sl']          = $sl;
                    $data['risk_unit']   = $riskPerShare;
                    $data['target']      = $target;
                    $data['qty']         = $qty;

                    echo "[{$currentTime}] ✅ OPEN: Entry ₹{$ltp} | SL ₹{$sl} | Target ₹{$target}\n";
                    echo "=================================================================\n\n";
                }
            }
        }

        // PHASE C: Trailing SL & Target Exit
        elseif ($data['traded'] && !$data['closed']) {
            if (!$config['paper_trade'] && $data['sl_order_id']) {
                $slStatus = $api->getOrderStatus($data['sl_order_id']);
                if ($slStatus === 'complete') {
                    $resPnl = $api->recordTradePnL('EQUITY_BOT', $symbol, 'nse_cm', $data['qty'], $data['entry'], $ltp);
                    echo "\n[{$currentTime}] 🛑 LIVE SL EXECUTED on {$symbol} @ ₹{$data['sl']} | Net P&L: ₹{$resPnl['net']}\n";
                    $data['closed'] = true;
                    continue;
                }
            }

            if ($config['paper_trade'] && $ltp <= $data['sl']) {
                $resPnl = $api->recordTradePnL('EQUITY_BOT', $symbol, 'nse_cm', $data['qty'], $data['entry'], $ltp);
                $tag = ($resPnl['net'] >= 0) ? '💰 PROFIT LOCKED (TSL HIT)' : '🛑 INITIAL SL HIT';
                echo "\n[{$currentTime}] {$tag} on {$symbol} @ ₹{$data['sl']} | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']}\n";
                $data['closed'] = true;
                continue;
            }

            if ($ltp >= $data['target']) {
                if ($data['sl_order_id']) $api->cancelOrder($data['sl_order_id']);
                $api->placeOrder($symbol, $data['qty'], 'S', 'MKT', '0', '0', 'nse_cm');
                $resPnl = $api->recordTradePnL('EQUITY_BOT', $symbol, 'nse_cm', $data['qty'], $data['entry'], $ltp);
                echo "\n[{$currentTime}] 🎯 TARGET HIT on {$symbol} @ ₹{$ltp} | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']}\n";
                $data['closed'] = true;
                continue;
            }

            if ($ltp > $data['highest_ltp']) {
                $data['highest_ltp'] = $ltp;
                $gain = $ltp - $data['entry'];
                $rMultiple = $gain / $data['risk_unit'];

                if ($rMultiple >= 1.0) {
                    $newSl = roundToTick(max($data['entry'] + ($data['risk_unit'] * 0.25), $ltp - ($data['risk_unit'] * 0.6)));
                    if ($newSl >= ($data['sl'] + 0.10) && $newSl < $ltp) {
                        echo "[{$currentTime}] 📈 [EQUITY TSL] {$symbol} @ ₹{$ltp} (+" . round($rMultiple, 1) . "R) -> SL: ₹{$data['sl']} ➔ ₹{$newSl}\n";
                        if ($data['sl_order_id']) {
                            $api->modifyOrder($data['sl_order_id'], $symbol, $data['qty'], $newSl, 'SL-M', 'nse_cm');
                        }
                        $data['sl'] = $newSl;
                    }
                }
            }
        }
    }

    sleep(1);
}
