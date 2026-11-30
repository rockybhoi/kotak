<?php
// stock_options_bot.php - F&O Stock Options Breakout Scalper (12:13 PM Handoff & 03:30 PM Final Stop)
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/KotakNeoAPI.php';

$config = require __DIR__ . '/config.php';
$api = new KotakNeoAPI($config);

function getStkOptTradesCountToday($config, $botName)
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

function getStkOptDailyNetPnL($config)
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

$maxBudget      = (float)($config['stk_opt_max_budget'] ?? 6500);
$maxTradesToday = (int)($config['stk_opt_max_trades'] ?? 2);
$slPct          = (float)($config['stk_opt_sl_pct'] ?? 0.18);
$targetPct      = (float)($config['stk_opt_target_pct'] ?? 0.35);

$modeLabel = $config['paper_trade'] ? 'PAPER TRADING (VIRTUAL STOCK OPTIONS)' : 'LIVE STOCK OPTIONS';
echo "=================================================================\n";
echo "  F&O STOCK OPTIONS BREAKOUT BOT | {$sessionName}\n";
echo "  Mode: {$modeLabel} | Max Lot Cost: ₹{$maxBudget}\n";
echo "  Square-Off: {$squareOffTime} | Bot Exit: {$botStopTime} | Date: " . date('d-M-Y') . "\n";
echo "=================================================================\n\n";

try {
    $api->login();
    echo "[" . date('H:i:s') . "] ✅ Login Successful!\n";
} catch (Exception $e) {
    die("[" . date('H:i:s') . "] ❌ Startup Login Error: " . $e->getMessage() . "\n");
}

$activePos      = null;
$squaredOffDone = false;
$tradesToday    = getStkOptTradesCountToday($config, 'STK_OPT_BOT');
$lastScanTs     = 0;

echo "[" . date('H:i:s') . "] 📊 Stock Option Trades Already Taken Today: {$tradesToday}/{$maxTradesToday}\n";

while (true) {
    $now = date('H:i:s');
    $nowTs = time();

    if ($now < '09:30:00') {
        sleep(2);
        continue;
    }

    // 1. Session Square-Off Check (12:12 PM Handoff ya 03:14 PM Final Square-Off)
    if ($now >= $squareOffTime && !$squaredOffDone) {
        echo "\n[{$now}] 🔔 Square-Off Time ({$squareOffTime}) Reached. Closing open stock option position...\n";
        if ($activePos) {
            $exitLtp = $api->getOptionLTP($activePos['token']) ?: $activePos['entry'];
            if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
            $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0', 'nse_fo');

            $resPnl = $api->recordTradePnL('STK_OPT_BOT', $activePos['symbol'], 'nse_fo', $activePos['qty'], $activePos['entry'], $exitLtp);
            echo "[{$now}] 🏁 Square-Off Exit {$activePos['symbol']} @ ₹{$exitLtp} | Net P&L: ₹{$resPnl['net']}\n";
            $activePos = null;
        }
        $squaredOffDone = true;
        echo "[{$now}] ⏳ Positions Squared Off. Standing by until {$botStopTime}...\n";
    }

    // 2. Session Stop Time (12:13 PM Handoff ya 03:30 PM Final Market Close)
    if ($now >= $botStopTime) {
        $dayNet = getStkOptDailyNetPnL($config);
        echo "\n=================================================================\n";
        echo "[{$now}] 🛑 STOCK OPTIONS BOT STOPPED ({$sessionName})\n";
        echo "   Stock Opt Trades Today: {$tradesToday}/{$maxTradesToday}\n";
        echo "   Combined Day Net P&L  : ₹{$dayNet}\n";
        echo "=================================================================\n";
        break;
    }

    if ($squaredOffDone) {
        sleep(2);
        continue;
    }

    // 3. Scan Top Liquid F&O Stock Movers Every 45 Seconds (Pre-handoff 12:05 PM ke baad lock)
    $canScanNow = ($now >= '09:35:00' && $now <= '14:30:00');
    if ($isMorningSession && $now >= '12:05:00') {
        $canScanNow = false;
    }

    if (!$activePos && $tradesToday < $maxTradesToday && $canScanNow) {
        if (($nowTs - $lastScanTs) >= 45 && !$api->isDailyLossLimitHit()) {
            $lastScanTs = $nowTs;
            try {
                $opt = $api->getAffordableStockOption($maxBudget);
                if ($opt) {
                    $entryLtp = (float)$opt['ltp'];
                    $qty      = (int)$opt['lotSize'];
                    $sl       = roundToTick($entryLtp * (1 - $slPct));
                    $target   = roundToTick($entryLtp * (1 + $targetPct));

                    echo "[{$now}] ⚡ STOCK OPTION SIGNAL: {$opt['base']} ({$opt['stkPct']}%) -> {$opt['symbol']} @ ₹{$entryLtp} (Lot: {$qty} | Cost: ₹{$opt['cost']})\n";
                    $buyRes = $api->placeOrder($opt['symbol'], $qty, 'B', 'MKT', '0', '0', 'nse_fo');

                    if (isset($buyRes['nOrdNo'])) {
                        $slRes = $api->placeOrder($opt['symbol'], $qty, 'S', 'SL-M', '0', $sl, 'nse_fo');
                        $activePos = [
                            'symbol'      => $opt['symbol'],
                            'token'       => (string)$opt['token'],
                            'qty'         => $qty,
                            'entry'       => $entryLtp,
                            'highest_ltp' => $entryLtp,
                            'sl'          => $sl,
                            'target'      => $target,
                            'cost_locked' => false,
                            'sl_order_id' => $slRes['nOrdNo'] ?? null
                        ];
                        $tradesToday++;
                        echo "[{$now}] ✅ STOCK OPTION OPEN: {$opt['symbol']} | Entry: ₹{$entryLtp} | SL: ₹{$sl} | Target: ₹{$target}\n\n";
                    }
                }
            } catch (Exception $e) {
                echo "[{$now}] Stock Option Scan Error: " . $e->getMessage() . "\n";
            }
        }
    }

    // 4. Manage Active Stock Option Every 1 Second
    if ($activePos) {
        $optLtp = $api->getOptionLTP($activePos['token']);
        if (is_numeric($optLtp)) {
            $optLtp = (float)$optLtp;
            $exitReason = null;
            $exitPrice  = $optLtp;

            if (!$config['paper_trade'] && $activePos['sl_order_id']) {
                if ($api->getOrderStatus($activePos['sl_order_id']) === 'complete') {
                    $exitPrice  = $optLtp;
                    $exitReason = "🛑 Live SL-M Executed @ ₹{$exitPrice}";
                }
            }

            if (!$exitReason && $optLtp <= $activePos['sl']) {
                $exitPrice  = $optLtp;
                $exitReason = ($exitPrice >= $activePos['entry'])
                    ? "💰 Profit-Lock TSL Hit @ ₹{$exitPrice}"
                    : "🛑 Initial SL Hit @ ₹{$exitPrice}";
            }

            if (!$exitReason && $optLtp >= $activePos['target']) {
                if ($activePos['sl_order_id']) $api->cancelOrder($activePos['sl_order_id']);
                $api->placeOrder($activePos['symbol'], $activePos['qty'], 'S', 'MKT', '0', '0', 'nse_fo');
                $exitPrice  = $optLtp;
                $exitReason = "🎯 Stock Option Target Hit @ ₹{$optLtp}";
            }

            if (!$exitReason && $optLtp > $activePos['highest_ltp']) {
                $activePos['highest_ltp'] = $optLtp;
                $gainPct = (($optLtp - $activePos['entry']) / $activePos['entry']) * 100;

                if ($gainPct >= 14 && !$activePos['cost_locked']) {
                    $beSl = roundToTick($activePos['entry'] * 1.03);
                    if ($beSl > $activePos['sl'] && $beSl < $optLtp) {
                        echo "[{$now}] 🔒 [STK OPT BREAKEVEN] {$activePos['symbol']} +" . round($gainPct, 1) . "% -> SL: ₹{$activePos['sl']} ➔ ₹{$beSl}\n";
                        if ($activePos['sl_order_id']) {
                            $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $beSl, 'SL-M', 'nse_fo');
                        }
                        $activePos['sl'] = $beSl;
                        $activePos['cost_locked'] = true;
                    }
                } elseif ($activePos['cost_locked']) {
                    $newSl = roundToTick($activePos['highest_ltp'] * 0.90);
                    if ($newSl >= ($activePos['sl'] + 0.15) && $newSl < $optLtp) {
                        echo "[{$now}] 📈 [STK OPT TSL] {$activePos['symbol']} @ ₹{$optLtp} -> SL: ₹{$activePos['sl']} ➔ ₹{$newSl}\n";
                        if ($activePos['sl_order_id']) {
                            $api->modifyOrder($activePos['sl_order_id'], $activePos['symbol'], $activePos['qty'], $newSl, 'SL-M', 'nse_fo');
                        }
                        $activePos['sl'] = $newSl;
                    }
                }
            }

            if ($exitReason) {
                $resPnl = $api->recordTradePnL('STK_OPT_BOT', $activePos['symbol'], 'nse_fo', $activePos['qty'], $activePos['entry'], $exitPrice);
                $dayNet = getStkOptDailyNetPnL($config);
                echo "\n[{$now}] 🏁 {$exitReason} | {$activePos['symbol']} | Gross: ₹{$resPnl['gross']} | Net: ₹{$resPnl['net']} | Day Net: ₹{$dayNet}\n\n";
                $activePos = null;
            }
        }
        sleep(1);
    } else {
        sleep(2);
    }
}
