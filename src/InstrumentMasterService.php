<?php
// InstrumentMasterService.php - broker ke scrip master se contracts dynamically (expiry, lot, strike step, token). Kuch hardcoded nahi.
class InstrumentMasterService
{
    private array $d = []; // name => ['segment','futs'=>[...],'opts'=>[...]]
    private string $cacheFile;

    public function __construct(private KotakNeoAPI $api, private array $cfg)
    {
        $this->cacheFile = $cfg['data_folder'] . '/instruments_' . date('Y-m-d') . '.json';
    }

    public function segmentOf(string $name): string
    {
        return $this->cfg['eng_index_segment'][$name] ?? 'nse_fo';
    }

    public function load(array $names, TradingLogger $log): void
    {
        if (is_file($this->cacheFile)) {
            $c = json_decode((string)file_get_contents($this->cacheFile), true);
            if (is_array($c) && !array_diff($names, array_keys($c))) {
                $this->d = $c;
                return;
            }
        }
        $now = strtotime(date('Y-m-d') . ' 00:00:00');
        $bySeg = [];
        foreach ($names as $n) $bySeg[$this->segmentOf($n)][] = $n;
        foreach ($bySeg as $seg => $list) {
            $file = $this->api->downloadMasterCsv($seg);
            if (!$file || !is_file($file)) {
                $log->info("Master CSV nahi mili: {$seg}");
                continue;
            }
            $h = fopen($file, 'r');
            $hd = array_map('trim', fgetcsv($h));
            $ix = fn($n) => array_search($n, $hd);
            $cTok = $ix('pSymbol');
            $cSym = $ix('pTrdSymbol');
            $cName = $ix('pSymbolName');
            $cInst = $ix('pInstType');
            $cOt = $ix('pOptionType');
            $cK = $ix('dStrikePrice;') !== false ? $ix('dStrikePrice;') : $ix('dStrikePrice');
            $cExp = $ix('lExpiryDate');
            $cLot = $ix('lLotSize');
            foreach ($list as $n) $this->d[$n] = ['segment' => $seg, 'futs' => [], 'opts' => []];
            while (($r = fgetcsv($h)) !== false) {
                if (!isset($r[$cName], $r[$cInst])) continue;
                $nm = trim($r[$cName]);
                if (!isset($this->d[$nm]) || $this->d[$nm]['segment'] !== $seg) continue;
                $inst = trim($r[$cInst]);
                $raw = (int)$r[$cExp];
                $exp = $raw > 1700000000 ? $raw : $raw + 315532800;
                if ($exp < $now) continue;
                if ($inst === 'FUTIDX') {
                    $this->d[$nm]['futs'][] = ['token' => trim($r[$cTok]), 'symbol' => trim($r[$cSym]), 'expiry' => $exp, 'lot' => (int)$r[$cLot]];
                } elseif ($inst === 'OPTIDX') {
                    $t = trim($r[$cOt]);
                    if ($t !== 'CE' && $t !== 'PE') continue;
                    $this->d[$nm]['opts'][] = ['token' => trim($r[$cTok]), 'symbol' => trim($r[$cSym]), 'type' => $t, 'strike' => (int)round((float)$r[$cK] / 100), 'expiry' => $exp, 'lot' => (int)$r[$cLot]];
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
        atomicWrite($this->cacheFile, json_encode($this->d));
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
