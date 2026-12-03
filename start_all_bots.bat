@echo off
setlocal
cd /d "%~dp0"
if not defined PHP_EXE set "PHP_EXE=php.exe"
where "%PHP_EXE%" >nul 2>&1
if errorlevel 1 if not exist "%PHP_EXE%" (
    echo PHP CLI was not found. Add PHP to PATH or set PHP_EXE to its full path. 1>&2
    exit /b 1
)
set "XDEBUG_MODE=off"
"%PHP_EXE%" -d zend.exception_ignore_args=1 -d display_errors=stderr -d log_errors=0 engine.php %*
exit /b %errorlevel%
