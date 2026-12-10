<?php
// Research-only Black-76 input from independent, same-expiry call/put books.
class ResearchPricing
{
    public static function reference(
        array $chain, array $option, int $ts, float $rate, int $maxAge, int $maxSkew
    ): ?array {
        $target = $option['q'];
        $years = OptionGreeksEngine::yearsToExpiry($option['e'], $ts);
        if ($years <= 0 || !QuoteParser::fresh($target, $ts, $maxAge) || !self::book($target)) return null;

        $pairs = [];
        foreach ($chain as $contract) {
            if ($contract['e'] !== $option['e'] || $contract['k'] == $option['k']) continue;
            $quote = $contract['q'];
            if (!QuoteParser::fresh($quote, $ts, $maxAge) || !self::book($quote) ||
                abs($quote['quote_ts'] - $target['quote_ts']) > $maxSkew) continue;
            $pairs[(string)$contract['k']][$contract['t']] = $quote;
        }

        $carry = exp($rate * $years);
        $intervals = [];
        foreach ($pairs as $strike => $pair) {
            if (!isset($pair['CE'], $pair['PE'])) continue;
            $call = $pair['CE'];
            $put = $pair['PE'];
            if (abs($call['quote_ts'] - $put['quote_ts']) > $maxSkew) continue;
            $intervals[] = [
                $strike + $carry * ($call['bid'] - $put['ask']),
                $strike + $carry * ($call['ask'] - $put['bid']),
            ];
        }

        // Find the region supported by the most independent strikes, excluding the tested strike.
        $support = 0;
        $regions = [];
        foreach ($intervals as [$start]) {
            $overlap = array_filter($intervals, fn($range) => $range[0] <= $start && $start <= $range[1]);
            $count = count($overlap);
            if ($count < $support) continue;
            if ($count > $support) $regions = [];
            $support = $count;
            $regions[] = [max(array_column($overlap, 0)), min(array_column($overlap, 1)),
                array_sum(array_map(fn($range) => $range[1] - $range[0], $overlap))];
        }
        if ($support < 2 || $support <= count($intervals) / 2) return null;
        if (max(array_column($regions, 0)) - min(array_column($regions, 1)) > ($option['tick'] ?? 0)) return null;
        // Sub-tick disagreement is unresolved by this option's book. Use the narrower source books.
        usort($regions, fn($a, $b) => ($a[2] <=> $b[2]) ?: ($a[0] <=> $b[0]));
        $bounds = $regions[0];
        if ($bounds[0] <= 0) return null;

        $forward = ($bounds[0] + $bounds[1]) / 2;
        $mid = ($target['bid'] + $target['ask']) / 2;
        $greeks = OptionGreeksEngine::greeks($mid, $forward, $option['k'], $years, $rate, $option['t'] === 'CE');
        return $greeks === null ? null : [
            'forward' => $forward, 'lower' => $bounds[0], 'upper' => $bounds[1],
            'support' => $support, 'pairs' => count($intervals), 'greeks' => $greeks,
        ];
    }

    public static function book(array $q): bool
    {
        return ($q['bid'] ?? 0) > 0 && ($q['ask'] ?? 0) >= $q['bid'] &&
            ($q['bid_qty'] ?? 0) > 0 && ($q['ask_qty'] ?? 0) > 0;
    }
}
