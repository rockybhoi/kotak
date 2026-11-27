@echo off
cd /d "C:\wamp64\www\kotak"
if not exist "logs" mkdir logs
"C:\wamp64\bin\php\php8.2.26\php.exe" engine.php >> logs\engine_console.log 2>&1
