<?php
// TradeMonitor.php - open position ka lifecycle: broker SL reconcile, profit protection, exit, P&L, logging.
class TradeMonitor
{
    public ?array $mark = null;
    public ?array $positionQuote = null;
    public function __construct(
        private array $cfg,
        private object $access,          // optionQuote(), exchange()
        private OrderExecutionService $exec,
        private PnLCalculator $pnl,
        private RiskManagementEngine $risk,
        private TradingLogger $log
    ) {}

    public function manage(MarketDataService $md, array $lastM, int $ts): ?array
    {
        $this->mark = null;
        $this->positionQuote = null;
        $pos = $this->risk->st['position'];
        if ($pos === null) return null;
        $name = $pos['index'];
        $q = $this->access->optionQuote($name, $pos, $ts);
        if ($q !== null) $this->positionQuote = ['index' => $name, 'token' => $pos['token'], 'q' => $q];
        $und = $md->ltp($name);
        // Broker-confirmed fills reconcile even when the market-data feed is unavailable.
        $ss = $this->isLive() ? $this->exec->stopStatus($pos) : null;
        if ($ss !== null && $ss['filled']) return $this->finish($pos, $ss['avg'], 'broker SL filled', $ts, false);
        if (($this->cfg['eng_require_book_fill'] ?? false) && ($q === null || ($q['bid_qty'] ?? 0) < $pos['qty'] || QuoteParser::spreadPct($q) === null)) return null;

        if (($q['bid'] ?? 0) > 0) {
            $buy = $pos['entry'] * $pos['qty'];
            $sell = $q['bid'] * $pos['qty'];
            $this->mark = ['trade_id' => PnLCalculator::tradeId($pos), 'ts' => $q['quote_ts'] ?? $ts,
                'net' => round($sell - $buy - $this->pnl->charges($buy, $sell, $pos['exchange']), 2)];
        }
        if ($this->risk->killRequested()) {
            if (!$this->isLive() && $q === null) return null;
            return $this->close($pos, $q['ltp'] ?? $pos['entry'], $q['bid'] ?? null, 'kill switch (Telegram)', $ts);
        }
        // Live: broker SL fill/reject reconcile
        if ($ss !== null && !empty($ss['dead'])) {
            $this->log->alert("SL order {$ss['status']} ho gaya! Emergency exit.");
            return $this->close($pos, $q['ltp'] ?? $pos['entry'], $q['bid'] ?? null, 'emergency: SL order dead', $ts);
        }
        if ($q === null || $q['ltp'] === null) return null; // data nahi => decision nahi

        $ltp = $q['ltp'];
        // paper/sim SL (stop-limit conservative fill)
        if (!$this->isLive()) {
            if ($ltp <= $pos['sl']) {
                $tick = $pos['tick'] ?? 0.05;
                $fill = roundToTick(max($tick, min($pos['sl'], $ltp, $q['bid'] ?? $ltp) * (1 - $this->cfg['eng_paper_slippage_pct'] / 100)), $tick);
                return $this->finish($pos, $fill, $pos['sl'] >= $this->pnl->breakevenPrice($pos['entry'], $pos['qty'], $pos['exchange']) ? 'trailing SL hit (profit protected)' : 'initial SL hit', $ts, true);
            }
        }
        if (($this->cfg['eng_require_book_fill'] ?? false) &&
            abs($ts - ($md->idx[$name]['quote_ts'] ?? 0)) > $this->cfg['quote_max_age_sec']) $und = null;
        $d = ProfitProtectionEngine::decide($this->cfg, $this->pnl, $pos, ['ltp' => $ltp, 'und' => $und, 'm' => $lastM[$name] ?? null, 'ts' => $ts]);
        $pos = $d['pos'];
        if ($d['action'] === 'exit') return $this->close($pos, $ltp, $q['bid'] ?? null, $d['reason'], $ts);
        if ($d['action'] === 'move_sl') {
            if ($this->exec->modifyStop($pos, $d['new_sl'], $pos['segment'])) {
                $this->log->decision('sl_move', ['symbol' => $pos['symbol'], 'old_sl' => $pos['sl'], 'new_sl' => $d['new_sl'], 'ltp' => $ltp, 'why' => $d['reason']], $ts);
                $pos['sl'] = $d['new_sl'];
            } else {
                $this->log->info("SL modification unconfirmed {$pos['symbol']} -> {$d['new_sl']}", $ts);
            }
        }
        $this->risk->onPositionUpdate($pos);
        return null;
    }

    private function isLive(): bool
    {
        return empty($this->cfg['paper_trade']);
    }

    public function close(array $pos, float $ref, ?float $bid, string $reason, int $ts): ?array
    {
        $r = $this->exec->exit($pos, $ref, $bid, $pos['segment'], $ts);
        if (empty($r['ok'])) return null; // exit fail: position state rakhte hain, agle tick par retry / alert already bheja
        $trade = $this->finish($pos, $r['price'], $reason, $ts, !empty($r['estimated']));
        $this->exec->acknowledgePersisted($r);
        return $trade;
    }

    private function finish(array $pos, float $exitPx, string $reason, int $ts, bool $estimated): array
    {
        $res = $this->pnl->record([
            'trade_id' => PnLCalculator::tradeId($pos), 'bot' => 'ENGINE', 'index' => $pos['index'], 'symbol' => $pos['symbol'], 'segment' => $pos['segment'], 'qty' => $pos['qty'], 'entry' => $pos['entry'],
            'exit' => $exitPx, 'exchange' => $pos['exchange'], 'reason' => $reason, 'ts' => $ts, 'source' => !$this->isLive() ? 'paper-fill' : ($estimated ? 'estimated' : 'broker-fill'),
        ]);
        $this->risk->onExit($res['net'], $ts);
        $trade = $pos + ['exit' => $exitPx, 'exit_ts' => $ts, 'reason' => $reason] + $res;
        $available = $this->pnl->availablePaperCapital($ts);
        $brokerage = 2 * ($this->cfg['charges']['brokerage_opt'] ?? $this->cfg['charges']['brokerage_flat']);
        $this->log->decision('exit', [
            'WHY_EXIT' => $reason, 'symbol' => $pos['symbol'], 'index' => $pos['index'], 'regime' => $pos['regime'], 'confidence' => $pos['confidence'],
            'entry' => $pos['entry'], 'exit' => $exitPx, 'qty' => $pos['qty'], 'gross' => $res['gross'], 'charges' => $res['charges'], 'net' => $res['net'],
            'pnl_source' => !$this->isLive() ? 'paper-fill' : ($estimated ? 'estimated' : 'broker-fill'), 'hold_min' => round(($ts - $pos['entry_ts']) / 60, 1),
        ], $ts);
        $icon = $res['net'] >= 0 ? '✅' : '🔻';
        $this->log->notify("{$icon} <b>EXIT</b> {$pos['index']} {$pos['symbol']}\nReason: " . Telegram::esc($reason)
            . "\n{$pos['entry']} → {$exitPx} x{$pos['qty']}\nGross ₹{$res['gross']} | Charges ₹{$res['charges']} | <b>Net ₹{$res['net']}</b>"
            . sprintf("\nModeled brokerage INR %.2f | statutory and exchange INR %.2f\nAvailable capital INR %.2f | daily risk remaining INR %.2f",
                $brokerage, $res['charges'] - $brokerage, $available, $this->pnl->remainingDailyRisk($ts)), false);
        return $trade;
    }
}
