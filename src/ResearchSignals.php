<?php
class ResearchSignals
{
    public const PROFILES = ['opening', 'scalping', 'hero_zero', 'reversal', 'price_action', 'oi_momentum'];
    public const OPEN = '09:15:00';
    // Conservative paper research buffer before the modeled 15:30 expiry.
    public const HERO_EXIT = '15:25:00';

    public static function policy(array $cfg, string $profile): array
    {
        $hold = match ($profile) {
            'opening' => 10, 'scalping' => 5, 'hero_zero' => 3, 'reversal' => 8, 'price_action', 'oi_momentum' => 15,
        };
        if ($profile === 'opening') {
            $cfg['eng_entry_start'] = '09:30:00';
            $cfg['eng_entry_end'] = '09:44:59';
        }
        if ($profile === 'hero_zero') {
            $cfg['eng_entry_start'] = '15:00:00';
            $cfg['eng_expiry_exit_time'] = self::HERO_EXIT;
            $cfg['eng_squareoff_time'] = self::HERO_EXIT;
            // Leave time for the modeled hold and one last execution observation.
            $cutoff = strtotime('2000-01-01 ' . self::HERO_EXIT) - ($hold + 1) * 60;
            $cfg['eng_entry_end'] = date('H:i:s', $cutoff);
        }
        $cfg['eng_max_hold_min'] = $cfg['eng_expected_hold_min'] = $hold;
        return $cfg;
    }

    // Use complete, contiguous buckets only. A 1-minute gap never becomes a valid 5-minute bar.
    public static function complete(array $bars, int $minutes, int $ts): array
    {
        $size = $minutes * 60;
        $buckets = [];
        foreach ($bars as $bar) {
            $start = intdiv($bar['t'], $size) * $size;
            if ($bar['t'] % 60 === 0 && $start + $size <= $ts) $buckets[$start][$bar['t']] = $bar;
        }
        $complete = [];
        foreach ($buckets as $bucket) {
            if (count($bucket) !== $minutes) continue;
            ksort($bucket);
            $five = Indicators::aggregate(array_values($bucket), $minutes, true)[0];
            if (count(array_filter($bucket, fn($bar) => ($bar['v'] ?? null) !== null)) !== $minutes) $five['v'] = null;
            $complete[] = $five;
        }
        return $complete;
    }

    public static function setup(string $profile, array $bars, array $premium, int $dir, int $ts, ?float $prevClose, array $priorCandles = []): ?array
    {
        $minimum = $profile === 'reversal' ? 5 : 6;
        if (count($bars) < $minimum || count($premium) < 4) return null;
        $last = $bars[array_key_last($bars)];
        if ($ts < $last['t'] + 60 || $ts - ($last['t'] + 60) >= 60 ||
            $last['t'] - $bars[count($bars) - $minimum]['t'] !== ($minimum - 1) * 60) return null;
        $recent = array_slice($bars, -5);
        if ($last['t'] - $recent[0]['t'] !== 240) return null;
        [$a, $b, $c, $d] = array_column(array_slice($premium, -4), 'mid');
        $prior = $recent[3];
        $accel = ($last['c'] - 2 * $prior['c'] + $recent[2]['c']) * $dir;
        $aligned = ($last['c'] - $prior['c']) * $dir > 0;
        $atrBars = count($bars) < 15 ? MomentumEngine::withWarmup($priorCandles, $bars) : $bars;
        $atr = Indicators::atr($atrBars, 14);
        if (!$aligned || $atr === null || $atr <= 0 || $d <= $c) return null;

        $premiumAccel = $d - 2 * $c + $b;
        $history = array_slice($bars, -6, 4);
        $boundary = $dir > 0 ? max(array_column($history, 'h')) : min(array_column($history, 'l'));
        $wrongSide = fn(float $price, float $level): bool => ($price - $level) * $dir <= 0;
        $breakout = !$wrongSide($last['c'], $boundary) && $wrongSide($prior['c'], $boundary);
        $closeSeries = array_column(array_slice($bars, -10), 'c');
        $ema = array_shift($closeSeries);
        foreach ($closeSeries as $close) $ema += 2 / 6 * ($close - $ema);
        $reclaim = !$wrongSide($last['c'], $ema) && $wrongSide($prior['c'], $ema);
        $invalidation = $dir > 0 ? min($prior['l'], $last['l']) : max($prior['h'], $last['h']);
        $score = 1.0;

        if ($profile === 'opening') {
            $start = strtotime(date('Y-m-d', $ts) . ' ' . self::OPEN);
            $range = array_values(array_filter($bars, fn($bar) => $bar['t'] >= $start && $bar['t'] < $start + 900));
            if (count($range) !== 15) return null;
            $invalidation = $dir > 0 ? max(array_column($range, 'h')) : min(array_column($range, 'l'));
            // Require two completed closes outside the range, and no chase far outside it.
            if ($wrongSide($last['c'], $invalidation) || $wrongSide($prior['c'], $invalidation) || $premiumAccel <= 0 ||
                abs($last['c'] - $invalidation) > $atr) return null;
            if ($prevClose !== null && ($range[0]['o'] - $prevClose) * $dir > 0) $score += 0.25;
        } elseif ($profile === 'scalping') {
            $five = self::complete(array_slice($bars, -16), 5, $ts);
            if (count($five) < 2) return null;
            $f1 = $five[count($five) - 2];
            $f2 = end($five);
            if ($f2['t'] - $f1['t'] !== 300 || $ts - ($f2['t'] + 300) >= 300 ||
                ($f2['c'] - $f1['c']) * $dir <= 0 || (!$breakout && !$reclaim) ||
                $premiumAccel <= 0 || abs($last['c'] - $prior['c']) > $atr) return null;
        } elseif ($profile === 'hero_zero') {
            // A compression lasting two transitions, a higher close, and underlying acceleration.
            if ($accel <= 0 || $c < $b || $d <= max($a, $b, $c) ||
                abs($c - $b) > abs($b - $a) || $premiumAccel <= 0 || $d - $c > max($a, $b, $c)) return null;
        } elseif ($profile === 'reversal') {
            // Confirm a failed premium breakdown, followed by a higher low and a reclaim.
            $emaPremium = 0.5 * $c + 0.25 * $b + 0.25 * $a;
            if ($b >= $a || $c <= $b || $c >= $a || $d <= max($a, $emaPremium) || $accel < 0) return null;
        } elseif (in_array($profile, ['price_action', 'oi_momentum'], true)) {
            if ((!$breakout && !$reclaim) || $accel <= 0 || $premiumAccel <= 0 ||
                abs($last['c'] - $prior['c']) > $atr) return null;
        } else {
            return null;
        }
        return ['atr' => $atr, 'invalidation' => $invalidation, 'score' => $score];
    }
}
