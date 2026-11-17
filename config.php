<?php
// config.php
return [
    'access_token'  => 'c60ffffb-077c-4651-8e4b-97cb3eb079ea',
    'mobile_number' => '+917818881516',
    'ucc'           => 'YIQW2',
    'mpin'          => '151615',
    'totp_secret'   => 'UF3HLW77ZCARV6JKQT2HLHXQGM',

    // Trading & Auto-Screener Settings
    'paper_trade'       => true,   // Test ke baad hi false karein
    'capital_per_trade' => 1400,   // Max ₹1,400 per stock (mehnge stocks auto-skip honge)
    'risk_reward_ratio' => 2.5,    // Trailing SL ke saath 1:2.5 max target
    'max_stocks_to_pick' => 3,      // Top 3 Nifty 50 Gainers select karega
    'min_gain_percent'  => 1.0,    // Kam se kam 1% upar hona chahiye
    'max_gain_percent'  => 3.5,    // 3.5% se zyada bhag chuke stocks skip karega

    'csv_folder'        => __DIR__ . '/csv_files'
];
