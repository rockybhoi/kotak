<?php
// bootstrap.php - autoload + config validation + small helpers (engine/recorder/backtest/telegram)
date_default_timezone_set('Asia/Kolkata');
ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', 'stderr');
error_reporting(E_ALL & ~E_DEPRECATED);

spl_autoload_register(function ($class) {
    $f = __DIR__ . '/src/' . $class . '.php';
    if (is_file($f)) require_once $f;
});
require_once __DIR__ . '/KotakNeoAPI.php';

function loadConfig(bool $requireSecrets = true): array
{
    $cfg = require __DIR__ . '/config.php';
    if ($requireSecrets) validateBrokerCredentials($cfg);
    foreach (['log_folder', 'data_folder', 'csv_folder'] as $k) {
        if (!is_dir($cfg[$k])) @mkdir($cfg[$k], 0700, true);
        if (!is_dir($cfg[$k]) || !is_writable($cfg[$k])) {
            throw new RuntimeException("Runtime directory is unavailable: {$k}.");
        }
    }
    return $cfg;
}

function validateBrokerCredentials(array $cfg): void
{
    $missing = [];
    foreach (['access_token', 'mobile_number', 'ucc', 'mpin', 'totp_secret'] as $key) {
        if (!is_string($cfg[$key] ?? null) || trim($cfg[$key]) === '') $missing[] = $key;
    }
    if ($missing) throw new RuntimeException('Missing Kotak credentials: ' . implode(', ', $missing) . '. Check environment variables or secrets.php.');
    if (!preg_match('/^[A-Z2-7]+={0,6}$/Di', trim($cfg['totp_secret'])) ||
        !preg_match('/^[0-9]{6}$/D', trim($cfg['mpin']))) {
        throw new RuntimeException('Invalid MPIN or Base32 TOTP seed format.');
    }
}

function atomicWrite(string $path, string $content): void
{
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $content, LOCK_EX) === strlen($content)) {
        // Windows readers can briefly prevent replacement while their file handle is open.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@rename($tmp, $path)) return;
            if (PHP_OS_FAMILY !== 'Windows') break;
            usleep(25000);
        }
    }
    @unlink($tmp);
    throw new RuntimeException('Could not update ' . basename($path));
}

function acquireRuntimeLock(array $cfg, string $name)
{
    $lock = @fopen($cfg['data_folder'] . "/{$name}.lock", 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException("Cannot acquire {$name} lock. Check for an existing process and directory permissions.");
    }
    return $lock;
}

function startLegacyStrategy(array $cfg)
{
    if (($cfg['legacy_paper_strategy'] ?? null) !== basename($_SERVER['SCRIPT_FILENAME'])) {
        fwrite(STDERR, "Legacy paper strategy disabled. Start the adaptive system with start_all_bots.bat.\n");
        exit(1);
    }
    return acquireRuntimeLock($cfg, 'trading');
}

function validatePaperRuntime(array $cfg): void
{
    if (($cfg['paper_trade'] ?? null) !== true) throw new RuntimeException('This build is paper-only.');
    $journal = ($cfg['data_folder'] ?? __DIR__ . '/data') . '/pending_orders.json';
    if (is_file($journal) && json_decode((string)file_get_contents($journal), true) !== []) {
        throw new RuntimeException('Unresolved or unreadable order journal. Review the broker records before starting.');
    }
    if (PHP_SAPI !== 'cli' || PHP_VERSION_ID < 80100) throw new RuntimeException('PHP CLI 8.1 or later is required.');
    foreach (['curl', 'openssl', 'mbstring', 'zlib'] as $extension) {
        if (!extension_loaded($extension)) throw new RuntimeException("Missing PHP extension: {$extension}.");
    }
    if (PHP_OS_FAMILY === 'Windows') {
        foreach (['curl.cainfo', 'openssl.cafile'] as $setting) {
            $path = (string)ini_get($setting);
            if (!is_file($path) || !is_readable($path) || !str_contains((string)file_get_contents($path), '-----BEGIN CERTIFICATE-----')) {
                throw new RuntimeException("Set {$setting} to a readable CA bundle in the PHP CLI configuration.");
            }
        }
    }
    $telegramToken = (string)($cfg['telegram_token'] ?? '');
    $telegramChat = (string)($cfg['telegram_chat_id'] ?? '');
    if (($telegramToken !== '' || $telegramChat !== '') &&
        (!preg_match('/^\d+:[a-zA-Z0-9_-]+$/D', $telegramToken) || !preg_match('/^[1-9]\d*$/D', $telegramChat))) {
        throw new RuntimeException('Configure both Telegram credentials with a private chat ID, or leave both blank.');
    }
    foreach (['total_capital', 'max_daily_loss', 'eng_premium_budget', 'eng_risk_per_trade', 'eng_max_lots', 'quote_max_age_sec'] as $key) {
        if (!is_numeric($cfg[$key] ?? null) || !is_finite((float)$cfg[$key]) || $cfg[$key] <= 0) throw new RuntimeException("Invalid {$key}.");
    }
    if ($cfg['eng_max_exposure_pct'] <= 0 || $cfg['eng_max_exposure_pct'] > 1 || empty($cfg['eng_indices'])) {
        throw new RuntimeException('Invalid exposure limit or index configuration.');
    }
    $previous = null;
    foreach (['eng_entry_start', 'eng_entry_end', 'eng_squareoff_time'] as $key) {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $cfg[$key]) || $cfg[$key] < '09:15:00' ||
            ($previous !== null && $cfg[$key] <= $previous) || $cfg[$key] >= '15:30:00') {
            throw new RuntimeException("Invalid session setting: {$key}.");
        }
        $previous = $cfg[$key];
    }
}

function regularMarketDay(array $cfg, int $ts): bool
{
    $date = date('Y-m-d', $ts);
    return $date >= $cfg['calendar_from'] && $date <= $cfg['calendar_through']
        && (int)date('N', $ts) <= 5 && !in_array($date, $cfg['market_holidays'], true);
}

function clamp01($x): float
{
    return (float)max(0.0, min(1.0, $x));
}

function hms(int $ts): string
{
    return date('H:i:s', $ts);
}
