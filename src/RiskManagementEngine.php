<?php
// RiskManagementEngine.php - daily loss cap, consecutive losses, session trade cap, cooldown, kill switch, exposure.
class RiskManagementEngine
{
    private array $cfg;
    private PnLCalculator $pnl;
    private ?string $stateFile;
    public array $st;

    public function __construct(array $cfg, PnLCalculator $pnl, ?string $stateFile = null)
    {
        $this->cfg = $cfg;
        $this->pnl = $pnl;
        $this->stateFile = $stateFile;
        $this->st = ['date' => date('Y-m-d'), 'consec_losses' => 0, 'trades' => 0, 'last_exit_ts' => 0, 'position' => null, 'engine_pnl' => 0.0];
        if ($stateFile && is_file($stateFile)) {
            $d = json_decode((string)file_get_contents($stateFile), true);
            if (!is_array($d) || !is_string($d['date'] ?? null) || !array_key_exists('position', $d)
                || !is_int($d['trades'] ?? null) || !is_int($d['consec_losses'] ?? null) || !is_int($d['last_exit_ts'] ?? null)
                || !is_numeric($d['engine_pnl'] ?? null)) throw new RuntimeException('Invalid engine state. Review the saved state before startup.');
            $position = $d['position'];
            if ($position !== null) {
                foreach (['index', 'segment', 'symbol', 'token', 'entry_ts', 'entry', 'qty', 'sl', 'target', 'expiry', 'exchange', 'regime', 'confidence', 'dir', 'delta', 'atr_u', 'move_u', 'risk_unit', 'peak', 'activated', 'und_inval'] as $key) {
                    if (!is_array($position) || !isset($position[$key])) throw new RuntimeException('Incomplete persisted paper position.');
                }
                if ($position['qty'] <= 0 || $position['entry'] <= 0) throw new RuntimeException('Invalid persisted paper position.');
                foreach ($pnl->readLedger($position['entry_ts'])['trades'] as $trade) {
                    if (($trade['trade_id'] ?? null) === PnLCalculator::tradeId($position)) {
                        $this->st = $d;
                        $this->onExit((float)$trade['net'], (int)$trade['ts']);
                        $d = $this->st;
                        $position = null;
                        break;
                    }
                }
            }
            if ($d['date'] === date('Y-m-d')) $this->st = $d;
            elseif ($position !== null) throw new RuntimeException('An open paper position remains from an earlier session. Review engine_state.json.');

        }
    }

    public function save(): void
    {
        if ($this->stateFile) atomicWrite($this->stateFile, json_encode($this->st));
    }

    public function killRequested(): bool
    {
        return $this->stateFile !== null && is_file(dirname($this->stateFile) . '/KILL');
    }

    public function paused(): bool
    {
        return $this->stateFile !== null && is_file(dirname($this->stateFile) . '/PAUSE');
    }

    // [ok, reason]
    public function canEnter(int $ts, float $openExposure): array
    {
        if ($this->killRequested()) return [false, 'kill switch active'];
        if ($this->paused()) return [false, 'paused (Telegram /pause)'];
        $hm = date('H:i:s', $ts);
        if ($hm < $this->cfg['eng_entry_start'] || $hm > $this->cfg['eng_entry_end']) return [false, 'entry window ke bahar'];
        if ($this->st['position'] !== null) return [false, 'position already open'];
        $net = $this->pnl->dayNet($ts);
        if ($net <= -$this->cfg['max_daily_loss']) return [false, "daily loss limit hit (net {$net})"];
        $tradeLimit = $this->cfg['eng_max_trades_session'];
        if ($tradeLimit !== null && $this->st['trades'] >= $tradeLimit) return [false, 'max trades/session'];
        if ($this->st['consec_losses'] >= $this->cfg['eng_max_consecutive_losses']) return [false, 'max consecutive losses'];
        if ($ts - $this->st['last_exit_ts'] < $this->cfg['eng_cooldown_min'] * 60 && $this->st['last_exit_ts'] > 0) return [false, 'cooldown after exit'];
        if ($openExposure > $this->cfg['total_capital'] * $this->cfg['eng_max_exposure_pct']) return [false, 'exposure limit'];
        return [true, 'ok'];
    }

    public function onEntry(array $pos): void
    {
        $old = $this->st;
        $this->st['trades']++;
        $this->st['position'] = $pos;
        try { $this->save(); } catch (Throwable $e) { $this->st = $old; throw $e; }
    }

    public function onPositionUpdate(array $pos): void
    {
        if ($this->st['position'] === $pos) return;
        $old = $this->st;
        $this->st['position'] = $pos;
        try { $this->save(); } catch (Throwable $e) { $this->st = $old; throw $e; }
    }

    public function onExit(float $net, int $ts): void
    {
        $old = $this->st;
        $this->st['position'] = null;
        $this->st['last_exit_ts'] = $ts;
        $this->st['engine_pnl'] = round($this->st['engine_pnl'] + $net, 2);
        $this->st['consec_losses'] = $net < 0 ? $this->st['consec_losses'] + 1 : 0;
        try { $this->save(); } catch (Throwable $e) { $this->st = $old; throw $e; }
    }
}
