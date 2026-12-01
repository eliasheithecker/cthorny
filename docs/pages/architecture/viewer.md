# Viewer

The viewer ("Scanner Quartett") is a PHP website that displays the aggregated results of the analyser. Each scanner group appears as a card with its key figures, similar to a Top Trumps card (*Quartett* in German). The viewer needs no database and no libraries other than PHP itself (≥ 8.2, `ext-json`).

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
│   ├── Config.php         ← where the data comes from (VIEWER_RESULTS_DIR), project links
│   ├── Source/            ← AggregatedSource, LocalDirectorySource
│   ├── Model/             ← AggregatedResult, Window, WindowActor, Traffic, …
│   └── View/              ← ActorCard, Radar (SVG), Timeline, Levels, Html, Icon
├── templates/
│   ├── page.php           ← full page
│   ├── site_header.php    ← header with logo, links and colour scheme toggle
│   ├── site_footer.php    ← footer, same content as in the docs
│   └── actor_detail.php   ← detail view of a group
├── router.php             ← router for `php -S`: redirects unknown paths to /
├── scripts/sample_data.py ← generates sample data
└── data/results/          ← default data directory
```

```mermaid
flowchart LR
    Q["GET /?window=…&sort=…&type=…&date=…"] --> I[index.php]
    I --> C["Config::source()"]
    C --> L["LocalDirectorySource<br/>aggregated/YYYY-MM-DD.json"]
    L --> M["Model: AggregatedResult"]
    M --> V["View: ActorCard, Radar, Timeline"]
    V --> T["templates/page.php"]
```

## Data source

The viewer reads `AggregatedResult` files from `<VIEWER_RESULTS_DIR>/aggregated/YYYY-MM-DD.json`. Each file is a reference date (`as_of`) with the windows `last_7d`, `last_31d`, `last_365d` and `all`. `VIEWER_RESULTS_DIR` defaults to `data/results`, either relative to `viewer/` or as an absolute path.

Access goes through the interface `AggregatedSource` with `dates()`, `load($date)` and `describe()`. Currently there is only `LocalDirectorySource`. Direct access to the S3 bucket is planned as a TODO in `Config.php`.

## User interface

| Element | Function |
|---|---|
| **Timeline** | one entry per reference date. Without a selection, the page always shows the latest state, and the URL then contains no date. The selected window is highlighted as a band. |
| **Window** | 7 days, 31 days, 365 days or all time (`window`). If a window is missing from the file, the viewer shows `all` and a notice. |
| **Filter** | by actor type (`type`), e.g. Academic, ISC or Unknown, with the count per type |
| **Sorting** | interaction (sum of the protocol scores), connections, IPs, days observed, name (`sort`) |
| **Card** | name, type (coloured), radar of the four protocol scores and five key figures |
| **Details** | modal per card: interaction depth per protocol, traffic, connection peaks, identity (ID, type, PTR suffix, ISC lists, first and last day, results of the PTR and FCrDNS lookups), contacted sensors and a filterable table of all IPs of the group |
| **Sensors** | modal with all sensors of the window, sorted by connections, and how many groups contacted each sensor |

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
make run                       # http://localhost:8000, data from data/results
make run RESULTS_DIR=/path     # different data directory
make sample-data               # generate sample aggregates from a daily file
make lint                      # PHP syntax check
```

If PHP or Composer is not installed, the Makefile automatically uses the Docker images `php:8.4-cli` and `composer:2`.

!!! info "Sample data"
    `make sample-data` builds artificial aggregates for `SAMPLE_DAYS` reference dates (default 60) from **one** real daily file (`DAILY_FILE`), so that the timeline and windows can be tested. The values are not real: groups and IPs count as observed on randomly but reproducibly chosen days, and individual days are deliberately missing.
