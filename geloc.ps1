param(
  [switch]$Local,
  [switch]$Tunnel,
  [int]$Port = 0,
  [int]$UiPort = 9090,
  [switch]$NoUi,
  [switch]$Setup,
  [switch]$Help
)

$ErrorActionPreference = "Stop"
$RootDir = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $RootDir

if ($Help) {
  Write-Host @"
Usage: powershell -ExecutionPolicy Bypass -File geloc.ps1 [OPTIONS]

Options:
  -Local         Run local PHP server without tunnel (default port: 8080)
  -Tunnel        Run PHP server behind cloudflared tunnel (default port: 3333)
  -Port <N>      Override target PHP server port (1-65535)
  -UiPort <N>    Override operator Web UI dashboard port (default: 9090)
  -NoUi          Disable the operator Web UI dashboard server
  -Setup         Run install.ps1 to install/verify Windows prerequisites and exit
  -Help          Show this help message and exit
"@
  exit 0
}

function Refresh-Path {
  $env:Path = [System.Environment]::GetEnvironmentVariable("Path", "Machine") + ";" +
              [System.Environment]::GetEnvironmentVariable("Path", "User")
}

Refresh-Path

if ($Setup) {
  & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $RootDir "install.ps1")
  exit $LASTEXITCODE
}

$phpCmd = Get-Command php -ErrorAction SilentlyContinue
if (-not $phpCmd) {
  Write-Host "[!] PHP is not installed." -ForegroundColor Red
  $ans = Read-Host "Run automatic Windows prerequisite setup (install.ps1) now? [Y/n]"
  if ([string]::IsNullOrWhiteSpace($ans) -or $ans -match '^[Yy]') {
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $RootDir "install.ps1")
    Refresh-Path
    $phpCmd = Get-Command php -ErrorAction SilentlyContinue
  }
  if (-not $phpCmd) {
    Write-Error "PHP is required. Run: powershell -ExecutionPolicy Bypass -File install.ps1"
    exit 1
  }
}

Write-Host ""
Write-Host "        ██████  ███████ ██       ██████   ██████ " -ForegroundColor Cyan
Write-Host "       ██       ██      ██      ██    ██ ██      " -ForegroundColor Cyan
Write-Host "       ██   ███ █████   ██      ██    ██ ██      " -ForegroundColor Cyan
Write-Host "       ██    ██ ██      ██      ██    ██ ██      " -ForegroundColor Cyan
Write-Host "        ██████  ███████ ███████  ██████   ██████ " -ForegroundColor Cyan
Write-Host ""
Write-Host "       Geloc Ver 0.2 (Windows) - by senpai80085" -ForegroundColor Yellow
Write-Host ""

New-Item -ItemType Directory -Path "logs", "public", "custom_pages" -Force | Out-Null

# Generate per-session webhook token and initial public/index.html
$tokenBytes = New-Object byte[] 16
[System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($tokenBytes)
$webhookToken = ($tokenBytes | ForEach-Object { $_.ToString("x2") }) -join ""
Set-Content -Path "logs\.webhook_token" -Value $webhookToken -NoNewline

$indexTemplate = Get-Content "index_chat.html" -Raw
$indexRendered = $indexTemplate.Replace("__GELOC_TOKEN__", $webhookToken)
Set-Content -Path "public\index.html" -Value $indexRendered -NoNewline
Copy-Item "template.php" "public\index.php" -Force

if (Test-Path "logs\data.txt") {
  Get-Content "logs\data.txt" -Raw -ErrorAction SilentlyContinue | Add-Content "logs\targetreport.txt"
}
"" | Set-Content "logs\data.txt" -NoNewline
Remove-Item "logs\ip.txt" -Force -ErrorAction SilentlyContinue

$uiProc = $null
$svcProc = $null
$cfProc = $null

function Stop-GelocProcesses {
  foreach ($pidFile in @("logs\.service.pid", "logs\.tunnel.pid")) {
    if (Test-Path $pidFile) {
      $p = (Get-Content $pidFile -Raw -ErrorAction SilentlyContinue).Trim()
      if ($p -match '^\d+$') {
        Stop-Process -Id ([int]$p) -Force -ErrorAction SilentlyContinue
      }
      Remove-Item $pidFile -Force -ErrorAction SilentlyContinue
    }
  }
  foreach ($proc in @($cfProc, $svcProc, $uiProc)) {
    if ($proc -and -not $proc.HasExited) {
      Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
    }
  }
}

try {
  if (-not $NoUi -and (Test-Path "dashboard")) {
    Write-Host "[+] Starting Web UI dashboard on http://127.0.0.1:$UiPort ..." -ForegroundColor Green
    $uiProc = Start-Process -FilePath $phpCmd.Source -ArgumentList @("-S", "127.0.0.1:$UiPort", "-t", "dashboard") -WorkingDirectory $RootDir -WindowStyle Hidden -PassThru
    Start-Sleep -Milliseconds 400
    if ($uiProc.HasExited) {
      Write-Host "[!] Warning: Dashboard failed to bind 127.0.0.1:$UiPort" -ForegroundColor Yellow
    } else {
      Write-Host "[*] Dashboard URL: http://127.0.0.1:$UiPort" -ForegroundColor Cyan
    }
  }

  if ($Local) {
    $targetPort = if ($Port -gt 0) { $Port } else { 8080 }
    "1" | Set-Content "logs\.tracking_enabled" -NoNewline
    "" | Set-Content "logs\.forwarding_link" -NoNewline
    Write-Host "[+] Starting target PHP server on http://127.0.0.1:$targetPort ..." -ForegroundColor Green
    $svcProc = Start-Process -FilePath $phpCmd.Source -ArgumentList @("-S", "127.0.0.1:$targetPort", "-t", "public", "public\router.php") -WorkingDirectory $RootDir -WindowStyle Hidden -PassThru
    Set-Content "logs\.service.pid" -Value $svcProc.Id -NoNewline
    Set-Content "logs\.service_port" -Value $targetPort -NoNewline
  } elseif ($Tunnel) {
    $targetPort = if ($Port -gt 0) { $Port } else { 3333 }
    "1" | Set-Content "logs\.tracking_enabled" -NoNewline
    Write-Host "[+] Starting target PHP server on http://127.0.0.1:$targetPort ..." -ForegroundColor Green
    $svcProc = Start-Process -FilePath $phpCmd.Source -ArgumentList @("-S", "127.0.0.1:$targetPort", "-t", "public", "public\router.php") -WorkingDirectory $RootDir -WindowStyle Hidden -PassThru
    Set-Content "logs\.service.pid" -Value $svcProc.Id -NoNewline
    Set-Content "logs\.service_port" -Value $targetPort -NoNewline
    Write-Host "[*] Open the Dashboard to manage or switch tunnel providers." -ForegroundColor Cyan
  } else {
    "0" | Set-Content "logs\.tracking_enabled" -NoNewline
    Write-Host ""
    Write-Host "[*] Dashboard-first mode active. Open http://127.0.0.1:$UiPort in your browser." -ForegroundColor Green
  }

  Write-Host "    Press Ctrl + C to stop Geloc and exit..." -ForegroundColor Gray
  while ($true) {
    Start-Sleep -Seconds 1
  }
} finally {
  Write-Host "`n[+] Stopping Geloc..." -ForegroundColor Yellow
  Stop-GelocProcesses
}
