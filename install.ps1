param(
  [switch]$SkipTunnel
)

$ErrorActionPreference = "Stop"

Write-Host "[+] Geloc Windows Prerequisite Installer" -ForegroundColor Green

function Refresh-Path {
  $env:Path = [System.Environment]::GetEnvironmentVariable("Path", "Machine") + ";" +
              [System.Environment]::GetEnvironmentVariable("Path", "User")
}

Refresh-Path

$winget = Get-Command winget -ErrorAction SilentlyContinue
if (-not (Get-Command php -ErrorAction SilentlyContinue)) {
  if (-not $winget) {
    Write-Error "[ERROR] winget is not available and PHP is not installed. Install App Installer from Microsoft Store."
    exit 1
  }
  Write-Host "[+] Installing PHP 8.3 via winget..." -ForegroundColor Cyan
  winget install --id PHP.PHP.8.3 --exact --source winget --accept-package-agreements --accept-source-agreements
  if ($LASTEXITCODE -ne 0) {
    Write-Error "[ERROR] winget failed to install PHP.PHP.8.3 (exit code $LASTEXITCODE)."
    exit 1
  }
  Refresh-Path
} else {
  Write-Host "[OK] PHP already installed: $((Get-Command php).Source)" -ForegroundColor Green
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
    Write-Host "[OK] Configured php.ini (openssl, curl, mbstring enabled)" -ForegroundColor Green
  }
}

if (-not $SkipTunnel) {
  $cfLocal = Join-Path (Get-Location) "cloudflared.exe"
  if ((Get-Command cloudflared -ErrorAction SilentlyContinue) -or (Test-Path $cfLocal)) {
    Write-Host "[OK] cloudflared already installed." -ForegroundColor Green
  } else {
    $installedViaWinget = $false
    if ($winget) {
      Write-Host "[+] Installing cloudflared via winget..." -ForegroundColor Cyan
      winget install --id Cloudflare.cloudflared --exact --source winget --accept-package-agreements --accept-source-agreements
      if ($LASTEXITCODE -eq 0) {
        Refresh-Path
        if (Get-Command cloudflared -ErrorAction SilentlyContinue) {
          $installedViaWinget = $true
          Write-Host "[OK] Installed cloudflared via winget." -ForegroundColor Green
        }
      } else {
        Write-Host "[WARN] winget cloudflared install returned exit $LASTEXITCODE; trying verified direct binary fallback..." -ForegroundColor Yellow
      }
    }

    if (-not $installedViaWinget) {
      $cfUrl = "https://github.com/cloudflare/cloudflared/releases/download/2026.12.0/cloudflared-windows-amd64.exe"
      $expectedHash = "d0e5ea55d46d0d28e5b55029f5a960b08751594634eb75e43652aeeb0082bcba"
      $tmpPath = "$cfLocal.tmp"
      Write-Host "[+] Downloading cloudflared 2026.12.0 to $cfLocal..." -ForegroundColor Cyan
      Invoke-WebRequest -Uri $cfUrl -OutFile $tmpPath -UseBasicParsing
      $actualHash = (Get-FileHash -Path $tmpPath -Algorithm SHA256).Hash.ToLowerInvariant()
      if ($actualHash -ne $expectedHash) {
        Remove-Item $tmpPath -Force -ErrorAction SilentlyContinue
        Write-Error "[ERROR] SHA-256 verification failed for cloudflared-windows-amd64.exe (got $actualHash)."
        exit 1
      }
      Move-Item -Path $tmpPath -Destination $cfLocal -Force
      Write-Host "[OK] Verified and installed $cfLocal" -ForegroundColor Green
    }
  }
}

Write-Host "[+] Verifying PHP..." -ForegroundColor Green
php -v
Write-Host "[OK] Setup complete!" -ForegroundColor Green
