# Extras addon, fallbacks and monitoring (2026-12-26)

## Scope

This document describes the free/official sources, provider fallbacks and the
playback monitor added on 2026-12-26. Video is client-side; only HLS provider
playlists/segments pass through the Cloudflare Worker to inject headers.

## Addon map

| Addon ID | URL | Owner |
| --- | --- | --- |
| `com.yammbo.tv` | `/manifest.json` | Laravel |
| `com.yammbo.premium` | `/yp/{token}/manifest.json` | Laravel (Premium only) |
| `com.yammbo.iptv` | `/iptv/manifest.json` | Worker |
| `com.yammbo.extras` | `/extras/manifest.json` | Worker |

The front installs catalog, IPTV and extras automatically; Premium is added or
removed by subscription state. All are `managed` IDs.

## Extras endpoints

- `manifest.json`
- `catalog/(movie|series)/<id>[/<extra>].json`
  - `extra-yt-movies`, `extra-yt-anime`, `extra-yt-series`, `extra-yt-docs`
  - `extra-archive`, `extra-legal`
- `meta/(movie|series)/<id>.json` for `yt:`, `archive:`, `legal:`
- `stream/(movie|series)/<id>.json` for `yt:`, `archive:`, `legal:`, `comx:`
- `hls?u=&r=&o=` (base64url URL/referer/origin)

`yt:` is an official YouTube video (embed). `archive:` is a public-domain
Internet Archive item. `legal:` is an external official service. `comx:` runs
the provider fallbacks.

## Provider fallbacks

Order: **PelisPlus → LaMovie → Latanime → Cuevana**. All run in parallel with a
22 s deadline. Results are deduplicated and capped at 24. Each stream is
validated with a Range request and a video/HLS content type before returning.

HLS is wrapped in the Worker proxy; YouTube/Archive/legal are not.

## Monitor

`yambo:monitor-playback` (every 5 min, Telegram after 2 failures) checks:

- six DBs readable/non-empty, refresh marker under 48 h, search index ready;
- public manifest/catalog/meta, extras manifest, YouTube and Archive catalogs;
- extras fallback streams for `comx:550`;
- main provider embed and both provider CDNs from the VPS;
- `embed_blocked` telemetry from at least 3 distinct installs in 30 min.

State `storage/app/playback-monitor.json`; re-alert every 6 h; recovery logged.

## Refresh

`yambo:refresh-comx` (daily 04:40) downloads to `.refresh-*`, runs
`PRAGMA integrity_check`, requires non-empty tables, keeps two backups, swaps
atomically, reindexes on change and writes `storage/app/comx-refresh.json`.

## Front behavior

- probes provider/CDNs from the browser; blocked → full notice + retry;
- only `mm:time` starts playback telemetry, `mm:ended` stops it;
- `embed_blocked` telemetry when network fails;
- YouTube host is embedded with `hl=es` + captions and treated as free;
- free hint `behaviorHints.yammboFree` bypasses Premium.

## Test checklist

1. All catalogs return non-empty arrays.
2. `/extras/hls` returns `#EXTM3U` and a variant 200.
3. YouTube stream opens without paywall; captions visible.
4. PelisPlus stream reaches `readyState=4`.
5. Archive direct file reaches `readyState=4`.
6. Monitor exits 0; front gates pass.

## Known gaps

- HLS proxy: no signed URLs, allowlist, segment cache or per-IP limits.
- Cuevana/VOE 403 on some networks.
- YouTube duration unavailable on runners; clips possible.
- Archive mostly SD; legal links open external pages.
- No Jellyfin/Plex connector.
