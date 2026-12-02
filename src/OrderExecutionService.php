<?php
// OrderExecutionService.php - broker-confirmed fills, duplicate-order guard, SL verify, controlled retry.
// $api = null => pure simulation (backtest). paper_trade => KotakNeoAPI paper orders + simulated fills.
class OrderExecutionService
{
    private array $cfg;
    private ?OrderBroker $api;
    private TradingLogger $log;
    private string $pendFile;
    public bool $uncertain = false; // order status unknown => naya order nahi

    public function __construct(array $cfg, ?OrderBroker $api, TradingLogger $log)
    {
        $this->cfg = $cfg;
        $this->api = $api;
        $this->log = $log;
        $this->pendFile = $cfg['data_folder'] . '/pending_orders.json';
        if ($this->live() && is_file($this->pendFile)) {
            $this->uncertain = $this->pending() !== [];
        }
    }

    private function live(): bool
    {
        return $this->api !== null && empty($this->cfg['paper_trade']);
    }

    private function pending(): array
    {
        if (!is_file($this->pendFile)) return [];
        $pending = json_decode((string)file_get_contents($this->pendFile), true);
        if (!is_array($pending)) throw new RuntimeException('Pending order journal needs manual review.');
        return $pending;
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
            try { $o = $this->api->getOrderDetail($id); } catch (Throwable $e) { return null; }
            if ($o !== null) {
                $st = strtolower(trim((string)($o['ordSt'] ?? '')));
                $filled = (int)($this->field($o, ['fldQty', 'filledQty']) ?? -1);
                $avg = (float)($this->field($o, ['avgPrc', 'avgPrice']) ?? 0);
                $last = ['status' => $st, 'filled' => $filled, 'avg' => $avg, 'reason' => (string)($o['rejRsn'] ?? '')];
                if ($this->confirmedTerminal($last, $qty)) return $last;
            }
            usleep(700000);
        } while (time() < $deadline);
        return $last;
    }

    private function confirmedTerminal(?array $fill, int $qty): bool
    {
        if ($fill === null || !in_array($fill['status'], ['complete', 'rejected', 'cancelled'], true)) return false;
        if ($fill['filled'] < 0 || $fill['filled'] > $qty || ($fill['status'] === 'complete' && $fill['filled'] !== $qty)) return false;
        return $fill['filled'] === 0 || $fill['avg'] > 0;
    }

    // ENTRY. $ref = reference price (bid/ask based). Return ['ok','qty','price','order_id','estimated','reason']
    public function enter(array $c, int $qty, float $ref, ?float $ask, string $segment, string $key, int $ts): array
    {
        if ($this->uncertain) return ['ok' => false, 'reason' => 'previous order status uncertain - trading halted'];
        if (isset($this->pending()[$key]) && $this->api !== null) return ['ok' => false, 'reason' => 'duplicate guard: order for this signal already pending'];

        if (!$this->live()) {
            // simulated fill: ask (agar pata ho) + slippage, warna ltp + assumed slippage
            $base = $ask ?? $ref;
            $px = roundToTick($base * (1 + $this->cfg['eng_paper_slippage_pct'] / 100), $c['tick'] ?? 0.05);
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
            if (($res['stat'] ?? '') === 'Not_Ok') {
                $this->setPending($key, null);
                return ['ok' => false, 'reason' => 'order rejected'];
            }
            $this->uncertain = true;
            return ['ok' => false, 'reason' => 'entry acknowledgement missing order number'];
        }
        $id = (string)$res['nOrdNo'];
        $this->setPending($key, ['symbol' => $c['symbol'], 'qty' => $qty, 'ts' => $ts, 'status' => 'placed', 'order_id' => $id]);
        $f = $this->waitFill($id, $qty, (int)$this->cfg['eng_fill_timeout_sec']);
        if (!$this->confirmedTerminal($f, $qty)) {
            try { $this->api->cancelOrder($id); } catch (Throwable $e) { $this->uncertain = true; return ['ok' => false, 'reason' => 'entry cancellation uncertain']; }
            usleep(800000);
            $f = $this->waitFill($id, $qty, 4);
            if (!$this->confirmedTerminal($f, $qty)) {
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
            $this->uncertain = true;
            return ['ok' => false, 'reason' => 'SL submission uncertain'];
        }
        if (empty($res['nOrdNo'])) {
            $this->uncertain = ($res['stat'] ?? '') !== 'Not_Ok';
            return ['ok' => false, 'reason' => $this->uncertain ? 'SL acknowledgement uncertain' : 'SL rejected'];
        }
        $id = (string)$res['nOrdNo'];
        sleep(1);
        try {
            $o = $this->api->getOrderDetail($id);
        } catch (Throwable $e) {
            $this->uncertain = true;
            return ['ok' => false, 'order_id' => $id, 'reason' => 'SL status unavailable'];
        }
        $st = $o ? strtolower((string)($o['ordSt'] ?? '')) : '';
        if ($st === 'rejected' || $st === 'cancelled') return ['ok' => false, 'reason' => 'SL ' . $st . ': ' . ($o['rejRsn'] ?? '')];
        if (!in_array($st, ['open', 'trigger pending', 'complete'], true)) {
            $this->uncertain = true;
            return ['ok' => false, 'order_id' => $id, 'reason' => 'SL status uncertain'];
        }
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
        $filled = (int)($this->field($o, ['fldQty', 'filledQty']) ?? -1);
        $avg = (float)($this->field($o, ['avgPrc', 'avgPrice']) ?? 0);
        if ($st === 'complete' && $filled === $pos['qty'] && $avg > 0) return ['filled' => true, 'avg' => $avg, 'status' => $st];
        $dead = in_array($st, ['rejected', 'cancelled'], true) && $filled === 0;
        return ['filled' => false, 'dead' => $dead, 'status' => $st];
    }

    // EXIT: pehle SL cancel (race check), phir aggressive limit, retry, last resort deeper limit.
    public function exit(array $pos, float $ref, ?float $bid, string $segment, int $ts): array
    {
        if (!$this->live()) {
            $base = $bid ?? $ref;
            $tick = $pos['tick'] ?? 0.05;
            $px = roundToTick(max($tick, $base * (1 - $this->cfg['eng_paper_slippage_pct'] / 100)), $tick);
            if ($this->api !== null) {
                $this->api->cancelOrder($pos['sl_order_id'] ?? 'PAPER_SL');
                $this->api->placeOrder($pos['symbol'], $pos['qty'], 'S', 'L', (string)$px, '0', $segment);
            }
            return ['ok' => true, 'price' => $px, 'estimated' => $bid === null];
        }
        if ($this->uncertain) return ['ok' => false, 'reason' => 'unresolved order status'];
        $key = 'exit|' . $pos['symbol'];
        $this->setPending($key, ['symbol' => $pos['symbol'], 'qty' => $pos['qty'], 'ts' => $ts, 'status' => 'exit started']);
        // Leave the journal in place until all sells have a confirmed terminal outcome.
        $this->uncertain = true;
        if (!empty($pos['sl_order_id'])) {
            try {
                $this->api->cancelOrder($pos['sl_order_id']);
                $ss = $this->stopStatus($pos);
            } catch (Throwable $e) {
                return ['ok' => false, 'reason' => 'protective stop cancellation uncertain'];
            }
            if (!empty($ss['filled'])) {
                $this->setPending($key, null);
                $this->uncertain = false;
                return ['ok' => true, 'price' => $ss['avg'], 'estimated' => false, 'via' => 'broker SL filled during exit'];
            }
            if (empty($ss['dead'])) return ['ok' => false, 'reason' => 'protective stop is unconfirmed or partially filled'];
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
            if (empty($res['nOrdNo'])) {
                if (($res['stat'] ?? '') === 'Not_Ok') continue;
                return ['ok' => false, 'reason' => 'exit acknowledgement missing order number'];
            }
            $this->setPending($key, ['symbol' => $pos['symbol'], 'qty' => $remaining, 'ts' => $ts, 'status' => 'exit placed', 'order_id' => (string)$res['nOrdNo']]);
            $f = $this->waitFill((string)$res['nOrdNo'], $remaining, 5);
            if (!$this->confirmedTerminal($f, $remaining)) {
                try { $this->api->cancelOrder((string)$res['nOrdNo']); } catch (Throwable $e) { return ['ok' => false, 'reason' => 'exit cancellation uncertain']; }
                usleep(700000);
                $f = $this->waitFill((string)$res['nOrdNo'], $remaining, 3);
            }
            if (!$this->confirmedTerminal($f, $remaining)) return ['ok' => false, 'reason' => 'exit fill uncertain'];
            if ($f['filled'] > 0) {
                $value += $f['filled'] * ($f['avg'] > 0 ? $f['avg'] : $px);
                $remaining -= $f['filled'];
            }
            if ($remaining === 0) {
                $this->setPending($key, null);
                $this->uncertain = false;
                return ['ok' => true, 'price' => round($value / $pos['qty'], 2), 'estimated' => false];
            }
        }
        $this->uncertain = true;
        $this->log->alert("EXIT poora nahi hua ({$remaining} qty bachi). MANUAL CHECK ZAROORI.");
        return ['ok' => false, 'reason' => 'exit incomplete', 'remaining' => $remaining];
    }
}
