@echo off
chcp 65001 >nul
cd /d "%~dp0"

where php >nul 2>nul
if errorlevel 1 (
    echo [HATA] PHP bulunamadi. Lutfen PHP 8.x kurulu ve PATH'e ekli oldugundan emin olun.
    pause
    exit /b 1
)

echo XenForo -> MySQL Kullanici Aktarim Araci baslatiliyor...
echo Adres: http://127.0.0.1:8099 (Yalnizca localhost)
echo Durdurmak icin bu pencereyi kapatin veya Ctrl+C tuslayin.
echo.

start "" "http://127.0.0.1:8099"
php -S 127.0.0.1:8099 -t public
