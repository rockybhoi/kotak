<?php
// OptionGreeksEngine.php - Black-76 (index futures ko forward maan kar). Greeks API se nahi aate to yahan calculate hote hain.
// Invalid input / no-solution => null (kabhi fabricate nahi).
class OptionGreeksEngine
{
    public static function N(float $x): float
    {
        // Normal CDF via erfc (Numerical Recipes Chebyshev, fractional error < 1.2e-7)
        $z = abs($x) / M_SQRT2;
        $t = 1.0 / (1.0 + 0.5 * $z);
        $r = $t * exp(-$z * $z - 1.26551223 + $t * (1.00002368 + $t * (0.37409196 + $t * (0.09678418 + $t * (-0.18628806 + $t * (0.27886807 + $t * (-1.13520398 + $t * (1.48851587 + $t * (-0.82215223 + $t * 0.17087277)))))))));
        $erfc = $r; // erfc(z) for z>=0
        return $x >= 0 ? 1 - 0.5 * $erfc : 0.5 * $erfc;
    }

    public static function pdf(float $x): float
    {
        return exp(-0.5 * $x * $x) / sqrt(2 * M_PI);
    }

    public static function price(float $F, float $K, float $T, float $r, float $sig, bool $call): float
    {
        $disc = exp(-$r * $T);
        if ($T <= 0 || $sig <= 0) return $disc * max($call ? $F - $K : $K - $F, 0);
        $sd = $sig * sqrt($T);
        $d1 = (log($F / $K) + 0.5 * $sd * $sd) / $sd;
        $d2 = $d1 - $sd;
        return $call ? $disc * ($F * self::N($d1) - $K * self::N($d2)) : $disc * ($K * self::N(-$d2) - $F * self::N(-$d1));
    }

    public static function impliedVol(float $price, float $F, float $K, float $T, float $r, bool $call): ?float
    {
        if ($price <= 0 || $F <= 0 || $K <= 0 || $T <= 0) return null;
        $disc = exp(-$r * $T);
        $intr = $disc * max($call ? $F - $K : $K - $F, 0);
        $upper = $disc * ($call ? $F : $K);
        if ($price <= $intr + 1e-9 || $price >= $upper) return null;
        $lo = 0.005;
        $hi = 4.0;
        if (self::price($F, $K, $T, $r, $hi, $call) < $price || self::price($F, $K, $T, $r, $lo, $call) > $price) return null;
        for ($i = 0; $i < 80; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::price($F, $K, $T, $r, $mid, $call) < $price) $lo = $mid;
            else $hi = $mid;
            if ($hi - $lo < 1e-7) break;
        }
        return ($lo + $hi) / 2;
    }

    // Return: iv, delta (wrt forward), gamma, theta_min (premium decay per minute, positive = loss), vega (per 1 vol pt)
    public static function greeks(float $price, float $F, float $K, float $T, float $r, bool $call): ?array
    {
        $iv = self::impliedVol($price, $F, $K, $T, $r, $call);
        if ($iv === null) return null;
        $disc = exp(-$r * $T);
        $sd = $iv * sqrt($T);
        $d1 = (log($F / $K) + 0.5 * $sd * $sd) / $sd;
        $delta = $call ? $disc * self::N($d1) : -$disc * self::N(-$d1);
        $gamma = $disc * self::pdf($d1) / ($F * $sd);
        $vega = $disc * $F * self::pdf($d1) * sqrt($T) / 100;
        $dt = min(15 / 525600, $T * 0.5);
        $theta = ($price - self::price($F, $K, $T - $dt, $r, $iv, $call)) / ($dt * 525600);
        return ['iv' => $iv, 'delta' => $delta, 'gamma' => $gamma, 'theta_min' => $theta, 'vega' => $vega];
    }

    // Expiry ka market close (15:30 IST) tak ka time, years me
    public static function yearsToExpiry(int $expiryTs, int $now): float
    {
        $close = strtotime(date('Y-m-d', $expiryTs) . ' 15:30:00');
        return max(0.0, ($close - $now) / (365 * 86400));
    }
}
