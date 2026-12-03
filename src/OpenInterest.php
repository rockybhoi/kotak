<?php

class OpenInterest
{
    public static function observe(array $series, array $quote): array
    {
        $ts = $quote['quote_ts'] ?? null;
        $last = $series ? $series[array_key_last($series)] : null;
        if ($ts === null || ($last && $ts <= $last['quote_ts'])) return $series;
        if ($last && date('Y-m-d', $last['quote_ts']) !== date('Y-m-d', $ts)) $series = [];
        $series[] = ['quote_ts' => $ts, 'ltp' => $quote['ltp'], 'oi' => $quote['oi'] ?? null, 'volume' => $quote['volume'] ?? null];
        return array_slice($series, -3);
    }

    public static function trend(array $series, int $now, int $maxAge): array
    {
        $current = array_pop($series);
        $previous = array_pop($series);
        $older = array_pop($series);
        $out = ['status' => 'missing', 'current' => $current['oi'] ?? null, 'previous' => $previous['oi'] ?? null,
            'delta' => null, 'percent' => null, 'per_minute' => null, 'acceleration' => null,
            'price_change' => null, 'volume_change' => null, 'relative_volume_rate' => null, 'pattern' => null];
        if ($current === null || $current['oi'] === null) return $out;
        if (!QuoteParser::fresh($current, $now, $maxAge)) {
            $out['status'] = 'stale_quote';
            return $out;
        }
        if ($previous === null || $previous['oi'] === null) {
            $out['status'] = 'no_comparable_sample';
            return $out;
        }
        if ($current['quote_ts'] - $previous['quote_ts'] > 300) {
            $out['status'] = 'sample_gap';
            return $out;
        }
        $minutes = ($current['quote_ts'] - $previous['quote_ts']) / 60;
        $delta = $current['oi'] - $previous['oi'];
        $price = $current['ltp'] - $previous['ltp'];
        $out['status'] = $delta == 0 ? 'unchanged' : 'changed';
        $out['delta'] = $delta;
        $out['percent'] = $previous['oi'] > 0 ? 100 * $delta / $previous['oi'] : null;
        $out['price_change'] = $price;
        $out['per_minute'] = $delta / $minutes;
        if (isset($older['oi']) && $previous['quote_ts'] - $older['quote_ts'] <= 300) {
            $previousMinutes = ($previous['quote_ts'] - $older['quote_ts']) / 60;
            $previousRate = ($previous['oi'] - $older['oi']) / $previousMinutes;
            $out['acceleration'] = ($out['per_minute'] - $previousRate) / (($minutes + $previousMinutes) / 2);
        }
        if (isset($current['volume'], $previous['volume']) && $current['volume'] >= $previous['volume']) {
            $out['volume_change'] = $current['volume'] - $previous['volume'];
            if (isset($older['volume']) && $previous['volume'] > $older['volume'] && $previous['quote_ts'] - $older['quote_ts'] <= 300) {
                $priorRate = 60 * ($previous['volume'] - $older['volume']) / ($previous['quote_ts'] - $older['quote_ts']);
                $out['relative_volume_rate'] = ($out['volume_change'] / $minutes) / $priorRate;
            }
        }
        // These labels describe co-movement. They carry no information about trade aggressors.
        if ($price != 0 && $delta != 0) {
            $out['pattern'] = $price > 0
                ? ($delta > 0 ? 'possible_long_buildup' : 'possible_short_covering')
                : ($delta > 0 ? 'possible_short_buildup' : 'possible_long_unwinding');
        }
        return $out;
    }

    public static function chain(array $rows, float $underlying): array
    {
        $out = [];
        foreach ($rows as $row) {
            $oi = $row['oi_flow'] ?? null;
            if (!in_array($oi['status'] ?? '', ['changed', 'unchanged'], true)) continue;
            $expiry = (string)$row['expiry'];
            $side = $row['type'];
            $out[$expiry][$side][(string)$row['strike']] = $oi;
        }
        foreach ($out as &$expiry) {
            // Compare a fixed, matched sample over the two observations.
            $calls = array_intersect_key($expiry['CE'] ?? [], $expiry['PE'] ?? []);
            $puts = array_intersect_key($expiry['PE'] ?? [], $calls);
            $call = array_sum(array_column($calls, 'current'));
            $priorCall = array_sum(array_column($calls, 'previous'));
            $put = array_sum(array_column($puts, 'current'));
            $priorPut = array_sum(array_column($puts, 'previous'));
            $pcr = $call > 0 ? $put / $call : null;
            $priorPcr = $priorCall > 0 ? $priorPut / $priorCall : null;
            $expiry = ['matched_strikes' => count($calls), 'pcr' => $pcr, 'previous_pcr' => $priorPcr,
                'pcr_change' => $pcr !== null && $priorPcr !== null ? $pcr - $priorPcr : null,
                'call_above' => self::concentration($calls, $underlying, true),
                'put_below' => self::concentration($puts, $underlying, false)];
        }
        unset($expiry);
        return $out;
    }

    private static function concentration(array $strikes, float $underlying, bool $above): ?array
    {
        $side = array_filter($strikes, fn($strike) => $above ? (float)$strike >= $underlying : (float)$strike <= $underlying, ARRAY_FILTER_USE_KEY);
        if (!$side) return null;
        $current = $previous = [];
        foreach ($side as $strike => $oi) {
            $current[$strike] = $oi['current'];
            $previous[$strike] = $oi['previous'];
        }
        arsort($current, SORT_NUMERIC);
        arsort($previous, SORT_NUMERIC);
        $strike = array_key_first($current);
        $prior = array_key_first($previous);
        return ['strike' => (float)$strike, 'previous_strike' => (float)$prior, 'oi' => $current[$strike],
            'oi_change' => $current[$strike] - $previous[$strike], 'distance_points' => (float)$strike - $underlying,
            'migration_points' => (float)$strike - (float)$prior];
    }
}
