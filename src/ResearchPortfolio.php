<?php
// A virtual ledger has no broker client and never writes to the baseline ledger.
class ResearchPortfolio
{
    private PnLCalculator $pnl;
    private RiskManagementEngine $risk;
    private ?array $pending = null;
    private ?string $exitReason = null;
    private array $trades = [];
    private array $rejects = [];
    private int $missing = 0;
    private int $signals = 0;
    private array $offered = [];
    private array $expiredEntries = [];
    private float $peakCommitted = 0.0;

    public function __construct(private array $cfg)
    {
        $this->pnl = new PnLCalculator($cfg, false);
        $this->risk = new RiskManagementEngine($cfg, $this->pnl);
    }

    public function reject(string $reason): void
    {
        $this->rejects[$reason] = 1 + ($this->rejects[$reason] ?? 0);
    }

    public function feedReset(): void
    {
        if ($this->pending !== null) $this->reject('entry cancelled on feed reset');
        $this->pending = null;
    }

    public function watchKey(): ?string
    {
        return $this->risk->st['position']['key'] ?? $this->pending['key'] ?? null;
    }

    public function pendingWatch(): ?array
    {
        return $this->pending === null ? null : array_intersect_key($this->pending,
            array_flip(['key', 'signal_ts', 'signal_at', 'quote_ts', 'symbol']));
    }

    public function availableCapital(int $ts): float
    {
        $reserved = $this->pending['reserved_cash'] ?? $this->risk->st['position']['reserved_cash'] ?? 0.0;
        return max(0.0, $this->cash($ts) - $reserved);
    }

    public function emergencyExit(): void
    {
        if ($this->risk->st['position'] !== null) $this->exitReason = 'operator kill';
    }

    public function offerRanked(array $candidates, int $ts): void
    {
        if (!$candidates) return;
        usort($candidates, fn($a, $b) => ($b['score'] <=> $a['score'])
            ?: strcmp($a['key'], $b['key']) ?: strcmp($a['profile'], $b['profile']));
        $unique = [];
        foreach ($candidates as $candidate) {
            $key = $candidate['key'];
            if (isset($unique[$key])) {
                $this->reject('duplicate same-contract signal');
                continue;
            }
            $unique[$key] = $candidate;
        }
        if ($this->watchKey() !== null) {
            $this->reject('portfolio already reserved or in position');
            return;
        }
        [$allowed, $reason] = $this->risk->canEnter($ts, 0);
        if (!$allowed) {
            $this->reject($reason);
            return;
        }
        foreach ($unique as $candidate) {
            if ($this->offer($candidate, $ts)) break;
        }
    }

    public function offer(array $candidate, int $ts): bool
    {
        $this->signals++;
        $this->offered[] = ['ts' => $ts, 'index' => $candidate['index'], 'symbol' => $candidate['symbol'],
            'profile' => $candidate['profile'], 'rank' => $candidate['score'] ?? null];
        [$allowed, $reason] = $this->entryAllowed($candidate, $ts);
        if (!$allowed || $this->pending !== null) {
            $this->reject($allowed ? 'pending entry' : $reason);
            return false;
        }
        $risk = $this->size($candidate, $candidate['limit'], $ts);
        if (!$risk['qty']) {
            $this->reject(implode(', ', $risk['reject']));
            return false;
        }
        $qty = $risk['qty'];
        $reserve = $candidate['limit'] * $qty + $this->feesReserved($candidate, $candidate['limit'], $qty, $ts);
        if ($reserve > $this->cash($ts)) {
            $this->reject('insufficient cash to reserve premium and fees');
            return false;
        }
        $this->peakCommitted = max($this->peakCommitted, $reserve);
        $candidate['reserved_cash'] = $reserve;
        $candidate['reserved_qty'] = $qty;
        $this->pending = $candidate + ['signal_ts' => $ts, 'signal_at' => microtime(true)];
        return true;
    }

    private function cash(int $ts): float
    {
        return $this->pnl->availablePaperCapital($ts);
    }

    private function feesReserved(array $c, float $entry, int $qty, int $ts): float
    {
        return $this->pnl->charges($entry * $qty, ($entry + max(0, $c['gain'])) * $qty, $c['exchange'], 'opt', $ts);
    }

    private function size(array $c, float $entry, int $ts): array
    {
        $cfg = $c['policy'];
        $tick = $c['tick'];
        $distance = PositionSizingEngine::stopDistance($cfg, $entry, $c['delta'], $c['atr_u']);
        $stop = max($tick, floor(($entry - $distance) / $tick + 1e-9) * $tick);
        $stopFill = $c['profile'] === 'hero_zero' ? 0.0 : max($tick,
            floor($stop * (1 - $cfg['eng_paper_slippage_pct'] / 100) / $tick + 1e-9) * $tick);
        return PositionSizingEngine::size($cfg, $entry, $entry - $stopFill, $c['lot'], $this->cash($ts), 0,
            $this->pnl, $c['exchange'], $stopFill, $ts) + ['stop' => $stop];
    }

    private function entryAllowed(array $candidate, int $ts): array
    {
        $hm = date('H:i:s', $ts);
        if ($hm < $candidate['policy']['eng_entry_start'] || $hm > $candidate['policy']['eng_entry_end']) {
            return [false, 'profile time window'];
        }
        return $this->risk->canEnter($ts, 0);
    }

    public function observe(array $books, array $underlying, int $ts): void
    {
        if ($this->risk->st['position'] !== null) {
            $this->manage($books, $underlying, $ts);
            return;
        }
        if ($this->pending === null || $ts <= $this->pending['signal_ts']) return;
        $candidate = $this->pending;
        if ($ts - $candidate['signal_ts'] > $this->cfg['eng_fill_timeout_sec']) {
            $this->pending = null;
            $this->reject('no timely fill at displayed price');
            $this->expiredEntries[] = ['index' => $candidate['index'], 'symbol' => $candidate['symbol'],
                'profile' => $candidate['profile'], 'signal_ts' => $candidate['signal_ts'],
                'deadline_ts' => $candidate['signal_ts'] + $this->cfg['eng_fill_timeout_sec'],
                'first_check_after_deadline_ts' => $ts,
                'last_blocker' => $candidate['last_quote_blocker'] ?? 'no newer contract quote within deadline'];
            return;
        }
        $q = $books[$candidate['key']] ?? [];
        if (($q['quote_ts'] ?? 0) <= $candidate['quote_ts']) return;
        if (!QuoteParser::fresh($q, $ts, $this->cfg['research_quote_age_sec']) || !ResearchPricing::book($q)) {
            $this->pending['last_quote_blocker'] = 'newer contract quote was stale or lacked a valid book';
            return;
        }
        $future = $underlying[$candidate['index']] ?? [];
        if (!QuoteParser::fresh($future, $ts, $this->cfg['research_quote_age_sec'])) {
            $this->pending['last_quote_blocker'] = 'no fresh underlying with the newer option quote';
            return;
        }
        if (($future['ltp'] - $candidate['invalidation']) * $candidate['dir'] <= 0) {
            $this->pending = null;
            $this->reject('underlying invalidated before fill');
            return;
        }
        [$allowed, $reason] = $this->entryAllowed($candidate, $ts);
        if (!$allowed) {
            $this->pending = null;
            $this->reject($reason);
            return;
        }
        $this->fill($candidate, $q, $ts);
    }

    private function fill(array $c, array $q, int $ts): void
    {
        $cfg = $c['policy'];
        $tick = $c['tick'];
        $slippage = $cfg['eng_paper_slippage_pct'] / 100;
        $entry = ceil(($q['ask'] * (1 + $slippage)) / $tick - 1e-9) * $tick;
        if ($entry > $c['limit'] || QuoteParser::spreadPct($q) > $cfg['eng_max_spread_pct']) {
            $this->pending['last_quote_blocker'] = 'newer book exceeded the limit or maximum spread';
            return;
        }
        $cfg['eng_max_lots'] = min($cfg['eng_max_lots'], intdiv($c['reserved_qty'], $c['lot']));
        $c['policy'] = $cfg;
        $size = $this->size($c, $entry, $ts);
        $stop = $size['stop'];
        $fullPremium = $c['profile'] === 'hero_zero';
        if ($size['qty'] <= 0) {
            $this->pending = null;
            $this->reject(implode(', ', $size['reject']));
            return;
        }
        // A whole-lot order remains pending if displayed quantity cannot fill it.
        if (min($q['ask_qty'], $q['bid_qty']) < $size['qty']) {
            $this->pending['last_quote_blocker'] = 'newer book lacked whole-lot depth';
            return;
        }
        $riskUnit = $entry - $stop;
        $projectedBid = $q['bid'] + $c['gain'];
        $projectedSale = max($tick, $projectedBid * (1 - $slippage));
        $friction = $entry - $q['bid'] + ($projectedBid - $projectedSale) +
            $this->pnl->charges($entry * $size['qty'], $projectedSale * $size['qty'], $c['exchange'], 'opt', $ts) / $size['qty'];
        if ($c['gain'] < $cfg['eng_min_edge_multiple'] * $friction ||
            $c['gain'] - $friction < $cfg['eng_min_rr'] * ($fullPremium ? $entry : $riskUnit)) {
            $this->pending = null;
            $this->reject('edge too small at executable entry');
            return;
        }
        $this->pending = null;
        $this->risk->onEntry($c + ['entry' => $entry, 'entry_ts' => $ts, 'qty' => $size['qty'],
            'risk_rs' => $size['risk_rs'], 'sl' => $stop, 'sl0' => $stop, 'risk_unit' => $riskUnit,
            'target' => $entry + $cfg['eng_target_r'] * $riskUnit, 'peak' => $entry, 'activated' => false,
            'und_inval' => $c['invalidation'], 'move_u' => $c['atr_u'] * sqrt($cfg['eng_expected_hold_min']),
            'managed_quote_ts' => $q['quote_ts'], 'entry_book' => array_intersect_key($q, array_flip(['quote_ts', 'bid', 'ask', 'bid_qty', 'ask_qty']))]);
    }

    private function manage(array $books, array $underlying, int $ts): void
    {
        $p = $this->risk->st['position'];
        $q = $books[$p['key']] ?? [];
        $cfg = $p['policy'];
        if ($ts >= strtotime(date('Y-m-d', $p['expiry']) . ' 15:30:00') ||
            !QuoteParser::fresh($q, $ts, $this->cfg['research_quote_age_sec']) || !ResearchPricing::book($q)) {
            $this->missing++;
            return;
        }
        if ($q['quote_ts'] <= $p['managed_quote_ts']) return;
        $p['managed_quote_ts'] = $q['quote_ts'];
        $future = $underlying[$p['index']] ?? [];
        $under = QuoteParser::fresh($future, $ts, $this->cfg['research_quote_age_sec']) ? $future['ltp'] : null;
        $decision = ProfitProtectionEngine::decide($cfg, $this->pnl, $p, ['ts' => $ts, 'ltp' => $q['bid'], 'und' => $under]);
        if ($q['bid'] <= $p['sl']) $this->exitReason ??= $p['sl'] > $p['sl0'] ? 'trailing stop' : 'initial stop';
        if ($decision['action'] === 'exit') $this->exitReason ??= $decision['reason'];
        if ($this->exitReason !== null && $q['bid_qty'] >= $p['qty']) {
            $tick = $p['tick'];
            $price = max($tick, floor($q['bid'] * (1 - $cfg['eng_paper_slippage_pct'] / 100) / $tick + 1e-9) * $tick);
            $trade = array_intersect_key($p, array_flip(['profile', 'symbol', 'index', 'expiry', 'entry',
                'entry_ts', 'signal_ts', 'qty', 'exchange', 'risk_rs', 'strike', 'sl0', 'target', 'entry_book', 'reserved_cash'])) +
                ['exit' => $price, 'exit_ts' => $ts, 'ts' => $ts, 'reason' => $this->exitReason,
                    'exit_book' => array_intersect_key($q, array_flip(['quote_ts', 'bid', 'ask', 'bid_qty', 'ask_qty']))];
            $trade += $this->pnl->record($trade);
            $trade['available_capital'] = $this->cash($ts);
            $this->trades[] = $trade;
            $this->risk->onExit($trade['net'], $ts);
            $this->exitReason = null;
            return;
        }
        if ($this->exitReason !== null) $this->missing++;
        $p = $decision['pos'];
        if ($this->exitReason === null && $decision['action'] === 'move_sl') $p['sl'] = $decision['new_sl'];
        $this->risk->onPositionUpdate($p);
    }

    public function report(): array
    {
        $rejected = $this->rejects;
        if ($this->pending !== null) $rejected['unfilled at end of recording'] = 1;
        arsort($rejected);
        $position = $this->risk->st['position'];
        $reserved = $this->pending['reserved_cash'] ?? $position['reserved_cash'] ?? 0.0;
        $ts = $this->trades ? end($this->trades)['ts'] : ($position['entry_ts'] ?? $this->pending['signal_ts'] ?? time());
        $brokerage = 2 * count($this->trades) * ($this->cfg['charges']['brokerage_opt'] ?? $this->cfg['charges']['brokerage_flat']);
        return ['capital' => $this->cfg['total_capital'], 'signals' => $this->signals,
            'reserved_cash' => round($reserved, 2), 'available_capital' => round($this->availableCapital($ts), 2),
            'pending_reservation' => round($this->pending['reserved_cash'] ?? 0, 2),
            'open_exposure' => round(($position['entry'] ?? 0) * ($position['qty'] ?? 0), 2),
            'remaining_daily_risk' => round($this->pnl->remainingDailyRisk($ts), 2),
            'peak_committed' => round($this->peakCommitted, 2),
            'brokerage' => round($brokerage, 2), 'other_charges' => round(array_sum(array_column($this->trades, 'charges')) - $brokerage, 2),
            'metrics' => BacktestingEngine::metrics($this->trades), 'trades' => $this->trades, 'offers' => $this->offered,
            'expired_entries' => $this->expiredEntries,
            'missing_execution_observations' => $this->missing,
            'unresolved' => $position === null ? null : array_intersect_key($position,
                array_flip(['profile', 'symbol', 'entry', 'entry_ts', 'qty', 'risk_rs'])),
            'rejections' => $rejected];
    }
}
