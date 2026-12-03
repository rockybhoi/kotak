<?php
// Manual read-only diagnostic for the adaptive market-data path.
require __DIR__ . '/bootstrap.php';
$cfg = loadConfig(true);
try {
    validatePaperRuntime($cfg);
    $lock = acquireRuntimeLock($cfg, 'trading');
    $api = new KotakNeoAPI($cfg);
    $api->login();
    echo "Kotak authentication succeeded.\n";
    $log = new TradingLogger($cfg, 'connection');
    $master = new InstrumentMasterService($api, $cfg);
    $master->load($cfg['eng_indices'], $log);
    $names = $master->indices();
    if (!$names) throw new RuntimeException('No configured indices resolved to a future and options.');
    $md = new MarketDataService($cfg);
    foreach ($names as $name) $md->register($name, $master->segmentOf($name));
    $access = new LiveMarketAccess($api, $cfg, $master, $md, $log, $names);
    $quotes = $access->refreshIndices(time());
    echo 'Indices resolved: ' . implode(', ', $names) . "\n";
    echo 'Indices with fresh futures quotes: ' . (implode(', ', array_keys($quotes)) ?: 'none') . "\n";
    exit($quotes ? 0 : 1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "Connection diagnostic failed. Check PHP and the configured environment.\n");
    exit(1);
}
