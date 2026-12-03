# Sensor

A sensor is an Ubuntu 22.04 VM with a public IPv4 address. The security group lets **all** incoming traffic through. This makes the sensor both a telescope that records everything and a honeypot that responds on selected ports. Everything that runs on the sensor is set up by `startup.sh` at boot. How that works is described under [Deploy scripts](scripts/index.md).

```mermaid
flowchart TB
    NET((Internet)) --> IF[Interface]
    IF --> GT["gotrace<br/>all IP packets"]
    IF --> TH["thorny<br/>22 SSH · 23 Telnet<br/>25 SMTP · 389 LDAP"]
    IF --> SSHD["sshd<br/>port 28763"]
    GT -->|"packets-*.pcap.gz"| SP1["/var/spool/gotrace"]
    TH -->|"thorny-*.jsonl"| SP2["/var/spool/thorny"]
    CRON["cron :01, :11, …"] --> UP[upload.sh]
    SP1 & SP2 --> UP
    UP -->|aws s3 cp| S3[(S3)]
    SW["spot-watch.sh<br/>polls IMDS every 5 s"] -->|warning| TD[teardown.sh]
    TD -->|FINAL=1| UP
```

## Services

| Service | Purpose | Started by |
|---|---|---|
| **thorny** | honeypot: one handler per port, one JSON line per session. See [Go application](go-application.md). | `thorny.service` |
| **gotrace** | records all IP packets at the interface as pcap, including those to ports without a thorny handler | `gotrace.service` (from the gotrace repo) |
| **upload.sh** | uploads completed data windows to S3 and deletes them locally | cron, every 10 minutes |
| **spot-watch.sh** | waits for the spot interruption warning and then starts `teardown.sh` | `spot-watch.service` |
| **teardown.sh** | stops thorny and gotrace, uploads everything, writes `termination.txt` | spot-watch or webhook |
| **webhook** | HTTPS remote control: `ping`, `status`, `teardown`, `restart`, `redeploy` | `webhook.socket` (port 51337, IPv6 only) |
| **sshd** | real admin access, moved from 22 to **28763** so that thorny gets port 22 | Ubuntu |

gotrace is built for amd64 only. On arm64 all other services run, but no pcaps are produced.

## Telescope and honeypot

The two data sources complement each other:

| | gotrace | thorny |
|---|---|---|
| Sees | every IP packet, including SYNs without a handshake and packets to arbitrary ports | only complete TCP connections on 22, 23, 25 and 389 |
| Writes | `packets-<unix>.pcap.gz` | `thorny-<unix>.jsonl`, one line per session |
| Good for | half-open scans, traffic volumes, ports without a handler | banners, logins, commands, TLS, mail contents |

Both start a new file at the same full 10-minute boundaries (UTC). A pcap and a thorny log with the same `<unix>` therefore always belong to the same time period.

On AWS the interface only knows the private IP; public traffic arrives via NAT. Therefore:

- thorny gets the public IP via the config (`network.primaryIp`) and writes it as `sensor_ip` into every log line.
- The pcaps initially contain the private IP. Before upload, `rewrite.sh` replaces it with the public one using `tcprewrite`, both as source and as destination.

## Files on the instance

Configuration, lifecycle state, data before upload, programs and logs live in fixed locations. The full list is under [Files on the sensor](../../../reference/sensor-files.md). The most important ones:

| Path | Contents |
|---|---|
| `/root/config/` | arguments of `startup.sh` and lifecycle state |
| `/var/spool/gotrace/`, `/var/spool/thorny/` | data windows that have not been uploaded yet |
| `/var/log/cloud-init-output.log` | output of `startup.sh` |
| `/var/log/cthorny-upload.log` | output of the uploads |

## Configuration

Most values are set by `startup.sh` from its arguments and environment variables. The most important ones:

| Setting | Default | Meaning |
|---|---|---|
| `THORNY_VERSION` | – (required) | Git tag from which scripts and binaries are loaded |
| `ROTATE_MINUTES` | `10` | window length for gotrace and thorny, also the interval of the upload cron |
| `PUBLIC_IP` | – | specify the public IP instead of detecting it |
| `S3_REGION` | `us-east-1` | region of the bucket |
| `IMDS_URL` | `http://169.254.169.254` | metadata service, a mock in the local test |

## Webhook

The webhook server ([adnanh/webhook](https://github.com/adnanh/webhook)) listens via HTTPS with a self-signed certificate on port 51337, **over IPv6 only**:

```bash
curl -k "https://[<ipv6>]:51337/hooks/status"
curl -k "https://[<ipv6>]:51337/hooks/teardown?token=<webhook-pw>"
```

| Hook | Token required | Effect |
|---|---|---|
| `ping` | no | sign of life |
| `status` | no | JSON with hostname, IPs, lifecycle start, teardown state and the state of all services |
| `teardown` | yes | same as on a spot warning |
| `restart` | yes | reboot, i.e. a new lifecycle |
| `redeploy` | yes | `cloud-init clean --reboot`: user data runs again from scratch |

!!! note "Not reachable on AWS"
    The AWS deployment uses the default VPC, which has no IPv6. The AWS sensors are therefore controlled via SSH, e.g. with `teardown-all.sh` (see [Terraform](../../../administration/thorny/aws-spot-terraform.md#teardown-before-terminating)).
