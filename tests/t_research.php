<?php
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/test_config.php';
$cfg = testConfig();
$cfg['paper_trade'] = true;
$cfg['research_quote_age_sec'] = 15;

function researchCheck(string $message, bool $ok): void
{
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
    if (!$ok) exit(1);
}

$ts = strtotime('2026-12-10 10:38:03');
$expiry = strtotime('2026-12-10 23:59:59');
$q = fn(float $bid, float $ask, int $stamp = 1796879281, int $quantity = 100): array => [
    'bid' => $bid, 'ask' => $ask, 'ltp' => ($bid + $ask) / 2, 'quote_ts' => $stamp,
    'ask_qty' => $quantity, 'bid_qty' => $quantity,
];
$option = ['k' => 84600, 'e' => $expiry, 't' => 'CE', 'tick' => 0.05, 'q' => $q(81.4, 81.6)];
$chain = [$option];
foreach ([84700 => [60.4, 60.55, 397.4, 398.8], 84900 => [32.45, 32.6, 569.6, 571.35],
    85200 => [12.5, 12.55, 846.55, 852.35], 85100 => [17.1, 17.15, 754.6, 757.35],
    84400 => [148, 148.3, 187.3, 187.65], 84500 => [111.1, 111.4, 248.25, 248.85],
    85000 => [24.05, 24.15, 661.9, 663.55], 84800 => [44.05, 44.2, 481.65, 483.05]] as $strike => [$cb, $ca, $pb, $pa]) {
    foreach (['CE' => $q($cb, $ca), 'PE' => $q($pb, $pa)] as $side => $book) {
        $chain[] = ['k' => $strike, 'e' => $expiry, 't' => $side, 'q' => $book];
    }
}
$rate = $cfg['eng_risk_free_rate'];
$years = OptionGreeksEngine::yearsToExpiry($expiry, $ts);
researchCheck('archived futures pricing input fails the IV lower bound',
    OptionGreeksEngine::greeks(81.50, 84815.05, 84600, $years, $rate, true) === null);
$pricing = ResearchPricing::reference($chain, $option, $ts, $rate, 15, 2);
researchCheck('same-expiry synchronized parity solves within independent book bounds',
    $pricing !== null && $pricing['forward'] > 84361 && $pricing['forward'] < 84363 && $pricing['support'] === 6);
researchCheck('tied ranges outside price tolerance are rejected', ResearchPricing::reference(
    $chain, array_replace($option, ['tick' => 0.01]), $ts, $rate, 15, 2) === null);
foreach (['future', 'stale', 'wrong expiry', 'one strike'] as $failure) {
    $bad = $chain;
    foreach ($bad as $i => &$pair) {
        if ($i === 0) continue;
        if ($failure === 'future') $pair['q']['quote_ts'] = $ts + 1;
        if ($failure === 'stale') $pair['q']['quote_ts'] = $ts - 20;
        if ($failure === 'wrong expiry') $pair['e'] += 86400;
    }
    unset($pair);
    if ($failure === 'one strike') $bad = array_slice($bad, 0, 3);
    researchCheck("parity rejects $failure evidence", ResearchPricing::reference($bad, $option, $ts, $rate, 15, 2) === null);
}

$open = strtotime('2026-12-10 09:15:00');
$bars = [];
for ($i = 0; $i < 5; $i++) $bars[] = ['t' => $open + $i * 60, 'o' => 100, 'h' => 103, 'l' => 99, 'c' => 102, 'v' => null];
researchCheck('five-minute bar requires every closed minute',
    ResearchSignals::complete($bars, 5, $open + 299) === [] &&
    ResearchSignals::complete(array_slice($bars, 1), 5, $open + 300) === [] &&
    ResearchSignals::complete($bars, 5, $open + 300)[0]['v'] === null);
$bars = [];
for ($i = 0; $i < 17; $i++) {
    $close = $i < 15 ? 100 + $i * 0.1 : ($i === 15 ? 102.1 : 102.9);
    $bars[] = ['t' => $open + $i * 60, 'o' => $close - 0.25, 'h' => $close + 0.5,
        'l' => $close - 0.5, 'c' => $close, 'v' => null];
}
$signalTime = $open + 17 * 60;
$samples = fn(array $price) => array_map(fn($mid) => ['mid' => $mid], $price);
researchCheck('opening uses two closed breakouts beyond a complete current-day range',
    ResearchSignals::setup('opening', $bars, $samples([7, 8, 9, 11]), 1, $signalTime, 99) !== null &&
    ResearchSignals::setup('opening', array_slice($bars, 1), $samples([7, 8, 9, 11]), 1, $signalTime, 99) === null);
researchCheck('scalping requires aligned completed five-minute structure',
    ResearchSignals::setup('scalping', array_slice($bars, 0, -1), $samples([7, 8, 9, 11]), 1, $signalTime - 60, 99) !== null);
researchCheck('expiry setup requires compression, acceleration and premium breakout',
    ResearchSignals::setup('hero_zero', $bars, $samples([1, 2, 2.5, 3.5]), 1, $signalTime, 99) !== null &&
    ResearchSignals::setup('hero_zero', $bars, $samples([1, 2, 6, 20]), 1, $signalTime, 99) === null);
researchCheck('reversal requires a higher low and premium reclaim with underlying confirmation',
    ResearchSignals::setup('reversal', $bars, $samples([10, 6, 8, 11]), 1, $signalTime, 99) !== null &&
    ResearchSignals::setup('reversal', $bars, $samples([10, 6, 5, 11]), 1, $signalTime, 99) === null);

$priorEnd = strtotime('2026-12-09 15:30:00');
$prior = [];
for ($i = 30; $i > 0; $i--) {
    $prior[] = ['t' => $priorEnd - $i * 60, 'o' => 99, 'h' => 101, 'l' => 98, 'c' => 100, 'v' => null];
}
foreach ([5, 6, 10, 15, 30] as $minutes) {
    $now = $open + $minutes * 60;
    $session = [];
    for ($i = 0; $i < $minutes; $i++) {
        $close = $i === $minutes - 1 ? 101.1 : 100.2 - ($minutes - 2 - $i) * 0.1;
        $session[] = ['t' => $open + $i * 60, 'o' => $close - 0.2, 'h' => $close + 0.5,
            'l' => $close - 1, 'c' => $close, 'v' => null];
    }
    $clock = date('H:i:s', $now);
    foreach (ResearchSignals::PROFILES as $profile) {
        $policyAtOpen = ResearchSignals::policy($cfg, $profile);
        $inside = $clock >= $policyAtOpen['eng_entry_start'] && $clock <= $policyAtOpen['eng_entry_end'];
        $premium = $samples($profile === 'reversal' ? [10, 6, 8, 11] : [7, 8, 9, 11]);
        $setup = ResearchSignals::setup($profile, $session, $premium, 1, $now, 99, $prior);
        $eligible = $inside && $setup !== null;
        $expected = match ($profile) {
            'reversal' => true,
            'price_action', 'oi_momentum' => $minutes >= 6,
            'scalping' => $minutes >= 10,
            default => false,
        };
        researchCheck("$profile time and setup eligibility at " . substr($clock, 0, 5), $eligible === $expected);
    }
    if ($minutes === 5) {
        researchCheck('09:20 reversal still needs sufficient ATR and cannot use a forming session bar',
            ResearchSignals::setup('reversal', $session, $samples([10, 6, 8, 11]), 1, $now, 99) === null &&
            ResearchSignals::setup('reversal', $session, $samples([10, 6, 8, 11]), 1, $now - 1, 99, $prior) === null);
    }
}
$row = ['ts' => $open, 'idx' => [], 'warmup' => ['prior_session' => true, 'candles' => $prior]];
$before = ['ts' => $open - 1, 'idx' => []];
$after = ['ts' => $open + 1, 'idx' => []];
researchCheck('forward research receives prior warm-up in receipt order',
    iterator_to_array(ResearchReplay::withPriorWarmup([$before, $after], [$row]), false) === [$before, $row, $after]);
$warmupFile = $cfg['data_folder'] . '/warmup-snapshots.jsonl';
file_put_contents($warmupFile, json_encode($before) . "\n" . json_encode($row) . "\n" . json_encode($after) . "\n");
researchCheck('forward restart recovers the original warm-up rows without loading market snapshots',
    ResearchReplay::priorWarmups($warmupFile) === [$row]);

$policy = ResearchSignals::policy($cfg, 'scalping');
$candidate = ['key' => 'SENSEX|1', 'index' => 'SENSEX', 'symbol' => 'TEST', 'profile' => 'scalping', 'lot' => 20, 'tick' => 0.05,
    'expiry' => strtotime('2026-12-17 23:59:59'), 'policy' => $policy, 'exchange' => 'BSE', 'dir' => 1,
    'atr_u' => 50, 'delta' => 0.5, 'gain' => 35, 'invalidation' => 84400, 'limit' => 31, 'quote_ts' => $ts];
$virtual = new ResearchPortfolio($policy);
$isolated = new ResearchPortfolio($policy);
$sparse = new ResearchPortfolio($policy);
$sparse->offer($candidate, $ts);
$late = $ts + $cfg['eng_fill_timeout_sec'] + 1;
$sparse->observe(['SENSEX|1' => $q(29.9, 30, $late)], ['SENSEX' => ['quote_ts' => $late, 'ltp' => 84500]], $late);
researchCheck('an executable quote after the deadline cannot retroactively fill a pending entry',
    $sparse->watchKey() === null && $sparse->report()['reserved_cash'] == 0
    && ($sparse->report()['rejections']['no timely fill at displayed price'] ?? 0) === 1);
researchCheck('expiry diagnostics distinguish an absent in-window quote from a late quote',
    ($sparse->report()['expired_entries'][0]['deadline_ts'] ?? null) === $late - 1 &&
    ($sparse->report()['expired_entries'][0]['last_blocker'] ?? null) === 'no newer contract quote within deadline');
$thin = new ResearchPortfolio($policy);
$thin->offer($candidate, $ts);
$thin->observe(['SENSEX|1' => $q(29.9, 30, $ts + 1, 19)],
    ['SENSEX' => ['quote_ts' => $ts + 1, 'ltp' => 84500]], $ts + 1);
$thin->observe([], [], $late);
researchCheck('expiry diagnostics retain the last newer book rejection without filling a thin quote',
    ($thin->report()['expired_entries'][0]['last_blocker'] ?? null) === 'newer book lacked whole-lot depth' &&
    $thin->report()['metrics']['n'] === 0);
$unified = new ResearchPortfolio($policy);
$tooExpensive = array_replace($candidate, ['key' => 'SENSEX|2', 'limit' => 2000, 'score' => 4]);
$sameSignal = array_replace($candidate, ['profile' => 'premium', 'score' => 1]);
$unified->offerRanked([$sameSignal, $tooExpensive, $candidate + ['score' => 2]], $ts);
$unified->offerRanked([array_replace($candidate, ['key' => 'NIFTY|3', 'score' => 3])], $ts);
$unifiedReport = $unified->report();
researchCheck('unified rejects duplicate contracts, falls back after failed sizing and reserves one position',
    $unified->watchKey() === $candidate['key'] && $unifiedReport['reserved_cash'] < $cfg['total_capital'] &&
    ($unifiedReport['rejections']['duplicate same-contract signal'] ?? 0) === 1 &&
    ($unifiedReport['rejections']['portfolio already reserved or in position'] ?? 0) === 1 &&
    $unifiedReport['signals'] === 2);
$virtual->offer($candidate, $ts);
researchCheck('pending entry reserves premium and modeled fees exactly once',
    $virtual->report()['reserved_cash'] > 620 && $virtual->report()['available_capital'] < $cfg['total_capital'] - 620);
$under = fn(int $at): array => ['SENSEX' => ['quote_ts' => $at, 'ltp' => 84500]];
$virtual->observe(['SENSEX|1' => $q(29.9, 30, $ts)], $under($ts), $ts);
$virtual->observe(['SENSEX|1' => $q(29.9, 30, $ts + 1, 19)], $under($ts + 1), $ts + 1);
researchCheck('entry waits for a new quote with a full lot displayed', $virtual->report()['unresolved'] === null);
$virtual->observe(['SENSEX|1' => $q(29.9, 30, $ts + 2)], $under($ts + 2), $ts + 2);
researchCheck('entry prices at later ask plus adverse slippage and stays isolated',
    abs(($virtual->report()['unresolved']['entry'] ?? 0) - 30.15) < 0.000001 && $isolated->report()['unresolved'] === null);
$virtual->observe(['SENSEX|1' => $q(19, 19.1, $ts + 3, 19)], $under($ts + 3), $ts + 3);
researchCheck('stop stays unresolved while a full exit lot cannot execute', $virtual->report()['unresolved'] !== null);
$virtual->observe(['SENSEX|1' => $q(18, 18.1, $ts + 4)], $under($ts + 4), $ts + 4);
$trade = $virtual->report()['trades'][0] ?? [];
researchCheck('latched stop fills from a later bid and includes charges',
    ($trade['reason'] ?? '') === 'initial stop' && $trade['exit'] < 18 && $trade['net'] < $trade['gross']);
researchCheck('closed position releases reservation and realized losses reduce reusable cash',
    $virtual->report()['reserved_cash'] == 0 && abs($virtual->report()['available_capital'] - $cfg['total_capital'] - $trade['net']) < 0.01);

$isolated->offer($candidate, $ts);
$isolated->feedReset();
$isolated->observe(['SENSEX|1' => $q(29.9, 30, $ts + 2)], $under($ts + 2), $ts + 2);
researchCheck('feed reset cancels pending entry', $isolated->report()['unresolved'] === null &&
    ($isolated->report()['rejections']['entry cancelled on feed reset'] ?? null) === 1);

$heroTime = strtotime('2026-12-10 15:09:00');
$heroCfg = ResearchSignals::policy($cfg, 'hero_zero');
$hero = new ResearchPortfolio($heroCfg);
$expensive = array_replace($candidate, ['policy' => $heroCfg, 'profile' => 'hero_zero', 'expiry' => $expiry,
    'quote_ts' => $heroTime, 'limit' => 101, 'gain' => 200]);
$hero->offer($expensive, $heroTime);
$hero->observe(['SENSEX|1' => $q(99.9, 100, $heroTime + 1)], $under($heroTime + 1), $heroTime + 1);
researchCheck('Hero Zero rejects a lot whose full premium and costs exceed existing risk',
    $hero->report()['unresolved'] === null && (bool)$hero->report()['rejections']);
$none = ResearchReplay::runDay($cfg, []);
researchCheck('report keeps paper results separate and flags coverage', str_contains(ResearchReplay::summary($none),
    'EXPERIMENTAL SIMULATION | 0 chain rows, 0 stream rows'));
$allocation = ResearchReplay::comparisonConfig($cfg, 'allocation');
$risk = new RiskManagementEngine($allocation, new PnLCalculator($allocation, false));
$risk->st['trades'] = $cfg['eng_max_trades_session'];
researchCheck('allocation continues beyond baseline count with original exposure and capital',
    $risk->canEnter($ts, 0)[0] && $allocation['eng_premium_budget'] <= $cfg['total_capital'] * $cfg['eng_max_exposure_pct']);
$risk->st['consec_losses'] = $cfg['eng_max_consecutive_losses'];
researchCheck('allocation still stops at the consecutive-loss guard', !$risk->canEnter($ts, 0)[0]);
$archive = $cfg['data_folder'] . '/stream.jsonl.gz';
$row = ['ts' => $ts, 'idx' => [], 'research_stream' => 'kotak-sfeed', 'research_reset' => true];
file_put_contents($archive, gzencode(json_encode($row) . "\n") .
    gzencode(json_encode(array_replace($row, ['ts' => $ts + 1])) . "\n"));
$stream = ResearchReplay::runDay($cfg, ResearchReplay::stream($archive));
researchCheck('split gzip captures retain both phases and reset rows do not count as broker messages',
    $stream['coverage']['rows'] === 2 && $stream['coverage']['stream_rows'] === 0);
$progress = [];
$live = [['ts' => $ts, 'idx' => ['SENSEX' => ['fq' => ['quote_ts' => $ts, 'ltp' => 84400]]],
    'research_stream' => 'kotak-sfeed']];
$liveReport = ResearchReplay::runDay($cfg, $live, function ($ts, $rows, $books) use (&$progress) {
    $progress[] = [$ts, $rows, count($books)];
});
researchCheck('forward progress is emitted before the input ends', $progress === [[$ts, 1, 7]]);
researchCheck('stream coverage distinguishes observed SENSEX quotes from absent BANKEX quotes',
    $liveReport['coverage']['stream_futures_by_index']['SENSEX'] === 1 &&
    $liveReport['coverage']['stream_futures_by_index']['BANKEX'] === 0 &&
    str_contains(ResearchReplay::summary($liveReport), 'BANKEX 0'));
$altCfg = $cfg;
$altCfg['charges']['brokerage_opt'] = 10.0;
$baselineFees = (new PnLCalculator($cfg, false))->charges(2000, 3000, 'BSE', 'opt', $ts);
$altFees = (new PnLCalculator($altCfg, false))->charges(2000, 3000, 'BSE', 'opt', $ts);
researchCheck('options brokerage changes only brokerage and its GST',
    abs($baselineFees - $altFees - 23.6) < 0.001);
researchCheck('portfolio Telegram summary includes capital, index and net figures',
    str_contains(PnLCalculator::portfolioSummary(['net_pnl' => -10, 'trades' => [
        ['index' => 'BANKEX', 'net' => -10, 'entry' => 30, 'qty' => 30],
    ]], 20000), "INR 20000.00 to 19990.00 | 0 wins, 1 non-wins | DD 10.00 | peak premium 900.00\nIndex net INR BANKEX -10.00"));
