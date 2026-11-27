<?php
// Indicators.php - pure functions (no I/O). Candle = ['t','o','h','l','c','v'(nullable)]
class Indicators
{
    public static function kamaSeries(array $closes, int $er = 10, int $fast = 2, int $slow = 30): array
    {
        $n = count($closes);
        if ($n <= $er) return [];
        $fs = 2 / ($fast + 1);
        $ss = 2 / ($slow + 1);
        $out = [];
        $kama = $closes[$er];
        $out[$er] = $kama;
        for ($i = $er + 1; $i < $n; $i++) {
            $change = abs($closes[$i] - $closes[$i - $er]);
            $vol = 0.0;
            for ($j = $i - $er + 1; $j <= $i; $j++) $vol += abs($closes[$j] - $closes[$j - 1]);
            $ratio = $vol > 0 ? $change / $vol : 0.0;
            $sc = pow($ratio * ($fs - $ss) + $ss, 2);
            $kama = $kama + $sc * ($closes[$i] - $kama);
            $out[$i] = $kama;
        }
        return $out;
    }

    // Wilder ATR (last value)
    public static function atr(array $c, int $n = 14): ?float
    {
        $cnt = count($c);
        if ($cnt < $n + 1) return null;
        $tr = [];
        for ($i = 1; $i < $cnt; $i++) {
            $tr[] = max($c[$i]['h'] - $c[$i]['l'], abs($c[$i]['h'] - $c[$i - 1]['c']), abs($c[$i]['l'] - $c[$i - 1]['c']));
        }
        $atr = array_sum(array_slice($tr, 0, $n)) / $n;
        for ($i = $n; $i < count($tr); $i++) $atr = ($atr * ($n - 1) + $tr[$i]) / $n;
        return $atr;
    }

    // ATR series (har candle par) - atr_ratio ke liye
    public static function atrSeries(array $c, int $n = 14): array
    {
        $cnt = count($c);
        if ($cnt < $n + 1) return [];
        $tr = [];
        for ($i = 1; $i < $cnt; $i++) {
            $tr[$i] = max($c[$i]['h'] - $c[$i]['l'], abs($c[$i]['h'] - $c[$i - 1]['c']), abs($c[$i]['l'] - $c[$i - 1]['c']));
        }
        $out = [];
        $atr = 0.0;
        for ($i = 1; $i <= $n; $i++) $atr += $tr[$i];
        $atr /= $n;
        $out[$n] = $atr;
        for ($i = $n + 1; $i < $cnt; $i++) {
            $atr = ($atr * ($n - 1) + $tr[$i]) / $n;
            $out[$i] = $atr;
        }
        return $out;
    }

    // Wilder ADX / +DI / -DI (needs >= 2n candles)
    public static function adx(array $c, int $n = 14): ?array
    {
        $cnt = count($c);
        if ($cnt < 2 * $n + 1) return null;
        $tr = $pdm = $mdm = [];
        for ($i = 1; $i < $cnt; $i++) {
            $up = $c[$i]['h'] - $c[$i - 1]['h'];
            $dn = $c[$i - 1]['l'] - $c[$i]['l'];
            $pdm[] = ($up > $dn && $up > 0) ? $up : 0.0;
            $mdm[] = ($dn > $up && $dn > 0) ? $dn : 0.0;
            $tr[] = max($c[$i]['h'] - $c[$i]['l'], abs($c[$i]['h'] - $c[$i - 1]['c']), abs($c[$i]['l'] - $c[$i - 1]['c']));
        }
        $sTr = array_sum(array_slice($tr, 0, $n));
        $sP = array_sum(array_slice($pdm, 0, $n));
        $sM = array_sum(array_slice($mdm, 0, $n));
        $dx = [];
        $pdi = $mdi = 0.0;
        for ($i = $n; $i <= count($tr); $i++) {
            if ($i > $n) {
                $sTr = $sTr - $sTr / $n + $tr[$i - 1];
                $sP = $sP - $sP / $n + $pdm[$i - 1];
                $sM = $sM - $sM / $n + $mdm[$i - 1];
            }
            $pdi = $sTr > 0 ? 100 * $sP / $sTr : 0.0;
            $mdi = $sTr > 0 ? 100 * $sM / $sTr : 0.0;
            $den = $pdi + $mdi;
            $dx[] = $den > 0 ? 100 * abs($pdi - $mdi) / $den : 0.0;
        }
        if (count($dx) < $n) return null;
        $adx = array_sum(array_slice($dx, 0, $n)) / $n;
        for ($i = $n; $i < count($dx); $i++) $adx = ($adx * ($n - 1) + $dx[$i]) / $n;
        $prev = null;
        if (count($dx) > $n + 3) { // 3 candle pehle ka ADX (rising/falling ke liye)
            $a = array_sum(array_slice($dx, 0, $n)) / $n;
            for ($i = $n; $i < count($dx) - 3; $i++) $a = ($a * ($n - 1) + $dx[$i]) / $n;
            $prev = $a;
        }
        return ['adx' => $adx, 'pdi' => $pdi, 'mdi' => $mdi, 'adx_prev3' => $prev];
    }

    // m-minute candles (minute multiple par aligned). Incomplete last bucket included=false by default.
    public static function aggregate(array $c, int $m, bool $includeLast = false): array
    {
        $out = [];
        $cur = null;
        foreach ($c as $k) {
            $b = intdiv($k['t'], $m * 60) * $m * 60;
            if ($cur === null || $cur['t'] !== $b) {
                if ($cur !== null) $out[] = $cur;
                $cur = ['t' => $b, 'o' => $k['o'], 'h' => $k['h'], 'l' => $k['l'], 'c' => $k['c'], 'v' => $k['v']];
            } else {
                $cur['h'] = max($cur['h'], $k['h']);
                $cur['l'] = min($cur['l'], $k['l']);
                $cur['c'] = $k['c'];
                if ($k['v'] !== null) $cur['v'] = ($cur['v'] ?? 0) + $k['v'];
            }
        }
        if ($cur !== null && $includeLast) $out[] = $cur;
        return $out;
    }

    // Fractal swings (k candles each side). Return last confirmed swing high / low.
    public static function swings(array $c, int $k = 2): array
    {
        $n = count($c);
        $hi = $lo = null;
        for ($i = $k; $i < $n - $k; $i++) {
            $isH = $isL = true;
            for ($j = 1; $j <= $k; $j++) {
                if ($c[$i]['h'] <= $c[$i - $j]['h'] || $c[$i]['h'] <= $c[$i + $j]['h']) $isH = false;
                if ($c[$i]['l'] >= $c[$i - $j]['l'] || $c[$i]['l'] >= $c[$i + $j]['l']) $isL = false;
            }
            if ($isH) $hi = $c[$i]['h'];
            if ($isL) $lo = $c[$i]['l'];
        }
        return ['high' => $hi, 'low' => $lo];
    }

    public static function mean(array $a): float
    {
        return count($a) ? array_sum($a) / count($a) : 0.0;
    }
}
