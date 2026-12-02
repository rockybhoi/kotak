<?php
require __DIR__ . '/test_config.php';
$cfg = testConfig();
$ref = json_decode(file_get_contents(__DIR__ . '/greeks_ref.json'), true);
$bad = 0;
foreach ($ref as $c) {
    $p = OptionGreeksEngine::price($c['F'], $c['K'], $c['T'], $c['r'], $c['s'], $c['call']);
    $g = OptionGreeksEngine::greeks($p, $c['F'], $c['K'], $c['T'], $c['r'], $c['call']);
    $e1 = abs($p - $c['price']); $e2 = abs($g['iv'] - $c['s']); $e3 = abs($g['delta'] - $c['delta']); $e4 = abs($g['gamma'] - $c['gamma']) / $c['gamma'];
    printf("K=%d T=%.3f price php=%.4f ref=%.4f | iv roundtrip err=%.1e | delta err=%.1e | gamma rel err=%.1e | theta/min=%.4f vega=%.3f\n", $c['K'], $c['T'], $p, $c['price'], $e2, $e3, $e4, $g['theta_min'], $g['vega']);
    if ($e1 > 1e-3 || $e2 > 1e-4 || $e3 > 1e-4 || $e4 > 1e-3 || $g['theta_min'] <= 0) $bad++;
}
// put-call parity: C - P = disc*(F-K)
$F = 24000; $K = 24100; $T = 0.02; $r = 0.065; $s = 0.15;
$C = OptionGreeksEngine::price($F, $K, $T, $r, $s, true); $P = OptionGreeksEngine::price($F, $K, $T, $r, $s, false);
$par = abs(($C - $P) - exp(-$r * $T) * ($F - $K));
echo "put-call parity error: " . sprintf('%.2e', $par) . "\n"; if ($par > 1e-6) $bad++;
// Invalid inputs must cause a test failure if they return Greeks.
$belowIntrinsic = OptionGreeksEngine::greeks(0.01, 24100, 24000, 0.02, 0.065, true) === null;
$atExpiry = OptionGreeksEngine::greeks(100, 24000, 24000, 0.0, 0.065, true) === null;
echo ($belowIntrinsic ? 'PASS' : 'FAIL') . " rejects a price below intrinsic\n";
echo ($atExpiry ? 'PASS' : 'FAIL') . " rejects T=0\n";
$bad += (int)!$belowIntrinsic + (int)!$atExpiry;

// P&L: charges, breakeven
$pnl = new PnLCalculator($cfg, false);
$ch = $pnl->charges(150 * 65, 165 * 65, 'NSE');
$be = $pnl->breakevenPrice(150, 65, 'NSE');
$chk = (($be - 150) * 65) - $pnl->charges(150 * 65, $be * 65, 'NSE');
printf("charges for 150->165 x65 = Rs%.2f | breakeven exit = %.2f (net at BE = %.3f)\n", $ch, $be, $chk);
if (abs($chk) > 0.7) $bad++; // rounding: 0.01 x qty
$r = $pnl->record(['symbol' => 'X', 'qty' => 65, 'entry' => 150, 'exit' => 165]);
echo json_encode($r) . "\n";
echo $bad ? "FAILED $bad\n" : "ALL OK\n";
exit($bad ? 1 : 0);
