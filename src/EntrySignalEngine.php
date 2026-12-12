<?php
// EntrySignalEngine.php - independent confirmations + weighted confidence (UNCALIBRATED score - probability nahi).
class EntrySignalEngine
{
    public static function evaluate(array $cfg, array $row, array $cand, array $size, float $slDist): array
    {
        $m = $row['m'];
        $dir = $row['regime']['direction'];
        $W = $cfg['eng_check_weights'];
        $checks = [];
        $add = function ($name, $avail, $pass, $note, $hard = false) use (&$checks, $W) {
            $checks[$name] = ['avail' => $avail, 'pass' => $avail ? (bool)$pass : false, 'w' => $W[$name] ?? 1.0, 'hard' => $hard, 'note' => $note];
        };

        // A. underlying
        $aligned = ($m['kama_slope'] * $dir > 0) && (($m['pdi'] - $m['mdi']) * $dir > 0) && (($m['close'] - $m['kama']) * $dir > 0);
        $add('trend', true, $aligned && $row['regime']['direction'] !== 0, "kama/DI/price aligned=" . ($aligned ? 'yes' : 'no'), true);

        $brk = ($m['orb_state'] ?? 0) === $dir || $m['bos'] === $dir || ($m['pd_break'] ?? 0) === $dir;
        $last = $m['last'];
        $prev = $m['prev'];
        $pull = $dir > 0
            ? ($prev['l'] <= $m['kama'] + 0.5 * $m['atr'] && $last['c'] > $last['o'] && $last['c'] > $m['kama'])
            : ($prev['h'] >= $m['kama'] - 0.5 * $m['atr'] && $last['c'] < $last['o'] && $last['c'] < $m['kama']);
        $add('structure', true, $brk || $pull, 'breakout=' . ($brk ? 'yes' : 'no') . ' pullback=' . ($pull ? 'yes' : 'no'), true);
        $add('accel', true, $m['accel'] * $dir >= 0 && $m['mom10'] * $dir > 0, 'accel=' . round($m['accel'], 2) . ' mom=' . round($m['mom10'], 2));

        // B. volume
        $volAvail = $m['rvol'] !== null;
        $add('volume', $volAvail, $volAvail && $m['rvol'] >= $cfg['eng_rvol_min'], $volAvail ? 'rvol=' . round($m['rvol'], 2) : 'volume feed unavailable', !empty($cfg['eng_require_volume']));
        if (!$volAvail && !empty($cfg['eng_require_volume'])) $checks['volume']['pass'] = false;

        // C. option premium
        $p = $cand['prem'];
        $add('prem_strength', $p !== null, $p !== null && $p['change'] >= 0 && $p['residual'] >= -0.02 * $cand['ltp'], $p ? 'dprem=' . round($p['change'], 2) . ' residual=' . round($p['residual'], 2) : 'premium history kam');
        $add('prem_breakout', $p !== null, $p !== null && $p['broke_high'], $p ? 'broke own recent high=' . ($p['broke_high'] ? 'yes' : 'no') : 'premium history kam');
        $liqOk = $cand['spread_known'] ? $cand['spread_pct'] <= $cfg['eng_max_spread_pct'] : !empty($cfg['paper_trade']);
        $add('liquidity', true, $liqOk, $cand['spread_known'] ? 'spread ' . round($cand['spread_pct'], 2) . '%' : 'spread unknown (paper assumption)');

        // D. volatility regime + expected payoff
        $volOk = in_array($row['regime']['regime'], MarketRegimeDetector::TRADEABLE, true) && $cand['exp']['net'] > 0;
        $add('vol_regime', true, $volOk, $row['regime']['regime'] . ', expected net ' . round($cand['exp']['net'], 2), true);

        // E. risk
        $rr = $slDist > 0 ? $cand['exp']['net'] / $slDist : 0;
        $riskOk = $size['lots'] >= 1 && $rr >= $cfg['eng_min_rr'];
        $checks['risk'] = ['avail' => true, 'pass' => $riskOk, 'w' => 0.0, 'hard' => true, 'note' => "lots={$size['lots']} rr=" . round($rr, 2) . " sl_dist=" . round($slDist, 2)];

        $num = $den = 0.0;
        $hardFail = [];
        foreach ($checks as $k => $c) {
            if ($c['hard'] && !$c['pass']) $hardFail[] = $k;
            if (!$c['avail'] || $c['w'] <= 0) continue;
            $den += $c['w'];
            if ($c['pass']) $num += $c['w'];
        }
        $conf = $den > 0 ? $num / $den : 0.0;
        $mode = $cfg['replay_strategy'] ?? 'baseline';
        $future = $row['future_oi'] ?? [];
        $oiAligned = ($future['status'] ?? '') === 'changed' &&
            ($future['price_change'] ?? 0) * $dir > 0;
        $premiumAligned = $p !== null && $p['change'] > 0 && $p['broke_high'] &&
            ($p['acceleration'] ?? 0) > 0 && $cand['spread_known'] && $liqOk;
        $setups = [];
        if (($m['orb_state'] ?? 0) === $dir && $aligned) $setups[] = $dir > 0 ? 'opening range breakout' : 'opening range breakdown';
        if ($pull && $aligned) $setups[] = 'pullback continuation';
        if ($aligned && $checks['accel']['pass']) $setups[] = 'directional continuation';
        if ($oiAligned && $aligned) $setups[] = $future['pattern'] ?? 'futures OI-confirmed momentum';
        if ($premiumAligned && $aligned) $setups[] = 'premium breakout';
        if (($cand['expiry_day'] ?? false) && $aligned && $checks['accel']['pass']) $setups[] = 'expiry-day directional momentum';
        $evidence = match ($mode) {
            'baseline', 'affordable', 'allocation' => true,
            'price' => $checks['accel']['pass'],
            'oi' => $oiAligned,
            'premium' => $premiumAligned,
            'combined' => $checks['accel']['pass'] && ($oiAligned || $premiumAligned),
            default => throw new InvalidArgumentException('Unknown replay strategy'),
        };
        if (!$evidence) $hardFail[] = $mode . ' evidence unavailable or unconfirmed';
        $go = !$hardFail && $conf >= $cfg['eng_min_confidence'];
        return ['go' => $go, 'confidence' => round($conf, 3), 'checks' => $checks, 'hard_fail' => $hardFail,
            'oi_aligned' => $oiAligned, 'premium_aligned' => $premiumAligned, 'setups' => $setups, 'rr' => round($rr, 2)];
    }
}
