<#
.SYNOPSIS
  Read-only pre-deploy & post-deploy smoke test for GRM WhatsApp CRM + Baileys Bridge.
  Contains NO secrets and sends NO WhatsApp messages or DB writes.

.EXAMPLE
  .\scripts\smoke_test.ps1
  .\scripts\smoke_test.ps1 -SkipLive
  $env:BRIDGE_RECEIPT_SECRET = "<secret>"; .\scripts\smoke_test.ps1
#>
param(
    [string]$CrmUrl = "https://maroon-partridge-532881.hostingersite.com",
    [string]$BridgeUrl = "https://alert-lightcoral-oryx-83.hostingersite.com",
    [switch]$SkipLive
)

$ErrorActionPreference = "Continue"
$repo = Split-Path -Parent $PSScriptRoot
$parentDir = Split-Path -Parent $repo
$pass = 0
$fail = 0
$warn = 0

function Report([string]$level, [string]$label, [string]$detail = "") {
    if ($level -eq "PASS") { $script:pass++; Write-Host "[PASS] $label $detail" -ForegroundColor Green }
    elseif ($level -eq "FAIL") { $script:fail++; Write-Host "[FAIL] $label $detail" -ForegroundColor Red }
    else { $script:warn++; Write-Host "[WARN] $label $detail" -ForegroundColor Yellow }
}

function Get-HttpStatus([string]$url, [hashtable]$headers = @{}) {
    try {
        $req = [System.Net.WebRequest]::Create($url)
        $req.Method = "GET"
        $req.Timeout = 12000
        if ($req -is [System.Net.HttpWebRequest]) { $req.AllowAutoRedirect = $false }
        foreach ($k in $headers.Keys) { $req.Headers.Add($k, $headers[$k]) }
        $resp = $req.GetResponse()
        $code = [int]$resp.StatusCode
        $loc = $resp.Headers["Location"]
        $resp.Close()
        return @{ Code = $code; Location = $loc }
    } catch [System.Net.WebException] {
        if ($_.Exception.Response) {
            $code = [int]$_.Exception.Response.StatusCode
            $loc = $_.Exception.Response.Headers["Location"]
            $_.Exception.Response.Close()
            return @{ Code = $code; Location = $loc }
        }
        return @{ Code = 0; Location = $_.Exception.Message }
    }
}

Write-Host "`n=== 1. LOCAL SYNTAX & ARTIFACT CHECKS ===" -ForegroundColor Cyan

foreach ($jsFile in @("bridge\server.js", "crm_app.js")) {
    $full = Join-Path $repo $jsFile
    if (-not (Test-Path $full)) { Report "FAIL" "Missing $jsFile"; continue }
    node --check $full 2>&1 | Out-Null
    if ($LASTEXITCODE -eq 0) { Report "PASS" "JS syntax: $jsFile" } else { Report "FAIL" "JS syntax: $jsFile" }
}

$phpBin = if (Get-Command php -ErrorAction SilentlyContinue) { "php" } else { "c:\xampp\php\php.exe" }
if ((Test-Path $phpBin) -or (Get-Command $phpBin -ErrorAction SilentlyContinue)) {
    foreach ($phpFile in @("api.php", "sse.php", "index.php", "auth.php", "webhook.php", "config\db.php", "config\rbac.php")) {
        $full = Join-Path $repo $phpFile
        if (-not (Test-Path $full)) { Report "WARN" "Skipped missing $phpFile"; continue }
        & $phpBin -l $full 2>&1 | Out-Null
        if ($LASTEXITCODE -eq 0) { Report "PASS" "PHP lint: $phpFile" } else { Report "FAIL" "PHP lint: $phpFile" }
    }
} else {
    Report "WARN" "PHP CLI not found; skipped php -l checks"
}

$jsSrc = Join-Path $repo "crm_app.js"
$jsMin = Join-Path $repo "crm_app.min.js"
if (Test-Path $jsMin) {
    $srcTime = (Get-Item $jsSrc).LastWriteTimeUtc
    $minTime = (Get-Item $jsMin).LastWriteTimeUtc
    $minBytes = (Get-Item $jsMin).Length
    if ($minTime -ge $srcTime) {
        Report "PASS" "crm_app.min.js is up to date ($minBytes bytes)"
    } else {
        Report "FAIL" "crm_app.min.js is OLDER than crm_app.js — re-run esbuild!"
    }
} else {
    Report "FAIL" "crm_app.min.js missing"
}

$zipPath = Join-Path $parentDir "grm-whatsapp-bridge.zip"
if (Test-Path $zipPath) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
    $entries = $zip.Entries | ForEach-Object { $_.FullName }
    $zip.Dispose()
    $bad = $entries | Where-Object { $_ -match 'node_modules|auth_sessions|\.env' }
    if ($bad) {
        Report "FAIL" "grm-whatsapp-bridge.zip contains forbidden files: $($bad -join ', ')"
    } else {
        $zLen = (Get-Item $zipPath).Length
        Report "PASS" "grm-whatsapp-bridge.zip clean ($($entries.Count) files, $zLen bytes)"
    }
} else {
    Report "WARN" "grm-whatsapp-bridge.zip not found at $zipPath"
}

if (-not $SkipLive) {
    Write-Host "`n=== 2. LIVE READ-ONLY AUTH & ENTRYPOINT CHECKS ===" -ForegroundColor Cyan
    $r1 = Get-HttpStatus "$CrmUrl/index.php"
    if ($r1.Code -eq 302) { Report "PASS" "CRM index.php redirects unauthenticated ($($r1.Code) -> $($r1.Location))" } else { Report "FAIL" "CRM index.php expected 302, got $($r1.Code)" }

    $r2 = Get-HttpStatus "$CrmUrl/index.html"
    if ($r2.Code -eq 302) { Report "PASS" "CRM index.html redirects to PHP ($($r2.Code) -> $($r2.Location))" } else { Report "FAIL" "CRM index.html expected 302, got $($r2.Code)" }

    $r3 = Get-HttpStatus "$CrmUrl/api.php?action=get_whatsapp_accounts"
    if ($r3.Code -eq 401) { Report "PASS" "CRM get_whatsapp_accounts requires auth (401)" } else { Report "FAIL" "CRM get_whatsapp_accounts expected 401, got $($r3.Code)" }

    $r4 = Get-HttpStatus "$CrmUrl/config/smtp_config.json"
    if ($r4.Code -eq 403 -or $r4.Code -eq 404) { Report "PASS" "CRM smtp_config.json blocked ($($r4.Code))" } else { Report "FAIL" "CRM smtp_config.json expected 403, got $($r4.Code)" }

    $b1 = Get-HttpStatus "$BridgeUrl/api/accounts"
    if ($b1.Code -eq 401) { Report "PASS" "Bridge /api/accounts requires auth (401)" } else { Report "FAIL" "Bridge /api/accounts expected 401, got $($b1.Code)" }

    $b2 = Get-HttpStatus "$BridgeUrl/api/debug/events"
    if ($b2.Code -eq 401) { Report "PASS" "Bridge /api/debug/events requires auth (401)" } else { Report "FAIL" "Bridge /api/debug/events expected 401, got $($b2.Code)" }

    Write-Host "`n=== 3. LIVE BRIDGE HEALTH ===" -ForegroundColor Cyan
    try {
        $health = Invoke-RestMethod -Uri "$BridgeUrl/api/health" -TimeoutSec 15
        if ($health.status -eq "UP") {
            Report "PASS" "Bridge UP (uptime=$($health.uptime_seconds)s, RSS=$($health.memory_usage_mb)MB, connected=$($health.connected_accounts)/$($health.total_accounts))"
        } else {
            Report "FAIL" "Bridge status=$($health.status)"
        }
        if ($health.receipt_secret_configured) { Report "PASS" "BRIDGE_RECEIPT_SECRET configured on bridge" } else { Report "FAIL" "BRIDGE_RECEIPT_SECRET missing on bridge" }
        if ($health.last_api_error) { Report "WARN" "Bridge last_api_error: $($health.last_api_error | ConvertTo-Json -Compress)" } else { Report "PASS" "Bridge last_api_error is null" }
        if ($health.caches) {
            Report "PASS" "RAM caches: $($health.caches | ConvertTo-Json -Compress)"
        } else {
            Report "WARN" "RAM cache telemetry not present yet (upload Phase 3+ bridge zip to enable)"
        }
        foreach ($acc in $health.accounts) {
            if ($acc.slot_mismatch) {
                Report "FAIL" "SLOT MISMATCH on $($acc.id): $($acc.slot_mismatch | ConvertTo-Json -Compress)"
            } elseif ($acc.status -eq "CONNECTED") {
                Report "PASS" "Slot $($acc.id): CONNECTED ($($acc.phone), pin=$($acc.pinned_phone_10))"
            } else {
                Report "WARN" "Slot $($acc.id): $($acc.status) ($($acc.phone))"
            }
        }
    } catch {
        Report "FAIL" "Could not reach $BridgeUrl/api/health: $($_.Exception.Message)"
    }

    if ($env:BRIDGE_RECEIPT_SECRET) {
        Write-Host "`n=== 4. AUTHENTICATED DIAGNOSTICS (env BRIDGE_RECEIPT_SECRET) ===" -ForegroundColor Cyan
        try {
            $hdr = @{ "X-Bridge-Secret" = $env:BRIDGE_RECEIPT_SECRET }
            $vAuth = Invoke-RestMethod -Uri "$CrmUrl/api.php?action=verify_bridge_auth" -Headers $hdr -TimeoutSec 15
            if ($vAuth.authenticated -and $vAuth.db_ok) {
                Report "PASS" "CRM verify_bridge_auth OK (authenticated=true, db_ok=true)"
            } else {
                Report "FAIL" "CRM verify_bridge_auth: $($vAuth | ConvertTo-Json -Compress)"
            }
            $dbg = Invoke-RestMethod -Uri "$BridgeUrl/api/debug/events" -Headers $hdr -TimeoutSec 15
            $rcpts = @($dbg.events.receipts)
            $upd = ($rcpts | Where-Object { $_.api_result -eq "updated" -or $_.api_result -eq "child_updated" }).Count
            $unm = ($rcpts | Where-Object { $_.api_result -eq "unmatched" }).Count
            $bulks = @($dbg.events.bulkSend)
            $bulkFail = ($bulks | Where-Object { $_.failed -gt 0 }).Count
            $slotEvs = @($dbg.events.slotGuard).Count
            Report "PASS" "Diagnostics: clients=$($dbg.active_socket_clients), pending=$($dbg.pending_receipts_count), receipts_updated=$upd, receipts_unmatched=$unm, bulk_batches=$($bulks.Count), bulk_with_failures=$bulkFail, slot_guard_events=$slotEvs"
        } catch {
            Report "FAIL" "Authenticated diagnostic call failed: $($_.Exception.Message)"
        }
    } else {
        Report "WARN" "Set env BRIDGE_RECEIPT_SECRET to also run verify_bridge_auth & /api/debug/events summary"
    }
}

Write-Host "`n=== SUMMARY: $pass PASS | $warn WARN | $fail FAIL ===" -ForegroundColor Cyan
if ($fail -gt 0) { exit 1 }
exit 0
