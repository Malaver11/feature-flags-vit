@echo off
rem Conexion con el portal de feature flags: doble clic aqui.
rem Descomprime el zip DENTRO de la carpeta del sistema (la que tiene artisan) y abre este
rem archivo: instalar.php busca el sistema solo y hace todos los pasos.
chcp 65001 >nul
cd /d "%~dp0"

set "PHPEXE="
where php >nul 2>nul && set "PHPEXE=php"

rem Sin php en el PATH: los sitios habituales de XAMPP, Laragon y WampServer.
if not defined PHPEXE if exist "C:\xampp\php\php.exe" set "PHPEXE=C:\xampp\php\php.exe"
if not defined PHPEXE for /d %%D in ("C:\laragon\bin\php\*") do if exist "%%D\php.exe" set "PHPEXE=%%D\php.exe"
if not defined PHPEXE for /d %%D in ("C:\wamp64\bin\php\*") do if exist "%%D\php.exe" set "PHPEXE=%%D\php.exe"

if not defined PHPEXE (
    echo No se encuentra PHP en este equipo.
    echo Instala PHP o anadelo al PATH y vuelve a abrir este archivo.
    echo.
    pause
    exit /b 1
)

"%PHPEXE%" instalar.php
echo.
pause
