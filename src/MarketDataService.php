<?php
// MarketDataService.php - per-index state: 1-min candles (closed + forming), VWAP/TWAP, day levels.
// Live aur backtest dono ingest() se data dete hain => same logic.
class MarketDataService
{
    private array $cfg;
    public array $idx = [];

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    public function register(string $name, string $segment, array $meta = []): void
    {
        $this->idx[$name] = $meta + [
            'name' => $name, 'segment' => $segment, 'candles' => [], 'prior_candles' => [], 'cur' => null, 'ltp' => null,
            'prev_close' => null, 'day_open' => null, 'day_high' => null, 'day_low' => null,
            'last_cum_vol' => null, 'pv' => 0.0, 'vol' => 0.0, 'tp_sum' => 0.0, 'tp_n' => 0,
            'has_volume' => false, 'closed_flag' => false, 'last_close_ts' => null,
            'pdh' => null, 'pdl' => null, 'quote_ts' => null, 'future_samples' => [],
        ];
    }

    // Crash-recovery / session handoff: candles + accumulators file me save/restore (sirf aaj ki date ka)
    public function save(string $file): void
    {
        atomicWrite($file, json_encode(['date' => date('Y-m-d'), 'idx' => $this->idx]));
    }

    public function restore(string $file): bool
    {
        if (!is_file($file)) return false;
        $d = json_decode((string)file_get_contents($file), true);
        if (!is_array($d) || ($d['date'] ?? '') !== date('Y-m-d')) return false;
        if (!is_array($d['idx'] ?? null)) return false;
        foreach ($d['idx'] as $n => $s) {
            if (!is_array($s) || !isset($this->idx[$n])) continue;
            if (($s['future_token'] ?? null) !== ($this->idx[$n]['future_token'] ?? null)) continue;
            $this->idx[$n] = $s + $this->idx[$n];
        }
        $this->clearFlags();
        return true;
    }

    public function observeFuture(string $name, array $quote): void
    {
        $this->idx[$name]['future_samples'] = OpenInterest::observe($this->idx[$name]['future_samples'], $quote);
    }

    public function has(string $name): bool
    {
        return isset($this->idx[$name]);
    }

    public function setPrevDayLevels(string $name, ?float $h, ?float $l): void
    {
        if (isset($this->idx[$name])) {
            $this->idx[$name]['pdh'] = $h;
            $this->idx[$name]['pdl'] = $l;
        }
    }

    // ts = epoch seconds. cumVol = cumulative traded volume (day) ya null.
    public function ingest(string $name, int $ts, float $ltp, ?float $cumVol = null, ?float $prevClose = null): void
    {
        if (!isset($this->idx[$name]) || $ltp <= 0) return;
        $s = &$this->idx[$name];
        if ($s['quote_ts'] !== null && $ts <= $s['quote_ts']) return;
        $s['quote_ts'] = $ts;
        $minute = intdiv($ts, 60) * 60;
        if ($prevClose !== null && $prevClose > 0) $s['prev_close'] = $prevClose;
        if ($s['day_open'] === null) $s['day_open'] = $ltp;
        $s['day_high'] = $s['day_high'] === null ? $ltp : max($s['day_high'], $ltp);
        $s['day_low'] = $s['day_low'] === null ? $ltp : min($s['day_low'], $ltp);
        $s['ltp'] = $ltp;

        $dv = null;
        if ($cumVol !== null) {
            if ($s['last_cum_vol'] !== null && $cumVol >= $s['last_cum_vol']) $dv = $cumVol - $s['last_cum_vol'];
            $s['last_cum_vol'] = $cumVol;
            if ($dv !== null) $s['has_volume'] = true;
        }
        if ($dv !== null && $dv > 0) {
            $s['pv'] += $ltp * $dv;
            $s['vol'] += $dv;
        }
        $s['tp_sum'] += $ltp;
        $s['tp_n']++;

        if ($s['cur'] === null) {
            $s['cur'] = ['t' => $minute, 'o' => $ltp, 'h' => $ltp, 'l' => $ltp, 'c' => $ltp, 'v' => $dv];
            return;
        }
        if ($s['cur']['t'] === $minute) {
            $s['cur']['h'] = max($s['cur']['h'], $ltp);
            $s['cur']['l'] = min($s['cur']['l'], $ltp);
            $s['cur']['c'] = $ltp;
            if ($dv !== null) $s['cur']['v'] = ($s['cur']['v'] ?? 0) + $dv;
        } else {
            // naya minute: purani candle close. Gap minutes (data nahi aaya) ko flat candle se bharte nahi - sirf close karte hain.
            $s['candles'][] = $s['cur'];
            $s['closed_flag'] = true;
            $s['last_close_ts'] = $s['cur']['t'] + 60;
            $s['cur'] = ['t' => $minute, 'o' => $ltp, 'h' => $ltp, 'l' => $ltp, 'c' => $ltp, 'v' => $dv];
        }
    }


    // Recorded/replay candle seedha daalo (backtest). Live me ingest() use hota he.
    public function ingestCandle(string $name, array $c, ?float $prevClose = null): void
    {
        if (!isset($this->idx[$name])) return;
        $s = &$this->idx[$name];
        if ($prevClose !== null && $prevClose > 0) $s['prev_close'] = $prevClose;
        if ($s['day_open'] === null) $s['day_open'] = $c['o'];
        $s['day_high'] = $s['day_high'] === null ? $c['h'] : max($s['day_high'], $c['h']);
        $s['day_low'] = $s['day_low'] === null ? $c['l'] : min($s['day_low'], $c['l']);
        $s['ltp'] = $c['c'];
        $s['quote_ts'] = $c['t'] + 60;
        $s['tp_sum'] += $c['c'];
        $s['tp_n']++;
        if (($c['v'] ?? null) !== null) {
            $s['has_volume'] = true;
            $s['pv'] += (($c['h'] + $c['l'] + $c['c']) / 3) * $c['v'];
            $s['vol'] += $c['v'];
        }
        $s['candles'][] = $c;
        $s['closed_flag'] = true;
        $s['last_close_ts'] = $c['t'] + 60;
    }

    public function seedWarmup(string $name, array $candles): void
    {
        if (!$this->has($name) || $this->idx[$name]['candles']) return;
        foreach ($candles as $candle) {
            // An OHLCV bar cannot reconstruct exchange VWAP or provide an executable quote.
            $candle['v'] = null;
            $this->ingestCandle($name, $candle);
        }
        $this->idx[$name]['quote_ts'] = $this->idx[$name]['ltp'] = null;
        $this->idx[$name]['closed_flag'] = false;
    }

    public static function previousSession(array $cfg, int $ts): ?string
    {
        $day = strtotime('yesterday', $ts);
        while (date('Y-m-d', $day) >= $cfg['calendar_from']) {
            if (regularMarketDay($cfg, $day)) return date('Y-m-d', $day);
            $day = strtotime('yesterday', $day);
        }
        return null;
    }

    public static function priorSessionTail(array $cfg, array $candles, int $ts): array
    {
        $day = self::previousSession($cfg, $ts);
        $count = $cfg['eng_min_candles'];
        if ($day === null || count($candles) < $count) return [];
        $tail = array_slice($candles, -$count);
        $expected = strtotime("$day 15:30:00") - $count * 60;
        foreach ($tail as $bar) {
            if (($bar['t'] ?? null) !== $expected) return [];
            $prices = array_intersect_key($bar, array_flip(['o', 'h', 'l', 'c']));
            if (count($prices) !== 4 || count(array_filter($prices, fn($p) => is_numeric($p) && is_finite((float)$p) && $p > 0)) !== 4 ||
                $bar['h'] < max($prices) || $bar['l'] > min($prices)) return [];
            $expected += 60;
        }
        return $tail;
    }

    // Kisi index ki candle abhi close hui? (read-and-clear)
    public function popClosed(string $name): bool
    {
        $f = $this->idx[$name]['closed_flag'] ?? false;
        if ($f) $this->idx[$name]['closed_flag'] = false;
        return $f;
    }

    public function anyNewClose(): bool
    {
        foreach ($this->idx as $s) if ($s['closed_flag']) return true;
        return false;
    }

    public function clearFlags(): void
    {
        foreach ($this->idx as $k => $_) $this->idx[$k]['closed_flag'] = false;
    }

    public function candles(string $name): array
    {
        return $this->idx[$name]['candles'] ?? [];
    }

    public function ltp(string $name): ?float
    {
        return $this->idx[$name]['ltp'] ?? null;
    }

    // Volume feed ho to asli VWAP, warna TWAP (naam alag - jhooth nahi bolte)
    public function vwap(string $name): ?array
    {
        $s = $this->idx[$name] ?? null;
        if (!$s) return null;
        if ($s['has_volume'] && $s['vol'] > 0) return ['value' => $s['pv'] / $s['vol'], 'kind' => 'vwap'];
        if ($s['tp_n'] > 0) return ['value' => $s['tp_sum'] / $s['tp_n'], 'kind' => 'twap'];
        return null;
    }

    // Opening range: 09:15 se 09:30 ki candles
    public function orb(string $name): ?array
    {
        $hi = $lo = null;
        $candles = $this->candles($name);
        if (!$candles) return null;
        $last = end($candles);
        $open = strtotime(date('Y-m-d', $last['t']) . ' 09:15:00');
        $minutes = [];
        foreach ($candles as $k) {
            if ($k['t'] >= $open && $k['t'] < $open + 900 && $k['t'] % 60 === 0) {
                $hi = $hi === null ? $k['h'] : max($hi, $k['h']);
                $lo = $lo === null ? $k['l'] : min($lo, $k['l']);
                $minutes[$k['t']] = true;
            }
        }
        if (count($minutes) !== 15 || $last['t'] < $open + 900) return null;
        return ['high' => $hi, 'low' => $lo];
    }
}
