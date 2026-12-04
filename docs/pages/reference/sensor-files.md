# Files on the sensor

This page lists everything the [deploy scripts](../developer/architecture/thorny/scripts/index.md) create or modify on an instance. It helps with troubleshooting via SSH (`ssh -p 28763 ubuntu@<ip>`, then `sudo -i`). Almost everything lives under `/root` and is readable by root only.

## Lifecycle state: /root/config

On every boot, `startup.sh` writes its arguments and the lifecycle state to `/root/config/`. The scripts read the values with `cfg <name>` from [`lib.sh`](../developer/architecture/thorny/scripts/index.md#libsh).

| File | Contents | written by |
|---|---|---|
| `bucket.txt` | bucket (argument 1) | `startup.sh` |
| `storageLoc.txt` | S3 endpoint (argument 2) | `startup.sh` |
| `storageAccKey.txt`, `storageSecKey.txt` | S3 keys (arguments 3, 4), **secret** | `startup.sh` |
| `webhookPw.txt` | webhook password (argument 5), **secret** | `startup.sh` |
| `provider.txt`, `region.txt` | arguments 6 and 7, part of the S3 path | `startup.sh` |
| `version.txt` | Git tag (`THORNY_VERSION`), `dev` in the local test | `startup.sh` |
| `window_minutes.txt` | window length (`ROTATE_MINUTES`) | `startup.sh` |
| `start.txt` | start of the lifecycle, Unix seconds, name of the lifecycle folder in the bucket | `startup.sh` |
| `ip4.txt`, `ip6.txt` | public IPs | `startup.sh` |
| `teardownState.txt` | `available` → `started` → `finished` | `startup.sh`, `teardown.sh` |
| `descriptor.txt` | local copy of the descriptor | `startup.sh` |
| `termination.txt` | local copy, after the teardown | `teardown.sh` |
| `linked/` | one marker per partition for which `descriptor-link.txt` has already been written. Markers older than one day are deleted. | `upload.sh` |
| `teardown.lock` | lock so that the teardown runs only once | `teardown.sh` |
| `aws/config` | region, and for non-AWS endpoints `endpoint_url` and path style | `startup.sh` |
| `aws/credentials` | S3 keys for the AWS CLI, `chmod 600`, only if keys were passed. **Secret** | `startup.sh` |
| `cert.pem`, `key.key` | self-signed certificate of the webhook server | `startup.sh` |
| `thorny/` | working directory of `thorny.service` | – |
| `thorny/ssh/id_ed25519`, `id_rsa`, `id_ecdsa` | SSH host keys of thorny, also in the bucket under `<lifecycle>/ssh/` | thorny |
| `thorny/tls/cert.pem`, `key.pem` | TLS certificate of thorny for SMTP and LDAP, also in the bucket under `<lifecycle>/tls/` | thorny |

On the next boot, `startup.sh` overwrites the values and deletes `linked/` and `termination.txt` of the previous lifecycle.

## Data not yet uploaded

| Path | Contents |
|---|---|
| `/var/spool/gotrace/packets-<unix>.pcap.gz` | pcaps from gotrace. gotrace keeps the current window in memory and only writes it at the end of the window. |
| `/var/spool/thorny/thorny-<unix>.jsonl` | thorny logs of the current window and of windows not yet uploaded |
| `/var/spool/thorny/thorny-<unix>.jsonl.gz` | compressed, but the upload failed. Picked up on the next run. |

In normal operation, only the files of the current window are here. If more accumulate, the upload is failing; see `/var/log/cthorny-upload.log`.

## Programs and scripts

| Path | Contents | Source |
|---|---|---|
| `/usr/local/bin/thorny` | honeypot | release for the tag |
| `/usr/local/bin/gotrace` | packet capture, amd64 only | gotrace repo, `main` |
| `/usr/local/bin/webhook` | webhook server | `adnanh/webhook` |
| `/usr/local/bin/aws` | AWS CLI v2 | `awscli.amazonaws.com` |
| `/var/scripts/` | `lib.sh`, `upload.sh`, `rewrite.sh`, `teardown.sh`, `spot-watch.sh`, `ping.sh`, `status.sh`, `restart.sh`, `redeploy.sh` | repo at the tag |

## Configuration and services

| Path | Contents |
|---|---|
| `/etc/thorny/config.yaml` | thorny config from `thorny/cmd/aws-config.yaml`, with public IP, `rotateMinutes` and `logDir` |
| `/etc/gotrace/config.yaml` | gotrace config from the gotrace repo, with interface, `split_time` and output folder |
| `/etc/webhook.json` | hooks of the webhook server, with password. **Secret** |
| `/usr/lib/systemd/system/` | `thorny.service`, `gotrace.service`, `spot-watch.service`, `webhook.service`, `webhook.socket` |
| root's crontab | `1-59/10 * * * * /var/scripts/upload.sh >> /var/log/cthorny-upload.log 2>&1` |

## System changes

| Path | Change | Why |
|---|---|---|
| `/etc/ssh/sshd_config.d/10-cthorny-port.conf` | `Port 28763` | free up port 22 for thorny (Ubuntu 22.04) |
| `/etc/systemd/system/ssh.socket.d/listen.conf` | `ListenStream=28763` | the same for Ubuntu ≥ 22.10 with socket activation |
| `/etc/resolv.conf` | `2001:4860:4860::8888` and `8.8.8.8`, `systemd-resolved` is disabled | fixed name servers as in the CAIDA original |

## Logs

| Where | Contents |
|---|---|
| `/var/log/cloud-init-output.log` | complete output of `startup.sh`, also in the instance's console log |
| `/var/log/cthorny-upload.log` | one line per upload run, errors for individual files |
| `journalctl -u thorny` | messages from thorny, e.g. logins and handshake errors (not the session logs) |
| `journalctl -u spot-watch` | polling and triggering of the teardown |
| `journalctl -u gotrace` | messages from gotrace |

## Secrets on the instance

The S3 keys and the webhook password are stored in plain text in several places: `/root/config/storage*.txt`, `/root/config/webhookPw.txt`, `/root/config/aws/credentials`, `/etc/webhook.json` and the user data under `/var/lib/cloud/instance/user-data.txt`. In addition, any process on the instance can retrieve them via IMDS (`/latest/user-data`). See [Secrets](../administration/thorny/index.md#secrets).
