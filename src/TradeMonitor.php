<?php
// TradeMonitor.php - open position ka lifecycle: broker SL reconcile, profit protection, exit, P&L, logging.
class TradeMonitor
{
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
        $pos = $this->risk->st['position'];
        if ($pos === null) return null;
        $name = $pos['index'];
        $q = $this->access->optionQuote($name, $pos, $ts);
        $und = $md->ltp($name);

        if ($this->risk->killRequested()) {
            return $this->close($pos, $q['ltp'] ?? $pos['entry'], $q['bid'] ?? null, 'kill switch (Telegram)', $ts);
        }
        // Live: broker SL fill/reject reconcile
        $ss = $this->exec->stopStatus($pos);
        if ($ss !== null && $ss['filled']) return $this->finish($pos, $ss['avg'], 'broker SL filled', $ts, false);
        if ($ss !== null && !empty($ss['dead'])) {
            $this->log->alert("SL order {$ss['status']} ho gaya! Emergency exit.");
            return $this->close($pos, $q['ltp'] ?? $pos['entry'], $q['bid'] ?? null, 'emergency: SL order dead', $ts);
        }
        if ($q === null || $q['ltp'] === null || $und === null) return null; // data nahi => decision nahi

        $ltp = $q['ltp'];
        // paper/sim SL (stop-limit conservative fill)
        if (!$this->isLive()) {
            if ($ltp <= $pos['sl']) {
                $fill = roundToTick(min($pos['sl'], $ltp) * (1 - $this->cfg['eng_paper_slippage_pct'] / 100));
                return $this->finish($pos, $fill, $pos['sl'] >= $this->pnl->breakevenPrice($pos['entry'], $pos['qty'], $pos['exchange']) ? 'trailing SL hit (profit protected)' : 'initial SL hit', $ts, true);
            }
        }
        $d = ProfitProtectionEngine::decide($this->cfg, $this->pnl, $pos, ['ltp' => $ltp, 'und' => $und, 'm' => $lastM[$name] ?? null, 'ts' => $ts]);
        $pos = $d['pos'];
        if ($d['action'] === 'exit') return $this->close($pos, $ltp, $q['bid'] ?? null, $d['reason'], $ts);
        if ($d['action'] === 'move_sl') {
            if ($this->exec->modifyStop($pos, $d['new_sl'], $pos['segment'])) {
                $this->log->decision('sl_move', ['symbol' => $pos['symbol'], 'old_sl' => $pos['sl'], 'new_sl' => $d['new_sl'], 'ltp' => $ltp, 'why' => $d['reason']], $ts);
                $pos['sl'] = $d['new_sl'];
            } else {
                $this->log->info("SL modify fail {$pos['symbol']} -> {$d['new_sl']} (purana SL active)", $ts);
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
        return $this->finish($pos, $r['price'], $reason, $ts, !empty($r['estimated']));
    }

    private function finish(array $pos, float $exitPx, string $reason, int $ts, bool $estimated): array
    {
        $res = $this->pnl->record([
            'bot' => 'ENGINE', 'symbol' => $pos['symbol'], 'segment' => $pos['segment'], 'qty' => $pos['qty'], 'entry' => $pos['entry'],
            'exit' => $exitPx, 'exchange' => $pos['exchange'], 'reason' => $reason, 'ts' => $ts, 'source' => $estimated ? 'estimated' : 'broker-fill',
        ]);
        $this->risk->onExit($res['net'], $ts);
        $trade = $pos + ['exit' => $exitPx, 'exit_ts' => $ts, 'reason' => $reason] + $res;
        $this->log->decision('exit', [
            'WHY_EXIT' => $reason, 'symbol' => $pos['symbol'], 'index' => $pos['index'], 'regime' => $pos['regime'], 'confidence' => $pos['confidence'],
            'entry' => $pos['entry'], 'exit' => $exitPx, 'qty' => $pos['qty'], 'gross' => $res['gross'], 'charges' => $res['charges'], 'net' => $res['net'],
            'pnl_source' => $estimated ? 'estimated' : 'broker-fill', 'hold_min' => round(($ts - $pos['entry_ts']) / 60, 1),
        ], $ts);
        $icon = $res['net'] >= 0 ? '✅' : '🔻';
        $this->log->notify("{$icon} <b>EXIT</b> {$pos['symbol']}\nReason: " . Telegram::esc($reason) . "\n{$pos['entry']} → {$exitPx} x{$pos['qty']}\nGross ₹{$res['gross']} | Charges ₹{$res['charges']} | <b>Net ₹{$res['net']}</b>\nDay net (all bots): ₹" . $this->pnl->dayNet($ts), false);
        return $trade;
    }
}
