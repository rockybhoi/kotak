<?php
// MultiIndexScanner.php - saare indices rank karta he (normalized composite score). Weak => SKIP ALL.
class MultiIndexScanner
{
    public static function rank(array $cfg, MarketDataService $md, array $names, ?int $ts = null): array
    {
        $rows = [];
        foreach ($names as $name) {
            if (!$md->has($name)) continue;
            $s = $md->idx[$name];
            if ($ts !== null && ($s['quote_ts'] === null || $s['quote_ts'] > $ts || $ts - $s['quote_ts'] > $cfg['quote_max_age_sec'])) {
                $rows[] = ['index' => $name, 'warming_up' => true, 'candles' => count($s['candles']),
                    'score' => 0.0, 'eligible' => false, 'reasons' => [$s['quote_ts'] === null ? 'futures quote unavailable' : 'futures quote stale or future-dated']];
                continue;
            }
            $session = $md->candles($name);
            $candles = $session;
            $last = $session[array_key_last($session)]['t'] ?? null;
            if (count($session) >= 5 && count($session) < $cfg['eng_min_candles']
                && ($s['prior_candles'] ?? []) && $last - $session[count($session) - 5]['t'] === 240
                && $session[0]['t'] >= ($open = strtotime(date('Y-m-d', $last) . ' 09:15:00'))
                && $last < $open + $cfg['eng_min_candles'] * 60) {
                $candles = MomentumEngine::withWarmup($s['prior_candles'], $session);
            }
            $orb = $md->orb($name);
            $ready = $ts === null || ($last !== null && $last + 60 <= $ts && $ts - ($last + 60) < 60
                && date('Y-m-d', $last) === date('Y-m-d', $ts));
            $m = $ready ? MomentumEngine::compute($cfg, $candles, $md->vwap($name), [
                'orb_high' => $orb['high'] ?? null, 'orb_low' => $orb['low'] ?? null, 'pdh' => $s['pdh'], 'pdl' => $s['pdl'],
            ], $session) : null;
            if ($m === null) {
                $reason = !$ready && $last !== null ? 'latest completed session candle stale or future-dated' : 'warm-up (indicators ke liye candles kam)';
                $rows[] = ['index' => $name, 'warming_up' => true, 'candles' => count($session), 'score' => 0.0, 'eligible' => false, 'reasons' => [$reason]];
                continue;
            }
            $regime = MarketRegimeDetector::classify($cfg, $m);
            $pct = ($s['prev_close'] ?? 0) > 0 ? ($s['ltp'] - $s['prev_close']) / $s['prev_close'] * 100 : null;
            $rows[] = ['index' => $name, 'm' => $m, 'regime' => $regime, 'pct' => $pct, 'warming_up' => false];
        }
        // cross-sectional relative strength: |% change| ka percentile rank (threshold-free)
        $abs = [];
        foreach ($rows as $i => $r) if (!$r['warming_up'] && $r['pct'] !== null) $abs[$i] = abs($r['pct']);
        $rank = [];
        if (count($abs) >= 2) {
            asort($abs);
            $k = 0;
            $nn = count($abs) - 1;
            foreach ($abs as $i => $_) $rank[$i] = $nn > 0 ? $k++ / $nn : 0.5;
        }
        $W = $cfg['eng_score_weights'];
        foreach ($rows as $i => &$r) {
            if ($r['warming_up']) continue;
            $m = $r['m'];
            $comp = [
                'mom'   => clamp01(abs($m['mom10']) / 2.0),
                'trend' => clamp01($m['adx'] / 35),
                'cons'  => clamp01($m['consistency']),
                'exp'   => clamp01(($m['atr_ratio'] - 0.8) / 0.8),
                'rs'    => $rank[$i] ?? null,
                'vwap'  => $m['vwap_dist'] !== null ? clamp01(abs($m['vwap_dist']) / 1.5) : null,
                'rvol'  => $m['rvol'] !== null ? clamp01($m['rvol'] / 2.0) : null,
                'range' => clamp01($m['range_exp'] / 1.5),
            ];
            $num = $den = 0.0;
            foreach ($comp as $k => $v) {
                if ($v === null) continue; // unavailable => weights renormalize
                $num += $W[$k] * $v;
                $den += $W[$k];
            }
            $r['components'] = $comp;
            $r['future_oi'] = $ts === null ? null : OpenInterest::trend($md->idx[$r['index']]['future_samples'], $ts, $cfg['quote_max_age_sec']);
            $r['score'] = $den > 0 ? $num / $den : 0.0;
            $tradeable = in_array($r['regime']['regime'], MarketRegimeDetector::TRADEABLE, true);
            $r['eligible'] = $tradeable && $r['regime']['direction'] !== 0 && $r['score'] >= $cfg['eng_min_opportunity'];
            $r['reasons'] = $tradeable
                ? ($r['eligible'] ? ['regime ' . $r['regime']['regime'] . ', score ok'] : ['score ' . round($r['score'], 2) . ' < min ' . $cfg['eng_min_opportunity']])
                : ['regime ' . $r['regime']['regime'] . ' tradeable nahi'];
        }
        unset($r);
        usort($rows, fn($a, $b) => ($b['eligible'] <=> $a['eligible']) ?: ($b['score'] <=> $a['score']));
        return $rows;
    }
}
