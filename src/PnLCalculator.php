<?php
// PnLCalculator.php - charges (config rates), breakeven, shared daily ledger (purane bots ke saath compatible)
class PnLCalculator
{
    private array $cfg;
    private array $ch;
    private bool $persist;
    private array $mem = [];

    public function __construct(array $cfg, bool $persist = true)
    {
        $this->cfg = $cfg;
        $this->ch = $cfg['charges'];
        $this->persist = $persist;
    }

    public function charges(float $buyVal, float $sellVal, string $exchange = 'NSE', string $kind = 'opt'): float
    {
        $c = $this->ch;
        if ($kind === 'eq') {
            $brk = min($c['brokerage_flat'], $buyVal * 0.0003) + min($c['brokerage_flat'], $sellVal * 0.0003);
            $stt = $sellVal * $c['stt_eq_sell'];
            $txn = ($buyVal + $sellVal) * $c['txn_eq'];
        } else {
            $brk = $c['brokerage_flat'] * 2;
            $stt = $sellVal * $c['stt_opt_sell'];
            $txn = ($buyVal + $sellVal) * ($c['txn_opt_' . $exchange] ?? $c['txn_opt_NSE']);
        }
        $sebi = ($buyVal + $sellVal) * $c['sebi'];
        $stamp = $buyVal * $c['stamp_buy'];
        $gst = $c['gst'] * ($brk + $txn + $sebi);
        return round($brk + $stt + $txn + $sebi + $stamp + $gst, 2);
    }

    // Exit price jahan net P&L = 0 (charges ke baad)
    public function breakevenPrice(float $entry, int $qty, string $exchange = 'NSE'): float
    {
        $x = $entry;
        for ($i = 0; $i < 6; $i++) $x = $entry + $this->charges($entry * $qty, $x * $qty, $exchange) / $qty;
        return round($x, 2);
    }

    public function costPerUnit(float $price, int $qty, string $exchange = 'NSE'): float
    {
        return $this->charges($price * $qty, $price * $qty, $exchange) / max(1, $qty);
    }

    public function ledgerFile(?int $ts = null): string
    {
        return $this->cfg['log_folder'] . '/daily_ledger_' . date('Y-m-d', $ts ?? time()) . '.json';
    }

    // Trade record. $t: bot, symbol, segment, qty, entry, exit, exchange, reason, ts, source(estimated|broker)
    public function record(array $t): array
    {
        $gross = round(($t['exit'] - $t['entry']) * $t['qty'], 2);
        $ch = $this->charges($t['entry'] * $t['qty'], $t['exit'] * $t['qty'], $t['exchange'] ?? 'NSE', 'opt');
        $net = round($gross - $ch, 2);
        $res = ['gross' => $gross, 'charges' => $ch, 'net' => $net];
        if (!$this->persist) {
            $d = date('Y-m-d', $t['ts'] ?? time());
            $this->mem[$d] = round(($this->mem[$d] ?? 0) + $net, 2);
            return $res;
        }

        $f = $this->ledgerFile($t['ts'] ?? null);
        $fp = fopen($f, 'c+');
        if ($fp && flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            $d = $raw ? json_decode($raw, true) : null;
            if (!is_array($d)) $d = ['net_pnl' => 0.0, 'gross_pnl' => 0.0, 'charges' => 0.0, 'trades' => []];
            $d['gross_pnl'] = round(($d['gross_pnl'] ?? 0) + $gross, 2);
            $d['charges'] = round(($d['charges'] ?? 0) + $ch, 2);
            $d['net_pnl'] = round(($d['net_pnl'] ?? 0) + $net, 2);
            $d['trades'][] = [
                'time' => date('H:i:s', $t['ts'] ?? time()), 'bot' => $t['bot'] ?? 'ENGINE', 'symbol' => $t['symbol'],
                'segment' => $t['segment'] ?? 'nse_fo', 'qty' => $t['qty'], 'entry' => $t['entry'], 'exit' => $t['exit'],
                'gross' => $gross, 'charges' => $ch, 'net' => $net, 'source' => $t['source'] ?? 'estimated', 'reason' => $t['reason'] ?? '',
            ];
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($d, JSON_PRETTY_PRINT));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        return $res;
    }

    public function dayNet(?int $ts = null): float
    {
        if (!$this->persist) return (float)($this->mem[date('Y-m-d', $ts ?? time())] ?? 0.0);
        $f = $this->ledgerFile($ts);
        if (!is_file($f)) return 0.0;
        $d = json_decode((string)file_get_contents($f), true);
        return (float)($d['net_pnl'] ?? 0.0);
    }
}
