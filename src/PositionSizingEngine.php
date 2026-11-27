<?php
// PositionSizingEngine.php
class PositionSizingEngine
{
    // SL distance (premium points): underlying ATR ke hisaab se option ki sensitivity (delta) * multiple, bounded
    public static function stopDistance(array $cfg, float $entry, float $delta, float $atrU): float
    {
        $M = $atrU * sqrt($cfg['eng_expected_hold_min']) * $cfg['eng_move_mult'];
        $d = abs($delta) * $M * $cfg['eng_sl_move_frac'];
        return max($entry * $cfg['eng_sl_min_pct'], min($d, $entry * $cfg['eng_sl_max_pct']));
    }

    public static function size(array $cfg, float $entry, float $slDist, int $lot, float $capital, float $openExposure): array
    {
        $byRisk = (int)floor($cfg['eng_risk_per_trade'] / max(0.01, $slDist * $lot));
        $byBudget = (int)floor($cfg['eng_premium_budget'] / max(0.01, $entry * $lot));
        $byExposure = (int)floor(max(0.0, $capital * $cfg['eng_max_exposure_pct'] - $openExposure) / max(0.01, $entry * $lot));
        $lots = max(0, min($byRisk, $byBudget, $byExposure, (int)$cfg['eng_max_lots']));
        return [
            'lots' => $lots, 'qty' => $lots * $lot, 'by_risk' => $byRisk, 'by_budget' => $byBudget, 'by_exposure' => $byExposure,
            'risk_rs' => round($lots * $lot * $slDist, 2), 'cost' => round($lots * $lot * $entry, 2),
        ];
    }
}
