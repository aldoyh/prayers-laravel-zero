# Prayers CLI

**Prayers CLI** is a modern, fast, and flexible command-line tool to fetch and display daily Islamic prayer times, calendars, and related information for any city and country, powered by the [Aladhan API](https://aladhan.com/prayer-times-api).

It is the data engine behind the **Loving Father Memorial** — a family memorial built on SvelteKit. The prayer timings it produces are served in real time to the site's **Sacred Hours** widget, which displays the next prayer and a live countdown to the visitor's screen.

![Banner Image](prayers-cli-banner.png)

---

## 🕌 Daily Prayer Timings

Automatically updated every day after midnight, and served to the memorial's live prayer widget.

<!-- PRAYER-TIMINGS-START -->
```text
Fajr      : 04:15 (Next)
Sunrise   : 05:35
Dhuhr     : 11:45
Asr       : 15:10
Maghrib   : 18:20
Isha      : 19:40
Time remaining: 1 hour and 25 minutes

Next prayer: Fajr in 1 hour and 25 minutes
```
<!-- PRAYER-TIMINGS-END -->

---

## How the Prayer Times Flow to the Memorial

```
Prayers CLI (prayers-0)
        │
        │ 1.  fetches prayer timings from Aladhan API
        ▼
   prayers:sync  →  stores latest timings as JSON file (24h cache)
        │
        ▼
   Prayers JSON Server (bin/prayers-json-server.php)
        │ 2.  serves HTTP on port 8080, cached ~60 seconds
        ▼
   loving_father (SvelteKit + Vercel Edge)
        │ 3.  public route /api/prayers/times
        ▼
   SacredHours.svelte  ← polls every 30 seconds
        │
        ▼
   ┌───────────────────┐
   │   Next prayer:    │
   │   Maghrib         │
   │   17:07           │
   │   in 40 mins      │
   └───────────────────┘
```

The widget is set to `Asia/Bahrain`, matching the CLI default. You can override the timezone and location by setting the `PRAYERS_JSON_TIMEZONE`, `PRAYERS_JSON_CITY`, and `PRAYERS_JSON_COUNTRY` environment variables.

---

## Features

- 🌍 **Fetches accurate prayer times** for any city and country via the Aladhan API.
- 📅 **Daily timings, monthly calendars, and Hijri calendars** — all from one CLI.
- 🕰️ **Current date, time, and timestamp** in any timezone.
- 🧮 **Lists available calculation methods** (Shafiʻi, Hanbali, Maliki, Hanafi, and more).
- 🔊 **Plays the Adhan** for all five prayers with multiple variants (Mishary, Makkah, Madinah, generic) and audio players (afplay, ffplay, auto).
- ⚡ **Zero-dependency real-time JSON feed** — the CLI exposes the latest timings over HTTP so a frontend can display them in real time.
- 📝 **File-based cache** (JSON) that the public API reads and writes. No database required.
- 🗓️ **Cron-friendly daemon** that plays Adhan at the correct prayer times on macOS.

---

## Installation

```sh
cd prayers-0
composer install
```

> **Requirements:** PHP 8.5+, Composer, and (for the JSON server) `node` is **not** required — the server is a zero-dependency PHP built-in-server script.

### Building the PHAR (optional)

```sh
composer install --no-dev
box compile
```

---

## Usage

Run the CLI with various options:

```sh
php prayers-cli prayers:times [--city=CityName] [--country=CountryName] [--date=DD-MM-YYYY] [--action=timings|calendar|hijricalendar|currentdate|currenttime|currenttimestamp|methods|playadhan] [--method=ID] [--timezone=Zone] [--next] [--prayer=PrayerName] [--variant=variant] [--player=player]
```

### Examples

```sh
# Show today's prayer times for Manama, Bahrain
php prayers-cli prayers:times

# Show prayer times for a specific date and city
php prayers-cli prayers:times --city=Cairo --country=Egypt --date=05-10-2025

# Show the full monthly calendar
php prayers-cli prayers:times --action=calendar --month=10 --year=2025

# List available calculation methods
php prayers-cli prayers:times --action=methods

# Play Adhan (interactive menu)
php prayers-cli prayers:times --action=playadhan

# Play Fajr Adhan directly
php prayers-cli prayers:times --action=playadhan --prayer=Fajr

# Play Dhuhr Adhan with Makkah variant using afplay
php prayers-cli prayers:times --action=playadhan --prayer=Dhuhr --variant=makkah --player=afplay

# Play all 5 prayers with Mishary variant using ffplay
php prayers-cli prayers:times --action=playadhan --variant=mshary --player=ffplay
```

### Adhan Playback Options

| Option      | Values                                      |
|-------------|---------------------------------------------|
| **Prayers** | `Fajr`, `Dhuhr`, `Asr`, `Maghrib`, `Isha` |
| **Variants**| `mshary` (default), `mshary-short` (first Takbir only), `makkah`, `madinah`, `generic` |
| **Players** | `auto` (default), `afplay` (macOS), `ffplay` (requires ffmpeg) |

---

## ⏰ Automatic Adhan Scheduler

Prayers CLI includes a cron-friendly daemon that automatically plays Adhan at the correct prayer times.

### Quick Start (macOS LaunchAgent)

```sh
php prayers-cli prayers:daemon start
```

This installs a LaunchAgent that runs every 60 seconds and plays Adhan at prayer times.

### Daemon Management

```sh
# Start the daemon
php prayers-cli prayers:daemon start [--variant=mshary] [--city=Manama] [--country=Bahrain]

# Check daemon status + next prayer time
php prayers-cli prayers:daemon status

# View recent daemon logs
php prayers-cli prayers:daemon logs [--lines=50]

# Stop and remove the daemon
php prayers-cli prayers:daemon stop

# Restart with new settings
php prayers-cli prayers:daemon restart --variant=makkah
```

### Manual Check (cron / scripting)

```sh
php prayers-cli prayers:check [--city=Manama] [--country=Bahrain] [--variant=mshary] [--player=auto] [--grace=2]
```

Options:

- `--grace=2` — Window in minutes around the exact prayer time (default: 2)
- `--log` — Enable logging output (silent by default)
- `--once` — Only check the next upcoming prayer
- `--foreground` — Run continuously (for testing)

---

## 🔌 Real-Time JSON Feed (for the Memorial Widget)

The CLI exposes the latest prayer timings as a zero-dependency HTTP API.

### Start the JSON server

```sh
php bin/prayers-json-server.php --port=8080
```

The server runs on PHP's built-in web server (zero Composer dependencies). It reads the file-based cache and serves the payload on `/api/times`. Set `PRAYERS_JSON_TIMEZONE`, `PRAYERS_JSON_CITY`, and `PRAYERS_JSON_COUNTRY` to override the defaults.

### Endpoints

| Endpoint      | Description                                        |
|---------------|----------------------------------------------------|
| `GET /`       | Server index page with endpoint links              |
| `GET /api/times` | Latest prayer timings (JSON) — the public feed  |
| `GET /api/health`| Health check (JSON)                            |

### Payload

```json
{
  "success": true,
  "timestamp": "2026-10-18T13:26:21+00:00",
  "timezone": "Asia/Bahrain",
  "city": "Manama",
  "country": "Bahrain",
  "method": "4",
  "timings": {
    "Fajr": "04:21",
    "Sunrise": "05:38",
    "Dhuhr": "11:23",
    "Asr": "14:41",
    "Sunset": "17:07",
    "Maghrib": "17:07",
    "Isha": "18:37",
    "Imsak": "04:11",
    "Midnight": "23:23",
    "Firstthird": "21:18",
    "Lastthird": "01:28"
  },
  "next_prayer": "Maghrib",
  "next_prayer_at": "17:07",
  "countdown": "40 mins 38 secs",
  "refreshed_at": "2026-10-18T13:26:21+00:00",
  "from_cache": false,
  "cache_ttl_seconds": 86400
}
```

### Cache

- The server uses a **file-based cache** (`storage/cache/latest.json`) with a TTL you can configure via `--ttl=60`.
- The `prayers:sync` command writes the same payload to the cache. The JSON server then serves the cached file, keeping the frontend instant and reducing load on the Aladhan API.

---

## Public API Command (`prayers:api`)

A dedicated command returns the latest prayer timings as JSON, the same payload the JSON server serves.

```sh
php prayers-cli prayers:api --city=Manama --country=Bahrain --method=4 --timezone=Asia/Bahrain
```

The command accepts:

- `--city` — City name (default: Manama)
- `--country` — Country name or ISO code (default: Bahrain)
- `--method` — Calculation method ID (default: 10)
- `--timezone` — Timezone (default: Asia/Bahrain)
- `--refresh` — Bypass the local cache and fetch fresh data from Aladhan

---

## Sync Command (`prayers:sync`)

Fetches the latest prayer timings from Aladhan and caches them as JSON for the public API.

```sh
php prayers-cli prayers:sync --city=Manama --country=Bahrain --method=4 --timezone=Asia/Bahrain
```

Options:

- `--city` — City name (default: Manama)
- `--country` — Country name or ISO code (default: Bahrain)
- `--method` — Calculation method ID (default: 10)
- `--timezone` — Timezone (default: Asia/Bahrain)
- `--force` — Bypass the local cache and fetch fresh from Aladhan

---

## 🔄 Automatic Daily Update (GitHub Actions)

`prayers-0` updates its own README.md with the latest daily timings automatically.

```yaml
# .github/workflows/update-readme-timings.yml
name: Update README with Latest Timings

on:
  schedule:
    - cron: '5 0 * * *' # Every day at 00:05 UTC
  workflow_dispatch:

jobs:
  update-readme:
    runs-on: ubuntu-latest
    steps:
      - name: Checkout repository
        uses: actions/checkout@v4
        with:
          persist-credentials: false

      - name: Set up PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'

      - name: Install Composer dependencies
        run: composer install --no-interaction --prefer-dist --optimize-autoloader

      - name: Fetch latest timings
        run: php prayers-cli prayers:times > timings.txt

      - name: Update README.md with timings
        run: |
          awk '/<!-- PRAYER-TIMINGS-START -->/,/<!-- PRAYER-TIMINGS-END -->/ { next } { print }' README.md > README.tmp
          echo '<!-- PRAYER-TIMINGS-START -->' >> README.tmp
          echo '\n```' >> README.tmp
          cat timings.txt >> README.tmp
          echo '```\n' >> README.tmp
          echo '<!-- PRAYER-TIMINGS-END -->' >> README.tmp
          mv README.tmp README.md
```

---

## Daemon Lifecycle

The Adhan daemon runs as a macOS LaunchAgent. It is discontinued for Linux/macOS environments that do not support user-level LaunchAgents.

---

## Architecture

| Layer                      | What it does                                                       |
|----------------------------|--------------------------------------------------------------------|
| `app/Commands/`            | All CLI commands: `prayers:times`, `prayers:api`, `prayers:sync`, `prayers:daemon`, `prayers:check`, `prayers:playadhan` |
| `app/Services/PrayerTimes.php` | Model object: stores timings, computes next prayer, countdown, and grace-window checks |
| `app/Services/PrayerTimesService.php` | Fetches from Aladhan API with 24-hour Laravel cache, and a `--force` bypass |
| `app/Services/AdhanService.php` | Adhan file resolution and playback orchestration                   |
| `app/Services/AudioPlayerService.php` | Platform audio player detection (`afplay`, `ffplay`, auto)         |
| `bin/prayers-json-server.php` | Zero-dependency PHP HTTP server that serves the latest timings JSON via `/api/times` |

**Data flow:**

1. `prayers:sync` → fetch from Aladhan → write `storage/cache/latest.json`
2. `bin/prayers-json-server.php` → serve `storage/cache/latest.json` over HTTP at `/api/times` with a short TTL
3. `loving_father` (SvelteKit + Vercel Edge) → `GET /api/prayers/times` every 30 seconds → render via `SacredHours.svelte`

---

## Development Commands

```sh
# Run any command
php prayers-cli prayers:times
php prayers-cli prayers:api --city=Manama --country=Bahrain

# Run the real-time JSON server
php bin/prayers-json-server.php --port=8080

# Sync the latest timings to the cache
php prayers-cli prayers:sync --city=Manama --country=Bahrain

# Test
./vendor/bin/pest

# Format
./vendor/bin/pint
```

---

## Environment Variables

| Variable          | Purpose                                              | Default        |
|-------------------|------------------------------------------------------|----------------|
| `PRAYERS_JSON_CITY`      | City for the JSON feed                            | `Manama`       |
| `PRAYERS_JSON_COUNTRY`   | Country for the JSON feed                         | `Bahrain`      |
| `PRAYERS_JSON_METHOD`    | Calculation method ID                             | `10`           |
| `PRAYERS_JSON_TIMEZONE`  | Timezone for next-prayer computation              | `Asia/Bahrain` |
| `PRAYERS_JSON_TTL`       | Cache TTL in seconds for the JSON server          | `86400`        |
| `PRAYERS_CACHE_DIR`      | Directory for the file-based cache                | `storage/cache` |

---

## CREATED BY

- [HASAN ALDOY](https://aldoy.net)

---

## License

MIT. See [LICENSE](LICENSE).

---

## 🕊️ Loving Father Memorial

| Directory   | What it does                                                       |
|-------------|--------------------------------------------------------------------|
| `src/routes/sacred-hours/+page.svelte` | The dedicated Sacred Hours page — a full-screen prayer widget |
| `src/routes/+page.svelte` | Homepage with the widget embedded in the hero section         |
| `src/lib/SacredHours.svelte` | Reusable prayer widget: fetches from `/api/prayers/times`, shows next prayer, time, live countdown |
| `src/routes/api/prayers/times/+server.ts` | Public SvelteKit endpoint that proxies the JSON feed with caching |
| `src/routes/api/prayers/times/+server.ts` | Public SvelteKit endpoint that proxies the JSON feed with caching |

The widget is set to **Manama, Bahrain** and **Asia/Bahrain** by default. To use a different location, set the `PRAYERS_JSON_CITY`, `PRAYERS_JSON_COUNTRY`, and `PRAYERS_JSON_TIMEZONE` environment variables — the widget updates in real time.

---

==✨==  <small>DESIGNED & DEVELOPED WITH LOVE ❤️ IN BAHRAIN 🇧🇭 BY HASAN ALDOY @aldoyh — <a href="https://doy.tech">doy.tech</a></small> ==✨==
