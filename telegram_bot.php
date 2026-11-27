<?php
// telegram_bot.php - Telegram command bot (engine ke saath, usi machine par chalao).
// Commands: /status /pnl /positions /why /pause /resume /kill /unkill /help
// Safety: sirf authorised chat_id; LIVE mode Telegram se enable NAHI hota.
require __DIR__ . '/bootstrap.php';
$cfg = loadConfig(false);
$opt = getopt('', ['until::']);
$until = $opt['until'] ?? '23:59:00';
$tg = new Telegram($cfg);
if (!$tg->enabled()) {
    fwrite(STDERR, "Telegram token/chat id set nahi (TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID).\n");
    exit(1);
}
$data = $cfg['data_folder'];
$pnl = new PnLCalculator($cfg, true);
$tg->send('📡 Telegram control bot online. /help');

function lastDecisions(array $cfg, int $n, array $types): array
{
    $f = $cfg['log_folder'] . '/decisions_' . date('Y-m-d') . '.jsonl';
    if (!is_file($f)) return [];
    $rows = [];
    foreach (array_slice(file($f, FILE_IGNORE_NEW_LINES), -400) as $l) {
        $j = json_decode($l, true);
        if ($j && in_array($j['type'], $types, true)) $rows[] = $j;
    }
    return array_slice($rows, -$n);
}

$offset = 0;
while (date('H:i:s') < $until) {
    [$offset, $msgs] = $tg->poll($offset, 20);
    foreach ($msgs as $text) {
        $cmd = strtolower(strtok($text, " @"));
        $state = is_file("$data/engine_state.json") ? (json_decode((string)file_get_contents("$data/engine_state.json"), true) ?: []) : [];
        switch ($cmd) {
            case '/start':
            case '/help':
                $tg->send("Commands:\n/status - engine + P&L\n/pnl - aaj ke trades\n/positions - open position\n/why - last decisions ka reason\n/pause - naye entries band\n/resume\n/kill - turant exit + entries band\n/unkill\n\nLIVE mode Telegram se enable nahi hota.");
                break;
            case '/status':
                $flags = (is_file("$data/KILL") ? ' 🛑KILL' : '') . (is_file("$data/PAUSE") ? ' ⏸PAUSE' : '');
                $p = $state['position'] ?? null;
                $tg->send('<b>Status</b> ' . date('H:i:s') . ($flags ?: ' ✅ active') . "\nMode: " . (!empty($cfg['paper_trade']) ? 'PAPER' : 'LIVE')
                    . "\nEngine trades: " . ($state['trades'] ?? 0) . ' | consec losses: ' . ($state['consec_losses'] ?? 0)
                    . "\nEngine P&L: ₹" . ($state['engine_pnl'] ?? 0) . "\nDay net (all bots): ₹" . $pnl->dayNet()
                    . "\nPosition: " . ($p ? "{$p['symbol']} x{$p['qty']} @ {$p['entry']} SL {$p['sl']}" : 'none'));
                break;
            case '/pnl':
                $f = $pnl->ledgerFile();
                $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
                if (!$d || empty($d['trades'])) { $tg->send('Aaj koi trade nahi.'); break; }
                $m = "<b>Aaj</b> net ₹{$d['net_pnl']} (gross ₹{$d['gross_pnl']}, charges ₹{$d['charges']})\n";
                foreach (array_slice($d['trades'], -12) as $t) $m .= "• {$t['time']} {$t['bot']} {$t['symbol']} ₹{$t['net']}\n";
                $tg->send($m);
                break;
            case '/positions':
                $p = $state['position'] ?? null;
                $tg->send($p ? "{$p['symbol']} x{$p['qty']}\nEntry {$p['entry']} | SL {$p['sl']} | Target {$p['target']}\nPeak {$p['peak']} | regime {$p['regime']} | conf {$p['confidence']}" : 'Koi open position nahi.');
                break;
            case '/why':
                $rows = lastDecisions($cfg, 3, ['entry', 'exit', 'skip']);
                $m = '';
                foreach ($rows as $r) {
                    $w = $r['WHY_TRADE'] ?? $r['WHY_EXIT'] ?? $r['WHY_SKIP'] ?? '';
                    $m .= "{$r['time']} <b>{$r['type']}</b>: " . Telegram::esc(mb_substr((string)$w, 0, 300)) . "\n";
                }
                $tg->send($m ?: 'Abhi koi decision nahi.');
                break;
            case '/pause':
                file_put_contents("$data/PAUSE", date('c'));
                $tg->send('⏸ Paused: naye entries band (open position chalti rahegi).');
                break;
            case '/resume':
                @unlink("$data/PAUSE");
                $tg->send('▶️ Resumed.');
                break;
            case '/kill':
                file_put_contents("$data/KILL", date('c'));
                $tg->send('🛑 KILL: open engine position exit hogi aur naye entries band (purane bots ke naye entries bhi band). Purane bots ki open positions ko app se check karo.');
                break;
            case '/unkill':
                @unlink("$data/KILL");
                $tg->send('Kill switch hata diya.');
                break;
            default:
                $tg->send('Unknown command. /help');
        }
    }
}
