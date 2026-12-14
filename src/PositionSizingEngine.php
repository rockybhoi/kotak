<?php
// PositionSizingEngine.php
class PositionSizingEngine
{
    public static function withCapital(array $cfg, float $capital): array
    {
        if (!is_finite($capital) || $capital <= 0 || $capital > $cfg['total_capital']) {
            throw new InvalidArgumentException('Paper capital must be positive and within the configured maximum.');
        }
        foreach (['max_daily_loss', 'eng_premium_budget', 'eng_risk_per_trade'] as $key) {
            $cfg[$key] = floor(100 * $cfg[$key] * $capital / $cfg['total_capital'] + 1e-9) / 100;
            if ($cfg[$key] <= 0) throw new InvalidArgumentException('Paper capital is too small for the configured risk limits.');
        }
        $cfg['total_capital'] = $capital;
        return $cfg;
    }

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
        $capital = min($capital, (float)$cfg['total_capital']);
        $exposureLimit = max(0, $capital * $cfg['eng_max_exposure_pct'] - $openExposure);
        $qty = 0;
        $risk = 0.0;
        $cost = 0.0;
        $rejected = [];
        $oneLot = null;
        if ($lot > 0 && $entry > 0 && $slDist > 0) {
            for ($lots = 1; $lots <= $cfg['eng_max_lots']; $lots++) {
                $candidate = $lots * $lot;
                $premium = $entry * $candidate;
                $charges = $pnl->charges($premium, $stopFill * $candidate, $exchange, 'opt', $ts);
                $candidateRisk = $slDist * $candidate + $charges;
                if ($lots === 1) $oneLot = ['premium' => round($premium, 2), 'charges_at_stop' => $charges,
                    'risk_at_stop' => round($candidateRisk, 2), 'risk_limit' => $riskLimit];
                if ($premium > $cfg['eng_premium_budget']) $rejected[] = 'one lot exceeds premium budget after simulated slippage';
                if ($premium > $exposureLimit) $rejected[] = 'one lot exceeds remaining exposure';
                if ($premium + $charges > $capital - $openExposure) $rejected[] = 'one lot and charges exceed available capital';
                if ($candidateRisk > $riskLimit) $rejected[] = 'one lot stop loss and charges exceed remaining trade risk';
                if ($rejected) break;
                $qty = $candidate;
                $risk = $candidateRisk;
                $cost = $premium;
            }
        }
        return ['lots' => $lot > 0 ? intdiv($qty, $lot) : 0, 'qty' => $qty, 'risk_rs' => round($risk, 2),
            'cost' => round($cost, 2), 'one_lot' => $oneLot,
            'reject' => $qty ? [] : ($rejected ?: ['invalid lot, entry or stop distance'])];
    }
}
