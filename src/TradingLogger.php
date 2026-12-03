<?php
// TradingLogger.php - readable log + structured JSONL decision records. Secrets auto-mask.
class TradingLogger
{
    private array $secrets = [];
    private string $dir;
    private string $name;
    private bool $quiet;
    private ?Telegram $tg;
    public array $mem = []; // quiet mode me last records (tests / backtest)

    public function __construct(array $cfg, string $name = 'engine', bool $quiet = false, ?Telegram $tg = null)
    {
        $this->dir = $cfg['log_folder'];
        $this->name = $name;
        $this->quiet = $quiet;
        $this->tg = $tg;
        foreach (['access_token', 'mpin', 'totp_secret', 'telegram_token', 'mobile_number', 'ucc'] as $k) {
            if (!empty($cfg[$k]) && strlen((string)$cfg[$k]) >= 4) $this->secrets[] = (string)$cfg[$k];
        }
        if (!$quiet && !is_dir($this->dir)) @mkdir($this->dir, 0777, true);
    }

    public function mask(string $s): string
    {
        foreach ($this->secrets as $x) $s = str_replace($x, '***', $s);
        return $s;
    }

    public function info(string $msg, ?int $ts = null): void
    {
        $line = '[' . date('H:i:s', $ts ?? time()) . '] ' . $this->mask($msg) . "\n";
        if ($this->quiet) { $this->mem[] = $line; return; }
        echo $line;
        @file_put_contents("{$this->dir}/{$this->name}_" . date('Y-m-d', $ts ?? time()) . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    // Structured record: type = scan | skip | entry | exit | sl_move | risk | system
    public function decision(string $type, array $rec, ?int $ts = null): void
    {
        $ts = $ts ?? time();
        $rec = ['ts' => $ts, 'time' => date('H:i:s', $ts), 'type' => $type] + $rec;
        $json = $this->mask(json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        if ($this->quiet) { $this->mem[] = $json; return; }
        @file_put_contents("{$this->dir}/decisions_" . date('Y-m-d', $ts) . '.jsonl', $json . "\n", FILE_APPEND | LOCK_EX);
    }

    public function alert(string $msg, bool $silent = false): void
    {
        $this->info('ALERT: ' . $msg);
        if ($this->tg && !$this->quiet) $this->tg->send(Telegram::esc($this->mask($msg)), $silent);
    }

    public function opportunitySummary(): string
    {
        $file = $this->dir . '/decisions_' . date('Y-m-d') . '.jsonl';
        if (!is_file($file) || !($stream = @fopen($file, 'rb'))) return '';
        $byIndex = $strongest = [];
        try {
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (($row['type'] ?? '') !== 'candidate' || ($row['decision'] ?? '') !== 'NO TRADE') continue;
                $name = $row['index'];
                foreach ($row['reasons'] as $reason) {
                    $reason = preg_replace('/\d+(?:\.\d+)?/', '#', $reason);
                    $byIndex[$name][$reason] = ($byIndex[$name][$reason] ?? 0) + 1;
                }
                $reward = $row['net_reward_per_unit'] ?? null;
                if ($reward !== null && $reward > ($strongest[$name]['net_reward_per_unit'] ?? 0)) {
                    $strongest[$name] = array_intersect_key($row, array_flip(['time', 'symbol', 'expiry', 'net_reward_per_unit', 'confidence', 'reasons']));
                }
            }
        } finally {
            fclose($stream);
        }
        $top = [];
        foreach ($byIndex as $name => &$counts) {
            arsort($counts);
            $top[] = $name . ' ' . array_key_first($counts) . ' (' . reset($counts) . ')';
        }
        unset($counts);
        $this->decision('opportunity_summary', ['rejections_by_index' => $byIndex, 'highest_model_reward_rejected' => $strongest]);
        return $top ? 'Top rejection reasons: ' . implode(' | ', $top) : '';
    }

    public function notify(string $html, bool $silent = true): void
    {
        if ($this->tg && !$this->quiet) $this->tg->send($this->mask($html), $silent);
    }
}
