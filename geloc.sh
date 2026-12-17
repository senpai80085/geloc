#!/bin/bash
# Geloc v 0.2
# By senpai80085

PHP_PID=""
CF_PID=""
TAIL_PID=""
UI_PID=""
CLOUDFLARED_VERSION="2026.12.0"
SERVER_MODE=""
CUSTOM_PORT=""
UI_PORT=9090
ENABLE_UI=true
NON_INTERACTIVE=false

trap 'printf "\n";stop' 2

usage() {
cat <<'EOF'
Usage: bash geloc.sh [OPTIONS]

Options:
  --local              Run local PHP server without Cloudflare tunnel (default port: 8080)
  --tunnel             Run PHP server behind Cloudflare Quick Tunnel (default port: 3333)
  --port <N>           Override local PHP server port (1-65535)
  --ui-port <N>        Override operator Web UI dashboard port (default: 9090)
  --no-ui              Disable the operator Web UI dashboard server
  --setup              Install missing OS prerequisites (via install.sh) and exit
  --non-interactive    Skip interactive prompts (defaults to dashboard-first mode)
  -h, --help           Show this help message and exit
EOF
}

parse_args() {
while (( $# > 0 )); do
  case "$1" in
    --local)
      SERVER_MODE="local"
      NON_INTERACTIVE=true
      shift
      ;;
    --tunnel)
      SERVER_MODE="tunnel"
      NON_INTERACTIVE=true
      shift
      ;;
    --port)
      if [[ -z "${2:-}" ]] || ! [[ "$2" =~ ^[0-9]+$ ]] || (( "$2" < 1 || "$2" > 65535 )); then
        printf "\e[1;31m[!] Invalid port: %s\e[0m\n" "${2:-}" >&2
        exit 2
      fi
      CUSTOM_PORT="$2"
      shift 2
      ;;
    --port=*)
      local p="${1#*=}"
      if ! [[ "$p" =~ ^[0-9]+$ ]] || (( p < 1 || p > 65535 )); then
        printf "\e[1;31m[!] Invalid port: %s\e[0m\n" "$p" >&2
        exit 2
      fi
      CUSTOM_PORT="$p"
      shift
      ;;
    --ui-port)
      if [[ -z "${2:-}" ]] || ! [[ "$2" =~ ^[0-9]+$ ]] || (( "$2" < 1 || "$2" > 65535 )); then
        printf "\e[1;31m[!] Invalid UI port: %s\e[0m\n" "${2:-}" >&2
        exit 2
      fi
      UI_PORT="$2"
      shift 2
      ;;
    --ui-port=*)
      local up="${1#*=}"
      if ! [[ "$up" =~ ^[0-9]+$ ]] || (( up < 1 || up > 65535 )); then
        printf "\e[1;31m[!] Invalid UI port: %s\e[0m\n" "$up" >&2
        exit 2
      fi
      UI_PORT="$up"
      shift
      ;;
    --no-ui)
      ENABLE_UI=false
      shift
      ;;
    --setup)
      if [[ -f "install.sh" ]]; then
        exec bash install.sh --yes
      else
        printf "\e[1;31m[!] install.sh not found.\e[0m\n" >&2
        exit 1
      fi
      ;;
    --non-interactive)
      NON_INTERACTIVE=true
      shift
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      printf "\e[1;31m[!] Unknown option: %s\e[0m\n" "$1" >&2
      usage >&2
      exit 2
      ;;
  esac
done
}

banner() {
if [[ "$NON_INTERACTIVE" != true ]] && [[ -t 1 ]]; then
  clear
fi
printf '\n        ██████  ███████ ██       ██████   ██████ \n'
printf '       ██       ██      ██      ██    ██ ██      \n'
printf '       ██   ███ █████   ██      ██    ██ ██      \n'
printf '       ██    ██ ██      ██      ██    ██ ██      \n'
printf '        ██████  ███████ ███████  ██████   ██████ \n\n'
printf '\e[1;31m       ▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀\n'
printf " \e[1;93m      Geloc Ver 0.2 - by senpai80085\e[0m \n"
printf "\e[1;90m Geloc is a simple and light tool for information gathering and capture GPS coordinates.\e[0m \n"
printf "\n"
}

dependencies() {
local missing=()
for bin in php grep cut tr tail wc mv rm; do
  if ! command -v "$bin" > /dev/null 2>&1; then
    missing+=("$bin")
  fi
done
if (( ${#missing[@]} > 0 )); then
  printf "\e[1;31m[!] Missing required binaries: %s\e[0m\n" "${missing[*]}" >&2
  if [[ "$NON_INTERACTIVE" != true ]] && [[ -f "install.sh" ]]; then
    read -p $'\e[1;93mRun automatic prerequisite setup (install.sh) now? [Y/n]: \e[0m' run_setup
    run_setup="${run_setup:-Y}"
    if [[ "$run_setup" == "Y" || "$run_setup" == "y" ]]; then
      bash install.sh --yes
      return 0
    fi
  fi
  exit 1
fi
for required_file in template.php index_chat.html; do
  if [[ ! -f "$required_file" ]]; then
    printf "\e[1;31m[!] Missing required file: %s\e[0m\n" "$required_file" >&2
    exit 1
  fi
done
}

stop() {
for pidfile in logs/.service.pid logs/.tunnel.pid; do
  if [[ -f "$pidfile" ]]; then
    local fpid
    fpid=$(tr -d ' \r\n' < "$pidfile")
    if [[ -n "$fpid" ]] && kill -0 "$fpid" > /dev/null 2>&1; then
      kill -2 "$fpid" > /dev/null 2>&1 || kill "$fpid" > /dev/null 2>&1
    fi
    rm -f "$pidfile"
  fi
done
for pid in "$TAIL_PID" "$UI_PID" "$CF_PID" "$PHP_PID"; do
  if [[ -n "$pid" ]] && kill -0 "$pid" > /dev/null 2>&1; then
    kill -2 "$pid" > /dev/null 2>&1 || kill "$pid" > /dev/null 2>&1
    sleep 0.2
    if kill -0 "$pid" > /dev/null 2>&1; then
      kill -9 "$pid" > /dev/null 2>&1
    fi
  fi
done
exit 0
}

catch_ip() {

ip=$(grep -a 'IP:' logs/ip.txt | cut -d " " -f2 | tr -d '\000-\037\177')
IFS=$'\n'
printf "\e[1;93m[\e[0m\e[1;77m+\e[0m\e[1;93m] IP:\e[0m\e[1;77m %s\e[0m\n" "$ip"
cat logs/ip.txt >> logs/saved.ip.txt

}

checkfound() {

printf "\n"
printf "\e[1;92m[\e[0m\e[1;77m*\e[0m\e[1;92m] Waiting targets,\e[0m\e[1;77m Press Ctrl + C to exit...\e[0m\n"
tail -f -n 110 logs/data.txt &
TAIL_PID=$!
while true; do
if [[ -e "logs/ip.txt" ]]; then
printf "\n\e[1;92m[\e[0m+\e[1;92m] Target opened the link!\n"
catch_ip
rm -f logs/ip.txt
fi
sleep 0.5
done
}


verify_sha256() {
local file="$1"
local expected="$2"
local actual=""
if command -v sha256sum > /dev/null 2>&1; then
  actual=$(sha256sum "$file" | cut -d ' ' -f1)
elif command -v shasum > /dev/null 2>&1; then
  actual=$(shasum -a 256 "$file" | cut -d ' ' -f1)
else
  printf "\e[1;31m[!] Missing sha256sum/shasum to verify download integrity.\e[0m\n" >&2
  return 1
fi
[[ "$actual" == "$expected" ]]
}

start_php_server() {
local port="$1"
printf "\e[1;92m[\e[0m+\e[1;92m] Starting php server on 127.0.0.1:%s...\n" "$port"
php -S "127.0.0.1:${port}" -t public public/router.php > /dev/null 2>&1 &
PHP_PID=$!
sleep 0.5
if ! kill -0 "$PHP_PID" > /dev/null 2>&1; then
  printf "\e[1;31m[!] Failed to start PHP server on 127.0.0.1:%s (port already in use?)\e[0m\n" "$port" >&2
  exit 1
fi
}

start_ui_server() {
if [[ "$ENABLE_UI" != true ]] || [[ ! -d "dashboard" ]]; then
  return 0
fi
printf "\e[1;92m[\e[0m+\e[1;92m] Starting Web UI dashboard on 127.0.0.1:%s...\n" "$UI_PORT"
php -S "127.0.0.1:${UI_PORT}" -t dashboard > /dev/null 2>&1 &
UI_PID=$!
sleep 0.4
if ! kill -0 "$UI_PID" > /dev/null 2>&1; then
  printf "\e[1;33m[!] Warning: Web UI dashboard failed to bind 127.0.0.1:%s\e[0m\n" "$UI_PORT" >&2
  UI_PID=""
else
  printf "\e[1;92m[\e[0m*\e[1;92m] Dashboard URL:\e[0m\e[1;77m http://127.0.0.1:%s\e[0m\n" "$UI_PORT"
fi
}

cf_server() {

CLOUDFLARED_BIN=""
if command -v cloudflared > /dev/null 2>&1; then
  CLOUDFLARED_BIN="$(command -v cloudflared)"
  echo "Using system cloudflared: $CLOUDFLARED_BIN"
elif [[ -x ./cloudflared ]]; then
  CLOUDFLARED_BIN="./cloudflared"
  echo "Cloudflared already installed."
else
  command -v wget > /dev/null 2>&1 || { echo >&2 "I require wget but it's not installed. Install it. Aborting."; exit 1; }
  printf "\e[1;92m[\e[0m+\e[1;92m] Downloading Cloudflared (%s)...\n" "$CLOUDFLARED_VERSION"
  os_name=$(uname -s)
  arch=$(uname -m)
  arch2=$(uname -a | grep -o 'Android' | head -n1 || true)
  cf_is_tgz=false
  if [[ "$os_name" == "Darwin" ]]; then
    if [[ "$arch" == "arm64" ]] || [[ "$arch" == "aarch64" ]]; then
      cf_asset="cloudflared-darwin-arm64.tgz"
      cf_sha256="898c3fbb9660b56c1badc03e9cb978e9c503c206dc9ce611126da681de726d60"
    else
      cf_asset="cloudflared-darwin-amd64.tgz"
      cf_sha256="09d1bf18ac1659e14d008e4111be2e312b0227173ace39f96219c8e1fa3bf5a7"
    fi
    cf_is_tgz=true
  elif [[ $arch == *'arm'* ]] || [[ $arch2 == *'Android'* ]] ; then
    cf_asset="cloudflared-linux-arm"
    cf_sha256="df03c66aee487f6b4e51329ae170eb1179ccfd967bf0bca9e992966bc36a04a0"
  elif [[ "$arch" == *'aarch64'* ]]; then
    cf_asset="cloudflared-linux-arm64"
    cf_sha256="113022beb797eb4bb1fa4a32f451aac7ea013dbfad1a55ee22b59c424bf2d373"
  elif [[ "$arch" == *'x86_64'* ]]; then
    cf_asset="cloudflared-linux-amd64"
    cf_sha256="55a73f40dfac9bee4a3bde83d8e8ff9364ba35816c4921adca949dc4fb9ba3ef"
  else
    cf_asset="cloudflared-linux-386"
    cf_sha256="91f85383f7e22e59c0dd0ff6cbb5063bb4784c34cb9905c4aa5b76cd82205a7c"
  fi
  cf_url="https://github.com/cloudflare/cloudflared/releases/download/${CLOUDFLARED_VERSION}/${cf_asset}"
  if ! wget -q "$cf_url" -O cloudflared.tmp; then
    rm -f cloudflared.tmp
    printf "\e[1;31m[!] Failed to download cloudflared from %s\e[0m\n" "$cf_url" >&2
    exit 1
  fi
  if ! verify_sha256 cloudflared.tmp "$cf_sha256"; then
    rm -f cloudflared.tmp
    printf "\e[1;31m[!] SHA-256 verification failed for %s\e[0m\n" "$cf_asset" >&2
    exit 1
  fi
  if [[ "$cf_is_tgz" == true ]]; then
    tar -xzf cloudflared.tmp -C .
    rm -f cloudflared.tmp
  else
    mv cloudflared.tmp cloudflared
  fi
  chmod +x cloudflared
  CLOUDFLARED_BIN="./cloudflared"
fi
local port="${CUSTOM_PORT:-3333}"
start_php_server "$port"
printf "\e[1;92m[\e[0m+\e[1;92m] Starting cloudflared tunnel...\n"
rm -f logs/cf.log
"$CLOUDFLARED_BIN" tunnel --protocol http2 --edge-ip-version 4 --url "127.0.0.1:${port}" --logfile logs/cf.log > /dev/null 2>&1 &
CF_PID=$!

link=""
attempts=0
max_attempts=60
while (( attempts < max_attempts )); do
  if ! kill -0 "$CF_PID" > /dev/null 2>&1; then
    break
  fi
  if [[ -f "logs/cf.log" ]]; then
    link=$(grep -o 'https://[-0-9a-z]*\.trycloudflare\.com' "logs/cf.log" 2>/dev/null | head -n1 || true)
    if [[ -n "$link" ]]; then
      break
    fi
  fi
  sleep 0.5
  attempts=$((attempts + 1))
done

if [[ -z "$link" ]]; then
  printf "\e[1;31m[!] Direct link failed to generate within 30s\e[0m\n" >&2
  stop
else
  # Wait briefly for DNS propagation so the URL resolves immediately on open
  cf_host="${link#https://}"
  for _ in $(seq 1 20); do
    if php -r 'exit(gethostbyname($argv[1]) !== $argv[1] ? 0 : 1);' -- "$cf_host" 2>/dev/null; then
      break
    fi
    sleep 0.5
  done
  printf "\e[1;92m[\e[0m*\e[1;92m] Direct link:\e[0m\e[1;77m %s\e[0m\n" "$link"
fi
printf '%s' "$link" > logs/.forwarding_link
cp template.php public/index.php
start_ui_server
checkfound
}

local_server() {
local port="${CUSTOM_PORT:-8080}"
printf '%s' "" > logs/.forwarding_link
cp template.php public/index.php
start_php_server "$port"
start_ui_server
checkfound
}
dashboard_only() {
printf '%s' "0" > logs/.tracking_enabled
start_ui_server
printf "\n\e[1;92m[\e[0m*\e[1;92m] Dashboard-first mode active.\e[0m Open the Dashboard above to start Service, Tunnel, Link & Tracking.\n"
printf "\e[1;77m    Press Ctrl + C to exit...\e[0m\n"
while true; do
  sleep 1
done
}

geloc() {
mkdir -p logs public custom_pages
for archive in logs/targetreport.txt logs/saved.ip.txt; do
  if [[ -f "$archive" ]] && [[ $(wc -c < "$archive") -ge 5242880 ]]; then
    mv "$archive" "${archive}.1"
  fi
done
if [[ -e logs/data.txt ]]; then
cat logs/data.txt >> logs/targetreport.txt
rm -rf logs/data.txt
fi
touch logs/data.txt
if [[ -e logs/ip.txt ]]; then
rm -rf logs/ip.txt
fi
if command -v openssl > /dev/null 2>&1; then
  webhook_token=$(openssl rand -hex 16)
else
  webhook_token=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
fi
printf '%s' "$webhook_token" > logs/.webhook_token
chmod 600 logs/.webhook_token
php -r 'echo str_replace("__GELOC_TOKEN__", $argv[1], (string) file_get_contents("index_chat.html"));' -- "$webhook_token" > public/index.html
if [[ "$SERVER_MODE" == "local" ]]; then
  printf '%s' "1" > logs/.tracking_enabled
  local_server
elif [[ "$SERVER_MODE" == "tunnel" ]]; then
  printf '%s' "1" > logs/.tracking_enabled
  cf_server
elif [[ "$NON_INTERACTIVE" == true ]]; then
  dashboard_only
else
  dashboard_only
fi
}

parse_args "$@"
banner
dependencies
geloc
