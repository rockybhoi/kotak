<?php
// StrikeSelectionEngine.php - dynamic ITM/ATM/OTM evaluation. Sasta hone ki wajah se kabhi OTM nahi chunta;
// score = expected net return on premium (Greeks + decay + spread + charges).
class StrikeSelectionEngine
{
    private array $hist = []; // token => [[ts, ltp, und], ...]

    public function observe(string $token, int $ts, float $ltp, float $und): void
    {
        $h = &$this->hist[$token];
        if ($h && $h[array_key_last($h)][0] >= $ts) return;
        $h[] = [$ts, $ltp, $und];
        if (count($h) > 90) array_shift($h);
    }

    public function history(string $token): array
    {
        return $this->hist[$token] ?? [];
    }

    // Premium momentum: actual premium change vs delta-explained change (last ~3 min)
    public function premiumMomentum(string $token, float $ltp, float $und, float $delta, int $ts): ?array
    {
        $h = $this->hist[$token] ?? [];
        if (count($h) < 4) return null;
        $ref = null;
        foreach ($h as $row) if ($ts - $row[0] >= 150 && $ts - $row[0] <= 400) $ref = $row; // ~3 min pehle ka observation
        if ($ref === null) return null;
        $actual = $ltp - $ref[1];
        $expected = $delta * ($und - $ref[2]);
        $prior = array_map(fn($r) => $r[1], array_slice($h, -11, 10));
        $recent = array_slice($h, -3);
        [$a, $b, $c] = $recent;
        $earlierMinutes = ($b[0] - $a[0]) / 60;
        $latestMinutes = ($c[0] - $b[0]) / 60;
        $acceleration = (($c[1] - $b[1]) / $latestMinutes - ($b[1] - $a[1]) / $earlierMinutes)
            / (($latestMinutes + $earlierMinutes) / 2);
        return ['acceleration' => $acceleration, 'change' => $actual, 'expected' => $expected, 'residual' => $actual - $expected, 'broke_high' => $ltp > max($prior), 'n' => count($h)];
    }

    // $chain: rows [symbol,token,strike,type,expiry,lot,q=>[ltp,bid,ask,volume,oi]]
    public function select(array $cfg, array $chain, float $F, int $dir, array $m, array $regime, int $ts, string $exchange, PnLCalculator $pnl): array
    {
        $type = $dir > 0 ? 'CE' : 'PE';
        $research = !in_array($cfg['replay_strategy'] ?? 'baseline', ['baseline', 'affordable'], true);
        $rows = array_values(array_filter($chain, fn($r) => $r['type'] === $type));
        if (!$rows) return ['best' => null, 'cands' => [], 'reason' => 'chain empty'];
        $exps = array_values(array_unique(array_column($rows, 'expiry')));
        sort($exps);
        $exps = array_slice($exps, 0, 2);

        $out = [];
        foreach ($exps as $exp) {
            $er = array_values(array_filter($rows, fn($r) => $r['expiry'] === $exp));
            $strikes = array_values(array_unique(array_column($er, 'strike')));
            sort($strikes);
            $step = $er[0]['grid_step'] ?? INF;
            if (!is_finite($step) && count($strikes) < 3 && !$research) continue;
            if (!is_finite($step)) {
                for ($i = 1; $i < count($strikes); $i++) $step = min($step, $strikes[$i] - $strikes[$i - 1]);
            }
            $atm = $er[0]['grid_atm'] ?? (is_finite($step) ? round($F / $step) * $step : $F);
            $T = OptionGreeksEngine::yearsToExpiry($exp, $ts);
            $hoursLeft = $T * 365 * 24;
            $isExpiryDay = date('Y-m-d', $exp) === date('Y-m-d', $ts);
            $byStrike = [];
            foreach ($er as $r) $byStrike[(string)$r['strike']] = $r;

            $keys = $research ? $strikes : array_map(fn($off) => $atm + $dir * $off * $step, $cfg['eng_strike_offsets']);
            foreach ($keys as $k) {
                $off = is_finite($step) ? ($k - $atm) / ($dir * $step) : null;
                $r = $byStrike[(string)$k] ?? null;
                if (!$r) continue;
                $c = ['symbol' => $r['symbol'], 'token' => $r['token'], 'strike' => $k, 'offset' => $off, 'type' => $type, 'expiry' => $exp, 'lot' => $r['lot'], 'tick' => $r['tick'] ?? null, 'expiry_day' => $isExpiryDay, 'reject' => []];
                $q = $r['q'];
                $ltp = $q['ltp'];
                $c['ltp'] = $ltp;
                $c['quote_ts'] = $q['quote_ts'] ?? null;
                $c['volume'] = $q['volume'] ?? null;
                $c['oi_flow'] = $r['oi_flow'] ?? null;
                $c['ask'] = $q['ask'];
                $c['bid'] = $q['bid'];
                $c['bid_qty'] = $q['bid_qty'] ?? null;
                $c['ask_qty'] = $q['ask_qty'] ?? null;
                if ($ltp === null || $ltp < $cfg['eng_min_option_ltp']) {
                    $c['reject'][] = 'ltp unavailable/too low';
                    $out[] = $c;
                    continue;
                }
                if ($T <= 0 || ($isExpiryDay && date('H:i:s', $ts) >= $cfg['eng_expiry_exit_time'])) $c['reject'][] = 'expiry cutoff reached';
                if ($isExpiryDay && $hoursLeft < $cfg['eng_min_expiry_hours']) $c['reject'][] = 'expiry too close (' . round($hoursLeft, 1) . 'h)';
                // spread / liquidity
                $sp = QuoteParser::spreadPct($q);
                $c['spread_pct'] = $sp;
                $c['spread_known'] = $sp !== null;
                $mid = $ltp;
                if ($sp === null) {
                    if (!$cfg['eng_allow_unknown_spread_paper'] || empty($cfg['paper_trade']) || !empty($cfg['eng_require_book_fill'])) $c['reject'][] = 'bid/ask unavailable (live ke liye zaroori)';
                    $spreadAbs = $ltp * 2 * $cfg['eng_paper_slippage_pct'] / 100; // assumed (flagged)
                } else {
                    if ($sp > $cfg['eng_max_spread_pct']) $c['reject'][] = 'spread ' . round($sp, 2) . '% > max';
                    $spreadAbs = $q['ask'] - $q['bid'];
                    $mid = ($q['ask'] + $q['bid']) / 2;
                }
                $c['spread_abs'] = $spreadAbs;
                if (!empty($cfg['eng_require_book_fill']) && empty($c['tick'])) $c['reject'][] = 'tick size unavailable';
                if ($r['lot'] <= 0) $c['reject'][] = 'invalid lot size';
                if ($r['lot'] * ($q['ask'] ?? $ltp) > $cfg['eng_premium_budget']) $c['reject'][] = 'lot cost over budget';

                $g = OptionGreeksEngine::greeks($mid, $F, $k, $T, $cfg['eng_risk_free_rate'], $type === 'CE');
                if ($g === null) {
                    $c['reject'][] = 'greeks unavailable (IV solve fail)';
                    $out[] = $c;
                    continue;
                }
                $c['greeks'] = $g;
                $ad = abs($g['delta']);
                $strongMom = in_array($regime['regime'], ['strong_bullish', 'strong_bearish', 'volatility_breakout'], true);
                $range = $isExpiryDay ? $cfg['eng_delta_expiry'] : ($strongMom ? $cfg['eng_delta_momentum'] : $cfg['eng_delta_normal']);
                $c['delta_range'] = $range;
                if ($ad < $range[0] || $ad > $range[1]) $c['reject'][] = 'delta ' . round($ad, 2) . ' range ke bahar';

                // expected payoff over hold horizon H (random-walk scale: ATR*sqrt(H))
                $H = $cfg['eng_expected_hold_min'];
                $Mv = $m['atr'] * sqrt($H) * $cfg['eng_move_mult'];
                $gain = $ad * $Mv + 0.5 * $g['gamma'] * $Mv * $Mv;
                $decay = $g['theta_min'] * $H;
                $costUnit = $pnl->costPerUnit($ltp, (int)$r['lot'], $exchange, $ts);
                $slippage = 0.0;
                if (empty($cfg['replay_legacy_cost_model']) && $sp !== null) {
                    $slipRate = $cfg['eng_paper_slippage_pct'] / 100;
                    $ask = $q['ask'];
                    $projectedBid = max($c['tick'] ?? 0.05, $q['bid'] + $gain - $decay);
                    $buy = $ask * (1 + $slipRate);
                    $sell = $projectedBid * (1 - $slipRate);
                    $slippage = ($buy - $ask) + ($projectedBid - $sell);
                    $lot = (int)$r['lot'];
                    if ($lot > 0) $costUnit = $pnl->charges($buy * $lot, $sell * $lot, $exchange, 'opt', $ts) / $lot;
                }
                // Unknown-spread fixtures already use a conservative slippage-derived proxy above.
                $friction = $spreadAbs + $slippage + $costUnit;
                $eNet = $gain - $decay - $friction;
                $c['exp'] = ['atr_1m' => $m['atr'], 'hold_min' => $H, 'move' => $Mv, 'gain' => $gain,
                    'decay' => $decay, 'spread' => $spreadAbs, 'fees' => $costUnit, 'slippage' => $slippage,
                    'friction' => $friction, 'net' => $eNet,
                    'net_floor' => max(0, ($cfg['eng_min_edge_multiple'] - 1) * $friction)];
                if (($gain - $decay) < $cfg['eng_min_edge_multiple'] * $friction) $c['reject'][] = 'expected move cost+decay ko cover nahi karta';
                if ($eNet <= 0) $c['reject'][] = 'expected net <= 0';

                $c['prem'] = $this->premiumMomentum($r['history_key'] ?? $r['token'], $ltp, $F, $g['delta'], $ts);
                $liq = $sp !== null ? 1 - clamp01($sp / (2 * $cfg['eng_max_spread_pct'])) : 0.7;
                $c['score'] = ($eNet / $ltp) * $liq;
                $out[] = $c;
            }
        }
        $ok = array_values(array_filter($out, fn($c) => !$c['reject']));
        usort($ok, fn($a, $b) => $b['score'] <=> $a['score']);
        return ['best' => $ok[0] ?? null, 'cands' => $out, 'reason' => $ok ? null : 'koi strike criteria pass nahi kar saka'];
    }
}
