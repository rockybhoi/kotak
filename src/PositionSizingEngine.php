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

    public static function size(array $cfg, float $entry, float $slDist, int $lot, float $capital, float $openExposure, PnLCalculator $pnl, string $exchange, float $stopFill, int $ts): array
    {
        $remainingLoss = max(0, $cfg['max_daily_loss'] + min(0, $pnl->dayNet($ts)));
        $riskLimit = min($remainingLoss, $cfg['eng_risk_per_trade']);
        $exposureLimit = max(0, $capital * $cfg['eng_max_exposure_pct'] - $openExposure);
        $qty = 0;
        $risk = 0.0;
        $cost = 0.0;
        if ($lot > 0 && $entry > 0 && $slDist > 0) {
            for ($lots = 1; $lots <= $cfg['eng_max_lots']; $lots++) {
                $candidate = $lots * $lot;
                $premium = $entry * $candidate;
                $charges = $pnl->charges($premium, $stopFill * $candidate, $exchange, 'opt', $ts);
                $candidateRisk = $slDist * $candidate + $charges;
                if ($premium > $cfg['eng_premium_budget'] || $premium > $exposureLimit ||
                    $premium + $charges > $capital || $candidateRisk > $riskLimit) break;
                $qty = $candidate;
                $risk = $candidateRisk;
                $cost = $premium;
            }
        }
        return ['lots' => $lot > 0 ? intdiv($qty, $lot) : 0, 'qty' => $qty, 'risk_rs' => round($risk, 2), 'cost' => round($cost, 2)];
    }
}
