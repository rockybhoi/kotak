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

    public function record(int $closeTs, array $candles, array $prevClose, array $chains, array $meta = []): void
    {
        $idx = [];
        foreach ($candles as $n => $c) {
            $ch = [];
            foreach ($chains[$n] ?? [] as $r) {
                $ch[] = ['s' => $r['symbol'], 'tk' => $r['token'], 'k' => $r['strike'], 't' => $r['type'], 'e' => $r['expiry'], 'l' => $r['lot'], 'q' => array_filter($r['q'], fn($v) => $v !== null)];
            }
            $idx[$n] = ['c' => $c, 'pc' => $prevClose[$n] ?? null, 'ch' => $ch] + $meta;
        }
        file_put_contents($this->file, json_encode(['ts' => $closeTs, 'idx' => $idx]) . "\n", FILE_APPEND | LOCK_EX);
    }

    public function gzipDay(): void
    {
        if (is_file($this->file) && filesize($this->file) > 0) {
            file_put_contents($this->file . '.gz', gzencode((string)file_get_contents($this->file), 9));
        }
    }
}
