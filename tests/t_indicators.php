<?php
require __DIR__ . '/../bootstrap.php';
$c = json_decode(file_get_contents(__DIR__ . '/series.json'), true);
$ref = json_decode(file_get_contents(__DIR__ . '/ref.json'), true);
$atr = Indicators::atr($c, 14);
$adx = Indicators::adx($c, 14);
$k = Indicators::kamaSeries(array_column($c, 'c'), 10, 2, 30);
$out = ['atr' => $atr, 'adx' => $adx['adx'], 'pdi' => $adx['pdi'], 'mdi' => $adx['mdi'], 'kama' => end($k)];
$ok = true;
foreach ($out as $key => $v) {
    $d = abs($v - $ref[$key]);
    printf("%-5s php=%.6f ref=%.6f diff=%.2e %s\n", $key, $v, $ref[$key], $d, $d < 1e-6 ? 'OK' : 'MISMATCH');
    if ($d >= 1e-6) $ok = false;
}
// aggregate
$a5 = Indicators::aggregate($c, 5);
echo "aggregate 5m candles: " . count($a5) . " (expect ~" . intdiv(count($c), 5) . ")\n";
exit($ok ? 0 : 1);
