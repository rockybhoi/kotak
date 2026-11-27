<?php
// bootstrap.php - autoload + config validation + small helpers (engine/recorder/backtest/telegram)
date_default_timezone_set('Asia/Kolkata');
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL & ~E_DEPRECATED);

spl_autoload_register(function ($class) {
    $f = __DIR__ . '/src/' . $class . '.php';
    if (is_file($f)) require_once $f;
});
require_once __DIR__ . '/KotakNeoAPI.php';

function loadConfig(bool $requireSecrets = true): array
{
    $cfg = require __DIR__ . '/config.php';
    if ($requireSecrets) {
        $missing = [];
        foreach (['access_token', 'mobile_number', 'ucc', 'mpin', 'totp_secret'] as $k) {
            if (empty($cfg[$k])) $missing[] = $k;
        }
        if ($missing) {
            fwrite(STDERR, "Config invalid: khaali secrets: " . implode(', ', $missing) . " (env KOTAK_* ya secrets.php check karo)\n");
            exit(1);
        }
    }
    foreach (['log_folder', 'data_folder', 'csv_folder'] as $k) {
        if (!is_dir($cfg[$k])) @mkdir($cfg[$k], 0777, true);
    }
    return $cfg;
}

function atomicWrite(string $path, string $content): void
{
    $tmp = $path . '.tmp' . getmypid();
    file_put_contents($tmp, $content, LOCK_EX);
    rename($tmp, $path);
}

function clamp01($x): float
{
    return (float)max(0.0, min(1.0, $x));
}

function hms(int $ts): string
{
    return date('H:i:s', $ts);
}
