<div align="center">

<img src=".github/logo.png" alt="Yammbo" width="320">

# Yammbo Tv

Streaming catalog, metadata, player and companion APIs for Yammbo TV.

</div>

---

## Overview

Yammbo TV is served on **yammbo.tv** (`tv.yammbo.com` stays for existing APKs).
The Laravel app unifies:

- a marketing landing, auth flows, account/pricing and Stripe billing,
- a **Stremio-based web player** (fork in `yammbocom/Yammbo-Tv-web`),
- a catalog and metadata addon backed by TMDB + CO-MX SQLite data,
- a **Premium streams addon** (`/yp/{token}`, one revocable token per account),
- an **extras addon** served by Cloudflare Worker (`/extras/*`) with official
  YouTube catalogs, Archive.org classics, legal free-service links and extra
  stream providers,
- live TV from `iptv-org` (`/iptv/*`, Worker) with 1080p/HD catalogs,
- a mobile/TV REST API (`/api/app-tv/*`) and admin panel.

Video always plays in the viewer's browser. The VPS serves JSON, pages and
metadata only; it does not proxy or transcode video. The extras Worker proxies
HLS only to add the `Referer`/`Origin` required by some hosts.

## Features

- **Unified catalog**: TMDB IDs are canonical; CO-MX supplies catalog data and
  the Premium addon; extras add free/official sources and fallbacks.
- **1080p live TV**: quality probed from HLS variants, Full HD/HD catalogs.
- **Playback guard**: the player probes provider hosts before counting a
  session; clear VPN/mobile-data notice + retry when the network blocks them.
- **Real playback telemetry**: only the provider's documented `mm:time` event
  starts a session; `mm:ended` closes playback.
- **Yammbo Library**: user-owned list, per-episode progress, soft delete.
- **Calendar** of upcoming/recent episodes from the library.
- **Premium policy**: catalog, IPTV and extras are managed automatically;
  Premium token addon follows the subscription state.
- **i18n**: EN/ES/PT/FR; locale auto-detected from the injected user.
- **Service-worker invalidation** by build hash.

## Tech stack

| Layer | Choice |
| --- | --- |
| Backend | PHP 8.4, Laravel 12, Wave |
| Admin | Filament 4 |
| Auth | devdojo/auth + JWT for APKs |
| Player | Stremio Web fork (React) |
| Edge | Cloudflare Workers (`yammbo-iptv`, `yammbo-tail`) |
| Data | MariaDB + CO-MX SQLite (read-only catalog) |
| Billing | Stripe checkout + webhook |

## Catalog and playback architecture

```
TMDB ──metadata──┐
CO-MX SQLite ────┼─► catalog/meta addon (/manifest.json, /catalog, /meta)
                 └─► Premium addon (/yp/{token})  ─┐
YouTube/Archive/providers ─► extras Worker (/extras) ─┼─► web player (client side)
iptv-org + Cloudflare ─────► live Worker (/iptv) ─────┘
```

- `/extras/*` and `/iptv/*` are Cloudflare Worker routes, not Laravel.
- `/extras/hls?u=&r=&o=` proxies only HLS playlists/segments and injects the
  required headers. YouTube and Archive play direct from origin.
- Provider fallbacks are validated with a Range/video request before shown.
- No video is downloaded to or relayed through the VPS.

## Route surface

| Path | Serves |
| --- | --- |
| `/`, `/pricing`, `/install` | Marketing, plans, downloads |
| `/app`, `/app/` | Stremio SPA (auth + email verified) |
| `/app/{path}` | redirect to `/app/#/{path}` |
| `/admin` | Filament admin |
| `/auth/*` | Login, register, reset |
| `/api/app-tv/*` | Session, subscription, library, calendar, telemetry, APK auth |
| `/api/app-tv/addon-url` | Tokenized `/yp/{token}/manifest.json` |
| `/yp/{token}/*` | Premium stream addon |
| `/manifest.json`, `/catalog/*`, `/meta/*` | Public catalog/meta addon |
| `/extras/*` | Extras addon (Worker) |
| `/iptv/*` | Live TV addon (Worker) |
| `/webhook/stripe` | Stripe webhook |

## Operations

### CO-MX data refresh

```bash
php artisan yambo:refresh-comx        # daily 04:40
```

Downloads all six DBs to `.refresh-*`, checks SQLite integrity and non-empty
tables, rotates two backups, swaps atomically and reindexes search only when a
file changed. Marker: `storage/app/comx-refresh.json`.

### Playback monitor

```bash
php artisan yambo:monitor-playback            # every 5 min
php artisan yambo:monitor-playback --test-alert
```

Checks DBs, refresh marker, search index, public addon, extras manifests/catalogs,
fallback providers, provider embed, provider CDNs and browser-reported blocks.
State: `storage/app/playback-monitor.json`; Telegram via `YamboAlerts`.

### Schedules

- `yambo:warm-trailers` daily 04:20
- `yambo:refresh-comx` daily 04:40
- `yambo:search-index` daily 05:10
- `yambo:monitor-playback` every 5 minutes
- `yambo:checkout-recovery` every 15 minutes
- subscription/deletion/activity/prune jobs daily/hourly as before

### Required environment

`YAMBO_ALERTS_URL`, `YAMBO_ALERTS_PATH` (secret path), optional
`YAMBO_TV_BASE_URL`, `YAMBO_MONITOR_EMBED`, `COMX_REFRESH_BASE`,
`COMX_DATA_DIR`. See `.env.example`.

## Data model

- `yambo_library` (`user_id`, `meta_id`, `meta_type` unique): snapshot of
  poster/title/genres/rating/runtime, `removed_at`, `watched_at`, progress.
- `yambo_library_episodes`: per-episode air date, watched timestamp, progress.

## Addon policy

| State | Managed |
| --- | --- |
| All users | Catalog (`com.yammbo.tv`), IPTV (`com.yammbo.iptv`), extras (`com.yammbo.extras`) |
| Premium | + Premium streams (`com.yammbo.premium`, tokenized URL) |
| Downgrade | Premium addon removed on next policy pass |

External Cinemeta/WatchHub/YouTube/public-domain addons are removed to avoid
duplicates. `/extras` replaces the YouTube and public-domain addons.

## Project layout

```
app/Console/Commands/             # refresh + monitor + existing jobs
app/Http/Controllers/AppTv/       # catalog, premium addon, TV API
app/Services/                     # TMDB, CO-MX, search index
app/Support/YamboAlerts.php       # Telegram worker client
config/{comx,yammbo}.php          # data/monitor/alert config
routes/{web,console,api}.php      # routes and schedules
public/app/                       # compiled SPA (one folder per build)
```

The front-end source lives in `yammbocom/Yammbo-Tv-web`; production builds from
`/home/tv/stremio-web-src` with `/root/bin/ai-promote bundle stremio`.

## Local development

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan jwt:secret
npm ci && npm run dev
php artisan serve
```

## Production

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan optimize
php artisan storage:link
```

## Known limits / next work

- Provider quality depends on the source; the main provider has no quality
  URL parameter. 1080p requires a source that carries it.
- HLS proxy has no signed URLs, host allowlist or segment cache yet.
- YouTube duration is unavailable from runners; catalogs can include clips.
- Archive items are often SD and some files are OGV/WebM.
- Legal links open the official web; they do not play inside the app.
- No Jellyfin/Plex connector yet.

## Contact

support@yammbo.com

## License

Proprietary. Upstream Wave/Stremio/devdojo/Filament licenses apply to those
parts.
