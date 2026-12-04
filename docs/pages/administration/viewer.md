# Viewer

The viewer ("Scanner Quartett") runs on an Ubuntu server without Docker. An install script from the release sets up nginx, PHP-FPM with a dedicated pool and system user, and the viewer itself. The viewer reads the results of the analyser live from the `aggregated` S3 store and caches them on disk; it needs no database and no cron job.

The script serves the viewer over **plain HTTP**. For HTTPS, put a reverse proxy (or a load balancer) in front of it, or extend the nginx site yourself.

You provide only the **config** and the **install location**; port and host name are optional.

## Requirements {#requirements}

| What | Value | Why |
|---|---|---|
| Operating system | **Ubuntu 24.04** | the script installs nginx and PHP 8.3 from apt |
| Access | root (sudo) | apt, system user, nginx and PHP-FPM config |
| RAM, disk | small: a few hundred MiB; the cache holds the window files of the visited days | PHP-FPM starts workers on demand |
| S3 | read-only keys for the `aggregated` store of the analyser | `s3:GetObject` on the prefix, `s3:ListBucket` on the bucket |
| Port | free HTTP port (default 80) | nginx listens on it |

The viewer can run on the same server as the [analyser](analyser.md). Both are independent of each other.

**Outbound network:**

| Destination | Used for |
|---|---|
| Ubuntu package mirrors | apt (installation only) |
| `github.com`, `objects.githubusercontent.com` | release download (installation only) |
| S3 endpoint of the `aggregated` store | results |

## Installation {#install}

**1. Choose a release** and download the config template of exactly this release.

```bash
V=v0.2.0
BASE=https://github.com/eliasheithecker/cthorny/releases/download/$V
curl -fLO $BASE/viewer-config.example.yaml
cp viewer-config.example.yaml config.yaml
```

**2. Fill in the config:** the `s3` section with the values of `s3.aggregated` from the analyser config (bucket, prefix, endpoint), ideally with separate read-only keys. Leave `cache.dir` at `.cache`; the script links it to `<dir>/cache`.

**3. Run the install script:**

```bash
curl -fLO $BASE/install-viewer.sh
sudo bash install-viewer.sh --config ./config.yaml --dir /opt/cthorny-viewer
```

| Option | Meaning |
|---|---|
| `--dir <path>` | install location (required) |
| `--config <file>` | config to install (required on the first installation) |
| `--port <port>` | HTTP port of nginx, default `80` |
| `--server-name <names>` | host name(s), e.g. `quartett.example.org`. Without it, the viewer is the default server on the port and the nginx welcome page is disabled. |
| `--user <name>` | system user of the PHP-FPM pool, default `cthorny-viewer` |
| `--version <tag>` | release to install, default: the release the script comes from |
| `--uninstall`, `--purge`, `--yes` | see [Uninstalling](#uninstall) |

The script:

1. checks for Ubuntu 24.04,
2. installs `nginx`, `php8.3-fpm` and the PHP extensions the AWS SDK needs (`curl`, `xml`, `mbstring`),
3. creates the system user (no login shell),
4. downloads `viewer.tar.gz` (including `vendor/` and the logos) and verifies it against `SHA256SUMS`,
5. installs the config (readable only by the user), rejects leftover template placeholders and **validates it with the code of this release**,
6. writes a PHP-FPM pool (`/etc/php/8.3/fpm/pool.d/cthorny-viewer.conf`) running as the user, and an nginx site (`/etc/nginx/sites-available/cthorny-viewer`),
7. checks the nginx config, restarts PHP-FPM and reloads nginx,
8. requests a CSS file and `/` and reports whether the viewer can reach the bucket.

The script can be run again at any time; it only changes what is needed.

### Directory layout {#layout}

```text
/opt/cthorny-viewer/
├── config.yaml              config (mode 600, owner cthorny-viewer)
├── install.env              installed version, user, port, server name
├── current -> releases/v0.2.0
├── releases/
│   └── v0.2.0/              viewer with vendor/ (the last 3 are kept); public/ is the nginx root
│       └── .cache -> /opt/cthorny-viewer/cache
└── cache/                   files from the bucket (cache.dir)
```

## Operation {#operation}

| Task | Command |
|---|---|
| status | `systemctl status nginx php8.3-fpm` |
| errors of the viewer | `sudo tail -f /var/log/nginx/error.log` (PHP messages such as `[viewer] error <id>: …`) |
| PHP-FPM log | `sudo tail -f /var/log/php8.3-fpm.log` |
| access log | `sudo tail -f /var/log/nginx/access.log` |
| clear the cache | `sudo find /opt/cthorny-viewer/cache -mindepth 1 -delete` |

**Error page with an ID:** the viewer shows only an error ID publicly. The full message (bucket, AWS error, request ID) is in `/var/log/nginx/error.log` under `[viewer] error <id>`.

**New results:** the viewer looks for a newer reference date in the bucket at most every `cache.latest_ttl` seconds (default 1 hour). Cached window files are valid for `cache.ttl` (default 1 day). After a manual re-run of the analyser for an old day, clear the cache.

**Changing the config:** edit `/opt/cthorny-viewer/config.yaml` directly; it is read on every request. Alternatively: `sudo bash install-viewer.sh --dir /opt/cthorny-viewer --config new.yaml` validates before replacing.

**Changing port or host name:** `sudo bash install-viewer.sh --dir /opt/cthorny-viewer --port 8080 --server-name quartett.example.org`.

## Upgrading {#upgrade}

Use the install script **of the new release**, without `--config`. Config, user, port and host name are kept.

```bash
V=v0.3.0
curl -fLO https://github.com/eliasheithecker/cthorny/releases/download/$V/install-viewer.sh
sudo bash install-viewer.sh --dir /opt/cthorny-viewer
```

- The new release is downloaded next to the old one, and the existing config is validated **with the new code** before anything is switched.
- **If the config does not fit the new release**, the script aborts and the old version keeps running. It prints a command that shows the differences to the new template:

    ```bash
    diff <(curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/v0.3.0/viewer-config.example.yaml) \
         /opt/cthorny-viewer/config.yaml
    ```

- Otherwise `current` is switched to the new release and PHP-FPM is restarted. Requests running at that moment are cut off; the viewer is unavailable for about a second.

## Rolling back {#rollback}

```bash
sudo bash install-viewer.sh --dir /opt/cthorny-viewer --version v0.2.0
```

If the version is still under `releases/` (the last 3 are kept), nothing is downloaded.

## Uninstalling {#uninstall}

```bash
sudo bash install-viewer.sh --dir /opt/cthorny-viewer --uninstall          # nginx site and PHP-FPM pool
sudo bash install-viewer.sh --dir /opt/cthorny-viewer --uninstall --purge  # plus directory and user
```

| Option | Removes | Keeps |
|---|---|---|
| `--uninstall` | nginx site and PHP-FPM pool | `/opt/cthorny-viewer` (config, cache), the user |
| `--uninstall --purge` | additionally the install directory and the user, after a confirmation (`--yes` skips it) | – |

`--purge` only deletes a directory that contains `install.env`, i.e. one created by the install script. nginx and PHP stay installed. If the script disabled the nginx welcome page, enable it again with `sudo ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/ && sudo systemctl reload nginx`. To remove the packages as well:

```bash
sudo apt-get remove nginx php8.3-fpm php8.3-cli php8.3-curl php8.3-xml php8.3-mbstring && sudo apt-get autoremove
```
