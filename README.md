# geloc

Geloc is a lightweight PHP, Bash, and browser telemetry tool with an operator Web UI dashboard, custom webpage upload, real-time analytics, and high-accuracy geolocation support.

Author: **senpai80085**

## Features

- **Dashboard-First Control Plane** (`http://127.0.0.1:9090`): Start/stop target service, start/stop Cloudflare tunnel, shorten & copy links, and start/pause tracking
- **Real-Time Analytics**: Visitor sessions, GeoIP/ISP breakdowns, device/browser details, GPS coordinates with accuracy & map links, JSON/CSV export
- **Custom Webpage Upload**: Upload any `.html` landing page — Geloc automatically injects telemetry and high-accuracy location UX
- **Cross-Platform Auto-Installer**: Automatic OS-aware prerequisite setup (`install.sh` / `install.ps1` / `bash geloc.sh --setup`)

## Quick Install & Run

### Linux / macOS / Termux / WSL

```bash
git clone https://github.com/senpai80085/geloc
cd geloc
bash install.sh
bash geloc.sh
```

Or auto-setup directly via:

```bash
bash geloc.sh --setup
```

### Windows (PowerShell / CMD)

```powershell
git clone https://github.com/senpai80085/geloc
cd geloc
powershell -ExecutionPolicy Bypass -File install.ps1
.\geloc.bat
```

Or run directly with PowerShell:

```powershell
powershell -ExecutionPolicy Bypass -File geloc.ps1
powershell -ExecutionPolicy Bypass -File geloc.ps1 -Local -Port 8080
```

## CLI Options

```bash
bash geloc.sh                      # Dashboard-first mode (opens http://127.0.0.1:9090)
bash geloc.sh --local --port 8080  # Headless local server + dashboard
bash geloc.sh --tunnel             # Headless Cloudflare tunnel + dashboard
bash geloc.sh --ui-port 9090       # Override dashboard port
bash geloc.sh --setup              # Auto-install OS prerequisites
```

---

Created and maintained by **senpai80085**.
