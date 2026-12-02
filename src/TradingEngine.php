<?php
// TradingEngine.php - orchestrator: scan -> regime -> rank -> strike -> confirmations -> size -> execute.
// Live aur backtest dono isi class se chalte hain (sirf $access, $exec alag).
class TradingEngine
{
    public array $lastM = [];
    public array $trades = [];
    private StrikeSelectionEngine $strike;
    private TradeMonitor $monitor;
    private array $skipSeen = [];

    public function __construct(
        private array $cfg,
        private MarketDataService $md,
        private object $access,          // chain(), optionQuote(), exchange()
        private OrderExecutionService $exec,
        private RiskManagementEngine $risk,
        private PnLCalculator $pnl,
        private TradingLogger $log,
        private array $names
    ) {
        $this->strike = new StrikeSelectionEngine();
        $this->monitor = new TradeMonitor($cfg, $access, $exec, $pnl, $risk, $log);
    }

    // Same skip reason baar baar log na ho (10 min me ek baar)
    private function skip(int $ts, array $rec): void
    {
        $key = ($rec['WHY_SKIP'] ?? '') . '|' . ($rec['index'] ?? '');
        if (isset($this->skipSeen[$key]) && $ts - $this->skipSeen[$key] < 600) return;
        $this->skipSeen[$key] = $ts;
        $this->log->decision('skip', $rec, $ts);
        if (str_contains($rec['WHY_SKIP'] ?? '', 'daily loss limit')) {
            $this->log->alert($rec['WHY_SKIP'], true);
        }
    }

    public function position(): ?array
    {
        return $this->risk->st['position'];
    }

    public function manage(int $ts): ?array
    {
        $t = $this->monitor->manage($this->md, $this->lastM, $ts);
        if ($t) $this->trades[] = $t;
        return $t;
    }

    public function positionMark(): ?array
    {
        return $this->position() !== null ? $this->monitor->mark : null;
    }

    public function forceExit(string $reason, int $ts): ?array
    {
        $pos = $this->position();
        if (!$pos) return null;
        $q = $this->access->optionQuote($pos['index'], $pos, $ts);
        if ($q === null || ($q['ltp'] ?? 0) <= 0 ||
            (($this->cfg['eng_require_book_fill'] ?? false) && (($q['bid_qty'] ?? 0) < $pos['qty'] || QuoteParser::spreadPct($q) === null))) return null;
        $t = $this->monitor->close($pos, $q['ltp'], $q['bid'] ?? null, $reason, $ts);
        if ($t) $this->trades[] = $t;
        return $t;
    }

    private function openExposure(): float
    {
        $p = $this->position();
        return $p ? $p['entry'] * $p['qty'] : 0.0;
    }

    // Har closed 1-min candle par call karo (ts = candle close time)
    public function onCandleClose(int $ts): void
    {
        $rows = MultiIndexScanner::rank($this->cfg, $this->md, $this->names, $ts);
        foreach ($rows as $r) if (!$r['warming_up']) $this->lastM[$r['index']] = $r['m'];

        $scan = [];
        foreach ($rows as $r) {
            $scan[] = $r['warming_up'] ? ['index' => $r['index'], 'warming_up' => true, 'candles' => $r['candles']]
                : ['index' => $r['index'], 'regime' => $r['regime']['regime'], 'dir' => $r['regime']['direction'], 'score' => round($r['score'], 3), 'eligible' => $r['eligible'], 'adx' => round($r['m']['adx'], 1), 'atr_ratio' => round($r['m']['atr_ratio'], 2), 'why' => $r['reasons'][0]];
        }
        $top = $rows[0] ?? null;
        $this->log->decision('scan', ['indices' => $scan, 'selected' => ($top && !empty($top['eligible'])) ? $top['index'] : null], $ts);
        if (!$top || $top['warming_up']) return;

        // Top index ki chain observe karo (premium history banane ke liye) - position ho ya na ho
        $F = $this->md->ltp($top['index']);
        if ($F === null) return;
        $chain = $this->access->chain($top['index'], $ts, $F);
        foreach ($chain as $row) if ($row['q']['ltp'] !== null) $this->strike->observe($row['token'], $ts, $row['q']['ltp'], $F);

        if ($this->position() !== null) return; // position khuli he: monitor sambhalta he
        if (!$top['eligible']) {
            $this->skip($ts, ['WHY_SKIP' => 'koi eligible index nahi: ' . $top['index'] . ' - ' . $top['reasons'][0]]);
            return;
        }
        [$ok, $why] = $this->risk->canEnter($ts, $this->openExposure());
        if (!$ok) {
            $this->skip($ts, ['WHY_SKIP' => 'risk engine: ' . $why, 'index' => $top['index']]);
            return;
        }

        $dir = $top['regime']['direction'];
        $ex = $this->access->exchange($top['index']);
        $sel = $this->strike->select($this->cfg, $chain, $F, $dir, $top['m'], $top['regime'], $ts, $ex, $this->pnl);
        $best = $sel['best'];
        if ($best === null) {
            $rej = [];
            foreach ($sel['cands'] as $c) $rej[] = ($c['symbol'] ?? '?') . ': ' . implode('; ', $c['reject']);
            $this->skip($ts, ['WHY_SKIP' => 'strike selection: ' . ($sel['reason'] ?? ''), 'index' => $top['index'], 'rejected' => array_slice($rej, 0, 12)]);
            return;
        }
        $tick = $best['tick'] ?? 0.05;
        $entry = roundToTick(($best['ask'] ?? $best['ltp']) * (1 + $this->cfg['eng_paper_slippage_pct'] / 100), $tick);
        $slDist = PositionSizingEngine::stopDistance($this->cfg, $entry, $best['greeks']['delta'], $top['m']['atr']);
        $stop = roundToTick(max($tick, $entry - $slDist), $tick);
        $stopFill = roundToTick(max($tick, $stop * (1 - $this->cfg['eng_paper_slippage_pct'] / 100)), $tick);
        $capital = max(0, $this->cfg['total_capital'] + min(0, $this->pnl->dayNet($ts)));
        $size = PositionSizingEngine::size($this->cfg, $entry, $entry - $stopFill, (int)$best['lot'], $capital, $this->openExposure(), $this->pnl, $ex, $stopFill, $ts);
        if (($this->cfg['eng_require_book_fill'] ?? false) && (($best['ask_qty'] ?? 0) < $size['qty'] || ($best['bid_qty'] ?? 0) < $size['qty'])) {
            $this->skip($ts, ['WHY_SKIP' => 'insufficient top-of-book quantity', 'index' => $top['index']]);
            return;
        }
        $ev = EntrySignalEngine::evaluate($this->cfg, $top, $best, $size, $slDist);
        $checks = array_map(fn($c) => ['pass' => $c['pass'], 'avail' => $c['avail'], 'note' => $c['note']], $ev['checks']);
        if (!$ev['go']) {
            $this->log->decision('skip', ['WHY_SKIP' => 'confirmations: ' . ($ev['hard_fail'] ? 'hard fail ' . implode(',', $ev['hard_fail']) : 'confidence ' . $ev['confidence'] . ' < ' . $this->cfg['eng_min_confidence']), 'index' => $top['index'], 'strike' => $best['symbol'], 'confidence' => $ev['confidence'], 'checks' => $checks], $ts);
            return;
        }
        $this->execute($top, $best, $size, $slDist, $ev, $chain, $checks, $F, $ts);
    }

    private function execute(array $top, array $best, array $size, float $slDist, array $ev, array $chain, array $checks, float $F, int $ts): void
    {
        $seg = $this->md->idx[$top['index']]['segment'];
        $ex = $this->access->exchange($top['index']);
        $q = null;
        foreach ($chain as $r) if ($r['token'] === $best['token']) $q = $r['q'];
        $key = $top['index'] . '|' . $best['symbol'] . '|' . date('Ymd_Hi', $ts);
        $fill = $this->exec->enter($best, $size['qty'], $q['ask'] ?? $best['ltp'], $q['ask'] ?? null, $seg, $key, $ts);
        if (empty($fill['ok'])) {
            $this->log->decision('skip', ['WHY_SKIP' => 'execution: ' . $fill['reason'], 'index' => $top['index'], 'strike' => $best['symbol']], $ts);
            return;
        }
        $entry = $fill['price'];
        $qty = $fill['qty'];
        $tick = $best['tick'] ?? 0.05;
        $sl = roundToTick(max($tick, $entry - $slDist), $tick);
        $dir = $top['regime']['direction'];
        $m = $top['m'];
        $sw = $dir > 0 ? $m['swing_low'] : $m['swing_high'];
        $M = $m['atr'] * sqrt($this->cfg['eng_expected_hold_min']) * $this->cfg['eng_move_mult'];
        $inval = $F - $dir * $M;
        if ($sw !== null && ($F - $sw) * $dir > 0 && ($F - $sw) * $dir <= 1.5 * $M) $inval = $sw - $dir * 0.1 * $m['atr'];

        $st = $this->exec->placeStop($best, $qty, $sl, $seg);
        $pos = [
            'index' => $top['index'], 'symbol' => $best['symbol'], 'token' => $best['token'], 'strike' => $best['strike'], 'type' => $best['type'],
            'tick' => $tick, 'expiry' => $best['expiry'], 'lot' => $best['lot'], 'qty' => $qty, 'entry' => $entry, 'sl' => $sl, 'sl0' => $sl, 'risk_unit' => $slDist,
            'peak' => $entry, 'delta' => $best['greeks']['delta'], 'dir' => $dir, 'atr_u' => $m['atr'], 'move_u' => $M, 'entry_ts' => $ts, 'exchange' => $this->access->exchange($top['index']),
            'segment' => $seg, 'activated' => false, 'und_inval' => $inval, 'target' => roundToTick($entry + $this->cfg['eng_target_r'] * $slDist, $tick),
            'sl_order_id' => $st['order_id'] ?? null, 'regime' => $top['regime']['regime'], 'confidence' => $ev['confidence'], 'fill_estimated' => !empty($fill['estimated']),
        ];
        $this->risk->onEntry($pos);
        $this->log->decision('entry', [
            'WHY_TRADE' => $top['regime']['regime'] . ' / ' . $top['reasons'][0], 'WHY_THIS_INDEX' => $top['index'] . ' score ' . round($top['score'], 3) . ' (best of ' . count($this->names) . ')',
            'WHY_THIS_STRIKE' => $best['symbol'] . ' delta ' . round($best['greeks']['delta'], 2) . ' iv ' . round($best['greeks']['iv'] * 100, 1) . '% theta/min ' . round($best['greeks']['theta_min'], 3) . ' exp_net ' . round($best['exp']['net'], 2) . ($best['expiry_day'] ? ' [expiry day]' : ''),
            'WHY_THIS_ENTRY' => 'confidence ' . $ev['confidence'] . ' (uncalibrated) rr ' . $ev['rr'], 'checks' => $checks,
            'entry' => $entry, 'qty' => $qty, 'sl' => $sl, 'target' => $pos['target'], 'risk_rs' => $size['risk_rs'], 'cost' => round($entry * $qty, 2),
            'fill_estimated' => !empty($fill['estimated']), 'partial' => !empty($fill['partial']),
        ], $ts);
        $this->log->notify("🚀 <b>ENTRY</b> {$best['symbol']}\nIndex {$top['index']} | " . Telegram::esc($top['regime']['regime']) . "\nBuy {$qty} @ {$entry} | SL {$sl} | Target {$pos['target']}\nRisk ₹" . round($slDist * $qty) . " | Confidence {$ev['confidence']}", false);
        if (empty($st['ok'])) {
            $this->log->alert('Protective SL place nahi hua (' . ($st['reason'] ?? '') . '). Position turant exit kar raha hu.');
            $t = $this->monitor->close($pos, $best['ltp'], $q['bid'] ?? null, 'SL placement failed - safety exit', $ts);
            if ($t) $this->trades[] = $t;
        }
    }
}
