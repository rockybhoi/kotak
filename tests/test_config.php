<?php

require_once __DIR__ . '/../bootstrap.php';

function testConfig(): array
{
    $configCredentials = [
        'access_token' => 'dummy-access-token',
        'mobile_number' => '0000000000',
        'ucc' => 'DUMMY',
        'mpin' => '000000',
        'totp_secret' => 'DUMMYSECRET',
        'telegram_token' => '',
        'telegram_chat_id' => '',
    ];
    $cfg = require __DIR__ . '/../config.php';
    $root = sys_get_temp_dir() . '/kotak_test_' . bin2hex(random_bytes(8));
    if (!mkdir($root, 0700)) throw new RuntimeException('Could not create temporary test directory.');
    register_shutdown_function(static function () use ($root): void {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($root);
    });
    foreach (['csv_folder', 'data_folder', 'log_folder'] as $key) {
        $cfg[$key] = $root . '/' . $key;
        if (!mkdir($cfg[$key], 0700)) throw new RuntimeException('Could not create isolated test state.');
    }
    return $cfg;
}
