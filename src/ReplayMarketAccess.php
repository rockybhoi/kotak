<?php
// ReplayMarketAccess.php - recorded snapshots se chain/quotes (backtest)
class ReplayMarketAccess
{
    private array $snap = [];
    private ?array $positionQuote = null;
    public int $missingQuotes = 0;

    public function __construct(private array $segMap = [], private ?int $maxQuoteAge = null)
    {
    }

    public function setSnapshot(array $line): void
    {
        foreach ($line['idx'] ?? [] as $name => $index) $this->snap[$name] = $index;
        if (isset($line['position_quote'])) $this->positionQuote = $line['position_quote'];
    }

    private static function q(array $q): array
    {
        return ['ltp' => $q['ltp'] ?? null, 'bid' => $q['bid'] ?? null, 'ask' => $q['ask'] ?? null, 'volume' => $q['volume'] ?? null, 'oi' => $q['oi'] ?? null,
            'bid_qty' => $q['bid_qty'] ?? null, 'ask_qty' => $q['ask_qty'] ?? null, 'quote_ts' => $q['quote_ts'] ?? null,
            'prev_close' => null, 'open' => null, 'high' => null, 'low' => null];
    }

    public function exchange(string $name): string
    {
        return ($this->segMap[$name] ?? 'nse_fo') === 'bse_fo' ? 'BSE' : 'NSE';
    }

    public function chains(int $ts): array
    {
        $out = [];
        foreach (array_keys($this->snap) as $name) $out[$name] = $this->chain($name, $ts, 0);
        return $out;
    }

    public function chain(string $name, int $ts, float $F, ?array $offsets = null): array
    {
        $out = [];
        foreach ($this->snap[$name]['ch'] ?? [] as $r) {
            $quote = self::q($r['q']);
            if ($this->maxQuoteAge !== null && !QuoteParser::fresh($quote, $ts, $this->maxQuoteAge)) continue;
            $out[] = ['symbol' => $r['s'], 'token' => (string)$r['tk'], 'strike' => $r['k'], 'type' => $r['t'], 'expiry' => $r['e'], 'lot' => $r['l'], 'tick' => $r['tick'] ?? null, 'grid_step' => $r['grid_step'] ?? null, 'grid_atm' => $r['grid_atm'] ?? null, 'q' => $quote];
        }
        return $out;
    }

    public function optionQuote(string $name, array $c, int $ts): ?array
    {
        $latest = null;
        $observation = $this->positionQuote;
        if (($observation['index'] ?? null) === $name && (string)$observation['token'] === (string)$c['token']) {
            $q = self::q($observation['q']);
            if ($this->maxQuoteAge === null || QuoteParser::fresh($q, $ts, $this->maxQuoteAge)) $latest = $q;
        }
        foreach ($this->snap[$name]['ch'] ?? [] as $r) {
            if ((string)$r['tk'] !== (string)$c['token']) continue;
            $quote = self::q($r['q']);
            if (($this->maxQuoteAge === null || QuoteParser::fresh($quote, $ts, $this->maxQuoteAge)) &&
                ($latest === null || ($quote['quote_ts'] ?? 0) > ($latest['quote_ts'] ?? 0))) $latest = $quote;
            break;
        }
        if ($latest !== null) return $latest;
        $this->missingQuotes++;
        return null;
    }
}
