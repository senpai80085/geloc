#!/bin/bash
# Geloc Prerequisite Installer (Linux / macOS / Termux / WSL)
# By senpai80085

set -euo pipefail

AUTO_YES=false
SKIP_TUNNEL=false

while (( $# > 0 )); do
  case "$1" in
    -y|--yes|--non-interactive)
      AUTO_YES=true
      shift
      ;;
    --skip-tunnel)
      SKIP_TUNNEL=true
      shift
      ;;
    -h|--help)
      cat <<'EOF'
Usage: bash install.sh [OPTIONS]

Options:
  -y, --yes, --non-interactive   Install prerequisites without prompts
  --skip-tunnel                  Skip installing cloudflared
  -h, --help                     Show this help message
EOF
      exit 0
      ;;
    *)
      printf '[!] Unknown option: %s\n' "$1" >&2
      exit 2
      ;;
  esac
done

log() { printf '[+] %s\n' "$1"; }
warn() { printf '[!] %s\n' "$1" >&2; }

OS_NAME="$(uname -s)"
ARCH_NAME="$(uname -m)"
IS_TERMUX=false
if [[ -n "${PREFIX:-}" ]] && [[ "$PREFIX" == *"com.termux"* ]]; then
  IS_TERMUX=true
fi

SUDO=""
if [[ "${EUID:-$(id -u)}" -ne 0 ]] && [[ "$IS_TERMUX" != true ]] && [[ "$OS_NAME" != "Darwin" ]]; then
  if command -v sudo > /dev/null 2>&1; then
    SUDO="sudo"
  else
    warn "Root or sudo is required to install system packages."
    exit 1
  fi
fi

install_packages() {
  if [[ "$IS_TERMUX" == true ]]; then
    log "Detected Termux — updating pkg..."
    pkg update -y
    pkg install -y php git wget openssl-tool tar
  elif [[ "$OS_NAME" == "Darwin" ]]; then
    if ! command -v brew > /dev/null 2>&1; then
      warn "Homebrew is required on macOS. Install from https://brew.sh and re-run."
      exit 1
    fi
    log "Detected macOS — installing prerequisites via Homebrew..."
    brew install php git wget openssl@3
  elif command -v apt-get > /dev/null 2>&1; then
    log "Detected Debian/Ubuntu/Kali — installing prerequisites via apt-get..."
    $SUDO apt-get update -y
    $SUDO apt-get install -y php-cli php-curl php-mbstring git wget openssl tar ca-certificates
  elif command -v dnf > /dev/null 2>&1; then
    log "Detected Fedora/RHEL — installing prerequisites via dnf..."
    $SUDO dnf install -y php-cli php-json php-mbstring git wget openssl tar ca-certificates
  elif command -v pacman > /dev/null 2>&1; then
    log "Detected Arch Linux — installing prerequisites via pacman..."
    $SUDO pacman -Sy --noconfirm php git wget openssl tar
  else
    warn "Unsupported package manager. Please install php, git, wget, openssl, and tar manually."
    exit 1
  fi
}

install_cloudflared() {
  if command -v cloudflared > /dev/null 2>&1 || [[ -x ./cloudflared ]]; then
    log "cloudflared is already available."
    return 0
  fi

  if [[ "$OS_NAME" == "Darwin" ]]; then
    log "Installing cloudflared via Homebrew..."
    brew install cloudflared
    return 0
  fi

  if [[ "$IS_TERMUX" == true ]]; then
    if pkg install -y cloudflared > /dev/null 2>&1; then
      log "Installed cloudflared via Termux pkg."
      return 0
    fi
  fi

  local version="2026.12.0"
  local asset=""
  local expected=""
  if [[ "$ARCH_NAME" == *"aarch64"* ]] || [[ "$ARCH_NAME" == *"arm64"* ]]; then
    asset="cloudflared-linux-arm64"
    expected="113022beb797eb4bb1fa4a32f451aac7ea013dbfad1a55ee22b59c424bf2d373"
  elif [[ "$ARCH_NAME" == *"arm"* ]]; then
    asset="cloudflared-linux-arm"
    expected="df03c66aee487f6b4e51329ae170eb1179ccfd967bf0bca9e992966bc36a04a0"
  elif [[ "$ARCH_NAME" == *"x86_64"* ]]; then
    asset="cloudflared-linux-amd64"
    expected="55a73f40dfac9bee4a3bde83d8e8ff9364ba35816c4921adca949dc4fb9ba3ef"
  else
    asset="cloudflared-linux-386"
    expected="91f85383f7e22e59c0dd0ff6cbb5063bb4784c34cb9905c4aa5b76cd82205a7c"
  fi

  local url="https://github.com/cloudflare/cloudflared/releases/download/${version}/${asset}"
  log "Downloading cloudflared (${version})..."
  wget -q "$url" -O cloudflared.tmp

  local actual=""
  if command -v sha256sum > /dev/null 2>&1; then
    actual="$(sha256sum cloudflared.tmp | cut -d ' ' -f1)"
  elif command -v shasum > /dev/null 2>&1; then
    actual="$(shasum -a 256 cloudflared.tmp | cut -d ' ' -f1)"
  else
    rm -f cloudflared.tmp
    warn "Missing sha256sum/shasum to verify cloudflared."
    exit 1
  fi

  if [[ "$actual" != "$expected" ]]; then
    rm -f cloudflared.tmp
    warn "SHA-256 verification failed for ${asset}."
    exit 1
  fi

  mv cloudflared.tmp cloudflared
  chmod +x cloudflared
  log "Installed ./cloudflared (${version})."
}

if [[ "$AUTO_YES" != true ]]; then
  printf 'Geloc Prerequisite Installer (%s / %s)\n' "$OS_NAME" "$ARCH_NAME"
fi

missing=false
for cmd in php git wget openssl tar; do
  if ! command -v "$cmd" > /dev/null 2>&1; then
    missing=true
  fi
done

if [[ "$missing" == true ]]; then
  install_packages
else
  log "Core CLI packages (php, git, wget, openssl, tar) already installed."
fi

if [[ "$SKIP_TUNNEL" != true ]]; then
  install_cloudflared
fi

log "Verifying PHP..."
php -v | head -n1
log "Setup complete! Run: bash geloc.sh"
