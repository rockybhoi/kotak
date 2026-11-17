@echo off
cd /d "C:\wamp64\www\kotak"
if not exist "logs" mkdir logs

set LOGFILE=logs\bot_%date:~-4,4%-%date:~-7,2%-%date:~-10,2%.log
echo ===== Bot Started at %date% %time% ===== >> "%LOGFILE%"

"C:\wamp64\bin\php\php8.2.26\php.exe" bot.php >> "%LOGFILE%" 2>&1
