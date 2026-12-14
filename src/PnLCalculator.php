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

    public function charges(float $buyVal, float $sellVal, string $exchange = 'NSE', string $kind = 'opt', ?int $ts = null): float
    {
        $c = $this->ch;
        if ($kind === 'eq') {
            $brk = min($c['brokerage_flat'], $buyVal * 0.0003) + min($c['brokerage_flat'], $sellVal * 0.0003);
            $stt = $sellVal * $c['stt_eq_sell'];
            $txn = ($buyVal + $sellVal) * $c['txn_eq'];
        } else {
            $brk = ($c['brokerage_opt'] ?? $c['brokerage_flat']) * 2;
            $sttRate = $ts !== null && date('Y-m-d', $ts) < '2026-04-01'
                ? ($c['stt_opt_sell_pre_apr_2026'] ?? $c['stt_opt_sell']) : $c['stt_opt_sell'];
            $stt = $sellVal * $sttRate;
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

    public function costPerUnit(float $price, int $qty, string $exchange = 'NSE', ?int $ts = null): float
    {
        return $this->charges($price * $qty, $price * $qty, $exchange, 'opt', $ts) / max(1, $qty);
    }

    public function ledgerFile(?int $ts = null): string
    {
        return $this->cfg['log_folder'] . '/daily_ledger_' . date('Y-m-d', $ts ?? time()) . '.json';
    }

    // Trade record. $t: bot, symbol, segment, qty, entry, exit, exchange, reason, ts, source(estimated|broker)
    public function record(array $t): array
    {
        $gross = round(($t['exit'] - $t['entry']) * $t['qty'], 2);
        $ch = $this->charges($t['entry'] * $t['qty'], $t['exit'] * $t['qty'], $t['exchange'] ?? 'NSE', 'opt', $t['ts'] ?? null);
        $net = round($gross - $ch, 2);
        $res = ['gross' => $gross, 'charges' => $ch, 'net' => $net];
        if (!$this->persist) {
            $d = date('Y-m-d', $t['ts'] ?? time());
            $this->mem[$d] = round(($this->mem[$d] ?? 0) + $net, 2);
            return $res;
        }

        $f = $this->ledgerFile($t['ts'] ?? null);
        $fp = @fopen($f . '.lock', 'c');
        if ($fp === false || !flock($fp, LOCK_EX)) throw new RuntimeException('Cannot lock daily ledger.');
        try {
            $d = $this->readLedger($t['ts'] ?? null);
            foreach ($d['trades'] as $old) {
                if (isset($t['trade_id']) && ($old['trade_id'] ?? null) === $t['trade_id']) {
                    return array_intersect_key($old, $res);
                }
            }
            $d['gross_pnl'] = round(($d['gross_pnl'] ?? 0) + $gross, 2);
            $d['charges'] = round(($d['charges'] ?? 0) + $ch, 2);
            $d['net_pnl'] = round($d['net_pnl'] + $net, 2);
            $d['trades'][] = [
                'trade_id' => $t['trade_id'] ?? null, 'ts' => $t['ts'] ?? time(),
                'time' => date('H:i:s', $t['ts'] ?? time()), 'bot' => $t['bot'] ?? 'ENGINE', 'symbol' => $t['symbol'],
                'index' => $t['index'] ?? null,
                'segment' => $t['segment'] ?? 'nse_fo', 'qty' => $t['qty'], 'entry' => $t['entry'], 'exit' => $t['exit'],
                'gross' => $gross, 'charges' => $ch, 'net' => $net, 'source' => $t['source'] ?? 'estimated', 'reason' => $t['reason'] ?? '',
            ];
            atomicWrite($f, json_encode($d, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } finally {
            fclose($fp);
        }
        return $res;
    }

    public function dayNet(?int $ts = null): float
    {
        if (!$this->persist) return (float)($this->mem[date('Y-m-d', $ts ?? time())] ?? 0.0);
        return (float)$this->readLedger($ts)['net_pnl'];
    }

    public function availablePaperCapital(?int $ts = null, float $committed = 0.0): float
    {
        return max(0, $this->cfg['total_capital'] + min(0, $this->dayNet($ts)) - $committed);
    }

    public function remainingDailyRisk(?int $ts = null): float
    {
        return max(0, $this->cfg['max_daily_loss'] + min(0, $this->dayNet($ts)));
    }

    public function readLedger(?int $ts = null): array
    {
        $f = $this->ledgerFile($ts);
        if (!is_file($f)) return ['net_pnl' => 0.0, 'gross_pnl' => 0.0, 'charges' => 0.0, 'trades' => []];
        $d = json_decode((string)file_get_contents($f), true);
        if (!is_array($d) || !is_numeric($d['net_pnl'] ?? null) || !is_array($d['trades'] ?? null)) {
            throw new RuntimeException('Daily ledger is unreadable or invalid: ' . basename($f));
        }
        return $d;
    }

    public static function strategySummary(array $ledger): string
    {
        $groups = ['ENGINE' => ['trades' => 0, 'gross' => 0.0, 'charges' => 0.0, 'net' => 0.0]];
        foreach ($ledger['trades'] as $trade) {
            $bot = $trade['bot'] ?? 'UNKNOWN';
            $groups[$bot]['trades'] = ($groups[$bot]['trades'] ?? 0) + 1;
            foreach (['gross', 'charges', 'net'] as $field) {
                $groups[$bot][$field] = ($groups[$bot][$field] ?? 0.0) + (float)($trade[$field] ?? 0);
            }
        }
        $lines = [];
        foreach ($groups as $bot => $group) {
            $lines[] = sprintf('%s | %d trades | gross INR %.2f | charges INR %.2f | net INR %.2f',
                $bot, $group['trades'], $group['gross'], $group['charges'], $group['net']);
        }
        return implode("\n", $lines);
    }

    public static function portfolioSummary(array $ledger, float $capital): string
    {
        $trades = $ledger['trades'];
        $stats = BacktestingEngine::metrics(array_map(fn($trade) => $trade + ['entry_ts' => 0, 'exit_ts' => 0], $trades));
        $byIndex = [];
        $peak = $wins = 0;
        foreach ($trades as $trade) {
            $wins += $trade['net'] > 0 ? 1 : 0;
            $peak = max($peak, ($trade['entry'] ?? 0) * ($trade['qty'] ?? 0));
            $index = $trade['index'] ?? 'unlabelled';
            $byIndex[$index] = ($byIndex[$index] ?? 0) + $trade['net'];
        }
        $groups = [];
        foreach ($byIndex as $index => $net) $groups[] = sprintf('%s %.2f', $index, $net);
        return sprintf('Paper portfolio INR %.2f to %.2f | %d wins, %d non-wins | DD %.2f | peak premium %.2f',
            $capital, $capital + $ledger['net_pnl'], $wins, count($trades) - $wins, $stats['max_drawdown'] ?? 0, $peak)
            . ($groups ? "\nIndex net INR " . implode(' | ', $groups) : '');
    }

    public static function tradeId(array $position): string
    {
        return 'ENGINE|' . $position['segment'] . '|' . $position['symbol'] . '|' . $position['entry_ts'];
    }
}
