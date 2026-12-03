<?php
// QuoteParser.php - Kotak quote item se tolerant field extraction. Missing field => null (kabhi fabricate nahi).
class QuoteParser
{
    private static function firstNum(array $q, array $keys): ?float
    {
        foreach ($keys as $k) {
            if (isset($q[$k]) && is_numeric($q[$k]) && is_finite((float)$q[$k]) && (float)$q[$k] >= 0) return (float)$q[$k];
        }
        return null;
    }

    public static function parse(array $q): array
    {
        $ohlc = is_array($q['ohlc'] ?? null) ? $q['ohlc'] : [];
        $bid = $ask = null;
        if (isset($q['depth']['buy'][0]['price']) && is_numeric($q['depth']['buy'][0]['price'])) $bid = (float)$q['depth']['buy'][0]['price'];
        if (isset($q['depth']['sell'][0]['price']) && is_numeric($q['depth']['sell'][0]['price'])) $ask = (float)$q['depth']['sell'][0]['price'];
        if ($bid !== null && $bid <= 0) $bid = null;
        if ($ask !== null && $ask <= 0) $ask = null;
        $updated = $q['lstup_time'] ?? null;
        $timestamp = is_numeric($updated) ? (int)$updated : (is_string($updated) ? strtotime($updated) : false);
        return [
            'quote_ts'   => $timestamp > 0 ? $timestamp : null,
            'bid_qty'    => self::firstNum($q['depth']['buy'][0] ?? [], ['quantity']),
            'ask_qty'    => self::firstNum($q['depth']['sell'][0] ?? [], ['quantity']),
            'ltp'        => self::firstNum($q, ['ltp']),
            'bid'        => $bid,
            'ask'        => $ask,
            'volume'     => self::firstNum($q, ['volume_traded_today', 'total_volume', 'volume']),
            'oi'         => self::firstNum($q, ['open_int', 'oi', 'open_interest']),
            'prev_close' => isset($ohlc['close']) && is_numeric($ohlc['close']) ? (float)$ohlc['close'] : null,
            'open'       => isset($ohlc['open']) && is_numeric($ohlc['open']) ? (float)$ohlc['open'] : null,
            'high'       => isset($ohlc['high']) && is_numeric($ohlc['high']) ? (float)$ohlc['high'] : null,
            'low'        => isset($ohlc['low']) && is_numeric($ohlc['low']) ? (float)$ohlc['low'] : null,
        ];
    }

    public static function fresh(array $quote, int $now, int $maxAge): bool
    {
        $ts = $quote['quote_ts'] ?? null;
        return $ts !== null && $ts <= $now && $now - $ts <= $maxAge && ($quote['ltp'] ?? 0) > 0;
    }

    public static function spreadPct(array $p): ?float
    {
        if ($p['bid'] === null || $p['ask'] === null || $p['ask'] < $p['bid']) return null;
        $mid = ($p['bid'] + $p['ask']) / 2;
        return $mid > 0 ? ($p['ask'] - $p['bid']) / $mid * 100 : null;
    }
}
