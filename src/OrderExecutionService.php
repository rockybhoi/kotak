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

    private function setPending(string $key, ?array $v, bool $exclusive = false, ?string $entryKey = null): bool
    {
        if ($this->api === null) return false;
        $lock = fopen($this->pendFile . '.lock', 'c');
        if ($lock === false) throw new RuntimeException('Cannot open order journal lock.');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock order journal.');
            $p = $this->pending();
            if ($exclusive && $p) {
                $entry = $entryKey !== null && count($p) === 1 ? ($p[$entryKey] ?? null) : null;
                if (($entry['status'] ?? null) !== 'entry filled' || $entry['symbol'] !== $v['symbol'] ||
                    $entry['segment'] !== $v['segment'] || $entry['filled'] !== $v['qty']) return false;
            }
            if ($v === null) unset($p[$key]);
            else $p[$key] = $v;
            atomicWrite($this->pendFile, json_encode($p, JSON_THROW_ON_ERROR));
            return true;
        } finally {
            fclose($lock);
        }
    }

    // The caller confirms only after its position or exit ledger has been saved.
    public function acknowledgePersisted(array $receipt): void
    {
        if (!$this->live() || !isset($receipt['journal_key'], $receipt['order_id'])) return;
        $key = $receipt['journal_key'];
        $record = $this->pending()[$key] ?? null;
        if ($record === null || $record['order_id'] !== $receipt['order_id'] ||
            !in_array($record['status'], ['entry filled', 'stop verified', 'exit filled'], true)) {
            throw new RuntimeException('Order receipt no longer matches the journal.');
        }
        $this->setPending($key, null);
    }

    // Recovery reads known broker order IDs. A missing ID or detail never authorizes a retry.
    public function reviewPendingOrders(): array
    {
        $report = [];
        foreach ($this->pending() as $key => $record) {
            $id = $record['order_id'] ?? null;
            try { $detail = $this->live() && $id !== null ? $this->api->getOrderDetail($id) : null; }
            catch (Throwable) { $detail = null; }
            $report[$key] = ['journal_status' => $record['status'], 'order_id' => $id,
                'broker_status' => $detail['ordSt'] ?? null,
                'filled' => $detail === null ? null : $this->field($detail, ['fldQty', 'filledQty'])];
        }
        return $report;
    }

    // Pass only rows from a successful authenticated position report.
    public function reconcilePositions(?array $brokerRows, ?array $local): string
    {
        if ($brokerRows === null || !array_is_list($brokerRows)) return 'unverified';
        if ($this->pending()) return 'journal requires review';
        $open = [];
        foreach ($brokerRows as $row) {
            if (!is_array($row)) return 'unverified';
            $qty = filter_var($row['netQty'] ?? null, FILTER_VALIDATE_INT);
            if ($qty === false) return 'unverified';
            if ($qty === 0) continue;
            if (empty($row['exSeg']) || !isset($row['tok'])) return 'unverified';
            $open[] = [$row['exSeg'], (string)$row['tok'], $qty];
        }
        $expected = $local === null ? [] : [[$local['segment'], (string)$local['token'], $local['qty']]];
        return $open === $expected ? 'matched' : 'position mismatch';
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
                $filled = filter_var($this->field($o, ['fldQty', 'filledQty']), FILTER_VALIDATE_INT);
                $filled = $filled === false ? -1 : $filled;
                $price = $this->field($o, ['avgPrc', 'avgPrice']);
                $avg = is_numeric($price) && is_finite((float)$price) ? (float)$price : 0.0;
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
        if ($fill['status'] === 'rejected' && $fill['filled'] !== 0) return false;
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
        if (!$this->setPending($key, ['symbol' => $c['symbol'], 'segment' => $segment, 'qty' => $qty,
            'ts' => $ts, 'status' => 'sending'], exclusive: true)) {
            return ['ok' => false, 'reason' => 'previous order journal requires reconciliation'];
        }
        try {
            $res = $this->api->placeOrder($c['symbol'], $qty, 'B', 'L', (string)$limit, '0', $segment);
        } catch (Throwable $e) {
            $this->uncertain = true; // POST fail: order gaya ya nahi - pata nahi => halt + manual check
            $this->log->alert('ENTRY order response uncertain. Trading halted pending broker reconciliation.');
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
            if ($f === null) {
                $this->uncertain = true;
                return ['ok' => false, 'reason' => 'entry order state unavailable'];
            }
            try { $this->api->cancelOrder($id); } catch (Throwable $e) { $this->uncertain = true; return ['ok' => false, 'reason' => 'entry cancellation uncertain']; }
            usleep(800000);
            $f = $this->waitFill($id, $qty, 4);
            if (!$this->confirmedTerminal($f, $qty)) {
                $this->uncertain = true;
                $this->log->alert("Entry order {$id} ka status nahi mila (cancel ke baad bhi). Trading halted; broker app check karo.");
                return ['ok' => false, 'reason' => 'status unknown after cancel'];
            }
        }
        if ($f['filled'] <= 0) {
            $this->setPending($key, null);
            return ['ok' => false, 'reason' => 'not filled (' . $f['status'] . ') ' . $f['reason']];
        }
        $this->setPending($key, ['symbol' => $c['symbol'], 'segment' => $segment, 'qty' => $qty, 'ts' => $ts,
            'status' => 'entry filled', 'order_id' => $id, 'filled' => $f['filled'], 'avg' => $f['avg']]);
        $est = $f['avg'] <= 0;
        return ['ok' => true, 'qty' => $f['filled'], 'price' => $est ? $limit : $f['avg'], 'order_id' => $id,
            'journal_key' => $key, 'estimated' => $est, 'partial' => $f['filled'] < $qty, 'reason' => 'filled'];
    }

    // Protective SL (SL limit + trigger). Fail => caller turant exit kare (naked position nahi).
    public function placeStop(array $c, int $qty, float $trigger, string $segment, ?string $entryKey = null): array
    {
        if (!$this->live()) {
            if ($this->api !== null) $this->api->placeOrder($c['symbol'], $qty, 'S', 'SL', (string)roundToTick($trigger * (1 - $this->cfg['eng_stop_limit_buffer'])), (string)$trigger, $segment);
            return ['ok' => true, 'order_id' => 'PAPER_SL'];
        }
        $px = roundToTick(max(0.05, $trigger * (1 - $this->cfg['eng_stop_limit_buffer'])));
        $key = 'stop|' . $segment . '|' . $c['symbol'];
        $intent = ['symbol' => $c['symbol'], 'qty' => $qty, 'segment' => $segment, 'status' => 'stop sending'];
        if ($this->uncertain || !$this->setPending($key, $intent, exclusive: true, entryKey: $entryKey)) {
            return ['ok' => false, 'reason' => 'previous order journal requires reconciliation'];
        }
        try {
            $res = $this->api->placeOrder($c['symbol'], $qty, 'S', 'SL', (string)$px, (string)$trigger, $segment);
        } catch (Throwable $e) {
            $this->uncertain = true;
            return ['ok' => false, 'reason' => 'SL submission uncertain'];
        }
        if (empty($res['nOrdNo'])) {
            $this->uncertain = ($res['stat'] ?? '') !== 'Not_Ok';
            if (!$this->uncertain) $this->setPending($key, null);
            return ['ok' => false, 'reason' => $this->uncertain ? 'SL acknowledgement uncertain' : 'SL rejected'];
        }
        $id = (string)$res['nOrdNo'];
        $intent['order_id'] = $id;
        $intent['status'] = 'stop placed';
        $this->setPending($key, $intent);
        sleep(1);
        try {
            $o = $this->api->getOrderDetail($id);
        } catch (Throwable $e) {
            $this->uncertain = true;
            return ['ok' => false, 'order_id' => $id, 'reason' => 'SL status unavailable'];
        }
        $st = strtolower(trim((string)($o['ordSt'] ?? '')));
        $filled = filter_var($this->field($o ?? [], ['fldQty', 'filledQty']), FILTER_VALIDATE_INT);
        $reported = filter_var($this->field($o ?? [], ['qty', 'quantity']), FILTER_VALIDATE_INT);
        if (in_array($st, ['rejected', 'cancelled'], true) && $filled === 0) {
            $this->setPending($key, null);
            return ['ok' => false, 'reason' => 'SL ' . $st];
        }
        $brokerTrigger = $this->field($o ?? [], ['trgPrc', 'triggerPrice']);
        $active = in_array($st, ['open', 'trigger pending'], true) && $reported === $qty && $filled === 0
            && is_numeric($brokerTrigger) && abs((float)$brokerTrigger - $trigger) < 1e-6;
        $complete = $st === 'complete' && $filled === $qty && (float)$this->field($o ?? [], ['avgPrc', 'avgPrice']) > 0;
        if (!$active && !$complete) {
            $this->uncertain = true;
            return ['ok' => false, 'order_id' => $id, 'reason' => 'SL status uncertain'];
        }
        $intent['status'] = 'stop verified';
        $this->setPending($key, $intent);
        return ['ok' => true, 'order_id' => $id, 'journal_key' => $key];
    }

    public function modifyStop(array $pos, float $trigger, string $segment): bool
    {
        if (!$this->live()) {
            if ($this->api !== null) $this->api->modifyOrder('PAPER_SL', $pos['symbol'], $pos['qty'], $trigger, 'SL', $segment, 'S', (string)roundToTick($trigger * (1 - $this->cfg['eng_stop_limit_buffer'])));
            return true;
        }
        $stopId = (string)($pos['sl_order_id'] ?? '');
        if ($stopId === '' || $this->uncertain) return false;
        $key = 'modify-stop|' . $segment . '|' . $pos['symbol'];
        $intent = ['symbol' => $pos['symbol'], 'segment' => $segment, 'qty' => $pos['qty'],
            'order_id' => $stopId, 'trigger' => $trigger, 'status' => 'stop modification requested'];
        if (!$this->setPending($key, $intent, exclusive: true)) return false;
        try {
            $px = roundToTick(max(0.05, $trigger * (1 - $this->cfg['eng_stop_limit_buffer'])));
            $res = $this->api->modifyOrder($stopId, $pos['symbol'], $pos['qty'], $trigger, 'SL', $segment, 'S', (string)$px);
            if (($res['stat'] ?? null) === 'Not_Ok' && empty($res['nOrdNo'])) {
                $this->setPending($key, null);
                return false;
            }
            $detail = $this->api->getOrderDetail($stopId);
            $reported = $this->field($detail ?? [], ['trgPrc', 'triggerPrice']);
            if (in_array(strtolower(trim((string)($detail['ordSt'] ?? ''))), ['open', 'trigger pending'], true) &&
                is_numeric($reported) && abs((float)$reported - $trigger) < 1e-6) {
                $this->setPending($key, null);
                return true;
            }
        } catch (Throwable $e) {
            // Keep the modification intent for reconciliation across a reconnect.
        }
        $this->uncertain = true;
        return false;
    }

    // Broker ka SL fill hua? Return null (unknown) | ['filled'=>bool,'avg'=>float]
    public function stopStatus(array $pos): ?array
    {
        if (!$this->live() || empty($pos['sl_order_id'])) return null;
        try { $o = $this->api->getOrderDetail($pos['sl_order_id']); }
        catch (Throwable) { return null; }
        if ($o === null) return null;
        $st = strtolower((string)($o['ordSt'] ?? ''));
        $filled = filter_var($this->field($o, ['fldQty', 'filledQty']), FILTER_VALIDATE_INT);
        $filled = $filled === false ? -1 : $filled;
        $price = $this->field($o, ['avgPrc', 'avgPrice']);
        $avg = is_numeric($price) && is_finite((float)$price) ? (float)$price : 0.0;
        if (in_array($st, ['complete', 'cancelled'], true) && $filled === $pos['qty'] && $avg > 0) {
            return ['filled' => true, 'avg' => $avg, 'status' => $st];
        }
        $dead = in_array($st, ['rejected', 'cancelled'], true) && $filled === 0;
        $partial = $st === 'cancelled' && $filled > 0 && $filled < $pos['qty'] && $avg > 0;
        return ['filled' => false, 'dead' => $dead, 'status' => $st, 'partial_qty' => $partial ? $filled : 0, 'avg' => $avg];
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
        $key = 'exit|' . $segment . '|' . $pos['symbol'];
        $intent = ['symbol' => $pos['symbol'], 'segment' => $segment, 'qty' => $pos['qty'], 'ts' => $ts,
            'status' => 'exit started', 'completed' => []];
        if (!$this->setPending($key, $intent, exclusive: true)) {
            return ['ok' => false, 'reason' => 'previous order journal requires reconciliation'];
        }
        // Leave the journal in place until all sells have a confirmed terminal outcome.
        $this->uncertain = true;
        $remaining = $pos['qty'];
        $value = 0.0;
        if (!empty($pos['sl_order_id'])) {
            $intent['order_id'] = (string)$pos['sl_order_id'];
            $intent['status'] = 'stop cancellation requested';
            $this->setPending($key, $intent);
            try {
                $this->api->cancelOrder($pos['sl_order_id']);
                $ss = $this->stopStatus($pos);
            } catch (Throwable $e) {
                return ['ok' => false, 'reason' => 'protective stop cancellation uncertain'];
            }
            if (!empty($ss['filled'])) {
                $intent['status'] = 'exit filled';
                $intent['completed'][] = ['order_id' => $intent['order_id'], 'qty' => $remaining, 'avg' => $ss['avg']];
                $this->setPending($key, $intent);
                $this->uncertain = false;
                return ['ok' => true, 'price' => $ss['avg'], 'estimated' => false, 'via' => 'broker SL filled during exit',
                    'journal_key' => $key, 'order_id' => $intent['order_id']];
            }
            $partial = $ss['partial_qty'] ?? 0;
            if (empty($ss['dead']) && !$partial) return ['ok' => false, 'reason' => 'protective stop is unconfirmed'];
            if ($partial) {
                $value += $partial * $ss['avg'];
                $remaining -= $partial;
                $intent['completed'][] = ['order_id' => $intent['order_id'], 'qty' => $partial, 'avg' => $ss['avg']];
            }
        }
        foreach ([0.01, 0.03, 0.08] as $cut) {
            $px = roundToTick(max(0.05, ($bid ?? $ref) * (1 - $cut)));
            unset($intent['order_id']);
            $intent['status'] = 'exit sending';
            $intent['remaining'] = $remaining;
            $this->setPending($key, $intent);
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
            $intent['order_id'] = (string)$res['nOrdNo'];
            $intent['status'] = 'exit placed';
            $this->setPending($key, $intent);
            $f = $this->waitFill($intent['order_id'], $remaining, 5);
            if (!$this->confirmedTerminal($f, $remaining)) {
                if ($f === null) return ['ok' => false, 'reason' => 'exit order state unavailable'];
                try { $this->api->cancelOrder((string)$res['nOrdNo']); } catch (Throwable $e) { return ['ok' => false, 'reason' => 'exit cancellation uncertain']; }
                usleep(700000);
                $f = $this->waitFill((string)$res['nOrdNo'], $remaining, 3);
            }
            if (!$this->confirmedTerminal($f, $remaining)) return ['ok' => false, 'reason' => 'exit fill uncertain'];
            if ($f['filled'] > 0) {
                $intent['completed'][] = ['order_id' => $intent['order_id'], 'qty' => $f['filled'], 'avg' => $f['avg']];
                $value += $f['filled'] * $f['avg'];
                $remaining -= $f['filled'];
            }
            if ($remaining === 0) {
                $intent['remaining'] = 0;
                $intent['status'] = 'exit filled';
                $this->setPending($key, $intent);
                $this->uncertain = false;
                return ['ok' => true, 'price' => round($value / $pos['qty'], 2), 'estimated' => false,
                    'journal_key' => $key, 'order_id' => $intent['order_id']];
            }
        }
        $this->uncertain = true;
        $this->log->alert("EXIT poora nahi hua ({$remaining} qty bachi). MANUAL CHECK ZAROORI.");
        return ['ok' => false, 'reason' => 'exit incomplete', 'remaining' => $remaining];
    }
}
