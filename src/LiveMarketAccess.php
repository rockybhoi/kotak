<?php
// LiveMarketAccess.php - Kotak API se index (futures proxy) + option chain quotes.
// Index spot ke exact symbol names guess nahi karte: nearest index future ko proxy maante hain (momentum ke liye consistent).
class LiveMarketAccess
{
    private array $futTok = [];     // name => token
    private bool $probed = false;
    private array $chainCache = [];
    private array $quoteStatus = [];

    public function __construct(private MarketDataBroker $api, private array $cfg, private InstrumentMasterService $master, private MarketDataService $md, private TradingLogger $log, private array $names)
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
        $started = microtime(true);
        $bySeg = [];
        foreach ($this->names as $n) if (isset($this->futTok[$n])) $bySeg[$this->master->segmentOf($n)][$n] = $this->futTok[$n];
        foreach ($bySeg as $seg => $map) {
            try {
                $raw = $this->api->getQuotes($seg, array_values($map), 'all');
            } catch (RuntimeException $e) {
                if (in_array($e->getCode(), [401, 403, 429], true)) throw $e;
                if (($this->quoteStatus[array_key_first($map)] ?? null) !== 'segment quote request failed') {
                    $this->log->info("Index quotes unavailable for {$seg}: quote request failed.");
                }
                foreach ($map as $n => $token) {
                    if (($this->quoteStatus[$n] ?? null) !== 'segment quote request failed') {
                        $this->log->decision('index_feed', ['index' => $n, 'segment' => $seg,
                            'instrument' => $this->master->nearestFuture($n)['symbol'],
                            'broker_code' => $e->getCode(), 'reason' => 'segment quote request failed']);
                    }
                    $this->quoteStatus[$n] = 'segment quote request failed';
                }
                continue;
            }
            foreach ($map as $n => $tok) {
                $reason = null;
                $quoteTs = null;
                if (!isset($raw[(string)$tok])) {
                    $reason = 'futures token missing in quote response';
                } else {
                    $p = QuoteParser::parse($raw[(string)$tok]);
                    $quoteTs = $p['quote_ts'];
                    if (($p['ltp'] ?? 0) <= 0) $reason = 'futures price unavailable';
                    elseif ($p['quote_ts'] === null) $reason = 'futures timestamp unavailable';
                    elseif (!QuoteParser::fresh($p, $ts + (int)(microtime(true) - $started), $this->cfg['quote_max_age_sec'])) $reason = 'futures quote stale or future-dated';
                }
                if (($this->quoteStatus[$n] ?? null) !== $reason) {
                    $this->log->info("Index {$n}: " . ($reason ?? 'fresh futures quotes resumed'));
                    $this->log->decision('index_feed', ['index' => $n, 'segment' => $seg,
                        'instrument' => $this->master->nearestFuture($n)['symbol'], 'broker_quote_ts' => $quoteTs,
                        'response_count' => count($raw), 'reason' => $reason ?? 'fresh futures quotes resumed']);
                }
                $this->quoteStatus[$n] = $reason;
                if ($reason !== null) continue;
                $p = QuoteParser::parse($raw[(string)$tok]);
                if (!$this->probed) {
                    $this->probed = true; // pehli baar raw field names save karo: kaunsi fields mil rahi hain verify karne ke liye
                    @file_put_contents($this->cfg['data_folder'] . '/field_probe.json', json_encode(['index_future_keys' => array_keys($raw[(string)$tok]), 'parsed' => $p], JSON_PRETTY_PRINT));
                }
                $this->md->ingest($n, $p['quote_ts'], $p['ltp'], $p['volume'], $p['prev_close']);
                $this->md->observeFuture($n, $p);
                $out[$n] = $p;
            }
        }
        return $out;
    }

    public function chain(string $name, int $ts, float $F, ?array $offsets = null): array
    {
        if ($offsets === null && isset($this->chainCache[$name]) && $this->chainCache[$name]['F'] === $F &&
            $ts - $this->chainCache[$name]['ts'] <= $this->cfg['quote_max_age_sec']) {
            $fresh = array_values(array_filter($this->chainCache[$name]['rows'], fn($o) => QuoteParser::fresh($o['q'], $ts, $this->cfg['quote_max_age_sec'])));
            if ($fresh) return $fresh;
        }
        $started = microtime(true);
        $recording = $offsets === $this->cfg['rec_offsets'];
        $offsets = $offsets ?? $this->cfg['eng_strike_offsets'];
        $opts = $this->master->options($name);
        if (!$opts) return [];
        $today = strtotime(date('Y-m-d', $ts) . ' 00:00:00');
        $exps = array_values(array_unique(array_column($opts, 'expiry')));
        sort($exps);
        $exps = array_slice(array_filter($exps, fn($e) => $e >= $today && OptionGreeksEngine::yearsToExpiry($e, $ts) > 0), 0, 2);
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
            foreach ($er as $o) {
                if ($o['strike'] >= $lo && $o['strike'] <= $hi) $rows[] = $o + ['grid_step' => $step, 'grid_atm' => $atm];
            }
        }
        if (!$rows) return [];
        $raw = $this->api->getQuotes($this->master->segmentOf($name), array_column($rows, 'token'), 'all');
        $out = [];
        foreach ($rows as $o) {
            if (!isset($raw[(string)$o['token']])) continue;
            $o['q'] = QuoteParser::parse($raw[(string)$o['token']]);
            if (QuoteParser::fresh($o['q'], $ts + (int)(microtime(true) - $started), $this->cfg['quote_max_age_sec'])) $out[] = $o;
        }
        if ($recording) $this->chainCache[$name] = ['ts' => $ts, 'F' => $F, 'rows' => $out];
        return $out;
    }

    public function optionQuote(string $name, array $c, int $ts): ?array
    {
        $started = microtime(true);
        try {
            $raw = $this->api->getQuotes($this->master->segmentOf($name), [$c['token']], 'all');
        } catch (Throwable $e) {
            return null;
        }
        if (!isset($raw[(string)$c['token']])) return null;
        $quote = QuoteParser::parse($raw[(string)$c['token']]);
        return QuoteParser::fresh($quote, $ts + (int)(microtime(true) - $started), $this->cfg['quote_max_age_sec']) ? $quote : null;
    }
}
