<?php
// config.php
return [
    'access_token'  => 'c60ffffb-077c-4651-8e4b-97cb3eb079ea',
    'mobile_number' => '+917818881516',
    'ucc'           => 'YIQW2',
    'mpin'          => '151615',
    'totp_secret'   => 'UF3HLW77ZCARV6JKQT2HLHXQGM',

    // Global Mode & Shared Risk Guard (₹20,000 Total Paper Capital)
    'paper_trade'          => true,    // Paper trade validate hone ke baad hi false karein
    'total_capital'        => 20000,   // Total virtual/live capital
    'max_daily_loss'       => 1500,    // ₹1,500 net daily loss hit hote hi sabhi bots lock honge
    'fo_product'           => 'MIS',   // 'MIS' (Intraday auto-squareoff safe) ya 'NRML'

    // 1. Intraday Equity Settings (bot.php)
    'eq_margin_per_trade'  => 1500,    // ₹1,500 margin per stock
    'eq_intraday_leverage' => 5,       // SEBI max 5x MIS leverage = ₹7,500 buying power/stock
    'eq_max_trades_day'    => 2,       // Max 2 stocks per day (Total margin ₹3,000)
    'eq_risk_reward'       => 2.5,     // 1:2.5 Target + Dynamic Trailing SL
    'max_stocks_to_pick'   => 4,       // Watchlist size
    'min_gain_percent'     => 0.8,     // Minimum +0.8% gain
    'max_gain_percent'     => 3.5,     // Skip already over-extended stocks (>3.5%)

    // 2. Every-Second Index Options Scalper (options_bot.php)
    'opt_max_budget'       => 8500,    // Max ₹8,500 per 1 lot option trade
    'opt_max_trades_day'   => 4,       // Max 4 scalps/day
    'opt_sl_pct'           => 0.15,    // 15% Initial Stop-Loss
    'opt_target_pct'       => 0.28,    // 28% Quick Profit Target

    // 3. F&O Stock Options Settings (stock_options_bot.php)
    'stk_opt_max_budget'   => 6500,    // Sirf wahi stock options jinka 1 lot <= ₹6,500 ho
    'stk_opt_max_trades'   => 2,       // Max 2 stock option trades/day
    'stk_opt_sl_pct'       => 0.18,    // 18% Initial SL
    'stk_opt_target_pct'   => 0.35,    // 35% Target

    // 4. Expiry Hero-Zero Settings (hero_zero_bot.php)
    'hz_max_budget'        => 2000,    // Max ₹2,000 risk per Hero-Zero lot
    'hz_max_trades_day'    => 3,       // Max 3 attempts on expiry day

    'csv_folder'           => __DIR__ . '/csv_files',
    'log_folder'           => __DIR__ . '/logs',
];
