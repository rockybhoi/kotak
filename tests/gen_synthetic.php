<?php
// SYNTHETIC data generator - sirf plumbing test ke liye (price model mera khud ka he, isliye P&L ka koi matlab nahi).
require __DIR__ . '/../bootstrap.php';
$out = $argv[1] ?? sys_get_temp_dir() . '/synth_snap';
$nDays = (int)($argv[2] ?? 9);
@mkdir($out, 0777, true);
foreach (glob("$out/*") as $f) @unlink($f);
mt_srand(42);
function gauss() { return sqrt(-2 * log(max(1e-12, mt_rand() / mt_getrandmax()))) * cos(2 * M_PI * mt_rand() / mt_getrandmax()); }
$IDX = [
    'NIFTY' => ['p' => 24000.0, 'step' => 50, 'lot' => 65, 'tick' => 9.0],
    'BANKNIFTY' => ['p' => 52000.0, 'step' => 100, 'lot' => 30, 'tick' => 22.0],
    'SENSEX' => ['p' => 80000.0, 'step' => 100, 'lot' => 20, 'tick' => 30.0],
];
$day = strtotime('2026-09-07');
$made = 0;
$pc = array_map(fn($x) => $x['p'], $IDX);
while ($made < $nDays) {
    $dow = (int)date('N', $day);
    if ($dow > 5) { $day += 86400; continue; }
    $date = date('Y-m-d', $day);
    $type = ['up', 'chop', 'down'][$made % 3];
    $expDay = ($made % 4 === 3) ? $day : $day + 2 * 86400; // kuch din expiry-day
    $exp1 = strtotime(date('Y-m-d', $expDay)); $exp2 = $exp1 + 7 * 86400;
    $cum = array_fill_keys(array_keys($IDX), 0);
    $price = $pc;
    $fh = fopen("$out/$date.jsonl", 'w');
    for ($m = 0; $m < 375; $m++) {
        $t0 = strtotime("$date 09:15:00") + $m * 60;
        $line = ['ts' => $t0 + 60, 'idx' => []];
        foreach ($IDX as $n => $c) {
            $drift = 0;
            if ($type === 'up' && $m > 20 && $m < 300) $drift = 0.15 * $c['tick'];
            if ($type === 'down' && $m > 20 && $m < 300) $drift = -0.15 * $c['tick'];
            $o = $price[$n]; $h = $o; $l = $o; $p = $o;
            for ($s = 0; $s < 6; $s++) { $p += $drift / 6 + gauss() * $c['tick'] * 0.41; $h = max($h, $p); $l = min($l, $p); }
            $price[$n] = $p;
            $v = (int)(8000 * (1 + ($type !== 'chop' ? 0.5 : 0) + 0.3 * gauss()) + 1000);
            $cum[$n] += max(500, $v);
            $F = $p;
            $chain = [];
            foreach ([[$exp1, 'W1'], [$exp2, 'W2']] as [$e, $tag]) {
                $T = OptionGreeksEngine::yearsToExpiry($e, $t0 + 60);
                if ($T <= 0) continue;
                $atm = round($F / $c['step']) * $c['step'];
                for ($k = -6; $k <= 6; $k++) {
                    $K = $atm + $k * $c['step'];
                    foreach (['CE', 'PE'] as $ty) {
                        $iv = 0.15 + 0.01 * abs($k) * 0.2 + 0.002 * gauss();
                        $px = OptionGreeksEngine::price($F, $K, $T, 0.065, $iv, $ty === 'CE');
                        if ($px < 0.5) continue;
                        $half = max(0.05, $px * 0.005);
                        $chain[] = ['s' => "$n{$tag}{$K}{$ty}", 'tk' => crc32("$n$tag$K$ty") % 1000000, 'k' => $K, 't' => $ty, 'e' => $e, 'l' => $c['lot'],
                            'q' => ['ltp' => round($px, 2), 'bid' => round($px - $half, 2), 'ask' => round($px + $half, 2), 'volume' => 1000, 'oi' => 5000]];
                    }
                }
            }
            $line['idx'][$n] = ['c' => ['t' => $t0, 'o' => round($o, 2), 'h' => round($h, 2), 'l' => round($l, 2), 'c' => round($p, 2), 'v' => $v], 'pc' => $pc[$n], 'ch' => $chain];
        }
        fwrite($fh, json_encode($line) . "\n");
    }
    fclose($fh);
    $pc = $price;
    $made++;
    $day += 86400;
}
echo "generated $made days in $out\n";
