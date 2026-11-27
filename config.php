<?php
// config.php - SECRETS yahan nahi hain. Environment variables ya secrets.php (gitignored) se aate hain.
//   Actions/VPS env: KOTAK_ACCESS_TOKEN, KOTAK_MOBILE, KOTAK_UCC, KOTAK_MPIN, KOTAK_TOTP_SECRET,
//                    TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID
//   Local PC: secrets.php banao (git me mat daalo): return ['access_token'=>..., 'mobile_number'=>..., 'ucc'=>..., 'mpin'=>..., 'totp_secret'=>..., 'telegram_token'=>..., 'telegram_chat_id'=>...];
$local = is_file(__DIR__ . '/secrets.php') ? (require __DIR__ . '/secrets.php') : [];
$env = function ($k, $d = '') {
    $v = getenv($k);
    return ($v === false || $v === '') ? $d : $v;
};

return [
    // ---------- Secrets (env > secrets.php) ----------
    'access_token'     => $env('KOTAK_ACCESS_TOKEN', $local['access_token'] ?? ''),
    'mobile_number'    => $env('KOTAK_MOBILE', $local['mobile_number'] ?? ''),
    'ucc'              => $env('KOTAK_UCC', $local['ucc'] ?? ''),
    'mpin'             => $env('KOTAK_MPIN', $local['mpin'] ?? ''),
    'totp_secret'      => $env('KOTAK_TOTP_SECRET', $local['totp_secret'] ?? ''),
    'telegram_token'   => $env('TELEGRAM_BOT_TOKEN', $local['telegram_token'] ?? ''),
    'telegram_chat_id' => $env('TELEGRAM_CHAT_ID', $local['telegram_chat_id'] ?? ''),

    // ---------- Global ----------
    'paper_trade'          => true,    // LIVE ke liye: false + data/LIVE_ARMED file (neeche dekho)
    'total_capital'        => 20000,
    'max_daily_loss'       => 1500,    // sabhi bots ka combined net loss limit (shared ledger)
    'fo_product'           => 'MIS',
    'ssl_verify'           => false,   // php.ini me cacert.pem set karke true karo
    'min_call_gap'         => 0.35,
    'session_max_age'      => 21600,
    'csv_folder'           => __DIR__ . '/csv_files',
    'log_folder'           => __DIR__ . '/logs',
    'data_folder'          => __DIR__ . '/data',

    // ---------- Purane bots (bot.php / hero_zero_bot.php / stock_options_bot.php) : unchanged ----------
    'eq_margin_per_trade'  => 1500,
    'eq_intraday_leverage' => 5,
    'eq_max_trades_day'    => 2,
    'eq_risk_reward'       => 2.5,
    'max_stocks_to_pick'   => 4,
    'min_gain_percent'     => 0.8,
    'max_gain_percent'     => 3.5,
    'opt_max_budget'       => 8500,
    'opt_max_trades_day'   => 4,
    'opt_sl_pct'           => 0.15,
    'opt_target_pct'       => 0.28,
    'stk_opt_max_budget'   => 6500,
    'stk_opt_max_trades'   => 2,
    'stk_opt_sl_pct'       => 0.18,
    'stk_opt_target_pct'   => 0.35,
    'hz_max_budget'        => 2000,
    'hz_max_trades_day'    => 3,

    // =====================================================================
    //  ADAPTIVE OPTIONS ENGINE (engine.php)
    //  NOTE: Neeche ke saare thresholds *defaults* hain, validated nahi. Inhe recorded data par
    //  backtest.php (in-sample/out-of-sample) se calibrate karo, phir hi live socho.
    // =====================================================================
    'eng_indices'          => ['NIFTY', 'BANKNIFTY', 'FINNIFTY', 'MIDCPNIFTY', 'SENSEX'],
    'eng_index_segment'    => ['SENSEX' => 'bse_fo', 'BANKEX' => 'bse_fo'], // baaki sab nse_fo
    'eng_max_exposure_pct' => 0.5,     // capital ka max itna % open option premium me
    'eng_premium_budget'   => 8500,    // ek trade me max premium cost (1 lot)
    'eng_risk_per_trade'   => 1000,    // Rs: SL hit hone par max loss per trade. DHYAN: Nifty 1 lot (65) me realistic stop (10-25% premium)
                                       // ~Rs800-1500 risk deta he; isse kam rakhoge to stop itna tight hoga ki noise se hit hoga (backtest me dikha).
    'eng_max_lots'         => 1,
    'eng_max_trades_session' => 3,
    'eng_max_consecutive_losses' => 2,
    'eng_cooldown_min'     => 10,      // loss ke baad naya entry se pehle wait
    'eng_entry_start'      => '09:45:00',
    'eng_entry_end'        => '14:45:00',
    'eng_squareoff_time'   => '15:10:00',
    'eng_expiry_exit_time' => '15:00:00', // expiry wale contract ka forced exit
    'eng_max_hold_min'     => 45,
    'eng_min_candles'      => 30,      // indicators warm-up (1-min candles)

    // indicators
    'eng_atr_period'       => 14,
    'eng_adx_period'       => 14,
    'eng_kama_er'          => 10,
    'eng_kama_fast'        => 2,
    'eng_kama_slow'        => 30,

    // regime thresholds
    'eng_adx_trend'        => 25,
    'eng_adx_strong'       => 30,
    'eng_adx_range'        => 20,
    'eng_atr_ratio_expand' => 1.4,
    'eng_atr_ratio_contract' => 0.7,
    'eng_atr_ratio_unstable' => 2.5,
    'eng_consistency_min'  => 0.6,
    'eng_rvol_min'         => 1.2,
    'eng_require_volume'   => false,   // true => volume data na ho to koi trade nahi

    // scanner
    'eng_min_opportunity'  => 0.55,
    'eng_score_weights'    => ['mom' => 1.0, 'trend' => 1.0, 'cons' => 1.0, 'exp' => 0.7, 'rs' => 0.8, 'vwap' => 0.7, 'rvol' => 0.8, 'range' => 0.5],

    // strike selection
    'eng_strike_offsets'   => [-2, -1, 0, 1, 2, 3], // ATM ke relative (+ = OTM, - = ITM)
    'eng_delta_normal'     => [0.45, 0.80],
    'eng_delta_momentum'   => [0.30, 0.80],
    'eng_delta_expiry'     => [0.35, 0.85],
    'eng_max_spread_pct'   => 3.0,
    'eng_allow_unknown_spread_paper' => true, // LIVE me hamesha false (bid/ask zaroori)
    'eng_min_option_ltp'   => 15,
    'eng_expected_hold_min' => 15,
    'eng_move_mult'        => 1.0,
    'eng_min_edge_multiple' => 3.0,    // expected net gain >= X * round-trip cost
    'eng_min_expiry_hours' => 1.5,     // expiry din bachi hui T itne ghante se kam ho to skip
    'eng_risk_free_rate'   => 0.065,

    // entry confirmation
    'eng_min_confidence'   => 0.70,
    'eng_min_rr'           => 1.0,     // expected net >= SL distance (calibrate karo)
    'eng_check_weights'    => ['trend' => 2.0, 'structure' => 2.0, 'accel' => 1.5, 'volume' => 1.5, 'prem_strength' => 1.0, 'prem_breakout' => 1.0, 'liquidity' => 1.5, 'vol_regime' => 1.5],

    // stops / profit protection
    'eng_sl_move_frac'     => 0.75,    // SL distance = delta * (expected move M) * frac   [M = ATR_1m * sqrt(hold_min) * move_mult]
    'eng_sl_min_pct'       => 0.10,
    'eng_sl_max_pct'       => 0.30,
    'eng_activate_r'       => 1.0,     // +1R par SL cost-adjusted breakeven par
    'eng_trail_move_frac'  => 0.5,     // trail gap = delta * M * frac (peak se)
    'eng_trail_min_pct'    => 0.06,
    'eng_target_r'         => 3.0,     // hard cap target (R multiple), trail pehle hit ho sakta he
    'eng_stop_limit_buffer' => 0.05,   // SL limit price = trigger * (1 - buffer)
    'eng_entry_limit_buffer' => 0.01,  // entry limit = ref * (1 + buffer)
    'eng_fill_timeout_sec' => 8,

    // paper realism
    'eng_paper_slippage_pct' => 0.5,   // spread data na ho to ye adverse slippage per side

    // charges (verify with Kotak/exchange schedule - rates badalte rehte hain)
    'charges' => [
        'brokerage_flat'   => 20.0,
        'stt_opt_sell'     => 0.001,
        'stt_eq_sell'      => 0.00025,
        'txn_opt_NSE'      => 0.0003503,
        'txn_opt_BSE'      => 0.000325,
        'txn_eq'           => 0.0000297,
        'sebi'             => 0.000001,
        'stamp_buy'        => 0.00003,
        'gst'              => 0.18,
    ],

    // recorder / backtest
    'rec_offsets'          => [-3, -2, -1, 0, 1, 2, 3],
    'bt_oos_fraction'      => 0.4,
];
