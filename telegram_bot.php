<?php
// telegram_bot.php - Telegram command bot (engine ke saath, usi machine par chalao).
// Commands: /status /pnl /positions /why /pause /resume /kill /unkill /help
// Safety: sirf authorised chat_id; LIVE mode Telegram se enable NAHI hota.
function lastDecisions(array $cfg, int $n, array $types): array
{
    $f = $cfg['log_folder'] . '/decisions_' . date('Y-m-d') . '.jsonl';
    if (!is_file($f)) return [];
    $rows = [];
    $fp = fopen($f, 'rb');
    if ($fp === false) return [];
    $start = max(0, filesize($f) - 262144);
    fseek($fp, $start);
    if ($start > 0) fgets($fp);
    while (($l = fgets($fp)) !== false) {
        $j = json_decode($l, true);
        if ($j && in_array($j['type'], $types, true)) $rows[] = $j;
    }
    fclose($fp);
    return array_slice($rows, -$n);
}

function pollTelegramCommands(Telegram $tg, array $cfg, PnLCalculator $pnl, int &$offset, int $timeout = 0): void
{
    $data = $cfg['data_folder'];
    [$offset, $msgs] = $tg->poll($offset, $timeout);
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
                $health = is_file("$data/health.json") ? json_decode((string)file_get_contents("$data/health.json"), true) : null;
                $mark = $health['mark'] ?? null;
                $regimes = [];
                foreach ($health['regimes'] ?? [] as $index => $label) $regimes[] = "$index $label";
                $unrealized = $p && $mark && ($mark['trade_id'] ?? null) === PnLCalculator::tradeId($p)
                    && time() - $mark['ts'] <= $cfg['quote_max_age_sec'] ? (string)$mark['net'] : 'unavailable';
                $tg->send('<b>Status</b> ' . date('H:i:s') . ($flags ?: ' ✅ active') . "\nMode: " . (!empty($cfg['paper_trade']) ? 'PAPER' : 'LIVE')
                    . "\nHealth: " . Telegram::esc($health['status'] ?? 'unavailable') . ' | ' . Telegram::esc($health['time'] ?? '')
                    . ($regimes ? "\nRegimes: " . Telegram::esc(implode(" | ", $regimes)) : "")
                    . "\nUnrealized estimated net INR: " . $unrealized
                    . "\nEngine trades: " . ($state['trades'] ?? 0) . ' | consec losses: ' . ($state['consec_losses'] ?? 0)
                    . "\nEngine P&L: ₹" . ($state['engine_pnl'] ?? 0) . "\nDay net (all bots): ₹" . $pnl->dayNet()
                    . "\nPosition: " . ($p ? "{$p['symbol']} x{$p['qty']} @ {$p['entry']} SL {$p['sl']}" : 'none'));
                break;
            case '/pnl':
                $d = $pnl->readLedger();
                if (!$d || empty($d['trades'])) { $tg->send('Aaj koi trade nahi.'); break; }
                $m = "<b>Aaj</b> net ₹{$d['net_pnl']} (gross ₹{$d['gross_pnl']}, charges ₹{$d['charges']})\n";
                foreach (array_slice($d['trades'], -12) as $t) $m .= "• {$t['time']} {$t['bot']} {$t['symbol']} ₹{$t['net']}\n";
                $tg->send($m . "\n" . Telegram::esc(PnLCalculator::strategySummary($d)));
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
                atomicWrite("$data/PAUSE", date('c'));
                $tg->send('⏸ Paused: naye entries band (open position chalti rahegi).');
                break;
            case '/resume':
                if (is_file("$data/PAUSE") && !unlink("$data/PAUSE")) throw new RuntimeException('Could not clear PAUSE.');
                $tg->send('▶️ Resumed.');
                break;
            case '/kill':
                atomicWrite("$data/KILL", date('c'));
                $tg->send('KILL active. Entries blocked. A paper exit requires a fresh executable quote.');
                break;
            case '/unkill':
                if (is_file("$data/KILL") && !unlink("$data/KILL")) throw new RuntimeException('Could not clear KILL.');
                $tg->send('Kill switch hata diya.');
                break;
            case '/shutdown':
                if (empty($cfg['cloud_shutdown_enabled'])) break;
                atomicWrite("$data/cloud_shutdown", date('Y-m-d'));
                $tg->send('Paper shutdown requested for today. Wait for the GitHub Actions checkpoint.');
                break;
            default:
                $tg->send('Unknown command. /help');
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require __DIR__ . '/bootstrap.php';
    $cfg = loadConfig(false);
    $telegramLock = acquireRuntimeLock($cfg, 'telegram');
    $until = getopt('', ['until:'])['until'] ?? '23:59:00';
    $tg = new Telegram($cfg);
    if (!$tg->enabled()) {
        fwrite(STDERR, "Telegram credentials are missing.\n");
        exit(1);
    }
    $pnl = new PnLCalculator($cfg, true);
    $offsetFile = $cfg['data_folder'] . '/telegram_offset';
    $offset = is_file($offsetFile) ? (int)file_get_contents($offsetFile) : 0;
    while (date('H:i:s') < $until) {
        $previous = $offset;
        pollTelegramCommands($tg, $cfg, $pnl, $offset, 10);
        if ($offset !== $previous) atomicWrite($offsetFile, (string)$offset);
        sleep(1);
    }
}
