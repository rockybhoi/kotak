<?php
// MomentumEngine.php - 1-min candles se indicators ka snapshot (pure)
class MomentumEngine
{
    public static function withWarmup(array $prior, array $session): array
    {
        if (!$prior || !$session) return $session;
        // Preserve historical price movements without treating the overnight gap as minute momentum.
        $scale = $session[0]['o'] / $prior[array_key_last($prior)]['c'];
        foreach ($prior as &$bar) {
            foreach (['o', 'h', 'l', 'c'] as $field) $bar[$field] *= $scale;
            $bar['v'] = null;
        }
        unset($bar);
        return array_merge($prior, $session);
    }

    public static function compute(array $cfg, array $candles, ?array $vw, array $lv, ?array $session = null): ?array
    {
        $n = count($candles);
        if ($n < ($cfg['eng_min_candles'] ?? 30)) return null;
        $atrN = $cfg['eng_atr_period'];
        $atr = Indicators::atr($candles, $atrN);
        $aser = Indicators::atrSeries($candles, $atrN);
        $adx = Indicators::adx($candles, $cfg['eng_adx_period']);
        if ($atr === null || $atr <= 0 || $adx === null) return null;

        $closes = array_column($candles, 'c');
        $kama = Indicators::kamaSeries($closes, $cfg['eng_kama_er'], $cfg['eng_kama_fast'], $cfg['eng_kama_slow']);
        if (count($kama) < 7) return null;
        $kLast = end($kama);
        $kPrev5 = $kama[$n - 6] ?? reset($kama);
        $c = $closes[$n - 1];

        $mom10 = ($c - $closes[$n - 11]) / $atr;                       // 10-min momentum (ATR units)
        $momA = ($c - $closes[$n - 6]) / $atr;                          // last 5
        $momB = ($closes[$n - 6] - $closes[$n - 11]) / $atr;            // previous 5
        $accel = $momA - $momB;
        $dir = $mom10 > 0 ? 1 : ($mom10 < 0 ? -1 : 0);

        $agree = 0;
        for ($i = $n - 10; $i < $n; $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            if (($d > 0 && $dir > 0) || ($d < 0 && $dir < 0)) $agree++;
        }
        $cons = $agree / 10;

        $tail = array_slice($aser, -30);
        $atrMean = Indicators::mean($tail);
        $atrRatio = $atrMean > 0 ? $atr / $atrMean : 1.0;

        $last15 = array_slice($candles, -15);
        $rng15 = max(array_column($last15, 'h')) - min(array_column($last15, 'l'));
        $rangeExp = $rng15 / ($atr * sqrt(15));

        $last = $candles[$n - 1];
        $lastRangeAtr = ($last['h'] - $last['l']) / $atr;

        $rvol = null;
        $vols = array_column($candles, 'v');
        if (!in_array(null, array_slice($vols, -35), true) && $n >= 35) {
            $recent = Indicators::mean(array_slice($vols, -5));
            $base = Indicators::mean(array_slice($vols, -35, 30));
            if ($base > 0) $rvol = $recent / $base;
        }

        $orbS = null;
        if (!empty($lv['orb_high']) && !empty($lv['orb_low'])) {
            $orbS = $c > $lv['orb_high'] ? 1 : ($c < $lv['orb_low'] ? -1 : 0);
        }
        $c5 = Indicators::aggregate($session ?? $candles, 5);
        $sw = count($c5) >= 6 ? Indicators::swings($c5, 2) : ['high' => null, 'low' => null];
        $bos = 0; // break of structure
        if ($sw['high'] !== null && $c > $sw['high']) $bos = 1;
        if ($sw['low'] !== null && $c < $sw['low']) $bos = -1;

        $pd = null;
        if (!empty($lv['pdh']) && $c > $lv['pdh']) $pd = 1;
        if (!empty($lv['pdl']) && $c < $lv['pdl']) $pd = -1;

        $vwDist = $vw ? ($c - $vw['value']) / $atr : null;

        return [
            'n' => $n, 'close' => $c, 'atr' => $atr, 'atr_ratio' => $atrRatio,
            'adx' => $adx['adx'], 'pdi' => $adx['pdi'], 'mdi' => $adx['mdi'],
            'adx_rising' => $adx['adx_prev3'] !== null ? $adx['adx'] > $adx['adx_prev3'] : null,
            'kama' => $kLast, 'kama_slope' => ($kLast - $kPrev5) / $atr,
            'mom10' => $mom10, 'accel' => $accel, 'dir' => $dir, 'consistency' => $cons,
            'range_exp' => $rangeExp, 'last_range_atr' => $lastRangeAtr,
            'rvol' => $rvol, 'vwap_kind' => $vw['kind'] ?? null, 'vwap_dist' => $vwDist,
            'orb_state' => $orbS, 'bos' => $bos, 'pd_break' => $pd,
            'swing_high' => $sw['high'], 'swing_low' => $sw['low'],
            'last' => $last, 'prev' => $candles[$n - 2],
        ];
    }
}
