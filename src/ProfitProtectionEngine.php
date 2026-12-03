<?php
// ProfitProtectionEngine.php - cost-adjusted breakeven, ATR/structure trail, momentum-deterioration & time exits.
// Pure: position + market in => decision out. Execution TradeMonitor karta he.
class ProfitProtectionEngine
{
    // $pos: entry, qty, sl, sl0, risk_unit, peak, delta, dir, atr_u, entry_ts, expiry, exchange, activated, und_inval, target
    // $mk : ltp (option), und (underlying), m (momentum snapshot or null), ts
    public static function decide(array $cfg, PnLCalculator $pnl, array $pos, array $mk): array
    {
        $ts = $mk['ts'];
        $ltp = $mk['ltp'];
        $tick = $pos['tick'] ?? 0.05;
        $hm = date('H:i:s', $ts);
        $pos['peak'] = max($pos['peak'], $ltp);

        // 1. time / expiry exits
        if ($hm >= $cfg['eng_squareoff_time']) return ['action' => 'exit', 'reason' => 'EOD square-off', 'pos' => $pos];
        if (date('Y-m-d', $pos['expiry']) === date('Y-m-d', $ts) && $hm >= $cfg['eng_expiry_exit_time']) return ['action' => 'exit', 'reason' => 'expiry-day forced exit', 'pos' => $pos];
        if (($ts - $pos['entry_ts']) >= $cfg['eng_max_hold_min'] * 60) return ['action' => 'exit', 'reason' => 'max holding time', 'pos' => $pos];

        // 2. hard target (R multiple)
        if ($ltp >= $pos['target']) return ['action' => 'exit', 'reason' => 'target ' . $cfg['eng_target_r'] . 'R', 'pos' => $pos];

        // 3. underlying invalidation (option SL se pehle underlying structure tootna)
        $dir = $pos['dir'];
        if ($mk['und'] !== null && ($mk['und'] - $pos['und_inval']) * $dir < 0) return ['action' => 'exit', 'reason' => 'underlying invalidation level broke', 'pos' => $pos];

        // 4. momentum deterioration (sirf jab trade profit me ho ya hold time > 5 min)
        $m = $mk['und'] !== null ? ($mk['m'] ?? null) : null;
        if ($m !== null && ($ltp > $pos['entry'] || ($ts - $pos['entry_ts']) > 300)) {
            $against = ($m['kama_slope'] * $dir < -0.15) && (($m['close'] - $m['kama']) * $dir < 0) && ($m['mom10'] * $dir < 0);
            if ($against && !empty($cfg['replay_exit_confirmed'])) {
                $prior = $m['previous_close_signal'] ?? null;
                $against = $prior !== null && $prior['kama_slope'] * $dir < -0.15
                    && ($prior['close'] - $prior['kama']) * $dir < 0 && $prior['mom10'] * $dir < 0;
            }
            if ($against) return ['action' => 'exit', 'reason' => 'momentum deterioration (kama/price/mom against)', 'pos' => $pos];
        }

        // 5. SL management: breakeven (cost-adjusted) -> trail
        $new = null;
        $be = $pnl->breakevenPrice($pos['entry'], $pos['qty'], $pos['exchange']);
        if (!$pos['activated'] && $pos['peak'] >= $pos['entry'] + $cfg['eng_activate_r'] * $pos['risk_unit']) {
            $pos['activated'] = true;
            $new = $be + $tick;
        }
        if ($pos['activated']) {
            $volTrail = max($cfg['eng_trail_move_frac'] * abs($pos['delta']) * $pos['move_u'], $cfg['eng_trail_min_pct'] * $pos['peak']);
            $t = $pos['peak'] - $volTrail;
            // structure trail: underlying swing level ko first-order se option price me map karo
            if ($m !== null) {
                $sw = $dir > 0 ? $m['swing_low'] : $m['swing_high'];
                if ($sw !== null && (($mk['und'] - $sw) * $dir > 0)) {
                    $eq = $ltp - abs($pos['delta']) * abs($mk['und'] - $sw);
                    $t = max($t, $eq);
                }
            }
            $new = max($new ?? 0, $t, $be + $tick);
        }
        if ($new !== null) {
            $new = roundToTick($new, $tick);
            if ($new > $pos['sl'] + $tick && $new < $ltp) {
                return ['action' => 'move_sl', 'new_sl' => $new, 'reason' => $pos['activated'] ? 'trail/breakeven' : '', 'pos' => $pos];
            }
        }
        return ['action' => 'hold', 'pos' => $pos];
    }
}
