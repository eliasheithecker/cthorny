# Viewer

The viewer ("Scanner Quartett") is a PHP website that displays the aggregated results of the analyser. Each scanner group appears as a card with its key figures, similar to a Top Trumps card (*Quartett* in German). The viewer needs no database; it reads the results directly from the S3 bucket via the AWS SDK for PHP (PHP ≥ 8.2, `ext-json`).

## Structure

```text
viewer/
├── public/
│   ├── index.php          ← the only page: read parameters, load data, render template
│   ├── js/viewer.js       ← colour scheme toggle, timeline tooltip, IP filter (loaded with defer)
│   ├── css/               ← design of the docs, light and dark mode:
│   │                         tokens (colours), base, site (header, footer),
│   │                         timeline, cards, dialogs; loaded in this order
│   └── assets/            ← logos, copied from ../assets by `make assets` (not in git)
├── src/                   ← namespace Viewer\ (PSR-4)
│   ├── Config.php         ← reads config.yaml (endpoint, bucket, credentials, cache), project links
│   ├── Http/Route.php     ← parses /<day>/<window> (redirects, 404)
│   ├── Source/            ← S3Source, FileCache
│   ├── Model/             ← WindowResult, Metadata, Window, WindowActor, Traffic, …
│   └── View/              ← ActorCard, Radar (SVG), Timeline, TimelineChart (SVG), Levels, Html, Icon
├── templates/
│   ├── page.php           ← full page
│   ├── site_header.php    ← header with logo, links and colour scheme toggle
│   ├── site_footer.php    ← footer, same content as in the docs
│   ├── actor_detail.php   ← detail view of a group
│   └── state.php          ← graphic for no data, 404 and error
├── router.php             ← router for `php -S`: files from public/, everything else to index.php
└── .cache/                ← cache of the files from the bucket (not in git)
```

```mermaid
flowchart LR
    Q["GET /2026-11-30/last_31d?sort=…&type=…"] --> I[index.php]
    I --> C["Config::source()"]
    C --> S["S3Source + FileCache<br/>…/year=…/month=…/day=…/*.json"]
    S --> M["Model: WindowResult, Metadata"]
    M --> V["View: ActorCard, Radar, Timeline"]
    V --> T["templates/page.php"]
```

## Data source

The viewer reads the files of the aggregate workflow directly from the analyser's aggregated bucket (`s3.aggregated` in `analyser/config.yaml`), one folder per reference date (`as_of`):

```text
<prefix>/year=YYYY/month=MM/day=DD/
├── last_7d.json, last_31d.json, last_365d.json, all.json   ← one window each (WindowResult)
└── metadata.json                                           ← key figures per day of the last 365 days
```

On every request it needs `metadata.json` and `all.json` of the latest reference date. The latest date is the most recent day (today or earlier, at most one year back) that has a `metadata.json`. Other dates and windows are loaded only when they are selected.

All files are kept in a file cache for **1 day**, the latest reference date for **1 hour**. After a new analyser run, `make clear-cache` shows the new files immediately.

The viewer is configured with `viewer/config.yaml` (template: `config.example.yaml`, path changeable via `VIEWER_CONFIG`). Endpoint, region, bucket and credentials are set only there; no AWS profile is read. The file contains credentials and is not in git.

```yaml
s3:
  endpoint: https://radosgw.public.os.wwu.de   # empty = AWS
  region: us-east-1                             # signing region
  path_style: true                              # bucket in the path (Ceph/MinIO); false for AWS
  bucket: thorny-aggregated                     # aggregated bucket of the analyser
  prefix: ""                                    # same as s3.aggregated.prefix; empty = bucket root
  access_key_id: "…"
  secret_access_key: "…"
cache:
  dir: .cache          # relative to viewer/ or absolute
  ttl: 86400           # files from the bucket, seconds
  latest_ttl: 3600     # latest reference date, seconds
```

The credentials need `s3:GetObject` on the prefix and `s3:ListBucket` on the bucket. Without `ListBucket`, S3 answers missing files with 403 instead of 404, and the viewer reports an error instead of a missing day. A missing or incomplete `config.yaml` also shows the error page; the reason is in the server log.

## Running locally {#running-locally}

```bash
cd viewer
cp config.example.yaml config.yaml   # once, then enter the credentials
make run                       # http://localhost:8000, data from the bucket
make clear-cache               # delete cached files, e.g. after a new analyser run
make lint                      # PHP syntax check
```

If PHP or Composer is not installed, the Makefile automatically uses the Docker images `php:8.4-cli` and `composer:2`.

On a server, the viewer is installed from a release with `install-viewer.sh`, see [Install → Viewer](../../administration/viewer.md).
