@echo off
title GRM WhatsApp CRM — Production Startup Orchestrator
color 0A
cd /d "%~dp0\.."

echo =========================================================================
echo       GRM WHATSAPP CRM & BUSINESS HUB — PRODUCTION LAUNCHER
echo =========================================================================
echo.

:: 1. Check Node.js
where node >nul 2>nul
if %ERRORLEVEL% neq 0 (
    echo [ERROR] Node.js is not installed or not in PATH! Please install Node.js 18+.
    pause
    exit /b 1
)

:: 2. Check Database port 3306 or 3307
echo [1/4] Verifying MySQL Database Connection...
netstat -an | find "3306" | find "LISTENING" >nul
if %ERRORLEVEL% equ 0 (
    echo       [OK] MySQL Server is listening on Port 3306.
) else (
    netstat -an | find "3307" | find "LISTENING" >nul
    if %ERRORLEVEL% equ 0 (
        echo       [OK] MySQL Server is listening on Port 3307.
    ) else (
        echo       [NOTICE] MySQL not detected on 3306 or 3307. Please ensure XAMPP MySQL is started.
    )
)

:: 3. Verify XAMPP Apache Web Server on Port 80 (multi-threaded; do NOT use single-threaded php -S with SSE)
echo.
echo [2/4] Verifying XAMPP Apache Web Server (Port 80)...
netstat -an | find ":80 " | find "LISTENING" >nul
if %ERRORLEVEL% equ 0 (
    echo       [OK] Apache Web Server is listening on Port 80.
) else (
    echo       [NOTICE] Apache not detected on Port 80. Please start Apache in XAMPP Control Panel.
)

:: 4. Start WhatsApp Bridge via PM2 or Node fallback
echo.
echo [3/4] Initializing WhatsApp Real-time Multi-Line Bridge (Port 3000)...
netstat -an | find "3000" | find "LISTENING" >nul
if %ERRORLEVEL% equ 0 (
    echo       [OK] WhatsApp Bridge already listening on Port 3000.
) else (
    where pm2 >nul 2>nul
    if %ERRORLEVEL% equ 0 (
        echo       [PM2 Found] Starting bridge with PM2 process supervisor...
        call pm2 start ecosystem.config.js
        call pm2 status
    ) else (
        echo       [Node Direct] Launching Bridge daemon in background window...
        start "GRM WhatsApp Bridge Daemon" cmd /k "cd bridge && node server.js"
    )
)

:: 5. Verify Endpoints
echo.
echo [4/4] System Ready! Opening CRM Dashboard...
timeout /t 2 >nul

start http://localhost/crm-mekha/Grm_Crm/index.php
start http://localhost:3000/api/health

echo.
echo =========================================================================
echo   CRM Web Workstation: http://localhost/crm-mekha/Grm_Crm/index.php
echo   Node Baileys Bridge: http://localhost:3000/api/health
echo   REST Health Check:   http://localhost/crm-mekha/Grm_Crm/api.php?action=get_whatsapp_accounts
echo =========================================================================
echo.
pause
