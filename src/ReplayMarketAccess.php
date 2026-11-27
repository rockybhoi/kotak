<?php
// ReplayMarketAccess.php - recorded snapshots se chain/quotes (backtest)
class ReplayMarketAccess
{
    private array $snap = [];
    private array $last = [];   // token => last known quote
    public int $missingQuotes = 0;

    public function __construct(private array $segMap = [])
    {
    }

    public function setSnapshot(array $line): void
    {
        $this->snap = $line['idx'] ?? [];
        foreach ($this->snap as $n => $x) {
            foreach ($x['ch'] ?? [] as $r) $this->last[$r['tk']] = self::q($r['q']);
        }
    }

    private static function q(array $q): array
    {
        return ['ltp' => $q['ltp'] ?? null, 'bid' => $q['bid'] ?? null, 'ask' => $q['ask'] ?? null, 'volume' => $q['volume'] ?? null, 'oi' => $q['oi'] ?? null,
            'prev_close' => null, 'open' => null, 'high' => null, 'low' => null];
    }

    public function exchange(string $name): string
    {
        return ($this->segMap[$name] ?? 'nse_fo') === 'bse_fo' ? 'BSE' : 'NSE';
    }

    public function chain(string $name, int $ts, float $F, ?array $offsets = null): array
    {
        $out = [];
        foreach ($this->snap[$name]['ch'] ?? [] as $r) {
            $out[] = ['symbol' => $r['s'], 'token' => (string)$r['tk'], 'strike' => $r['k'], 'type' => $r['t'], 'expiry' => $r['e'], 'lot' => $r['l'], 'q' => self::q($r['q'])];
        }
        return $out;
    }

    public function optionQuote(string $name, array $c, int $ts): ?array
    {
        foreach ($this->snap[$name]['ch'] ?? [] as $r) if ((string)$r['tk'] === (string)$c['token']) return self::q($r['q']);
        $this->missingQuotes++;
        return $this->last[$c['token']] ?? null; // contract recorded window se bahar: last known (limitation)
    }
}
