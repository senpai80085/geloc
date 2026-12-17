param(
  [switch]$SkipTunnel
)

$ErrorActionPreference = "Stop"

Write-Host "[+] Geloc Windows Prerequisite Installer" -ForegroundColor Green

$winget = Get-Command winget -ErrorAction SilentlyContinue
if (-not $winget) {
  Write-Error "winget is required on Windows. Install App Installer from Microsoft Store and re-run."
  exit 1
}

function Refresh-Path {
  $env:Path = [System.Environment]::GetEnvironmentVariable("Path", "Machine") + ";" +
              [System.Environment]::GetEnvironmentVariable("Path", "User")
}

Refresh-Path

if (-not (Get-Command php -ErrorAction SilentlyContinue)) {
  Write-Host "[+] Installing PHP 8.3 via winget..." -ForegroundColor Cyan
  winget install --id PHP.PHP.8.3 --exact --source winget --accept-package-agreements --accept-source-agreements
  Refresh-Path
} else {
  Write-Host "[+] PHP already installed: $((Get-Command php).Source)" -ForegroundColor Green
}

$phpCmd = Get-Command php -ErrorAction SilentlyContinue
if ($phpCmd) {
  $phpDir = Split-Path -Parent $phpCmd.Source
  $iniProd = Join-Path $phpDir "php.ini-production"
  $iniFile = Join-Path $phpDir "php.ini"
  if ((Test-Path $iniProd) -and -not (Test-Path $iniFile)) {
    Copy-Item $iniProd $iniFile
  }
  if (Test-Path $iniFile) {
    $ini = Get-Content $iniFile -Raw
    $ini = $ini -replace ';extension_dir = "ext"', 'extension_dir = "ext"'
    $ini = $ini -replace ';extension=openssl', 'extension=openssl'
    $ini = $ini -replace ';extension=curl', 'extension=curl'
    $ini = $ini -replace ';extension=mbstring', 'extension=mbstring'
    Set-Content -Path $iniFile -Value $ini -NoNewline
    Write-Host "[+] Configured php.ini (openssl, curl, mbstring enabled)" -ForegroundColor Green
  }
}

if (-not $SkipTunnel) {
  if (-not (Get-Command cloudflared -ErrorAction SilentlyContinue)) {
    Write-Host "[+] Installing cloudflared via winget..." -ForegroundColor Cyan
    winget install --id Cloudflare.cloudflared --exact --source winget --accept-package-agreements --accept-source-agreements
    Refresh-Path
  } else {
    Write-Host "[+] cloudflared already installed." -ForegroundColor Green
  }
}

Write-Host "[+] Verifying PHP..." -ForegroundColor Green
php -v
Write-Host "[+] Setup complete! Open a new terminal and run: bash geloc.sh" -ForegroundColor Green
