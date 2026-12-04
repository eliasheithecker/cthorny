# Analyser

The analyser runs on a Linux server with systemd, without Docker. The install script of a release only does three things: it downloads the analyser into `<dir>/app`, creates a Python environment in `<dir>/venv` and registers a systemd timer that runs the analysis every night for the previous UTC day (daily and aggregate workflow).

Everything else is up to you: the [software](#software) the analyser needs and the [config](#install).

## Requirements {#requirements}

| What | Value | Why |
|---|---|---|
| Operating system | Linux with systemd; target system **Debian 13**, amd64 and arm64 | the commands below are for Debian 13 |
| Access | root (sudo) | systemd units, system user |
| RAM | at least `spark.driver_memory` (default `8g`) plus 2–4 GiB | Spark runs locally in one process |
| Disk | room for one day of raw data plus intermediate results | the working directory of a day is deleted after the run (unless `cleanup.skip`) |
| S3 | keys for the stores `raw`, `daily` and `aggregated` | permissions: [Requirements → S3](requirements.md#s3) |

### Software {#software}

Install it before the analyser. The timer finds the programs in the default `PATH` of systemd (`/usr/local/bin`, `/usr/bin`, …).

| Program | Version | Used for | Installation |
|---|---|---|---|
| Python with `venv` (`python3`) | 3.11 to 3.13 (Debian 13: 3.13) | the analyser itself; the install script creates the venv with `python3` | [python.org](https://www.python.org/downloads/), [venv](https://docs.python.org/3/library/venv.html) |
| Java (`java`) | 17 or 21 | Spark | [OpenJDK](https://openjdk.org/install/) |
| `tshark`, `mergecap` | from Wireshark | reading and merging the pcaps | [Wireshark](https://www.wireshark.org/download.html) |
| AWS CLI (`aws`) | v2 | all S3 transfers | [AWS CLI](https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html) |
| `zdns` | v2, tested with v2.1.1 | reverse DNS | [zdns](https://github.com/zmap/zdns), see [below](#zdns) |
| `curl`, `tar` | – | the install script | preinstalled on most systems |

On Debian 13 (answer *No* when tshark asks whether non-superusers may capture packets):

```bash
sudo apt-get install -y python3-venv openjdk-21-jre-headless tshark curl unzip
# AWS CLI v2 is not in apt
curl -fsSL "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" -o awscliv2.zip
unzip -q awscliv2.zip && sudo ./aws/install
```

### zdns {#zdns}

The analyser resolves the scanner IPs with [zdns](https://github.com/zmap/zdns) (`zdns MULTIPLE`, i.e. zdns v2). It is not part of the release, so you decide which version to use; tested with **v2.1.1**. zdns is a single Go binary. Build it on any machine with Go (the version in zdns' `go.mod`) and copy it to the server, for amd64:

```bash
git clone --depth 1 --branch v2.1.1 https://github.com/zmap/zdns.git && cd zdns
CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath -o zdns .    # arm64: GOARCH=arm64
```

On the analyser server:

```bash
sudo install -m 755 zdns /usr/local/bin/zdns
```

### Network {#network}

| Destination | Used for |
|---|---|
| `github.com`, `objects.githubusercontent.com` | release download (installation only) |
| `pypi.org`, `files.pythonhosted.org` | Python packages (installation only) |
| S3 endpoints | download of raw data, upload of results |
| `isc.sans.edu` | research scanner list (`identify.isc.url`) |
| DNS servers in `identify.zdns.name_servers` (default `1.1.1.1`, `1.0.0.1`) | reverse DNS of the scanner IPs |
| `publicsuffix.org` | public suffix list for tldextract (cached after the first run) |
| editorial URL | only with `editorial.source: url` |

## Installation {#install}

**1. Run the install script** of the release you want to install:

```bash
V=v0.2.0
BASE=https://github.com/eliasheithecker/cthorny/releases/download/$V
curl -fLO $BASE/install-analyser.sh
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --time 03:00
```

| Option | Meaning |
|---|---|
| `--dir <path>` | install location (required) |
| `--version <tag>` | release to install, default: the release the script comes from |
| `--time HH:MM` | daily start time in **UTC**, default `03:00` |
| `--user <name>` | system user the analyser runs as, default `cthorny`; created if missing |

Choose the time so that the sensors have uploaded the last windows of the previous day: they upload every 10 minutes, so anything after about 00:30 UTC works.

The script:

1. downloads `analyser.tar.gz` of the release and extracts it to `<dir>/app` (replacing an older version),
2. creates the Python environment `<dir>/venv` (once) and installs the analyser into it,
3. creates the system user (if missing) and the working directory `<dir>/work`,
4. writes `cthorny-analyser.service` and `cthorny-analyser.timer` to `/etc/systemd/system/` and enables the timer.

**2. Put the config in place.** Use the template of exactly this release: the analyser rejects keys that do not belong to its version.

```bash
curl -fLO $BASE/analyser-config.example.yaml
sudo install -m 600 -o cthorny -g cthorny analyser-config.example.yaml /opt/cthorny-analyser/config.yaml
sudoedit /opt/cthorny-analyser/config.yaml
```

Fill in at least the three S3 stores `s3.raw`, `s3.daily` and `s3.aggregated`. All other sections are optional; the values in the template are the defaults. The analyser checks the config at the start of every run and stops with a message if something is wrong.

**3. Try it** (analyses the previous day, see the logs):

```bash
sudo systemctl start --no-block cthorny-analyser.service
journalctl -u cthorny-analyser -f
```

### Directory layout {#layout}

```text
/opt/cthorny-analyser/
├── config.yaml              config (yours; readable by the user only)
├── app/                     analyser source of the installed release
├── venv/                    Python environment
└── work/                    working directory (one subdirectory per analysed day), home of the user
```

## Operation {#operation}

| Task | Command |
|---|---|
| next scheduled run | `systemctl list-timers cthorny-analyser.timer` |
| follow the logs | `journalctl -u cthorny-analyser -f` |
| status of the last run | `systemctl status cthorny-analyser.service` |
| run now (previous day) | `sudo systemctl start --no-block cthorny-analyser.service` |
| analyse a specific day | `cd /opt/cthorny-analyser && sudo -u cthorny venv/bin/python app/src/main.py --config config.yaml --working-tmp-dir work --date 2026-11-29` |

`main.py` also takes `--only daily|aggregate`, `--debug` and `--force-reload`. Do not start a manual run while the timer's run is active (`systemctl is-active cthorny-analyser.service`): both use `work/`.

**Missed runs:** if the server was off at the scheduled time, systemd starts the run right after the next boot (`Persistent=true`). Only the previous day is analysed in that case; days missed before that have to be run by hand with `--date`.

**Changing the config:** edit `/opt/cthorny-analyser/config.yaml`; it is read anew on every run.

**Changing the time:** run the install script again with the installed version and the new `--time`.

## Upgrading {#upgrade}

Run the install script **of the new release** while no analysis is running:

```bash
V=v0.3.0
curl -fLO https://github.com/eliasheithecker/cthorny/releases/download/$V/install-analyser.sh
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --time 03:00
```

A new release may change the config. Compare yours with the new template and adapt it:

```bash
diff <(curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/$V/analyser-config.example.yaml) \
     /opt/cthorny-analyser/config.yaml
```

## Rolling back {#rollback}

The same with the old version:

```bash
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --version v0.2.0 --time 03:00
```

## Stopping {#stop}

Pause the nightly runs (installation and config stay):

```bash
sudo systemctl disable --now cthorny-analyser.timer   # no more scheduled runs
sudo systemctl stop cthorny-analyser.service          # aborts a running analysis, if any
```

Resume with `sudo systemctl enable --now cthorny-analyser.timer`. Days missed in between are not analysed automatically; run them by hand with `--date` ([Operation](#operation)).

## Uninstalling {#uninstall}

```bash
sudo systemctl disable --now cthorny-analyser.timer
sudo systemctl stop cthorny-analyser.service
sudo rm /etc/systemd/system/cthorny-analyser.service /etc/systemd/system/cthorny-analyser.timer
sudo systemctl daemon-reload
sudo rm -rf /opt/cthorny-analyser && sudo userdel cthorny
```

The software from [Requirements](#software) stays installed, and so do the results in the `daily` and `aggregated` buckets.
