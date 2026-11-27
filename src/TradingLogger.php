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
        $this->mem[] = $line;
        if ($this->quiet) return;
        echo $line;
        @file_put_contents("{$this->dir}/{$this->name}_" . date('Y-m-d', $ts ?? time()) . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    // Structured record: type = scan | skip | entry | exit | sl_move | risk | system
    public function decision(string $type, array $rec, ?int $ts = null): void
    {
        $ts = $ts ?? time();
        $rec = ['ts' => $ts, 'time' => date('H:i:s', $ts), 'type' => $type] + $rec;
        $json = $this->mask(json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $this->mem[] = $json;
        if ($this->quiet) return;
        @file_put_contents("{$this->dir}/decisions_" . date('Y-m-d', $ts) . '.jsonl', $json . "\n", FILE_APPEND | LOCK_EX);
    }

    public function alert(string $msg, bool $silent = false): void
    {
        $this->info('ALERT: ' . $msg);
        if ($this->tg && !$this->quiet) $this->tg->send(Telegram::esc($this->mask($msg)), $silent);
    }

    public function notify(string $html, bool $silent = true): void
    {
        if ($this->tg && !$this->quiet) $this->tg->send($this->mask($html), $silent);
    }
}
