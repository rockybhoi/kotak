<?php
// MarketRegimeDetector.php - rule-based regime classifier (multiple independent indicators)
class MarketRegimeDetector
{
    public const TRADEABLE = ['strong_bullish', 'strong_bearish', 'weak_bullish', 'weak_bearish', 'volatility_breakout'];

    public static function classify(array $cfg, array $m): array
    {
        $reasons = [];
        $adx = $m['adx'];
        $why = fn($s) => $reasons[] = $s;

        // direction: kama slope + DI + price vs kama (teen me se kam se kam 2 agree)
        $votes = ($m['kama_slope'] > 0.15 ? 1 : ($m['kama_slope'] < -0.15 ? -1 : 0))
            + ($m['pdi'] > $m['mdi'] ? 1 : -1)
            + ($m['close'] > $m['kama'] ? 1 : -1);
        $dir = $votes >= 2 ? 1 : ($votes <= -2 ? -1 : 0);

        if ($m['atr_ratio'] >= $cfg['eng_atr_ratio_unstable'] || $m['last_range_atr'] >= 4.0) {
            return ['regime' => 'unstable_news', 'direction' => 0, 'strength' => 0.0, 'reasons' => ['ATR spike/outsized candle (news-driven risk)']];
        }
        $broke = ($m['orb_state'] ?? 0) !== 0 || $m['bos'] !== 0 || ($m['pd_break'] ?? 0) !== 0;
        if ($m['atr_ratio'] >= $cfg['eng_atr_ratio_expand'] && $m['range_exp'] >= 1.2 && $broke && $dir !== 0) {
            return ['regime' => 'volatility_breakout', 'direction' => $dir, 'strength' => clamp01(($m['atr_ratio'] - 1) / 1.0), 'reasons' => ["ATR expansion {$m['atr_ratio']}, structure break"]];
        }
        if ($m['atr_ratio'] <= $cfg['eng_atr_ratio_contract'] && $adx < $cfg['eng_adx_range']) {
            return ['regime' => 'volatility_contraction', 'direction' => 0, 'strength' => 0.0, 'reasons' => ['ATR contraction + low ADX']];
        }
        if ($adx < $cfg['eng_adx_range'] && $m['consistency'] < $cfg['eng_consistency_min']) {
            return ['regime' => 'sideways', 'direction' => 0, 'strength' => 0.0, 'reasons' => ["ADX {$adx} low, consistency {$m['consistency']}"]];
        }
        if ($dir === 0) {
            return ['regime' => 'sideways', 'direction' => 0, 'strength' => 0.0, 'reasons' => ['indicators direction par agree nahi']];
        }
        $strong = $adx >= $cfg['eng_adx_strong'] && $m['consistency'] >= $cfg['eng_consistency_min'] && abs($m['mom10']) >= 1.0;
        $weak = $adx >= $cfg['eng_adx_range'];
        if ($strong) {
            return ['regime' => $dir > 0 ? 'strong_bullish' : 'strong_bearish', 'direction' => $dir, 'strength' => clamp01($adx / 45), 'reasons' => ["ADX {$adx}, mom {$m['mom10']} ATR"]];
        }
        if ($weak) {
            return ['regime' => $dir > 0 ? 'weak_bullish' : 'weak_bearish', 'direction' => $dir, 'strength' => clamp01($adx / 60), 'reasons' => ["ADX {$adx} moderate"]];
        }
        return ['regime' => 'sideways', 'direction' => 0, 'strength' => 0.0, 'reasons' => ['trend strength insufficient']];
    }
}
