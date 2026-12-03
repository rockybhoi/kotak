<?php
// DataRecorder.php - har closed 1-min candle par: index candle + option chain snapshot => data/snapshots/YYYY-MM-DD.jsonl
// Backtest isi data par chalta he. (Kotak se expired contracts ka historical data nahi milta - isliye khud record karte hain.)
class DataRecorder
{
    private string $file;

    public function __construct(private array $cfg, ?int $ts = null)
    {
        $dir = $cfg['data_folder'] . '/snapshots';
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $this->file = $dir . '/' . date('Y-m-d', $ts ?? time()) . '.jsonl';
    }

    public function record(int $closeTs, array $candles, array $prevClose, array $chains, array $features = []): void
    {
        $idx = [];
        foreach ($candles as $n => $c) {
            $ch = [];
            foreach ($chains[$n] ?? [] as $r) {
                $ch[] = ['s' => $r['symbol'], 'tk' => $r['token'], 'k' => $r['strike'], 't' => $r['type'], 'e' => $r['expiry'], 'l' => $r['lot'], 'tick' => $r['tick'] ?? null, 'q' => array_filter($r['q'], fn($v) => $v !== null)];
            }
            $idx[$n] = ['c' => $c, 'pc' => $prevClose[$n] ?? null, 'ch' => $ch] + ($features[$n] ?? []);
        }
        $row = json_encode(['ts' => $closeTs, 'idx' => $idx], JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents($this->file, $row, FILE_APPEND | LOCK_EX) !== strlen($row)) {
            throw new RuntimeException('Could not append market snapshot.');
        }
    }

    public function gzipDay(): void
    {
        if (is_file($this->file) && filesize($this->file) > 0) {
            $fp = fopen($this->file, 'rb');
            $tmp = $this->file . '.gz.tmp' . getmypid();
            $gz = gzopen($tmp, 'wb6');
            if ($fp === false || $gz === false) throw new RuntimeException('Could not compress recorded snapshots.');
            try {
                while (!feof($fp)) {
                    $chunk = fread($fp, 65536);
                    if ($chunk === false || gzwrite($gz, $chunk) !== strlen($chunk)) throw new RuntimeException('Snapshot compression failed.');
                }
            } finally {
                fclose($fp);
                gzclose($gz);
            }
            if (!rename($tmp, $this->file . '.gz')) throw new RuntimeException('Could not publish compressed snapshots.');
        }
    }
}
