@echo off
cd /d "C:\wamp64\www\kotak"
if not exist "logs" mkdir logs

set PHP_EXE="C:\wamp64\bin\php\php8.2.26\php.exe"
set TODAY=%date:~-4,4%-%date:~-7,2%-%date:~-10,2%

start "1. Equity Bot (5x MIS)" cmd /k "%PHP_EXE% bot.php >> logs\equity_%TODAY%.log 2>&1"
start "2. Nifty 1s Options Scalper" cmd /k "%PHP_EXE% options_bot.php >> logs\nifty_opt_%TODAY%.log 2>&1"
start "3. F&O Stock Options Bot" cmd /k "%PHP_EXE% stock_options_bot.php >> logs\stock_opt_%TODAY%.log 2>&1"
start "4. Expiry Hero-Zero Bot" cmd /k "%PHP_EXE% hero_zero_bot.php >> logs\herozero_%TODAY%.log 2>&1"

echo All 4 Kotak Neo Bots started in Paper Trade mode!