# Viewer

The viewer ("Scanner Quartett") runs on a Linux server with nginx and PHP-FPM, without Docker. The install script of a release only downloads the viewer into `<dir>/app` and registers it as an nginx site; PHP runs in the PHP-FPM of the system. The viewer reads the results of the analyser live from the `aggregated` S3 store and caches them on disk; it needs no database and no cron job.

Everything else is up to you: the [software](#software) and the [config](#install). The site serves **plain HTTP**. For HTTPS, put a reverse proxy (or a load balancer) in front of it, or extend the nginx site yourself.

## Requirements {#requirements}

| What | Value | Why |
|---|---|---|
| Operating system | Linux with systemd; target system **Debian 13** | the commands below are for Debian 13 |
| Access | root (sudo) | nginx config |
| RAM, disk | small: a few hundred MiB; the cache holds the window files of the visited days | – |
| S3 | read-only keys for the `aggregated` store of the analyser | `s3:GetObject` on the prefix, `s3:ListBucket` on the bucket |
| Port | free HTTP port (default 80) | nginx listens on it |

The viewer can run on the same server as the [analyser](analyser.md). Both are independent of each other.

### Software {#software}

| Program | Version | Used for | Installation |
|---|---|---|---|
| nginx | – | web server | [nginx](https://nginx.org/en/linux_packages.html) |
| PHP-FPM with the extensions `curl`, `xml`, `mbstring` | ≥ 8.2, Debian 13: 8.4 (the script uses its socket, e.g. `/run/php/php8.4-fpm.sock`) | the viewer, the AWS SDK | [PHP-FPM](https://www.php.net/manual/en/install.fpm.php) |
| `curl`, `tar` | – | the install script | preinstalled on most systems |

On Debian 13 (`php-fpm` etc. install the PHP version of the distribution, 8.4):

```bash
sudo apt-get install -y nginx php-fpm php-curl php-xml php-mbstring curl
```

**Outbound network:** `github.com` and `objects.githubusercontent.com` (installation only), the S3 endpoint of the `aggregated` store.

## Installation {#install}

**1. Run the install script** of the release you want to install:

```bash
V=v0.2.0
BASE=https://github.com/eliasheithecker/cthorny/releases/download/$V
curl -fLO $BASE/install-viewer.sh
sudo bash install-viewer.sh --dir /opt/cthorny-viewer
```

| Option | Meaning |
|---|---|
| `--dir <path>` | install location (required) |
| `--version <tag>` | release to install, default: the release the script comes from |
| `--port <port>` | HTTP port of nginx, default `80` |

The script:

1. downloads `viewer.tar.gz` (including `vendor/` and the logos) and extracts it to `<dir>/app` (replacing an older version),
2. finds the socket of the installed PHP-FPM (`/run/php/php*-fpm.sock`) and creates the cache directory `<dir>/app/.cache` for `www-data`,
3. writes the nginx site `/etc/nginx/sites-available/cthorny-viewer` as the default server on the port, enables it and disables the nginx welcome page,
4. checks the nginx config and reloads nginx.

**2. Put the config in place.** Use the template of the same release and fill in the `s3` section with the values of `s3.aggregated` from the analyser config (bucket, prefix, endpoint), ideally with separate read-only keys. Leave `cache.dir` at `.cache`.

```bash
curl -fLO $BASE/viewer-config.example.yaml
sudo install -m 640 -o root -g www-data viewer-config.example.yaml /opt/cthorny-viewer/config.yaml
sudoedit /opt/cthorny-viewer/config.yaml
```

The config is read on every request; there is nothing to restart. Open `http://<server>/` to check: an error page with an ID means the config or the bucket is not right, see [Operation](#operation).

### Directory layout {#layout}

```text
/opt/cthorny-viewer/
├── config.yaml              config (yours; readable by www-data)
└── app/                     viewer of the installed release, with vendor/; public/ is the nginx root
    └── .cache/              files from the bucket (cache.dir), emptied by every upgrade
```

## Operation {#operation}

| Task | Command |
|---|---|
| status | `systemctl status nginx php8.4-fpm` |
| errors of the viewer | `sudo tail -f /var/log/nginx/error.log` (PHP messages such as `[viewer] error <id>: …`) |
| access log | `sudo tail -f /var/log/nginx/access.log` |
| clear the cache | `sudo find /opt/cthorny-viewer/app/.cache -mindepth 1 -delete` |

**Error page with an ID:** the viewer shows only an error ID publicly. The full message (bucket, AWS error, request ID) is in `/var/log/nginx/error.log` under `[viewer] error <id>`.

**New results:** the viewer looks for a newer reference date in the bucket at most every `cache.latest_ttl` seconds (default 1 hour). Cached window files are valid for `cache.ttl` (default 1 day). After a manual re-run of the analyser for an old day, clear the cache.

**Changing the port:** run the install script again with the installed version and the new `--port`.

## Upgrading {#upgrade}

Run the install script **of the new release**:

```bash
V=v0.3.0
curl -fLO https://github.com/eliasheithecker/cthorny/releases/download/$V/install-viewer.sh
sudo bash install-viewer.sh --dir /opt/cthorny-viewer
```

A new release may change the config. Compare yours with the new template and adapt it:

```bash
diff <(curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/$V/viewer-config.example.yaml) \
     /opt/cthorny-viewer/config.yaml
```

## Rolling back {#rollback}

The same with the old version:

```bash
sudo bash install-viewer.sh --dir /opt/cthorny-viewer --version v0.2.0
```

## Stopping {#stop}

Take the viewer offline (installation and config stay):

```bash
sudo rm /etc/nginx/sites-enabled/cthorny-viewer && sudo systemctl reload nginx
```

Bring it back with `sudo ln -s /etc/nginx/sites-available/cthorny-viewer /etc/nginx/sites-enabled/ && sudo systemctl reload nginx`. nginx and PHP-FPM keep running for other sites; stop them as well with `sudo systemctl disable --now nginx php8.4-fpm` if nothing else uses them.

## Uninstalling {#uninstall}

```bash
sudo rm /etc/nginx/sites-enabled/cthorny-viewer /etc/nginx/sites-available/cthorny-viewer
sudo ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/   # nginx welcome page again
sudo systemctl reload nginx
sudo rm -rf /opt/cthorny-viewer
```

nginx and PHP stay installed.
