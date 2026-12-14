<?php
require __DIR__ . '/test_config.php';
require_once __DIR__ . '/../.github/scripts/paper_actions.php';

function checkCloud(string $name, bool $passed): void
{
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$passed) $GLOBALS['failures']++;
}
function cloudRejects(callable $action): bool
{
    try {
        $action();
        return false;
    } catch (RuntimeException $e) {
        return true;
    }
}

$failures = 0;
$cfg = testConfig();
$cfg['calendar_from'] = '2026-12-01';
$cfg['calendar_through'] = '2026-12-31';
$cfg['market_holidays'] = ['2026-12-25'];
$root = dirname($cfg['data_folder']);
$created = '2026-12-02T03:17:00Z';
$window = fn($phase, $when) => paperActionsWindow($cfg, $phase, $created, strtotime($when));
checkCloud('morning and afternoon trade in separate IST windows',
    $window('morning', '2026-12-02 08:47') === '12:03:00'
    && $window('morning', '2026-12-02 08:44') === null
    && $window('morning', '2026-12-02 12:03') === null
    && $window('afternoon', '2026-12-02 12:03') === '15:30:00'
    && $window('afternoon', '2026-12-02 15:27') === null);
checkCloud('a delayed run cannot start on a later day and a holiday cannot start',
    $window('morning', '2026-12-03 10:00') === null
    && paperActionsWindow($cfg, 'morning', '2026-12-25T03:37:00Z', strtotime('2026-12-25 09:07')) === null);
$friday = '2026-12-04T13:47:30Z';
checkCloud('December 4 late schedule skips both sessions at 19:18 IST',
    paperActionsWindow($cfg, 'morning', $friday, strtotime('2026-12-04T13:48:09Z')) === null
    && paperActionsWindow($cfg, 'afternoon', $friday, strtotime('2026-12-04T13:48:20Z')) === null);
checkCloud('December 7 schedule is eligible at 03:17 UTC',
    paperActionsWindow($cfg, 'morning', '2026-12-07T03:17:00Z', strtotime('2026-12-07T03:17:00Z')) === '12:03:00');
checkCloud('external dispatch slots are inside the morning gate and before the exchange opens',
    paperActionsWindow($cfg, 'morning', '2026-12-10T03:16:00Z', strtotime('2026-12-10 08:46:00')) === '12:03:00'
    && paperActionsWindow($cfg, 'morning', '2026-12-10T03:34:00Z', strtotime('2026-12-10 09:04:00')) === '12:03:00');
checkCloud('calendar coverage failure blocks startup',
    cloudRejects(fn() => paperActionsWindow($cfg, 'morning', '2027-01-04T03:37:00Z', strtotime('2027-01-04 09:07'))));

$day = '2026-12-02';
$start = 'kotak-paper-v1-start-2026-12-02-morning-400-1';
$state = str_replace('-start-', '-state-', $start);
$later = 'kotak-paper-v1-start-2026-12-02-afternoon-401-1';
$artifact = fn($id, $name, $run, $branch = 'main') => ['id' => $id, 'name' => $name, 'expired' => false,
    'workflow_run' => ['id' => $run, 'head_branch' => $branch, 'head_repository_id' => 100]];
checkCloud('empty state is available on the explicitly configured first day only',
    paperActionsPrevious([['artifacts' => []]], $day, $day, '100') === ''
    && cloudRejects(fn() => paperActionsPrevious([['artifacts' => []]], $day, '2026-12-03', '100')));
$known = [$artifact(31, $state, 400), $artifact(30, $start, 400)];
checkCloud('matching checkpoint wins over a feature branch marker',
    paperActionsPrevious([['artifacts' => [...$known, $artifact(32, $later, 401, 'feature')]]], $day, $day, '100') === $state);
checkCloud('an unresolved latest start cannot fall back to a stale checkpoint',
    cloudRejects(fn() => paperActionsPrevious([['artifacts' => [...$known, $artifact(32, $later, 401)]]], $day, $day, '100')));
$expired = array_replace($known[0], ['expired' => true]);
checkCloud('expired checkpoint blocks restart',
    cloudRejects(fn() => paperActionsPrevious([['artifacts' => [$expired, $known[1]]]], $day, $day, '100')));

$key = base64_encode(random_bytes(32));
putenv('KOTAK_PAPER_STATE_KEY=' . $key);
mkdir("$root/source/data/snapshots", 0700, true);
mkdir("$root/source/logs", 0700, true);
file_put_contents("$root/source/secrets.php", 'unused sensitive source');
file_put_contents("$root/source/data/session_example.json", 'fake session secret');
file_put_contents("$root/source/data/KILL", 'enabled');
file_put_contents("$root/source/data/engine_state.json", '{"position":{"qty":65}}');
$orderJournal = '{"test-order":{"status":"sending","qty":65}}';
file_put_contents("$root/source/data/pending_orders.json", $orderJournal);
file_put_contents("$root/source/data/health.json", '{"pid":10}');
file_put_contents("$root/source/data/snapshots/{$day}.jsonl", "sample quote\n");
file_put_contents("$root/source/logs/daily_ledger_{$day}.json", '{"net_pnl":42}');
file_put_contents("$root/source/logs/console_{$day}.log", 'private console');
$box = "$root/checkpoint.bin";
$quote = ['ltp' => 90.5, 'oi' => 550, 'volume' => 400, 'bid' => 90.4, 'ask' => 90.6, 'bid_qty' => 20, 'ask_qty' => 40];
$snapshot = json_encode(['ts' => strtotime("$day 11:58"), 'idx' => ['SENSEX' => ['ch' => [['q' => $quote]]]]], JSON_THROW_ON_ERROR) . "\n";
$decisions = "{\"type\":\"candidate\",\"reason\":\"spread too wide\"}\n{\"type\":\"exit\",\"net\":42}\n";
file_put_contents("$root/source/data/snapshots/{$day}.jsonl", $snapshot);
file_put_contents("$root/source/logs/decisions_{$day}.jsonl", $decisions);
$research = '{"coverage":{"stream_rows":0},"profiles":{"opening":{"metrics":{"n":0}}}}';
file_put_contents("$root/source/logs/research_{$day}.json", $research);
$stream = gzencode('{"research_stream":"kotak-sfeed","idx":[]}');
file_put_contents("$root/source/data/research_{$day}.jsonl.gz", $stream);
paperActionsPack($box, $state, $day, 0, "$root/source");
checkCloud('encryption hides paper position and console data',
    !str_contains((string)file_get_contents($box), 'private console') && !str_contains((string)file_get_contents($box), '"qty":65'));
checkCloud('same-day restore transfers position, kill switch and replay data while excluding secret files and the old heartbeat',
    paperActionsRestore($box, $state, "$root/restore", $day) === 'morning'
    && file_get_contents("$root/restore/data/KILL") === 'enabled'
    && file_get_contents("$root/restore/data/engine_state.json") === '{"position":{"qty":65}}'
    && is_file("$root/restore/data/snapshots/{$day}.jsonl")
    && !is_file("$root/restore/data/health.json")
    && !is_file("$root/restore/data/session_example.json")
    && !is_file("$root/restore/secrets.php"));
checkCloud('encrypted checkpoint preserves OI, premium, volume, book depth, decisions, and ledger byte for byte',
    file_get_contents("$root/restore/data/snapshots/{$day}.jsonl") === $snapshot
    && file_get_contents("$root/restore/logs/decisions_{$day}.jsonl") === $decisions
    && file_get_contents("$root/restore/logs/daily_ledger_{$day}.json") === '{"net_pnl":42}');
checkCloud('optional research report round-trips in the encrypted checkpoint',
    file_get_contents("$root/restore/logs/research_{$day}.json") === $research);
checkCloud('research capture round-trips for the next phase',
    file_get_contents("$root/restore/data/research_{$day}.jsonl.gz") === $stream);
checkCloud('unresolved order journal is encrypted and restored for operator reconciliation',
    !str_contains((string)file_get_contents($box), 'test-order')
    && file_get_contents("$root/restore/data/pending_orders.json") === $orderJournal
    && cloudRejects(fn() => validatePaperRuntime(array_replace($cfg, ['data_folder' => "$root/restore/data"]))));
paperActionsPack($box, $state, $day, 1, "$root/source");
checkCloud('failed morning without terminal proof cannot recover',
    cloudRejects(fn() => paperActionsRestore($box, $state, "$root/incomplete", $day, '400'))
    && !is_dir("$root/incomplete"));
file_put_contents("$root/source/data/health.json", json_encode(['checkpoint_ready' => true, 'time' => "{$day}T12:03:00+05:30"]));
paperActionsPack($box, $state, $day, 1, "$root/source");
checkCloud('finalized failed morning may recover its same-day position and risk state',
    paperActionsRestore($box, $state, "$root/recovery", $day, '400') === 'morning'
    && is_file("$root/recovery/data/engine_state.json")
    && file_get_contents("$root/recovery/data/KILL") === 'enabled');
checkCloud('recovery rejects a different run or trading date before writing files',
    cloudRejects(fn() => paperActionsRestore($box, $state, "$root/other-run", $day, '401'))
    && cloudRejects(fn() => paperActionsRestore($box, $state, "$root/other-day", '2026-12-03', '400')));
checkCloud('next-day restore retains risk state and prior ledger for recovery',
    paperActionsRestore($box, $state, "$root/next", '2026-12-03') === 'prior'
    && is_file("$root/next/logs/daily_ledger_{$day}.json") && !is_file("$root/next/data/snapshots/{$day}.jsonl"));
file_put_contents("$root/source/data/cloud_shutdown", $day);
paperActionsPack($box, $state, $day, 0, "$root/source");
checkCloud('shutdown checkpoint blocks the afternoon job or a same-day rerun',
    paperActionsRestore($box, $state, "$root/stopped", $day) === 'halted'
    && paperActionsRestore($box, $state, "$root/stopped-recovery", $day, '400') === 'halted');
checkCloud('an archive cannot be substituted for a different run',
    cloudRejects(fn() => paperActionsRestore($box, str_replace('-400-', '-401-', $state), "$root/wrong", $day)));

$largeCapture = "$root/source/data/research_{$day}.jsonl.gz";
$large = gzopen($largeCapture, 'wb1');
for ($i = 0; $i < 70; $i++) gzwrite($large, random_bytes(1024 * 1024));
gzclose($large);
clearstatcache(true, $largeCapture);
memory_reset_peak_usage();
$baselineMemory = memory_get_usage(true);
paperActionsPack($box, $state, $day, 0, "$root/source");
paperActionsRestore($box, $state, "$root/large", $day);
$recordingPeak = memory_get_peak_usage(true) - $baselineMemory;
printf("Encrypted recording fixture: %d compressed bytes, %d additional peak PHP bytes\n", filesize($largeCapture), $recordingPeak);
checkCloud('recording larger than the legacy checkpoint cap round-trips using bounded memory',
    filesize($largeCapture) > 64 * 1024 * 1024 &&
    $recordingPeak < 16 * 1024 * 1024 &&
    hash_file('sha256', $largeCapture) === hash_file('sha256', "$root/large/data/research_{$day}.jsonl.gz"));
mkdir("$root/missing-box");
copy($box, "$root/missing-box/checkpoint.bin");
checkCloud('missing recording blocks same-day restore while prior-day baseline state is still recoverable',
    cloudRejects(fn() => paperActionsRestore("$root/missing-box/checkpoint.bin", $state, "$root/missing-feed", $day)) &&
    !is_file("$root/missing-feed/data/engine_state.json") &&
    paperActionsRestore("$root/missing-box/checkpoint.bin", $state, "$root/prior-feed", '2026-12-03') === 'prior');
$encryptedRecording = fopen("$root/sfeed.bin", 'r+b');
fseek($encryptedRecording, PAPER_RECORDING_CHUNK + 37);
$original = fread($encryptedRecording, 1);
fseek($encryptedRecording, -1, SEEK_CUR);
fwrite($encryptedRecording, $original ^ "\x01");
fclose($encryptedRecording);
checkCloud('tampering with a recording chunk blocks same-day restore before engine state is written',
    cloudRejects(fn() => paperActionsRestore($box, $state, "$root/corrupt", $day)) &&
    !is_file("$root/corrupt/data/engine_state.json") && !is_file("$root/corrupt/data/research_{$day}.jsonl.gz"));
putenv('KOTAK_PAPER_STATE_KEY=' . base64_encode(random_bytes(32)));
checkCloud('the wrong key is rejected before any files are restored',
    cloudRejects(fn() => paperActionsRestore($box, $state, "$root/wrong-key", $day))
    && !is_dir("$root/wrong-key"));
putenv('KOTAK_PAPER_STATE_KEY');
exit($failures ? 1 : 0);
