# geloc

Geloc is a lightweight PHP, Bash, and browser telemetry tool for authorized testing and diagnostics.

Author: **senpai80085**

## Features

- Capture browser/device metadata, GeoIP details, and HTML5 Geolocation
- Isolated `public/` webroot with token-authenticated webhook and rotating JSONL logs
- Local PHP server (`--local`) or Cloudflare Quick Tunnel (`--tunnel`) with custom `--port` support

## Tested On

- Kali Linux
- Windows (WSL)
- Termux
- macOS
- Ubuntu
- Parrot Sec OS

## Requirements

- `php`
- `git`
- `wget` (if auto-downloading `cloudflared`)

```bash
apt-get -y install php git wget
```

## Usage

```bash
git clone https://github.com/senpai80085/geloc
cd geloc
bash geloc.sh
```

Non-interactive flags:

```bash
bash geloc.sh --local --port 8080
bash geloc.sh --tunnel --non-interactive
```

---

Created and maintained by **senpai80085**.
