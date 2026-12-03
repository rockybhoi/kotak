<?php
// InstrumentMasterService.php - broker ke scrip master se contracts dynamically (expiry, lot, strike step, token). Kuch hardcoded nahi.
class InstrumentMasterService
{
    private array $d = []; // name => ['segment','futs'=>[...],'opts'=>[...]]
    private string $cacheFile;
    private array $failures = [];

    public function __construct(private MarketDataBroker $api, private array $cfg)
    {
        $this->cacheFile = $cfg['data_folder'] . '/instruments_' . date('Y-m-d') . '.json';
    }

    public function segmentOf(string $name): string
    {
        return $this->cfg['eng_index_segment'][$name] ?? 'nse_fo';
    }

    public function load(array $names, TradingLogger $log): void
    {
        $this->d = $this->failures = [];
        if (is_file($this->cacheFile)) {
            $c = json_decode((string)file_get_contents($this->cacheFile), true);
            if (is_array($c['contracts'] ?? null) && ($c['version'] ?? 0) === 3 &&
                array_keys($c['contracts']) === $names &&
                !array_filter($names, fn($name) => ($c['contracts'][$name]['segment'] ?? null) !== $this->segmentOf($name))) {
                $this->d = $c['contracts'];
                return;
            }
        }
        $now = strtotime(date('Y-m-d') . ' 00:00:00');
        $bySeg = [];
        foreach ($names as $n) $bySeg[$this->segmentOf($n)][] = $n;
        foreach ($bySeg as $seg => $list) {
            try {
                $file = $this->api->downloadMasterCsv($seg);
            } catch (RuntimeException $e) {
                if (in_array($e->getCode(), [401, 403, 429], true)) throw $e;
                foreach ($list as $name) $this->failures[$name] = "master download failed for {$seg}";
                continue;
            }
            if (!$file || !is_file($file)) {
                foreach ($list as $name) $this->failures[$name] = "master file unavailable for {$seg}";
                continue;
            }
            $h = @fopen($file, 'r');
            if ($h === false) {
                foreach ($list as $name) $this->failures[$name] = "cannot read {$seg} master file";
                continue;
            }
            $hd = array_map('trim', fgetcsv($h) ?: []);
            if (isset($hd[0])) $hd[0] = ltrim($hd[0], "\xEF\xBB\xBF");
            $ix = fn($n) => array_search($n, $hd, true);
            $cTok = $ix('pSymbol');
            $cSym = $ix('pTrdSymbol');
            $cName = $ix('pSymbolName');
            $cInst = $ix('pInstType');
            $cOt = $ix('pOptionType');
            $cK = $ix('dStrikePrice;') !== false ? $ix('dStrikePrice;') : $ix('dStrikePrice');
            $cExp = $ix('lExpiryDate');
            $cLot = $ix('lLotSize');
            $cTick = $ix('dTickSize');
            $futureTypes = $seg === 'bse_fo' ? ['IF', 'FUTIDX'] : ['FUTIDX'];
            $optionTypes = $seg === 'bse_fo' ? ['IO', 'OPTIDX'] : ['OPTIDX'];
            if (in_array(false, [$cTok, $cSym, $cName, $cInst, $cOt, $cK, $cExp, $cLot], true)) {
                fclose($h);
                foreach ($list as $name) $this->failures[$name] = "missing required columns in {$seg} master file";
                continue;
            }
            foreach ($list as $n) $this->d[$n] = ['segment' => $seg, 'futs' => [], 'opts' => []];
            while (($r = fgetcsv($h)) !== false) {
                if (!isset($r[$cName], $r[$cInst], $r[$cTok], $r[$cSym], $r[$cExp], $r[$cLot], $r[$cOt], $r[$cK])) continue;
                $nm = strtoupper(trim($r[$cName]));
                if (!isset($this->d[$nm]) || $this->d[$nm]['segment'] !== $seg) continue;
                $inst = trim($r[$cInst]);
                if (!ctype_digit(trim($r[$cTok])) || trim($r[$cSym]) === '' || (int)$r[$cLot] <= 0 || (int)$r[$cExp] <= 0) continue;
                $raw = (int)$r[$cExp];
                $exp = $seg === 'bse_fo' ? $raw : $raw + 315532800;
                $tick = $cTick !== false && (float)($r[$cTick] ?? 0) > 0 ? (float)$r[$cTick] / 100 : null;
                if ($exp < $now) continue;
                if (in_array($inst, $futureTypes, true)) {
                    $this->d[$nm]['futs'][] = ['token' => trim($r[$cTok]), 'symbol' => trim($r[$cSym]), 'expiry' => $exp, 'lot' => (int)$r[$cLot], 'tick' => $tick];
                } elseif (in_array($inst, $optionTypes, true)) {
                    $t = trim($r[$cOt]);
                    if (($t !== 'CE' && $t !== 'PE') || (float)$r[$cK] <= 0) continue;
                    $this->d[$nm]['opts'][] = ['token' => trim($r[$cTok]), 'symbol' => trim($r[$cSym]), 'type' => $t, 'strike' => (float)$r[$cK] / 100, 'expiry' => $exp, 'lot' => (int)$r[$cLot], 'tick' => $tick];
                }
            }
            fclose($h);
        }
        // sirf nearest 3 expiries rakho (size chhota)
        foreach ($this->d as $n => &$x) {
            $exps = array_values(array_unique(array_column($x['opts'], 'expiry')));
            sort($exps);
            $keep = array_flip(array_slice($exps, 0, 3));
            $x['opts'] = array_values(array_filter($x['opts'], fn($o) => isset($keep[$o['expiry']])));
            usort($x['futs'], fn($a, $b) => $a['expiry'] <=> $b['expiry']);
        }
        unset($x);
        if (!array_diff($names, $this->indices())) {
            $ordered = array_replace(array_fill_keys($names, []), $this->d);
            atomicWrite($this->cacheFile, json_encode(['version' => 3, 'contracts' => $ordered], JSON_THROW_ON_ERROR));
        }
        foreach ($names as $name) {
            if (!$this->nearestFuture($name) || !$this->options($name)) {
                $reason = $this->failures[$name] ?? (!$this->nearestFuture($name) ? 'no valid unexpired index future' : 'no valid unexpired CE/PE contracts');
                $log->info("Index {$name} excluded ({$this->segmentOf($name)}): {$reason}.");
            }
        }
    }

    public function indices(): array
    {
        $ok = [];
        foreach ($this->d as $n => $x) if ($x['futs'] && $x['opts']) $ok[] = $n;
        return $ok;
    }

    public function nearestFuture(string $name): ?array
    {
        return $this->d[$name]['futs'][0] ?? null;
    }

    public function options(string $name): array
    {
        return $this->d[$name]['opts'] ?? [];
    }

    public function lot(string $name): int
    {
        return (int)($this->d[$name]['futs'][0]['lot'] ?? 0);
    }
}
