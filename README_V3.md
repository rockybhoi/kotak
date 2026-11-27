# Kotak Adaptive Options Engine (v3) - quick guide

## Kya naya he
| File | Kaam |
|---|---|
| `engine.php` | Adaptive multi-index options **buying** engine (NIFTY, BANKNIFTY, FINNIFTY, MIDCPNIFTY, SENSEX). Paper default. |
| `recorder.php` | Har minute index candle + option chain record -> `data/snapshots/*.jsonl` (backtest ka data) |
| `backtest.php` | Recorded data par replay: costs+slippage, IN/OUT-of-sample, folds, regime/index/hour breakdown, confidence calibration |
| `telegram_bot.php` | /status /pnl /positions /why /pause /resume /kill /unkill |
| `src/*.php` | MarketData, Indicators, MomentumEngine, MarketRegimeDetector, MultiIndexScanner, OptionGreeksEngine, StrikeSelectionEngine, EntrySignalEngine, PositionSizingEngine, RiskManagementEngine, OrderExecutionService, ProfitProtectionEngine, TradeMonitor, PnLCalculator, TradingLogger, InstrumentMasterService, DataRecorder, BacktestingEngine |
| `KotakNeoAPI.php` | Patched: shared-session login (4 bots, 1 TOTP login), throttle+retry (body-level "too many request"), `getQuotes/getOrderBook/getOrderDetail`, `modifyOrder` side/price, kill-switch aware `isDailyLossLimitHit`, `sendDailySummaryTelegram` |
| `config.php` | Secrets env/secrets.php se. Saare engine thresholds `eng_*` (defaults, validated nahi) |

Purane bots (`bot.php`, `hero_zero_bot.php`, `stock_options_bot.php`) **unchanged**; `options_bot.php` ki jagah `engine.php`.

## Setup
1. Kotak se **naye** token/MPIN/TOTP banao (purane leak ho chuke hain).
2. Local: `secrets.php` banao (gitignored). Actions: Secrets `KOTAK_ACCESS_TOKEN, KOTAK_MOBILE, KOTAK_UCC, KOTAK_MPIN, KOTAK_TOTP_SECRET, TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID`.
3. Telegram: @BotFather -> /newbot -> token. Apne bot ko message bhejo, phir `https://api.telegram.org/bot<TOKEN>/getUpdates` se `chat.id` lo.
4. `sh tests/run_all.sh` (PHP CLI chahiye) - sab PASS hona chahiye.
5. Paper mode me `start_all_bots.bat` ya Actions.

## Pehle 3-4 hafte kya karna he
1. Recorder roz chalne do. `data/field_probe.json` kholo: dekho Kotak quotes me **volume / OI / bid-ask** aa rahe hain ya nahi (engine unavailable fields ko fabricate nahi karta; live ke liye bid/ask zaroori he).
2. Kam se kam ~20-30 trading days ka data aane ke baad: `php backtest.php` -> OOS verdict dekho.
3. Thresholds (`eng_*`) sirf in-sample se tune karo, OOS par ek baar verify.
4. Phir bhi 4+ hafte paper-forward. Tab hi live socho: `paper_trade=false` + `data/LIVE_ARMED` file (text: `I_UNDERSTAND_REAL_MONEY`).

## Known limits
- Index spot ki jagah **nearest index future** proxy hota he (exact spot symbol names guess nahi kiye).
- Backtest 1-minute resolution par: intrabar SL/target ka path nahi pata.
- Charges rates `config['charges']` me **verify karo** (STT etc. badalte rehte hain).
- Greeks Black-76 (futures forward) se calculate hote hain (Kotak Greeks nahi deta, ya hame nahi pata).
- Confidence score probability **nahi** he (uncalibrated). `backtest.php` ka calibration table dekho.
- Live order-book field names (`ordSt, fldQty, avgPrc, rejRsn`) paper me test nahi ho sakte: pehle live din bahut chhote size par.
- GitHub Actions par static IP nahi hota; live ke liye VPS (static IP) behtar.
