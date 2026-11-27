<?php
// LiveMarketAccess.php - Kotak API se index (futures proxy) + option chain quotes.
// Index spot ke exact symbol names guess nahi karte: nearest index future ko proxy maante hain (momentum ke liye consistent).
class LiveMarketAccess
{
    private array $futTok = [];     // name => token
    private bool $probed = false;

    public function __construct(private KotakNeoAPI $api, private array $cfg, private InstrumentMasterService $master, private MarketDataService $md, private TradingLogger $log, private array $names)
    {
        foreach ($names as $n) {
            $f = $master->nearestFuture($n);
            if ($f) $this->futTok[$n] = $f['token'];
        }
    }

    public function exchange(string $name): string
    {
        return $this->master->segmentOf($name) === 'bse_fo' ? 'BSE' : 'NSE';
    }

    // Saare indices ke futures quotes -> md->ingest. Return: name => parsed quote
    public function refreshIndices(int $ts): array
    {
        $out = [];
        $bySeg = [];
        foreach ($this->names as $n) if (isset($this->futTok[$n])) $bySeg[$this->master->segmentOf($n)][$n] = $this->futTok[$n];
        foreach ($bySeg as $seg => $map) {
            $raw = $this->api->getQuotes($seg, array_values($map), 'all');
            foreach ($map as $n => $tok) {
                if (!isset($raw[(string)$tok])) continue;
                $p = QuoteParser::parse($raw[(string)$tok]);
                if ($p['ltp'] === null) continue;
                $this->md->ingest($n, $ts, $p['ltp'], $p['volume'], $p['prev_close']);
                $out[$n] = $p;
                if (!$this->probed) {
                    $this->probed = true; // pehli baar raw field names save karo: kaunsi fields mil rahi hain verify karne ke liye
                    @file_put_contents($this->cfg['data_folder'] . '/field_probe.json', json_encode(['index_future_keys' => array_keys($raw[(string)$tok]), 'parsed' => $p], JSON_PRETTY_PRINT));
                }
            }
        }
        return $out;
    }

    public function chain(string $name, int $ts, float $F, ?array $offsets = null): array
    {
        $offsets = $offsets ?? $this->cfg['eng_strike_offsets'];
        $opts = $this->master->options($name);
        if (!$opts) return [];
        $today = strtotime(date('Y-m-d', $ts) . ' 00:00:00');
        $exps = array_values(array_unique(array_column($opts, 'expiry')));
        sort($exps);
        $exps = array_slice(array_filter($exps, fn($e) => $e >= $today), 0, 2);
        $rows = [];
        foreach ($exps as $e) {
            $er = array_values(array_filter($opts, fn($o) => $o['expiry'] === $e));
            $ks = array_values(array_unique(array_column($er, 'strike')));
            sort($ks);
            if (count($ks) < 3) continue;
            $step = INF;
            for ($i = 1; $i < count($ks); $i++) $step = min($step, $ks[$i] - $ks[$i - 1]);
            $atm = round($F / $step) * $step;
            $lo = $atm - (max(array_map('abs', $offsets)) + 1) * $step;
            $hi = $atm + (max(array_map('abs', $offsets)) + 1) * $step;
            foreach ($er as $o) if ($o['strike'] >= $lo && $o['strike'] <= $hi) $rows[] = $o;
        }
        if (!$rows) return [];
        $raw = $this->api->getQuotes($this->master->segmentOf($name), array_column($rows, 'token'), 'all');
        $out = [];
        foreach ($rows as $o) {
            if (!isset($raw[(string)$o['token']])) continue;
            $o['q'] = QuoteParser::parse($raw[(string)$o['token']]);
            $out[] = $o;
        }
        return $out;
    }

    public function optionQuote(string $name, array $c, int $ts): ?array
    {
        try {
            $raw = $this->api->getQuotes($this->master->segmentOf($name), [$c['token']], 'all');
        } catch (Throwable $e) {
            return null;
        }
        return isset($raw[(string)$c['token']]) ? QuoteParser::parse($raw[(string)$c['token']]) : null;
    }
}
