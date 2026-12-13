<?php
// DataRecorder.php - har closed 1-min candle par: index candle + option chain snapshot => data/snapshots/YYYY-MM-DD.jsonl
// Backtest isi data par chalta he. (Kotak se expired contracts ka historical data nahi milta - isliye khud record karte hain.)
class DataRecorder
{
    private string $file;
    private ?array $lastPositionQuote = null;

    public function __construct(private array $cfg, ?int $ts = null)
    {
        $dir = $cfg['data_folder'] . '/snapshots';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('Snapshot directory is not writable.');
        $this->file = $dir . '/' . date('Y-m-d', $ts ?? time()) . '.jsonl';
        if (file_exists($this->file) && (!is_file($this->file) || !is_writable($this->file))) {
            throw new RuntimeException('Current snapshot file is not writable.');
        }
    }

    public function record(int $closeTs, array $candles, array $prevClose, array $chains, array $features = []): void
    {
        $idx = [];
        foreach ($candles as $n => $c) {
            $ch = [];
            foreach ($chains[$n] ?? [] as $r) {
                $ch[] = ['s' => $r['symbol'], 'tk' => $r['token'], 'k' => $r['strike'], 't' => $r['type'], 'e' => $r['expiry'], 'l' => $r['lot'], 'tick' => $r['tick'] ?? null, 'grid_step' => $r['grid_step'] ?? null, 'grid_atm' => $r['grid_atm'] ?? null, 'q' => array_filter($r['q'], fn($v) => $v !== null)];
            }
            $idx[$n] = ['c' => $c, 'pc' => $prevClose[$n] ?? null, 'ch' => $ch] + ($features[$n] ?? []);
        }
        $this->append(['ts' => $closeTs, 'idx' => $idx]);
    }

    public function recordPositionQuote(int $receivedAt, ?array $observation): void
    {
        if ($observation === null || $observation === $this->lastPositionQuote) return;
        if (($observation['q']['quote_ts'] ?? PHP_INT_MAX) > $receivedAt) return;
        $this->append(['ts' => $receivedAt, 'idx' => [], 'position_quote' => $observation]);
        $this->lastPositionQuote = $observation;
    }

    public function recordWarmup(int $receivedAt, string $name, string $token, array $candles, bool $prior = false): void
    {
        $this->append(['ts' => $receivedAt, 'idx' => [], 'warmup' => [
            'index' => $name, 'future_token' => $token, 'source' => 'kotak historical 1min', 'candles' => $candles,
            'prior_session' => $prior,
        ]]);
    }

    public function restoreCandles(MarketDataService $md, int $now): int
    {
        if (!is_file($this->file)) return 0;
        $missing = array_filter($md->idx, fn($index) => !$index['candles'] && isset($index['future_token']));
        if (!$missing || !($stream = fopen($this->file, 'rb'))) return 0;
        $last = [];
        $count = 0;
        try {
            while (($raw = fgets($stream)) !== false) {
                $row = json_decode($raw, true);
                if (!is_int($row['ts'] ?? null) || $row['ts'] > $now) continue;
                foreach ($row['idx'] ?? [] as $name => $record) {
                    if (!isset($missing[$name]) || (string)($record['future_token'] ?? '') !== (string)$missing[$name]['future_token']) continue;
                    $c = $record['c'] ?? [];
                    $t = $c['t'] ?? null;
                    if (!is_int($t) || $t % 60 !== 0 || $t <= ($last[$name] ?? 0) || $t + 60 > $row['ts'] ||
                        date('Y-m-d', $t) !== date('Y-m-d', $now) || date('H:i', $t) < '09:15' || date('H:i', $t) >= '15:30') continue;
                    $prices = array_intersect_key($c, array_flip(['o', 'h', 'l', 'c']));
                    if (count($prices) !== 4 || count(array_filter($prices, fn($p) => is_numeric($p) && is_finite((float)$p) && $p > 0)) !== 4 ||
                        $c['h'] < max($prices) || $c['l'] > min($prices)) continue;
                    // OHLC can seed indicators. Aggregate OHLC cannot reconstruct exchange VWAP.
                    $c['v'] = null;
                    $md->ingestCandle($name, $c, $record['pc'] ?? null);
                    $last[$name] = $t;
                    $count++;
                }
            }
        } finally {
            fclose($stream);
        }
        foreach ($last as $name => $t) $md->idx[$name]['quote_ts'] = null;
        $md->clearFlags();
        return $count;
    }

    private function append(array $data): void
    {
        $row = json_encode($data, JSON_THROW_ON_ERROR) . "\n";
        $stream = @fopen($this->file, 'c+b');
        if ($stream === false) throw new RuntimeException('Could not open market snapshot for append.');
        try {
            if (!flock($stream, LOCK_EX) || fseek($stream, 0, SEEK_END) !== 0 || ($offset = ftell($stream)) === false) {
                throw new RuntimeException('Could not lock or seek to the end of the market snapshot.');
            }
            if ($offset > 0 && (fseek($stream, -1, SEEK_END) !== 0 || fread($stream, 1) !== "\n")) {
                throw new RuntimeException('Market snapshot has an incomplete trailing row. Review before resuming recording.');
            }
            if (@fwrite($stream, $row) !== strlen($row) || !@fflush($stream)) {
                if (!@ftruncate($stream, $offset)) throw new RuntimeException('A partial market snapshot could not be rolled back.');
                throw new RuntimeException('Could not append market snapshot.');
            }
        } finally {
            fclose($stream);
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
