# Startup

At startup, a fresh Ubuntu VM becomes a sensor. Two files take care of this: the user data, which cloud-init executes, and `startup.sh`, which the user data loads from the Git tag.

## User data

cloud-init runs the user data on **every** boot, not just the first. The cloud-config part in `userData.sh.tpl` ensures this:

```yaml
cloud_final_modules:
- [scripts-user, always]
```

The shell part loads `startup.sh` from the Git tag `THORNY_VERSION` and calls it with seven arguments:

```text
THORNY_VERSION=<tag> startup.sh <bucket> <s3-endpoint> <access-key> <secret-key> <webhook-pw> <provider> <region>
```

| # | Argument | Example | becomes |
|---|---|---|---|
| 1 | Bucket | `thorny-data` | `bucket.txt` |
| 2 | S3 endpoint | `https://s3.example.org` | `storageLoc.txt`, AWS CLI config |
| 3, 4 | Access and secret key | | `storageAccKey.txt`, `storageSecKey.txt`, AWS CLI credentials |
| 5 | Webhook password | | `webhookPw.txt`, `/etc/webhook.json` |
| 6 | Provider | `aws` | `provider.txt`, path `provider=` |
| 7 | Region, the AZ on AWS | `eu-central-1a` | `region.txt`, path `region=` |

## What startup.sh does

```mermaid
sequenceDiagram
    participant CI as cloud-init
    participant ST as startup.sh
    participant GH as GitHub (tag)
    participant MD as IMDS
    participant S3
    CI->>GH: startup.sh @ tag
    CI->>ST: 7 arguments
    ST->>ST: install apt packages
    ST->>GH: scripts to /var/scripts
    ST->>ST: set up lifecycle (start.txt, delete old markers)
    ST->>GH: thorny binary + aws-config.yaml (release)
    ST->>ST: install AWS CLI, webhook, gotrace
    ST->>MD: public IPv4/IPv6
    ST->>ST: write configs (thorny, gotrace, AWS CLI)
    ST->>S3: descriptor.txt
    ST->>ST: cron, sshd → 28763, resolv.conf, webhook
    ST->>ST: start gotrace, thorny, spot-watch
    ST->>S3: ssh/ and tls/ (once thorny has generated them)
```

1. **Packages:** curl, jq, dnsutils, tcpdump, tcpreplay (for `tcprewrite`), cron and others.
2. **Scripts:** `lib.sh`, `upload.sh`, `rewrite.sh` and the service scripts to `/var/scripts`.
3. **Lifecycle:** arguments and start time to `/root/config/*.txt`, `teardownState=available`. Markers and `termination.txt` of the previous lifecycle are deleted.
4. **Binaries:** AWS CLI v2, webhook and thorny, each matching the architecture. gotrace is only available for amd64.
5. **gotrace config:** insert the interface, set `split_time` to `ROTATE_MINUTES`, output to `/var/spool/gotrace`.
6. **Public IP:** `PUBLIC_IP`, otherwise IMDS (`meta-data/public-ipv4`, AWS only), otherwise a DNS query to OpenDNS. The IPv6 address likewise comes from IMDS or via DNS.
7. **thorny config:** replace `##PUBLICIP##` with the public IP, set `rotateMinutes` and `logDir`.
8. **AWS CLI:** `config` with region, and for non-AWS endpoints also `endpoint_url` and path style. `credentials` only if keys were passed, otherwise an IAM role applies.
9. **Descriptor:** create `descriptor.txt` and upload it to `<lifecycle>/descriptor.txt`.
10. **Host:** cron for `upload.sh`, sshd on port 28763, own name servers, webhook socket.
11. **Services:** start gotrace, thorny and spot-watch.
12. **Keys:** wait up to 60 s until thorny has written its SSH host keys and TLS certificate, then upload them to `<lifecycle>/ssh/` and `<lifecycle>/tls/`. This makes it possible to check later which key a sensor responded with.

At the end, the log says `We are operational, lifecycle s3://…`. The complete output goes to `/var/log/cloud-init-output.log` and to the instance's console log.

## Where the files come from

| What | Source |
|---|---|
| Deploy scripts | `BASE_URL`, default `raw.githubusercontent.com/eliasheithecker/cthorny/<tag>/thorny/deploy` |
| thorny, `aws-config.yaml` | `THORNY_RELEASE_URL`, default `github.com/eliasheithecker/cthorny/releases/download/<tag>` |
| gotrace, config, unit | `gitlab.git.nrw/nkempen/gotrace`, `main` build |
| webhook | latest release of `adnanh/webhook` |
| AWS CLI | `awscli.amazonaws.com` |

`BASE_URL` and `THORNY_RELEASE_URL` may also be `file://` URLs. This is how the [local test](../../../deployment/thorny/local.md) loads everything from the working copy.

## When startup aborts

| Condition | Consequence |
|---|---|
| not exactly 7 arguments | abort before anything else |
| neither `THORNY_VERSION` nor `BASE_URL` and `THORNY_RELEASE_URL` set | abort |
| `lib.sh` cannot be loaded | abort, e.g. if the tag does not exist |
| no public IPv4 can be determined | abort, because it is part of the S3 path |
| other downloads fail | message `download failed: <url>`, the script continues, the affected service is missing |

!!! warning "A reboot is a new lifecycle"
    Because `startup.sh` runs on every boot, a new lifecycle begins after a reboot (e.g. webhook `restart`). The old one does not get a `termination.txt`.
