<?php
// OrderExecutionService.php - broker-confirmed fills, duplicate-order guard, SL verify, controlled retry.
// $api = null => pure simulation (backtest). paper_trade => KotakNeoAPI paper orders + simulated fills.
class OrderExecutionService
{
    private array $cfg;
    private ?KotakNeoAPI $api;
    private TradingLogger $log;
    private string $pendFile;
    public bool $uncertain = false; // order status unknown => naya order nahi

    public function __construct(array $cfg, ?KotakNeoAPI $api, TradingLogger $log)
    {
        $this->cfg = $cfg;
        $this->api = $api;
        $this->log = $log;
        $this->pendFile = $cfg['data_folder'] . '/pending_orders.json';
    }

    private function live(): bool
    {
        return $this->api !== null && empty($this->cfg['paper_trade']);
    }

    private function pending(): array
    {
        return is_file($this->pendFile) ? (json_decode((string)file_get_contents($this->pendFile), true) ?: []) : [];
    }

    private function setPending(string $key, ?array $v): void
    {
        if ($this->api === null) return;
        $p = $this->pending();
        if ($v === null) unset($p[$key]);
        else $p[$key] = $v;
        atomicWrite($this->pendFile, json_encode($p));
    }

    private function field(array $o, array $keys)
    {
        foreach ($keys as $k) if (isset($o[$k]) && $o[$k] !== '') return $o[$k];
        return null;
    }

    // Poll broker order book until terminal. Return ['status','filled','avg'] ya null (status unknown)
    private function waitFill(string $id, int $qty, int $timeout): ?array
    {
        $deadline = time() + $timeout;
        $last = null;
        do {
            $o = $this->api->getOrderDetail($id);
            if ($o !== null) {
                $st = strtolower(trim((string)($o['ordSt'] ?? '')));
                $filled = (int)($this->field($o, ['fldQty', 'filledQty']) ?? ($st === 'complete' ? $qty : 0));
                $avg = (float)($this->field($o, ['avgPrc', 'avgPrice']) ?? 0);
                $last = ['status' => $st, 'filled' => $filled, 'avg' => $avg, 'reason' => (string)($o['rejRsn'] ?? '')];
                if (in_array($st, ['complete', 'rejected', 'cancelled'], true)) return $last;
            }
            usleep(700000);
        } while (time() < $deadline);
        return $last;
    }

    // ENTRY. $ref = reference price (bid/ask based). Return ['ok','qty','price','order_id','estimated','reason']
    public function enter(array $c, int $qty, float $ref, ?float $ask, string $segment, string $key, int $ts): array
    {
        if ($this->uncertain) return ['ok' => false, 'reason' => 'previous order status uncertain - trading halted'];
        if (isset($this->pending()[$key]) && $this->api !== null) return ['ok' => false, 'reason' => 'duplicate guard: order for this signal already pending'];

        if (!$this->live()) {
            // simulated fill: ask (agar pata ho) + slippage, warna ltp + assumed slippage
            $base = $ask ?? $ref;
            $px = roundToTick($base * (1 + $this->cfg['eng_paper_slippage_pct'] / 100));
            if ($this->api !== null) $this->api->placeOrder($c['symbol'], $qty, 'B', 'L', (string)$px, '0', $segment); // paper log line
            return ['ok' => true, 'qty' => $qty, 'price' => $px, 'order_id' => 'PAPER_' . $ts, 'estimated' => $ask === null, 'reason' => 'paper fill'];
        }
        $limit = roundToTick($ref * (1 + $this->cfg['eng_entry_limit_buffer']));
        $this->setPending($key, ['symbol' => $c['symbol'], 'qty' => $qty, 'ts' => $ts, 'status' => 'sending']);
        try {
            $res = $this->api->placeOrder($c['symbol'], $qty, 'B', 'L', (string)$limit, '0', $segment);
        } catch (Throwable $e) {
            $this->uncertain = true; // POST fail: order gaya ya nahi - pata nahi => halt + manual check
            $this->log->alert('ENTRY order response uncertain (' . substr($e->getMessage(), 0, 80) . '). Trading halted; broker app check karo.');
            return ['ok' => false, 'reason' => 'order post failed, status uncertain'];
        }
        if (empty($res['nOrdNo'])) {
            $this->setPending($key, null);
            return ['ok' => false, 'reason' => 'order rejected: ' . substr(json_encode($res), 0, 120)];
        }
        $id = (string)$res['nOrdNo'];
        $this->setPending($key, ['symbol' => $c['symbol'], 'qty' => $qty, 'ts' => $ts, 'status' => 'placed', 'order_id' => $id]);
        $f = $this->waitFill($id, $qty, (int)$this->cfg['eng_fill_timeout_sec']);
        if ($f === null || !in_array($f['status'], ['complete', 'rejected', 'cancelled'], true)) {
            $this->api->cancelOrder($id);
            usleep(800000);
            $f = $this->waitFill($id, $qty, 4);
            if ($f === null) {
                $this->uncertain = true;
                $this->log->alert("Entry order {$id} ka status nahi mila (cancel ke baad bhi). Trading halted; broker app check karo.");
                return ['ok' => false, 'reason' => 'status unknown after cancel'];
            }
        }
        $this->setPending($key, null);
        if ($f['filled'] <= 0) return ['ok' => false, 'reason' => 'not filled (' . $f['status'] . ') ' . $f['reason']];
        $est = $f['avg'] <= 0;
        return ['ok' => true, 'qty' => $f['filled'], 'price' => $est ? $limit : $f['avg'], 'order_id' => $id, 'estimated' => $est, 'partial' => $f['filled'] < $qty, 'reason' => 'filled'];
    }

    // Protective SL (SL limit + trigger). Fail => caller turant exit kare (naked position nahi).
    public function placeStop(array $c, int $qty, float $trigger, string $segment): array
    {
        if (!$this->live()) {
            if ($this->api !== null) $this->api->placeOrder($c['symbol'], $qty, 'S', 'SL', (string)roundToTick($trigger * (1 - $this->cfg['eng_stop_limit_buffer'])), (string)$trigger, $segment);
            return ['ok' => true, 'order_id' => 'PAPER_SL'];
        }
        $px = roundToTick(max(0.05, $trigger * (1 - $this->cfg['eng_stop_limit_buffer'])));
        try {
            $res = $this->api->placeOrder($c['symbol'], $qty, 'S', 'SL', (string)$px, (string)$trigger, $segment);
        } catch (Throwable $e) {
            return ['ok' => false, 'reason' => 'SL post failed'];
        }
        if (empty($res['nOrdNo'])) return ['ok' => false, 'reason' => 'SL rejected: ' . substr(json_encode($res), 0, 100)];
        $id = (string)$res['nOrdNo'];
        sleep(1);
        $o = $this->api->getOrderDetail($id);
        $st = $o ? strtolower((string)($o['ordSt'] ?? '')) : '';
        if ($st === 'rejected' || $st === 'cancelled') return ['ok' => false, 'reason' => 'SL ' . $st . ': ' . ($o['rejRsn'] ?? '')];
        return ['ok' => true, 'order_id' => $id];
    }

    public function modifyStop(array $pos, float $trigger, string $segment): bool
    {
        if (!$this->live()) {
            if ($this->api !== null) $this->api->modifyOrder('PAPER_SL', $pos['symbol'], $pos['qty'], $trigger, 'SL', $segment, 'S', (string)roundToTick($trigger * (1 - $this->cfg['eng_stop_limit_buffer'])));
            return true;
        }
        try {
            $px = roundToTick(max(0.05, $trigger * (1 - $this->cfg['eng_stop_limit_buffer'])));
            $res = $this->api->modifyOrder($pos['sl_order_id'], $pos['symbol'], $pos['qty'], $trigger, 'SL', $segment, 'S', (string)$px);
            return !empty($res['nOrdNo']) || (($res['stat'] ?? '') === 'Ok');
        } catch (Throwable $e) {
            return false;
        }
    }

    // Broker ka SL fill hua? Return null (unknown) | ['filled'=>bool,'avg'=>float]
    public function stopStatus(array $pos): ?array
    {
        if (!$this->live() || empty($pos['sl_order_id'])) return null;
        $o = $this->api->getOrderDetail($pos['sl_order_id']);
        if ($o === null) return null;
        $st = strtolower((string)($o['ordSt'] ?? ''));
        if ($st === 'complete') return ['filled' => true, 'avg' => (float)($this->field($o, ['avgPrc', 'avgPrice']) ?? $pos['sl']), 'status' => $st];
        if ($st === 'rejected' || $st === 'cancelled') return ['filled' => false, 'dead' => true, 'status' => $st];
        return ['filled' => false, 'status' => $st];
    }

    // EXIT: pehle SL cancel (race check), phir aggressive limit, retry, last resort deeper limit.
    public function exit(array $pos, float $ref, ?float $bid, string $segment, int $ts): array
    {
        if (!$this->live()) {
            $base = $bid ?? $ref;
            $px = roundToTick(max(0.05, $base * (1 - $this->cfg['eng_paper_slippage_pct'] / 100)));
            if ($this->api !== null) {
                $this->api->cancelOrder($pos['sl_order_id'] ?? 'PAPER_SL');
                $this->api->placeOrder($pos['symbol'], $pos['qty'], 'S', 'L', (string)$px, '0', $segment);
            }
            return ['ok' => true, 'price' => $px, 'estimated' => $bid === null];
        }
        if (!empty($pos['sl_order_id'])) {
            $this->api->cancelOrder($pos['sl_order_id']);
            usleep(700000);
            $ss = $this->stopStatus($pos);
            if ($ss && $ss['filled']) return ['ok' => true, 'price' => $ss['avg'], 'estimated' => false, 'via' => 'broker SL filled during exit'];
        }
        $remaining = $pos['qty'];
        $value = 0.0;
        foreach ([0.01, 0.03, 0.08] as $i => $cut) {
            $px = roundToTick(max(0.05, ($bid ?? $ref) * (1 - $cut)));
            try {
                $res = $this->api->placeOrder($pos['symbol'], $remaining, 'S', 'L', (string)$px, '0', $segment);
            } catch (Throwable $e) {
                $this->uncertain = true;
                $this->log->alert('EXIT order response uncertain - broker app check karo!');
                return ['ok' => false, 'reason' => 'exit post failed'];
            }
            if (empty($res['nOrdNo'])) continue;
            $f = $this->waitFill((string)$res['nOrdNo'], $remaining, 5);
            if ($f === null || !in_array($f['status'], ['complete', 'rejected', 'cancelled'], true)) {
                $this->api->cancelOrder((string)$res['nOrdNo']);
                usleep(700000);
                $f = $this->waitFill((string)$res['nOrdNo'], $remaining, 3);
            }
            if ($f && $f['filled'] > 0) {
                $value += $f['filled'] * ($f['avg'] > 0 ? $f['avg'] : $px);
                $remaining -= $f['filled'];
            }
            if ($remaining <= 0) return ['ok' => true, 'price' => round($value / $pos['qty'], 2), 'estimated' => false];
        }
        $this->uncertain = true;
        $this->log->alert("EXIT poora nahi hua ({$remaining} qty bachi). MANUAL CHECK ZAROORI.");
        return ['ok' => false, 'reason' => 'exit incomplete', 'remaining' => $remaining];
    }
}
