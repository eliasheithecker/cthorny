# Analyser

The analyser runs on an Ubuntu server without Docker. An install script from the release sets everything up: packages, a dedicated system user, the Python environment and a systemd timer that runs the analysis every night for the previous UTC day (daily and aggregate workflow).

You provide only three things: the **config**, the **install location** and the **time** of the nightly run.

## Requirements {#requirements}

| What | Value | Why |
|---|---|---|
| Operating system | **Ubuntu 24.04**, amd64 or arm64 | the script installs Python 3.12 and Java 21 from apt |
| Access | root (sudo) | apt, system user, systemd units |
| RAM | at least `spark.driver_memory` (default `8g`) plus 2–4 GiB | Spark runs locally in one process |
| Disk | room for one day of raw data plus intermediate results | the working directory of a day is deleted after the run (unless `cleanup.skip`) |
| S3 | keys for the stores `raw`, `daily` and `aggregated` | permissions: [Requirements → S3](requirements.md#s3) |

**Outbound network:**

| Destination | Used for |
|---|---|
| Ubuntu package mirrors | apt (installation only) |
| `github.com`, `objects.githubusercontent.com` | release download (installation only) |
| `awscli.amazonaws.com` | AWS CLI v2 (installation only) |
| `pypi.org`, `files.pythonhosted.org` | Python packages (installation only) |
| S3 endpoints | download of raw data, upload of results |
| `isc.sans.edu` | research scanner list (`identify.isc.url`) |
| DNS servers in `identify.zdns.name_servers` (default `1.1.1.1`, `1.0.0.1`) | reverse DNS of the scanner IPs |
| `publicsuffix.org` | public suffix list for tldextract (cached after the first run) |
| editorial URL | only with `editorial.source: url` |

## Installation {#install}

**1. Choose a release** and download the config template of exactly this release. The analyser rejects unknown keys, so template and code must match.

```bash
V=v0.2.0
BASE=https://github.com/eliasheithecker/cthorny/releases/download/$V
curl -fLO $BASE/analyser-config.example.yaml
cp analyser-config.example.yaml config.yaml
```

**2. Fill in the config.** At least the three S3 stores `s3.raw`, `s3.daily` and `s3.aggregated`. All other sections are optional; the values in the template are the defaults.

**3. Run the install script:**

```bash
curl -fLO $BASE/install-analyser.sh
sudo bash install-analyser.sh --config ./config.yaml --dir /opt/cthorny-analyser --time 03:00
```

| Option | Meaning |
|---|---|
| `--dir <path>` | install location (required) |
| `--config <file>` | config to install (required on the first installation) |
| `--time HH:MM` | daily start time in **UTC**, default `03:00` |
| `--on-calendar <expr>` | instead of `--time`: any systemd [`OnCalendar`](https://www.freedesktop.org/software/systemd/man/latest/systemd.time.html#Calendar%20Events) expression |
| `--user <name>` | system user the analyser runs as, default `cthorny` |
| `--version <tag>` | release to install, default: the release the script comes from |
| `--wait` | if an analysis is currently running, wait for it instead of aborting |
| `--uninstall`, `--purge`, `--yes` | see [Uninstalling](#uninstall) |

Choose the time so that the sensors have uploaded the last windows of the previous day: they upload every 10 minutes, so anything after about 00:30 UTC works.

The script:

1. checks for Ubuntu 24.04 and amd64/arm64,
2. installs `python3.12-venv`, `openjdk-21-jre-headless`, `tshark` (with `mergecap`) and other packages via apt, and the AWS CLI v2 if it is missing,
3. creates the system user (no login shell),
4. downloads `analyser.tar.gz` and zdns of the release and verifies them against `SHA256SUMS`,
5. creates the Python environment and installs the analyser,
6. installs the config (readable only by the user) and **validates it with the code of this release**; an invalid config aborts the installation,
7. writes `run.sh` and the systemd units `cthorny-analyser.service` and `cthorny-analyser.timer` and enables the timer,
8. prints the next run and the most important commands.

The script can be run again at any time; it only changes what is needed.

### Directory layout {#layout}

```text
/opt/cthorny-analyser/
├── config.yaml              config (mode 600, owner cthorny)
├── install.env              installed version, user, schedule
├── run.sh                   starts the analyser (timer and manual runs)
├── current -> releases/v0.2.0
├── releases/
│   └── v0.2.0/              analyser source and bin/zdns of this release (the last 3 are kept)
├── venv/                    Python environment
├── work/                    working directory, one subdirectory per analysed day
└── home/                    home of the user (caches)
```

## Operation {#operation}

| Task | Command |
|---|---|
| next scheduled run | `systemctl list-timers cthorny-analyser.timer` |
| follow the logs | `journalctl -u cthorny-analyser -f` |
| logs of the last run | `journalctl -u cthorny-analyser -n 200 --no-pager` |
| status of the last run | `systemctl status cthorny-analyser.service` |
| run now (previous day) | `sudo systemctl start --no-block cthorny-analyser.service` |
| analyse a specific day | `sudo -u cthorny /opt/cthorny-analyser/run.sh --date 2026-11-29` |
| only one workflow | `sudo -u cthorny /opt/cthorny-analyser/run.sh --only aggregate` |
| check the config | `sudo -u cthorny /opt/cthorny-analyser/run.sh --check-config` |

`run.sh` takes the same arguments as `src/main.py` (`--date`, `--only`, `--debug`, `--force-reload`). It never runs twice at the same time: a manual run while the timer is running (or the other way round) aborts with `Es läuft bereits eine Analyse`.

**Missed runs:** if the server was off at the scheduled time, systemd starts the run right after the next boot (`Persistent=true`). Only the previous day is analysed in that case; days missed before that have to be run by hand with `--date`.

**Changing the config:** edit `/opt/cthorny-analyser/config.yaml` directly and check it with `run.sh --check-config`. It is read anew on every run. Alternatively: `sudo bash install-analyser.sh --dir /opt/cthorny-analyser --config new.yaml` validates before replacing.

**Changing the time:** `sudo bash install-analyser.sh --dir /opt/cthorny-analyser --time 04:30`.

## Upgrading {#upgrade}

Use the install script **of the new release**, without `--config`. Config, user and time are kept.

```bash
V=v0.3.0
curl -fLO https://github.com/eliasheithecker/cthorny/releases/download/$V/install-analyser.sh
sudo bash install-analyser.sh --dir /opt/cthorny-analyser
```

- If an analysis is currently running, the script aborts. Run it later or add `--wait`.
- The new release is downloaded next to the old one, and the existing config is validated **with the new code** before anything is switched.
- **If the config does not fit the new release** (e.g. a new required key), the script aborts, and the old version stays active. It prints a command that shows the differences to the new template:

    ```bash
    diff <(curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/v0.3.0/analyser-config.example.yaml) \
         /opt/cthorny-analyser/config.yaml
    ```

    Adapt the config (or pass a new one with `--config`) and run the script again.

- Otherwise `current` is switched to the new release. The next run uses the new version.

## Rolling back {#rollback}

```bash
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --version v0.2.0
```

If the version is still under `releases/` (the last 3 are kept), nothing is downloaded. The config is validated against the old version as well.

## Uninstalling {#uninstall}

```bash
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --uninstall          # timer and service
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --uninstall --purge  # plus directory and user
```

| Option | Removes | Keeps |
|---|---|---|
| `--uninstall` | timer and service | `/opt/cthorny-analyser` (config, working directory), the user |
| `--uninstall --purge` | additionally the install directory and the user, after a confirmation (`--yes` skips it) | – |

`--purge` only deletes a directory that contains `install.env`, i.e. one created by the install script. Packages from apt and the AWS CLI stay installed, because other programs may use them. To remove them as well:

```bash
sudo apt-get remove openjdk-21-jre-headless tshark python3.12-venv && sudo apt-get autoremove
sudo rm -rf /usr/local/aws-cli /usr/local/bin/aws /usr/local/bin/aws_completer
```
