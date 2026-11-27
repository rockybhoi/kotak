@echo off
cd /d "C:\wamp64\www\kotak"
if not exist "logs" mkdir logs
set PHP_EXE="C:\wamp64\bin\php\php8.2.26\php.exe"
set TODAY=%date:~-4,4%-%date:~-7,2%-%date:~-10,2%

start "0. Telegram Control" cmd /k "%PHP_EXE% telegram_bot.php >> logs\telegram_%TODAY%.log 2>&1"
start "1. Data Recorder"    cmd /k "%PHP_EXE% recorder.php >> logs\recorder_console_%TODAY%.log 2>&1"
start "2. Adaptive Engine"  cmd /k "%PHP_EXE% engine.php >> logs\engine_console_%TODAY%.log 2>&1"
start "3. Equity Bot"       cmd /k "%PHP_EXE% bot.php >> logs\equity_%TODAY%.log 2>&1"
start "4. Stock Options"    cmd /k "%PHP_EXE% stock_options_bot.php >> logs\stock_opt_%TODAY%.log 2>&1"
start "5. Hero-Zero"        cmd /k "%PHP_EXE% hero_zero_bot.php >> logs\herozero_%TODAY%.log 2>&1"

echo Sab bots Paper mode me start. (Purana options_bot.php ab engine.php se replace he.)
