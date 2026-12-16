<?php
// GitHub Actions paper session scheduling and authenticated checkpoint files.
require_once __DIR__ . '/../../bootstrap.php';

function paperActionsWindow(array $cfg, string $phase, string $createdAt, int $now): ?string
{
    $day = date('Y-m-d', $now);
    if (date('Y-m-d', (new DateTimeImmutable($createdAt))->getTimestamp()) !== $day) return null;
    if ($day < $cfg['calendar_from'] || $day > $cfg['calendar_through']) {
        throw new RuntimeException('Exchange calendar does not cover this run.');
    }
    if (!regularMarketDay($cfg, $now)) return null;
    $time = date('H:i:s', $now);
    return match ($phase) {
        'morning' => $time >= '08:45:00' && $time < '12:03:00' ? '12:03:00' : null,
        'afternoon' => $time >= '12:03:00' && $time < '15:27:00' ? '15:30:00' : null,
        default => throw new RuntimeException('Unknown paper session.'),
    };
}

function paperActionsPrevious(array $pages, string $epoch, string $day, string $repoId): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $epoch) || $epoch > $day) {
        throw new RuntimeException('Set KOTAK_PAPER_STATE_START_DATE before starting the paper workflow.');
    }
    $latest = null;
    $states = [];
    foreach ($pages as $page) {
        if (!is_array($page['artifacts'] ?? null)) throw new RuntimeException('Invalid artifact listing.');
        foreach ($page['artifacts'] as $a) {
            if (!preg_match('/^kotak-paper-v1-(start|state)-(\d{4}-\d{2}-\d{2})-(morning|afternoon)-(\d+)-(\d+)$/D', $a['name'] ?? '', $m)) continue;
            $run = $a['workflow_run'] ?? [];
            if (($run['head_branch'] ?? '') !== 'main' || (string)($run['head_repository_id'] ?? '') !== $repoId ||
                (string)($run['id'] ?? '') !== $m[4] || $m[2] < $epoch) continue;
            if ($m[1] === 'state') {
                $states[$a['name']] = $a;
            } elseif ($latest === null || $a['id'] > $latest['id']) {
                $latest = $a;
            }
        }
    }
    if ($latest === null) {
        if ($day === $epoch) return '';
        throw new RuntimeException('No start marker exists after the configured checkpoint start date.');
    }
    $name = str_replace('-start-', '-state-', $latest['name']);
    if (!isset($states[$name]) || $states[$name]['expired']) {
        throw new RuntimeException('Latest started session has no usable checkpoint. Review its run before restarting.');
    }
    return $name;
}

function paperActionsFiles(string $day): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) throw new RuntimeException('Invalid checkpoint date.');
    return [
        'data/engine_state.json', 'data/pending_orders.json', 'data/md_state.json', 'data/levels.json', 'data/KILL', 'data/PAUSE',
        'data/telegram_offset', 'data/cloud_shutdown', 'data/health.json',
        "data/snapshots/{$day}.jsonl",
        "logs/daily_ledger_{$day}.json", "logs/engine_{$day}.log", "logs/console_{$day}.log", "logs/decisions_{$day}.jsonl",
        "logs/research_{$day}.json",
        "data/research-forward-{$day}.json.final",
        "data/research-capture-{$day}.json",
        "data/research_{$day}.jsonl.gz",
    ];
}

function paperActionsKey(): string
{
    $key = base64_decode((string)getenv('KOTAK_PAPER_STATE_KEY'), true);
    if ($key === false || strlen($key) !== 32) throw new RuntimeException('KOTAK_PAPER_STATE_KEY must hold 32 random bytes encoded as Base64.');
    return $key;
}

const PAPER_RECORDING_BUDGET = 1024 * 1024 * 1024;
const PAPER_RECORDING_CHUNK = 1024 * 1024;

function paperActionsRecording(string $source, string $target, string $identity, int $size, bool $encrypt): void
{
    if ($size < 1 || $size > PAPER_RECORDING_BUDGET || is_link($source) || is_link($target) || (!$encrypt && file_exists($target))) {
        throw new RuntimeException('Invalid SFeed recording size or path.');
    }
    $chunks = (int)ceil($size / PAPER_RECORDING_CHUNK);
    if (!is_file($source) || filesize($source) !== $size + ($encrypt ? 0 : 28 * $chunks)) {
        throw new RuntimeException('SFeed recording is missing or has an unexpected length.');
    }
    $key = paperActionsKey();
    $input = fopen($source, 'rb');
    $temp = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $output = fopen($temp, 'xb');
    try {
        if (!$input || !$output) throw new RuntimeException('Could not open SFeed recording files.');
        for ($offset = 0; $offset < $size; $offset += PAPER_RECORDING_CHUNK) {
            $bytes = min(PAPER_RECORDING_CHUNK, $size - $offset) + ($encrypt ? 0 : 28);
            $part = fread($input, $bytes);
            if ($part === false || strlen($part) !== $bytes) throw new RuntimeException('SFeed recording read failed.');
            $aad = "$identity|sfeed|$size|$offset";
            if ($encrypt) {
                $iv = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($part, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
                $part = $cipher === false ? false : $iv . $tag . $cipher;
            } else {
                $part = openssl_decrypt(substr($part, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                    substr($part, 0, 12), substr($part, 12, 16), $aad);
            }
            if ($part === false || fwrite($output, $part) !== strlen($part)) {
                throw new RuntimeException('SFeed recording authentication or write failed.');
            }
        }
        if (!fflush($output)) throw new RuntimeException('Could not flush SFeed recording.');
        fclose($output);
        if (!rename($temp, $target)) throw new RuntimeException('Could not publish SFeed recording.');
    } finally {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        if (is_file($temp)) unlink($temp);
    }
}

function paperActionsPack(string $path, string $identity, string $day, int $exitCode, string $root): void
{
    $files = [];
    $size = 0;
    $recording = null;
    foreach (paperActionsFiles($day) as $file) {
        $source = "$root/$file";
        if (!is_file($source)) continue;
        $bytes = filesize($source);
        if ($file === "data/research_{$day}.jsonl.gz") {
            if ($bytes === false || is_link($source)) throw new RuntimeException('Invalid SFeed recording.');
            if ($bytes > 0) $recording = $bytes;
            continue;
        }
        $size += $bytes;
        if ($size > 64 * 1024 * 1024 || is_link($source)) throw new RuntimeException('Checkpoint file set is too large or contains a symbolic link.');
        $content = file_get_contents($source);
        if ($content === false) throw new RuntimeException('Could not read a checkpoint file.');
        $files[$file] = base64_encode($content);
    }
    $payload = gzencode(json_encode(['version' => 1, 'identity' => $identity, 'date' => $day, 'exit_code' => $exitCode,
        'files' => $files, 'sfeed_bytes' => $recording], JSON_THROW_ON_ERROR), 6);
    if ($payload === false) throw new RuntimeException('Could not compress the checkpoint.');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($payload, 'aes-256-gcm', paperActionsKey(), OPENSSL_RAW_DATA, $iv, $tag, $identity, 16);
    if ($cipher === false) throw new RuntimeException('Could not encrypt the checkpoint.');
    if ($recording !== null) {
        paperActionsRecording("$root/data/research_{$day}.jsonl.gz", dirname($path) . '/sfeed.bin', $identity, $recording, true);
    }
    atomicWrite($path, $iv . $tag . $cipher);
}

function paperActionsRestore(string $path, string $identity, string $root, ?string $today = null, ?string $recoverRun = null): string
{
    if (!preg_match('/^kotak-paper-v1-state-(\d{4}-\d{2}-\d{2})-(morning|afternoon)-(\d+)-\d+$/D', $identity, $m)) {
        throw new RuntimeException('Invalid checkpoint identity.');
    }
    $box = is_file($path) && filesize($path) <= 96 * 1024 * 1024 ? file_get_contents($path) : false;
    if ($box === false || strlen($box) < 29) throw new RuntimeException('Checkpoint file is missing or invalid.');
    $payload = openssl_decrypt(substr($box, 28), 'aes-256-gcm', paperActionsKey(), OPENSSL_RAW_DATA, substr($box, 0, 12), substr($box, 12, 16), $identity);
    if ($payload === false || ($json = @gzdecode($payload, 96 * 1024 * 1024)) === false) {
        throw new RuntimeException('Checkpoint authentication or decompression failed.');
    }
    $saved = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (($saved['version'] ?? null) !== 1 || ($saved['identity'] ?? null) !== $identity ||
        ($saved['date'] ?? null) !== $m[1] || !is_int($saved['exit_code'] ?? null) || !is_array($saved['files'] ?? null)) {
        throw new RuntimeException('Checkpoint metadata is invalid.');
    }
    $allow = paperActionsFiles($m[1]);
    foreach ($saved['files'] as $file => $encoded) {
        if (!in_array($file, $allow, true) || !is_string($encoded) || base64_decode($encoded, true) === false) {
            throw new RuntimeException('Checkpoint contains an invalid path or file.');
        }
    }
    if ($today !== null && $m[1] > $today) throw new RuntimeException('Checkpoint is dated in the future.');
    if ($recoverRun !== null) {
        $health = json_decode(base64_decode($saved['files']['data/health.json'] ?? '', true), true);
        $finalTime = strtotime($health['time'] ?? '');
        if ($m[1] !== $today || $m[2] !== 'morning' || $m[3] !== $recoverRun ||
            ($health['checkpoint_ready'] ?? null) !== true || !$finalTime || date('Y-m-d', $finalTime) !== $today) {
            throw new RuntimeException('Afternoon recovery requires a finalized morning checkpoint from this trading day and workflow run.');
        }
    }
    $recording = $saved['sfeed_bytes'] ?? null;
    if ($recording !== null && (!is_int($recording) || $recording < 1 || $recording > PAPER_RECORDING_BUDGET ||
        isset($saved['files']["data/research_{$m[1]}.jsonl.gz"]))) throw new RuntimeException('Invalid SFeed checkpoint metadata.');
    if ($m[1] === ($today ?? $m[1]) && $recording !== null) {
        $dir = "$root/data";
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('Could not create checkpoint directory.');
        paperActionsRecording(dirname($path) . '/sfeed.bin', "$dir/research_{$m[1]}.jsonl.gz", $identity, $recording, false);
    }
    foreach ($saved['files'] as $file => $encoded) {
        if ($today !== null && ($file === 'data/health.json' || ($m[1] !== $today &&
            ((str_starts_with($file, 'logs/') && !str_starts_with($file, 'logs/daily_ledger_')) ||
            str_starts_with($file, 'data/snapshots/') || str_starts_with($file, 'data/research'))))) continue;
        $target = "$root/$file";
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) throw new RuntimeException('Could not create checkpoint directory.');
        if (is_file($target)) throw new RuntimeException('Restore requires an empty destination for checkpoint files.');
        atomicWrite($target, base64_decode($encoded, true));
    }
    if ($m[1] !== $today) return 'prior';
    if (($saved['exit_code'] !== 0 && $recoverRun === null) || isset($saved['files']['data/cloud_shutdown']) &&
        base64_decode($saved['files']['data/cloud_shutdown'], true) === $today) return 'halted';
    return $m[2];
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        $root = dirname(__DIR__, 2);
        switch ($argv[1] ?? '') {
            case 'plan':
                $cfg = require $root . '/config.php';
                echo paperActionsWindow($cfg, $argv[2], $argv[3], time()) ?? '';
                break;
            case 'previous':
                echo paperActionsPrevious(json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR), $argv[2], $argv[3], $argv[4]);
                break;
            case 'key-check':
                paperActionsKey();
                break;
            case 'pack':
                paperActionsPack($argv[2], $argv[3], $argv[4], (int)$argv[5], $root);
                break;
            case 'restore':
                echo paperActionsRestore($argv[2], $argv[3], $root, $argv[4], $argv[5] ?? null);
                break;
            case 'unpack':
                paperActionsRestore($argv[2], $argv[3], $argv[4]);
                break;
            case 'notify':
                $telegram = new Telegram(['telegram_token' => getenv('TELEGRAM_BOT_TOKEN'),
                    'telegram_chat_id' => getenv('TELEGRAM_CHAT_ID')]);
                $message = getenv('PAPER_PHASE') === 'afternoon' &&
                    (getenv('PAPER_PREPARE_RESULT') === 'failure' || getenv('PAPER_CHECK_RESULT') === 'failure')
                    ? 'PAPER afternoon blocked. Morning checkpoint or trading-day risk state could not be verified.'
                    : 'PAPER workflow phase failed. Review its state before restarting.';
                if (getenv('PAPER_PHASE') === 'tests') $message = 'PAPER trading did not start because automated workflow tests failed.';
                $link = (string)getenv('GITHUB_SERVER_URL') . '/' . getenv('GITHUB_REPOSITORY') . '/actions/runs/' . getenv('GITHUB_RUN_ID');
                $identity = date('Y-m-d H:i:s') . ' IST | paper-session.sh/' . getenv('PAPER_PHASE')
                    . ' | adaptive-options-v3/baseline';
                if (!$telegram->send(Telegram::esc($identity . "\n" . $message . "\n" . $link))) {
                    throw new RuntimeException('Telegram delivery failed.');
                }
                break;
            default:
                throw new RuntimeException('Unknown paper workflow command.');
        }
    } catch (Throwable $e) {
        fwrite(STDERR, ($e instanceof RuntimeException ? $e->getMessage() : 'Invalid paper workflow checkpoint or arguments.') . PHP_EOL);
        exit(1);
    }
}
