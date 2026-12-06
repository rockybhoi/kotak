<?php
// InstrumentMasterService.php - broker ke scrip master se contracts dynamically (expiry, lot, strike step, token). Kuch hardcoded nahi.
class InstrumentMasterService
{
    private array $d = []; // name => ['segment','futs'=>[...],'opts'=>[...]]
    private string $cacheFile;
    private array $failures = [];
    private array $diagnostics = [];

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
        $this->d = $this->failures = $this->diagnostics = [];
        $day = date('Y-m-d');
        $cached = is_file($this->cacheFile) ? json_decode((string)file_get_contents($this->cacheFile), true) : null;
        $cache = ($cached['version'] ?? null) === 4 && ($cached['date'] ?? null) === $day
            && is_array($cached['contracts'] ?? null) ? $cached['contracts'] : [];
        $now = strtotime($day . ' 00:00:00');
        $latestExpiry = strtotime('+10 years', $now);
        $bySeg = [];
        foreach ($names as $n) $bySeg[$this->segmentOf($n)][] = $n;
        foreach ($bySeg as $seg => $list) {
            foreach ($list as $name) $this->diagnostics[$name] = ['segment' => $seg, 'source' => 'csv', 'rows' => 0, 'rejected' => []];
            try {
                $file = $this->api->downloadMasterCsv($seg);
            } catch (RuntimeException $e) {
                if (in_array($e->getCode(), [401, 403, 429], true)) {
                    foreach ($list as $name) $this->failures[$name] = 'broker master request rejected (HTTP ' . $e->getCode() . ')';
                    $this->logDiagnostics($list, $log);
                    throw $e;
                }
                $file = null;
                foreach ($list as $name) $this->failures[$name] = 'master download failed';
            }
            if (!$file || !is_file($file)) {
                foreach ($list as $name) {
                    $this->failures[$name] ??= 'no downloadable master file for segment';
                    $saved = $cache[$name] ?? null;
                    if ($this->validCache($saved, $seg, $now)) {
                        $this->d[$name] = $saved;
                        $this->diagnostics[$name]['source'] = 'validated same-day cache';
                    }
                }
                continue;
            }
            $h = @fopen($file, 'r');
            if ($h === false) {
                foreach ($list as $name) $this->failures[$name] = "cannot read {$seg} master file";
                continue;
            }
            $hd = array_map(static fn($field) => trim(rtrim(trim((string)$field), ';')), fgetcsv($h, 0, ',', '"', '') ?: []);
            if (isset($hd[0])) $hd[0] = preg_replace('/^\xEF\xBB\xBF/', '', $hd[0]);
            $ix = fn($n) => array_search($n, $hd, true);
            $cTok = $ix('pSymbol');
            $cSym = $ix('pTrdSymbol');
            $cName = $ix('pSymbolName');
            $cInst = $ix('pInstType');
            $cOt = $ix('pOptionType');
            $cK = $ix('dStrikePrice');
            $cSeg = $ix('pExchSeg');
            $cExp = $ix('lExpiryDate');
            $cLot = $ix('lLotSize');
            $cTick = $ix('dTickSize');
            $futureTypes = $seg === 'bse_fo' ? ['IF', 'FUTIDX'] : ['FUTIDX'];
            $optionTypes = $seg === 'bse_fo' ? ['IO', 'OPTIDX'] : ['OPTIDX'];
            $fields = ['pSymbol' => $cTok, 'pTrdSymbol' => $cSym, 'pSymbolName' => $cName, 'pInstType' => $cInst,
                'pOptionType' => $cOt, 'dStrikePrice' => $cK, 'lExpiryDate' => $cExp, 'lLotSize' => $cLot, 'pExchSeg' => $cSeg];
            $missing = array_keys(array_filter($fields, static fn($col) => $col === false));
            if ($missing || count($hd) !== count(array_unique($hd))) {
                fclose($h);
                $reason = $missing ? 'missing columns: ' . implode(', ', $missing) : 'duplicate CSV headers';
                foreach ($list as $name) $this->failures[$name] = $reason;
                continue;
            }
            foreach ($list as $n) $this->d[$n] = ['segment' => $seg, 'futs' => [], 'opts' => []];
            while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
                $nm = strtoupper(trim((string)($r[$cName] ?? '')));
                if (!in_array($nm, $list, true)) continue;
                $this->diagnostics[$nm]['rows']++;
                if (count($r) !== count($hd) || strtolower(trim($r[$cSeg])) !== $seg) {
                    $this->reject($nm, 'row width or exchange segment mismatch');
                    continue;
                }
                $inst = strtoupper(trim($r[$cInst]));
                $token = trim($r[$cTok]);
                if (!ctype_digit($token) || (int)$token <= 0 || trim($r[$cSym]) === '' ||
                    !ctype_digit(trim($r[$cLot])) || (int)$r[$cLot] <= 0 || !ctype_digit(trim($r[$cExp])) || (int)$r[$cExp] <= 0) {
                    $this->reject($nm, 'invalid token, symbol, lot or expiry');
                    continue;
                }
                // Kotak documents a different epoch for NSE derivatives and Unix time for BSE.
                $exp = (int)$r[$cExp] + ($seg === 'nse_fo' ? 315511200 : 0);
                $tick = $cTick !== false && is_numeric($r[$cTick]) ? (float)$r[$cTick] / 100 : null;
                if ($tick !== null && (!is_finite($tick) || $tick <= 0)) $tick = null;
                if ($exp < $now || $exp > $latestExpiry) {
                    $this->reject($nm, 'expired or invalid expiry date');
                    continue;
                }
                if (in_array($inst, $futureTypes, true)) {
                    $this->d[$nm]['futs'][] = ['token' => $token, 'symbol' => trim($r[$cSym]), 'expiry' => $exp, 'lot' => (int)$r[$cLot], 'tick' => $tick];
                } elseif (in_array($inst, $optionTypes, true)) {
                    $t = strtoupper(trim($r[$cOt]));
                    if (!in_array($t, ['CE', 'PE'], true) || !is_numeric($r[$cK]) || !is_finite((float)$r[$cK]) || (float)$r[$cK] <= 0) {
                        $this->reject($nm, 'invalid option side or strike');
                        continue;
                    }
                    $this->d[$nm]['opts'][] = ['token' => $token, 'symbol' => trim($r[$cSym]), 'type' => $t, 'strike' => (float)$r[$cK] / 100, 'expiry' => $exp, 'lot' => (int)$r[$cLot], 'tick' => $tick];
                } else {
                    $this->reject($nm, 'unsupported instrument type');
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
        // Keep good segments available for transport recovery, even if another segment is unavailable.
        foreach ($this->indices() as $name) $cache[$name] = $this->d[$name];
        foreach ($names as $name) {
            if ((!isset($this->d[$name]) && !empty($this->failures[$name])) ||
                (isset($this->d[$name]) && !in_array($name, $this->indices(), true))) unset($cache[$name]);
        }
        if ($cache) atomicWrite($this->cacheFile, json_encode(['version' => 4, 'date' => $day, 'contracts' => $cache], JSON_THROW_ON_ERROR));
        $this->logDiagnostics($names, $log);
    }

    private function reject(string $name, string $reason): void
    {
        $counts = &$this->diagnostics[$name]['rejected'];
        $counts[$reason] = ($counts[$reason] ?? 0) + 1;
    }

    private function logDiagnostics(array $names, TradingLogger $log): void
    {
        foreach ($names as $name) {
            $entry = $this->diagnostics[$name];
            $entry['futures'] = count($this->d[$name]['futs'] ?? []);
            $entry['options'] = count($this->options($name));
            $entry['status'] = $entry['futures'] && $entry['options'] ? 'available' : 'excluded';
            $entry['reason'] = $this->failures[$name] ?? (!$entry['futures'] ? 'no valid index future' :
                (!$entry['options'] ? 'no valid CE/PE contracts' : null));
            $log->decision('instrument_master', ['index' => $name] + $entry);
            $log->info("Index {$name} {$entry['status']} ({$entry['segment']}, {$entry['source']}): "
                . "{$entry['rows']} matching rows, {$entry['futures']} futures, {$entry['options']} options"
                . ($entry['reason'] !== null ? '. ' . $entry['reason'] : ''));
        }
    }

    private function validCache(mixed $entry, string $segment, int $today): bool
    {
        if (!is_array($entry) || ($entry['segment'] ?? null) !== $segment ||
            !is_array($entry['futs'] ?? null) || !$entry['futs'] || !is_array($entry['opts'] ?? null) || !$entry['opts']) return false;
        foreach (['futs', 'opts'] as $kind) {
            if (!array_is_list($entry[$kind])) return false;
            $latestExpiry = strtotime('+10 years', $today);
            foreach ($entry[$kind] as $row) {
                if (!is_array($row) || !is_string($row['token'] ?? null) || !ctype_digit($row['token']) ||
                    (int)$row['token'] <= 0 || !is_string($row['symbol'] ?? null) || trim($row['symbol']) === '' ||
                    !is_int($row['lot'] ?? null) || $row['lot'] <= 0 ||
                    !is_int($row['expiry'] ?? null) || $row['expiry'] < $today || $row['expiry'] > $latestExpiry ||
                    (isset($row['tick']) && (!is_numeric($row['tick']) || !is_finite((float)$row['tick']) || $row['tick'] <= 0)) ||
                    ($kind === 'opts' && (!in_array($row['type'] ?? null, ['CE', 'PE'], true) ||
                        !is_numeric($row['strike'] ?? null) || !is_finite((float)$row['strike']) || $row['strike'] <= 0))) return false;
            }
        }
        return true;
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
