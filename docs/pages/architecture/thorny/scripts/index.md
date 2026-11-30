# Deploy scripts

The Bash scripts in `thorny/deploy` turn a fresh Ubuntu VM into a sensor and control its **lifecycle**: startup, regular upload and a clean end. They are based on [CAIDA cloudtelescope-public](https://github.com/CAIDA/cloudtelescope-public) (`scripts/`).

| Phase | Scripts | Page |
|---|---|---|
| Startup | `userData.sh.tpl` → `startup.sh` | [Startup](start.md) |
| Operation | `upload.sh`, `rewrite.sh` | [Upload](upload.md) |
| End | `spot-watch.sh`, `teardown.sh` | [Termination](termination.md) |

## Lifecycle

Every boot of a sensor starts a new lifecycle. It is named after its start time (`start=$(date +%s)`) and ends with the teardown, or without it if the instance dies unprepared. In between, the sensor uploads its data every 10 minutes.

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Boot: cloud-init
    Boot --> Running: startup.sh finished
    Running --> Running: upload.sh every 10 min
    Running --> Teardown: spot warning / webhook / teardown-all.sh
    Teardown --> Finished: termination.txt uploaded
    Running --> [*]: crash, terminate without warning, reboot
    Finished --> [*]: AWS terminates
```

`/root/config/teardownState.txt` holds the state: `available` → `started` → `finished`.

All files of a lifecycle are stored in the bucket under `provider=…/region=…/ip=…/<start>/`. Because cloud providers reassign IPs, the descriptor and `termination.txt` belong to the lifecycle and not just to the IP. See [Data formats](../../../reference/data-formats.md#s3-layout).

## How the scripts interact

| Script | called by | calls | reads | writes |
|---|---|---|---|---|
| `userData.sh.tpl` | cloud-init, every boot | `startup.sh` (curl) | Terraform variables | – |
| `startup.sh` | user data | loads all other scripts, `systemctl`, `aws s3` | arguments, IMDS | `/root/config/*`, `/etc/thorny`, `/etc/gotrace`, S3: `descriptor.txt`, `ssh/`, `tls/` |
| `lib.sh` | sourced by all | – | `/root/config/*.txt` | – |
| `upload.sh` | cron, `teardown.sh` (`FINAL=1`) | `rewrite.sh`, `aws s3` | spool directories | S3: data and `descriptor-link.txt`, `linked/` markers |
| `rewrite.sh` | `upload.sh` (aws, gcp, azure …) | `tcprewrite` | `ip4.txt`, IP of the interface | pcap, in place |
| `spot-watch.sh` | `spot-watch.service` | `teardown.sh` | IMDS | – |
| `teardown.sh` | spot-watch, webhook `teardown`, `teardown-all.sh` | `stop_service`, `upload.sh` | – | `teardownState.txt`, S3: `termination.txt` |
| `status.sh`, `ping.sh` | webhook | `systemctl is-active` | `/root/config/*` | – |
| `restart.sh`, `redeploy.sh` | webhook | `reboot` or `cloud-init clean --reboot` | – | – |

Which files the scripts create on the instance is listed under [Files on the sensor](../../../reference/sensor-files.md).

## lib.sh

All scripts source `/var/scripts/lib.sh`. It defines the paths and provides shared functions.

| Function | Purpose |
|---|---|
| `cfg <name>` | value from `/root/config/<name>.txt` |
| `s3_prefix` | `s3://<bucket>/provider=…/region=…/ip=…` |
| `lifecycle_prefix` | `<s3_prefix>/<start>` |
| `partition_path <unix>` | `year=…/month=…/day=…/hour=…` in UTC |
| `window_closed <unix>` | is the window over? Always yes with `FINAL=1` |
| `imds_get <path>` | query to the metadata service, IMDSv2 with token, otherwise IMDSv1 |
| `s3`, `s3_cat` | `aws s3` with the sensor's settings |
| `start_service`, `stop_service` | start or stop a systemd service, with `SIGKILL` after 20 s |

`lib.sh` also sets `PATH` (cron does not know `/usr/local/bin`) and `AWS_CONFIG_FILE` and `AWS_SHARED_CREDENTIALS_FILE`. This way every script can simply call `aws s3 …`.

All paths can be overridden via environment variables (`CONFIG_DIR`, `SPOOL_GOTRACE`, `SPOOL_THORNY`, `IMDS_URL` …). The [local test](../../../deployment/thorny/local.md) makes use of this.
