# Viewer

The viewer ("Scanner Quartett") is a PHP website that displays the aggregated results of the analyser. Each scanner group appears as a card with its key figures, similar to a Top Trumps card (*Quartett* in German). The viewer needs no database; it reads the results directly from the S3 bucket via the AWS SDK for PHP (PHP ≥ 8.2, `ext-json`).

## Structure

```text
viewer/
├── public/
│   ├── index.php          ← the only page: read parameters, load data, render template
│   ├── css/               ← design of the docs, light and dark mode:
│   │                         tokens (colours), base, site (header, footer),
│   │                         timeline, cards, dialogs; loaded in this order
│   └── assets/            ← logos, copied from ../assets by `make assets` (not in git)
├── src/                   ← namespace Viewer\ (PSR-4)
│   ├── Config.php         ← bucket, profile, region, cache (VIEWER_S3_*, VIEWER_CACHE_DIR), project links
│   ├── Source/            ← S3Source, FileCache
│   ├── Model/             ← WindowResult, Metadata, Window, WindowActor, Traffic, …
│   └── View/              ← ActorCard, Radar (SVG), Timeline, TimelineChart (SVG), Levels, Html, Icon
├── templates/
│   ├── page.php           ← full page
│   ├── site_header.php    ← header with logo, links and colour scheme toggle
│   ├── site_footer.php    ← footer, same content as in the docs
│   └── actor_detail.php   ← detail view of a group
├── router.php             ← router for `php -S`: files from public/, everything else to index.php
└── .cache/                ← cache of the files from the bucket (not in git)
```

```mermaid
flowchart LR
    Q["GET /2026-11-30/last_31d?sort=…&type=…"] --> I[index.php]
    I --> C["Config::source()"]
    C --> S["S3Source + FileCache<br/>…/aggregated/*.json"]
    S --> M["Model: WindowResult, Metadata"]
    M --> V["View: ActorCard, Radar, Timeline"]
    V --> T["templates/page.php"]
```

## Data source

The viewer reads the files of the aggregate workflow directly from the bucket, one folder per reference date (`as_of`):

```text
<prefix>/year=YYYY/month=MM/day=DD/aggregated/
├── last_7d.json, last_31d.json, last_365d.json, all.json   ← one window each (WindowResult)
└── metadata.json                                           ← key figures per day of the last 365 days
```

On every request it needs `metadata.json` and `all.json` of the latest reference date. The latest date is the most recent day (today or earlier, at most one year back) that has a `metadata.json`. Other dates and windows are loaded only when they are selected.

All files are kept in a file cache for **1 day**, the latest reference date for **1 hour**. After a new analyser run, `make clear-cache` shows the new files immediately.

| Variable | Default | Meaning |
|---|---|---|
| `VIEWER_S3_BUCKET` | `thorny-data` | bucket of the analyser |
| `VIEWER_S3_PREFIX` | `results` | folder of the results in the bucket |
| `VIEWER_S3_PROFILE` | – | AWS profile from `~/.aws`; empty = `AWS_PROFILE` or `default` |
| `VIEWER_S3_ENDPOINT` | `endpoint_url` of the profile | S3 endpoint, e.g. an S3-compatible store such as Ceph RadosGW (path-style); without it AWS |
| `VIEWER_S3_REGION` | `region` of the profile, else `us-east-1` | signing region |
| `VIEWER_CACHE_DIR` | `<tmp>/cthorny-viewer` | cache directory; `make run` uses `viewer/.cache` |

Like the aws CLI, the viewer takes `endpoint_url` and `region` from the profile in `~/.aws/config` (or `AWS_CONFIG_FILE`); the credentials come from the profile via the SDK. The credentials need `s3:GetObject` on the prefix and `s3:ListBucket` on the bucket. Without `ListBucket`, S3 answers missing files with 403 instead of 404, and the viewer reports an error instead of a missing day.

## Addresses

The day and the window are part of the path, filter and sorting are query parameters:

| Address | Result |
|---|---|
| `/2026-11-30/last_31d?sort=connections&type=Academic` | day 2026-11-30, 31-day window, filtered and sorted |
| `/` | redirect to the latest day: `/<latest>/all` (or the window from `?window=`) |
| `/2026-11-30` | redirect to `/2026-11-30/all` |
| `/?date=2026-11-30&window=last_7d` | redirect to `/2026-11-30/last_7d` (used by the date field) |
| wrong format, e.g. `/2026-13-01/all` or `/2026-11-30/week` | 404 page with graphic |

Valid addresses without results show the "no data" graphic (HTTP 200) below the timeline. Internal errors show the error graphic with an error ID (HTTP 500); the message itself only goes to the server log. The graphics are in `assets/` in the repository root (light and dark variant each) and are copied to `public/assets/` by `make assets`.

Outside the built-in PHP server (`router.php`), the web server must route every path that is not a file in `public/` to `index.php`.

## User interface

| Element | Function |
|---|---|
| **Timeline** | the last 365 days up to today, independent of the selected date. Above the days, a chart shows the connections per day (stacked: half-open and full) and the number of scanner groups as a line with its own scale; the line follows the type filter. Days without data interrupt the chart. Without a selection, the page always shows the latest state, and the URL then contains no date. The selected window is highlighted as a band. Older dates can be chosen in the date field. |
| **Window** | 7 days, 31 days, 365 days or all time (`last_7d`, `last_31d`, `last_365d`, `all`). If there is no file for the day and window, the page keeps the timeline and shows a "no data" graphic instead of the cards. |
| **Filter** | by actor type (`type`), e.g. Academic, ISC or Unknown, with the count per type |
| **Sorting** | interaction (sum of the protocol scores), connections, IPs, days observed, name (`sort`) |
| **Card** | name, type (coloured), radar of the four protocol scores and five key figures |
| **Details** | modal per card: interaction depth per protocol, traffic, connection peaks, identity (ID, type, PTR suffix, ISC lists, first and last day, results of the PTR and FCrDNS lookups), contacted sensors and a filterable table of all IPs of the group |
| **Sensors** | modal with all sensors (one per IP) of the window, sorted by connections: status (running or ended), start of the latest lifecycle, lifecycles ended in the window and how many groups contacted each sensor |

Key figures on each card:

| Key figure | Meaning |
|---|---|
| IPs observed | number of IPs of the group in the window. "Unknown" shows `–`, because the daily files do not store IPs for this group. |
| FCrDNS valid | share of IPs whose PTR hostname resolves back to the IP |
| Connections | all connection attempts of the group |
| Peak / sensor · 1 h | highest number of connections of the group to one sensor within one hour |
| Days seen | days with observations / days with data in the window |

The type of a card is the actor type from the curated scanner list. Groups that were only identified via the ISC list have the type "ISC"; unmatched sources have the type "Unknown".

The display names of the levels in `View/Levels.php` must match `analyser/src/models/levels.py`. If a level changes there, the viewer must be changed as well.

## Running locally {#running-locally}

```bash
cd viewer
make run                       # http://localhost:8000, data from the bucket
make run S3_PROFILE=uni        # different AWS profile (also S3_BUCKET, S3_PREFIX, S3_ENDPOINT, S3_REGION)
make clear-cache               # delete cached files, e.g. after a new analyser run
make lint                      # PHP syntax check
```

If PHP or Composer is not installed, the Makefile automatically uses the Docker images `php:8.4-cli` and `composer:2`; `~/.aws` is then mounted read-only into the container.
