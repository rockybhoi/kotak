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
    private array $optionSamples = [];
    public array $regimes = [];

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

    public function positionQuote(): ?array
    {
        return $this->monitor->positionQuote;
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

    public function onCandleClose(int $ts, ?array $recordedChains = null, ?callable $entryTime = null, ?array $recordedScan = null, ?callable $researchSignal = null): void
    {
        $mode = $this->cfg['replay_strategy'] ?? 'baseline';
        $research = $mode !== 'baseline';
        $diagnostics = $research || $recordedChains !== null;
        foreach ($recordedScan['market_context'] ?? [] as $name => $context) {
            if (!$this->md->has($name) || !QuoteParser::fresh($context, $ts, $this->cfg['quote_max_age_sec'])) continue;
            $this->md->idx[$name]['quote_ts'] = $context['quote_ts'];
            $this->md->idx[$name]['ltp'] = $context['ltp'];
        }
        $rows = MultiIndexScanner::rank($this->cfg, $this->md, $this->names, $ts);
        if ($recordedScan !== null) {
            $byIndex = array_column($rows, null, 'index');
            $rows = [];
            foreach ($recordedScan['indices'] as $name => $observed) {
                if (!isset($byIndex[$name])) continue;
                $row = $byIndex[$name];
                $context = $recordedScan['market_context'][$name] ?? [];
                if (isset($context['rank'], $context['close_ts']) && $context['close_ts'] <= $ts &&
                    QuoteParser::fresh($context, $ts, $this->cfg['quote_max_age_sec'])) {
                    $row = $context['rank'];
                    $this->md->idx[$name]['last_close_ts'] = $context['close_ts'];
                }
                if (!$row['warming_up']) {
                    $row['score'] = $observed['score'];
                    $row['eligible'] = $observed['eligible'];
                    $row['reasons'] = [$observed['reason']];
                }
                $rows[] = $row;
            }
        }
        $top = $rows[0]['index'] ?? null;
        $this->regimes = [];
        $ranked = [];
        $scan = [];
        $exposureAtScan = $this->openExposure();
        $availableCapital = $diagnostics ? $this->pnl->availablePaperCapital($ts) : null;
        [$allowed, $riskReason] = $this->risk->canEnter($ts, $this->openExposure());
        // Drop inactive contracts to bound memory when strikes change.
        $this->optionSamples = array_filter($this->optionSamples,
            fn($series) => $ts - $series[array_key_last($series)]['quote_ts'] <= 600);

        foreach ($rows as $row) {
            $name = $row['index'];
            $this->regimes[$name] = $row['regime']['regime'] ?? $row['reasons'][0];
            $scan[$name] = ['score' => round($row['score'], 3), 'eligible' => $row['eligible'],
                'reason' => $row['reasons'][0], 'future_oi' => $row['future_oi'] ?? null,
                'completed_candles' => count($this->md->candles($name)),
                'regime' => $row['regime']['regime'] ?? null,
                'future_quote_ts' => $this->md->idx[$name]['quote_ts'],
                'fresh_recorded_contracts' => count($recordedChains[$name] ?? [])];
            if ($row['warming_up']) $scan[$name]['no_candidate_reason'] = $row['reasons'][0];
            if (!$row['warming_up']) {
                $previous = $this->lastM[$name] ?? null;
                $closeTs = $this->md->idx[$name]['last_close_ts'];
                if (($previous['candle_close_ts'] ?? null) !== $closeTs) {
                    $row['m']['previous_close_signal'] = $previous && $closeTs - $previous['candle_close_ts'] === 60
                        ? array_intersect_key($previous, array_flip(['kama_slope', 'kama', 'close', 'mom10'])) : null;
                    $row['m']['candle_close_ts'] = $closeTs;
                    $this->lastM[$name] = $row['m'];
                }
            }
            $F = $this->md->ltp($name);
            if ($F === null || (!$diagnostics && $name !== $top)) continue;
            if ($row['warming_up'] && !($research && $row['reasons'][0] === 'warm-up (indicators ke liye candles kam)')) continue;
            $baseline = !$research && $name === $top;
            $chain = $baseline || $research
                ? $this->access->chain($name, $ts, $F)
                : ($recordedChains[$name] ?? []);
            $chain = $this->observeOptions($chain, $name, $ts, $F, $baseline, $research);
            if ($diagnostics) $scan[$name]['chain_oi'] = OpenInterest::chain($chain, $F);
            if ($row['warming_up']) continue;
            $dir = $row['regime']['direction'];
            if ($dir === 0) {
                $scan[$name]['no_candidate_reason'] = 'no directional setup in current regime';
                continue;
            }
            $exchange = $this->access->exchange($name);
            $selection = $this->strike->select($this->cfg, $chain, $F, $dir, $row['m'], $row['regime'], $ts, $exchange, $this->pnl);
            if (!$selection['cands']) $scan[$name]['no_candidate_reason'] = $selection['reason'];

            foreach ($selection['cands'] as $candidate) {
                $reasons = $candidate['reject'];
                $review = !$reasons ? $this->evaluateContract($row, $candidate, $exchange, $ts) : null;
                if (!$row['eligible']) $reasons[] = $row['reasons'][0];
                if (!$allowed) $reasons[] = $riskReason;
                if ($review) $reasons = array_merge($reasons, $review['reject']);
                $passesChecks = !$reasons;
                $selected = $passesChecks && ($research || ($baseline && $candidate['token'] === ($selection['best']['token'] ?? null)));
                if (!$selected && !$reasons) {
                    $reasons[] = $baseline ? 'baseline ranked another strike first' : 'baseline ranked another index first';
                }
                if ($baseline && $candidate['token'] === ($selection['best']['token'] ?? null) && $reasons) {
                    $this->skip($ts, ['index' => $name, 'strike' => $candidate['symbol'], 'WHY_SKIP' => implode('; ', $reasons)]);
                }
                $item = ['row' => $row, 'candidate' => $candidate, 'review' => $review, 'chain' => $chain,
                    'F' => $F, 'reasons' => $reasons, 'eligible' => $selected, 'passes_checks' => $passesChecks];
                if ($selected || $diagnostics) $ranked[] = $item;
            }
            if ($baseline && !$selection['best'] && $row['eligible'] && $allowed) {
                $this->skip($ts, ['index' => $name, 'WHY_SKIP' => 'strike selection: ' . $selection['reason']]);
            }
        }

        if (!$allowed && $this->position() === null && $rows) $this->skip($ts, ['WHY_SKIP' => 'risk engine: ' . $riskReason]);
        $eligible = array_filter($ranked, fn($item) => $item['eligible']);
        $affordableRank = static fn($a, $b) => ($b['row']['score'] <=> $a['row']['score']) ?:
            ($b['candidate']['score'] <=> $a['candidate']['score']) ?: strcmp($a['candidate']['symbol'], $b['candidate']['symbol']);
        if ($mode === 'affordable') {
            usort($eligible, $affordableRank);
        } elseif ($research) {
            usort($eligible, static function ($a, $b) {
                // Rank complete executable candidates using the model reward/risk, evidence and spread-adjusted score.
                $score = static fn($item) => $item['review']['ev']['rr'] * $item['review']['ev']['confidence']
                    * $item['row']['score'] * $item['candidate']['score'];
                return ($score($b) <=> $score($a)) ?: strcmp($a['candidate']['symbol'], $b['candidate']['symbol']);
            });
        }
        $winner = $eligible ? reset($eligible) : null;
        if ($researchSignal !== null) {
            if ($winner !== null) {
                $winner['invalidation'] = $this->underlyingInvalidation($winner['row'], $winner['F']);
                $researchSignal($winner);
            }
            return;
        }
        if (!$research && !empty($this->cfg['shadow_affordable_selection'])) {
            $shadow = array_values(array_filter($ranked, fn($item) => $item['passes_checks'] &&
                $item['review']['size']['qty'] >= $item['candidate']['lot'] &&
                isset($item['candidate']['quote_ts']) && $item['candidate']['quote_ts'] <= $ts &&
                $ts - $item['candidate']['quote_ts'] <= $this->cfg['quote_max_age_sec']));
            // Keep the same one-position rule. Pick one fully checked candidate after index and strike ranking.
            usort($shadow, $affordableRank);
            if ($shadow) {
                $best = $shadow[0];
                $this->log->decision('shadow_candidate', ['mode' => 'affordable', 'qualified_count' => count($shadow),
                    'index' => $best['row']['index'], 'contract' => $best['candidate']['symbol'],
                    'size' => $best['review']['size'], 'expected_per_unit' => $best['candidate']['exp'],
                    'baseline_index' => $winner['row']['index'] ?? null,
                    'baseline_contract' => $winner['candidate']['symbol'] ?? null], $ts);
            }
        }
        $marketContext = [];
        if (!empty($this->cfg['shadow_affordable_selection'])) {
            foreach ($rows as $row) {
                if ($row['warming_up']) continue;
                $state = $this->md->idx[$row['index']];
                $marketContext[$row['index']] = ['quote_ts' => $state['quote_ts'], 'ltp' => $state['ltp'],
                    'close_ts' => $state['last_close_ts'], 'rank' => $row];
            }
        }
        $this->log->decision('scan', ['indices' => $scan, 'market_context' => $marketContext,
            'selected' => $winner['row']['index'] ?? null], $ts);
        $entryBlocked = $executionRejection = null;
        $filled = false;
        if ($winner) {
            $now = $entryTime !== null ? $entryTime() : $ts;
            if ($now === null) {
                $entryBlocked = 'shutdown or session cutoff reached during scan';
            } else {
                [$stillAllowed, $reason] = $this->risk->canEnter($now, $this->openExposure());
                if (!$stillAllowed) $entryBlocked = $reason;
                if ($entryTime !== null && $entryBlocked === null) {
                    $underlyingTs = $this->md->idx[$winner['row']['index']]['quote_ts'];
                    foreach ([$underlyingTs, $winner['candidate']['quote_ts']] as $quoteTs) {
                        if ($quoteTs === null || $quoteTs > $now || $now - $quoteTs > $this->cfg['quote_max_age_sec']) {
                            $entryBlocked = 'market quote expired before entry';
                            break;
                        }
                    }
                }
            }
            if ($entryBlocked !== null) {
                $this->skip($ts, ['index' => $winner['row']['index'], 'WHY_SKIP' => $entryBlocked]);
            } else {
                $r = $winner['review'];
                $executionRejection = $this->execute($winner['row'], $winner['candidate'], $r['size'], $r['distance'], $r['ev'], $winner['chain'], $r['checks'], $winner['F'], $now);
                $filled = $executionRejection === null;
            }
        }
        if (!$diagnostics) return;
        $availableExposure = max(0, $availableCapital * $this->cfg['eng_max_exposure_pct'] - $exposureAtScan);
        foreach ($ranked as $item) {
            $c = $item['candidate'];
            $row = $item['row'];
            $won = $winner && $winner['row']['index'] === $row['index'] && $winner['candidate']['token'] === $c['token'];
            $reasons = $item['reasons'];
            if (!$won && !$reasons) $reasons[] = 'lower ranked executable opportunity';
            $entered = $won && $filled;
            if ($won && !$entered) $reasons[] = $entryBlocked ?? $executionRejection;
            $ask = $c['ask'] ?? null;
            $bid = $c['bid'] ?? null;
            $lot = (int)$c['lot'];
            $tick = $c['tick'] ?? 0.05;
            $slippage = $this->cfg['eng_paper_slippage_pct'] / 100;
            $entry = $ask !== null ? roundToTick($ask * (1 + $slippage), $tick) : null;
            $required = $entry !== null ? round($entry * $lot, 2) : null;
            $sell = $bid !== null ? roundToTick(max($tick, $bid * (1 - $slippage)), $tick) : null;
            $charges = $required !== null && $bid !== null && $lot > 0
                ? $this->pnl->charges($required, $sell * $lot, $this->access->exchange($row['index']), 'opt', $ts) : null;
            // The risk check reports the streak before cooldown. Require cooldown to have elapsed.
            $lastExit = $this->risk->st['last_exit_ts'];
            $futureQuoteTs = $this->md->idx[$row['index']]['quote_ts'];
            $lossGuardShadow = $reasons === ['max consecutive losses'] &&
                $lastExit > 0 && $ts - $lastExit >= $this->cfg['eng_cooldown_min'] * 60 &&
                QuoteParser::fresh(['quote_ts' => $futureQuoteTs, 'ltp' => $item['F']], $ts, $this->cfg['quote_max_age_sec']) &&
                QuoteParser::fresh(['quote_ts' => $c['quote_ts'], 'ltp' => $c['ltp']], $ts, $this->cfg['quote_max_age_sec']) &&
                $c['spread_known'] && $c['ask_qty'] >= $item['review']['size']['qty'] &&
                $c['bid_qty'] >= $item['review']['size']['qty'];
            $this->log->decision('candidate', [
                'date' => date('Y-m-d', $ts), 'index' => $row['index'], 'symbol' => $c['symbol'],
                'direction' => $c['type'], 'strike' => $c['strike'], 'expiry' => date('Y-m-d', $c['expiry']),
                'premium' => $c['ltp'], 'lot' => $c['lot'],
                'option_token' => $c['token'], 'loss_guard_shadow' => $lossGuardShadow,
                'option_book' => ['ts' => $c['quote_ts'], 'bid' => $bid, 'ask' => $ask,
                    'bid_qty' => $c['bid_qty'], 'ask_qty' => $c['ask_qty']],
                'pricing_future' => ['token' => $this->md->idx[$row['index']]['future_token'] ?? null,
                    'ltp' => $item['F'], 'ts' => $futureQuoteTs],
                'one_lot_at_ask_inr' => $ask !== null ? round($ask * $lot, 2) : null,
                'capital_inr' => ['one_lot_premium_with_slippage' => $required, 'current_book_round_trip_charges' => $charges,
                    'available' => $availableCapital, 'unused_exposure' => $availableExposure,
                    'effective_premium_cap_before_fees' => min($this->cfg['eng_premium_budget'], $availableCapital, $availableExposure),
                    'size' => $item['review']['size'] ?? null],
                'sized_quantity' => $item['review']['size']['qty'] ?? null,
                'passed_entry_checks' => $item['eligible'],
                'volume' => $c['volume'], 'oi' => $c['oi_flow'],
                'futures_oi' => $row['future_oi'], 'premium_momentum' => $c['prem'] ?? null,
                'spread_pct' => $c['spread_pct'] ?? null, 'model_greeks' => $c['greeks'] ?? null,
                'regime' => $row['regime']['regime'],
                'strategy' => $this->cfg['replay_strategy'] ?? 'baseline',
                'index_score' => $row['score'], 'required_index_score' => $this->cfg['eng_min_opportunity'],
                'expected_per_unit' => $c['exp'] ?? null,
                'levels' => ['previous_high' => $this->md->idx[$row['index']]['pdh'], 'previous_low' => $this->md->idx[$row['index']]['pdl'],
                    'opening_range' => $this->md->orb($row['index']), 'swing_high' => $row['m']['swing_high'], 'swing_low' => $row['m']['swing_low'],
                    'vwap_or_twap' => $this->md->vwap($row['index'])],
                'momentum' => $row['m']['mom10'],
                'structure' => ['opening_range' => $row['m']['orb_state'], 'break_of_structure' => $row['m']['bos'],
                    'previous_session_break' => $row['m']['pd_break'], 'relative_volume' => $row['m']['rvol'],
                    'expiry_day' => $c['expiry_day']],
                'acceleration' => $row['m']['accel'], 'confidence' => $item['review']['ev']['confidence'] ?? null,
                'net_reward_per_unit' => $c['exp']['net'] ?? null, 'risk' => $item['review']['size']['risk_rs'] ?? null,
                'decision_latency_sec' => $ts - $this->md->idx[$row['index']]['last_close_ts'],
                'quote_age_sec' => $c['quote_ts'] !== null ? $ts - $c['quote_ts'] : null,
                'decision' => $entered ? 'BUY ' . $c['type'] : 'NO TRADE', 'reasons' => $reasons,
                'setups' => $item['review']['ev']['setups'] ?? [],
                'checks' => $item['review']['checks'] ?? [],
            ], $ts);
        }
    }

    private function observeOptions(array $chain, string $name, int $ts, float $F, bool $baseline, bool $research): array
    {
        foreach ($chain as &$contract) {
            $quote = $contract['q'];
            $key = $name . '|' . $contract['token'] . '|' . $contract['expiry'];
            $contract['history_key'] = $key;
            if (($quote['quote_ts'] ?? $ts) <= $ts && $quote['ltp'] !== null) {
                $this->optionSamples[$key] = OpenInterest::observe($this->optionSamples[$key] ?? [], $quote);
                if ($baseline || $research) {
                    $sampleTime = $research ? ($quote['quote_ts'] ?? null) : $ts;
                    if ($sampleTime !== null) $this->strike->observe($key, $sampleTime, $quote['ltp'], $F);
                }
            }
            $contract['oi_flow'] = OpenInterest::trend($this->optionSamples[$key] ?? [], $ts, $this->cfg['quote_max_age_sec']);
        }
        unset($contract);
        return $chain;
    }

    private function evaluateContract(array $row, array $best, string $exchange, int $ts): array
    {
        $tick = $best['tick'] ?? 0.05;
        $entry = roundToTick(($best['ask'] ?? $best['ltp']) * (1 + $this->cfg['eng_paper_slippage_pct'] / 100), $tick);
        $distance = PositionSizingEngine::stopDistance($this->cfg, $entry, $best['greeks']['delta'], $row['m']['atr']);
        $stop = roundToTick(max($tick, $entry - $distance), $tick);
        $stopFill = roundToTick(max($tick, $stop * (1 - $this->cfg['eng_paper_slippage_pct'] / 100)), $tick);
        $capital = $this->pnl->availablePaperCapital($ts);
        $size = PositionSizingEngine::size($this->cfg, $entry, $entry - $stopFill, (int)$best['lot'], $capital, $this->openExposure(), $this->pnl, $exchange, $stopFill, $ts);
        $ev = EntrySignalEngine::evaluate($this->cfg, $row, $best, $size, $distance);
        $checks = array_map(fn($c) => ['pass' => $c['pass'], 'avail' => $c['avail'], 'note' => $c['note']], $ev['checks']);
        $reject = $ev['hard_fail'];
        if (!$size['qty']) $reject = array_merge($reject, $size['reject']);
        if (($this->cfg['eng_require_book_fill'] ?? false) && (($best['ask_qty'] ?? 0) < $size['qty'] || ($best['bid_qty'] ?? 0) < $size['qty'])) {
            $reject[] = 'insufficient top-of-book quantity';
        }
        if (!$ev['go'] && !$ev['hard_fail']) $reject[] = 'confidence below configured threshold';
        return compact('distance', 'size', 'ev', 'checks', 'reject');
    }

    private function underlyingInvalidation(array $row, float $future): float
    {
        $dir = $row['regime']['direction'];
        $m = $row['m'];
        $swing = $dir > 0 ? $m['swing_low'] : $m['swing_high'];
        $move = $m['atr'] * sqrt($this->cfg['eng_expected_hold_min']) * $this->cfg['eng_move_mult'];
        $distance = $swing === null ? null : ($future - $swing) * $dir;
        return $distance !== null && $distance > 0 && $distance <= 1.5 * $move
            ? $swing - $dir * 0.1 * $m['atr'] : $future - $dir * $move;
    }

    private function execute(array $top, array $best, array $size, float $slDist, array $ev, array $chain, array $checks, float $F, int $ts): ?string
    {
        $seg = $this->md->idx[$top['index']]['segment'];
        $ex = $this->access->exchange($top['index']);
        $q = null;
        foreach ($chain as $r) if ($r['token'] === $best['token']) $q = $r['q'];
        $key = $top['index'] . '|' . $best['symbol'] . '|' . date('Ymd_Hi', $ts);
        $fill = $this->exec->enter($best, $size['qty'], $q['ask'] ?? $best['ltp'], $q['ask'] ?? null, $seg, $key, $ts);
        if (empty($fill['ok'])) {
            $reason = 'execution: ' . $fill['reason'];
            $this->log->decision('skip', ['WHY_SKIP' => $reason, 'index' => $top['index'], 'strike' => $best['symbol']], $ts);
            return $reason;
        }
        $entry = $fill['price'];
        $qty = $fill['qty'];
        $tick = $best['tick'] ?? 0.05;
        $sl = roundToTick(max($tick, $entry - $slDist), $tick);
        $dir = $top['regime']['direction'];
        $m = $top['m'];
        $M = $m['atr'] * sqrt($this->cfg['eng_expected_hold_min']) * $this->cfg['eng_move_mult'];
        $inval = $this->underlyingInvalidation($top, $F);

        $st = $this->exec->placeStop($best, $qty, $sl, $seg, $fill['journal_key'] ?? null);
        $pos = [
            'index' => $top['index'], 'symbol' => $best['symbol'], 'token' => $best['token'], 'strike' => $best['strike'], 'type' => $best['type'],
            'tick' => $tick, 'expiry' => $best['expiry'], 'lot' => $best['lot'], 'qty' => $qty, 'entry' => $entry, 'sl' => $sl, 'sl0' => $sl, 'risk_unit' => $slDist,
            'peak' => $entry, 'delta' => $best['greeks']['delta'], 'dir' => $dir, 'atr_u' => $m['atr'], 'move_u' => $M, 'entry_ts' => $ts, 'exchange' => $this->access->exchange($top['index']),
            'signal_latency_sec' => $ts - $this->md->idx[$top['index']]['last_close_ts'],
            'segment' => $seg, 'activated' => false, 'und_inval' => $inval, 'target' => roundToTick($entry + $this->cfg['eng_target_r'] * $slDist, $tick),
            'sl_order_id' => $st['order_id'] ?? null, 'regime' => $top['regime']['regime'], 'confidence' => $ev['confidence'], 'fill_estimated' => !empty($fill['estimated']),
        ];
        $this->risk->onEntry($pos);
        $this->exec->acknowledgePersisted($fill);
        if ($st['ok']) $this->exec->acknowledgePersisted($st);
        $cost = round($entry * $qty, 2);
        $fees = $this->pnl->charges($cost, $pos['target'] * $qty, $pos['exchange'], 'opt', $ts);
        $brokerage = 2 * ($this->cfg['charges']['brokerage_opt'] ?? $this->cfg['charges']['brokerage_flat']);
        $this->log->decision('entry', [
            'WHY_TRADE' => $top['regime']['regime'] . ' / ' . $top['reasons'][0], 'WHY_THIS_INDEX' => $top['index'] . ' score ' . round($top['score'], 3) . ' (best of ' . count($this->names) . ')',
            'WHY_THIS_STRIKE' => $best['symbol'] . ' delta ' . round($best['greeks']['delta'], 2) . ' iv ' . round($best['greeks']['iv'] * 100, 1) . '% theta/min ' . round($best['greeks']['theta_min'], 3) . ' exp_net ' . round($best['exp']['net'], 2) . ($best['expiry_day'] ? ' [expiry day]' : ''),
            'WHY_THIS_ENTRY' => 'confidence ' . $ev['confidence'] . ' (uncalibrated) rr ' . $ev['rr'], 'checks' => $checks,
            'entry' => $entry, 'qty' => $qty, 'sl' => $sl, 'target' => $pos['target'], 'risk_rs' => $size['risk_rs'],
            'cost' => $cost, 'committed' => $cost + $fees,
            'fill_estimated' => !empty($fill['estimated']), 'partial' => !empty($fill['partial']),
        ], $ts);
        $available = round($this->pnl->availablePaperCapital($ts, $cost + $fees), 2);
        $this->log->notify("🚀 <b>BASELINE ENTRY</b> {$top['index']} {$best['symbol']}\n" . Telegram::esc($top['regime']['regime'] . ' / ' . $top['reasons'][0])
            . "\nBuy {$qty} @ {$entry} | SL {$sl} | Target {$pos['target']}\nPremium INR {$cost} | Available INR {$available}"
            . sprintf("\nEstimated fees at target INR %.2f | brokerage %.2f | statutory and exchange %.2f", $fees, $brokerage, $fees - $brokerage)
            . sprintf("\nPaper committed INR %.2f | Daily risk remaining INR %.2f", $cost + $fees,
                max(0, $this->pnl->remainingDailyRisk($ts) - $size['risk_rs']))
            . "\nModeled risk INR {$size['risk_rs']} | Signal score {$ev['confidence']} (uncalibrated)", false);
        if (empty($st['ok'])) {
            $this->log->alert('Protective SL place nahi hua (' . ($st['reason'] ?? '') . '). Position turant exit kar raha hu.');
            $t = $this->monitor->close($pos, $best['ltp'], $q['bid'] ?? null, 'SL placement failed - safety exit', $ts);
            if ($t) $this->trades[] = $t;
        }
        return null;
    }
}
