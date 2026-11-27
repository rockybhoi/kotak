@echo off
cd /d "C:\wamp64\www\kotak"
if not exist "logs" mkdir logs
"C:\wamp64\bin\php\php8.2.26\php.exe" telegram_bot.php >> logs\telegram_console.log 2>&1
