# Local

There are two ways to run thorny locally:

| Method | What runs | Purpose |
|---|---|---|
| [thorny only](#thorny-only) | the Go program directly on your own machine | developing and trying out handlers |
| [Sensor in Docker](#sensor-in-docker) | a complete sensor with gotrace, upload, spot-watch and webhook | testing the deploy scripts without the cloud |

You need Go and make, and for the sensor in Docker additionally Docker with Compose ≥ 2.30. Versions: [Prerequisites → Operator workstation](../prerequisites.md#workstation).

## thorny only {#thorny-only}

```bash
cd thorny
make run-dev
```

This starts thorny with `cmd/dev-config.yaml`. Logs, SSH keys and the TLS certificate end up under `thorny/cmd/data/`. thorny listens on ports 22, 23, 25 and 389. If one of them is taken (e.g. 22 by your own SSH server) or you lack permissions for ports below 1024, change the ports in a copy of the config and start thorny with it:

```bash
cd thorny/cmd && go run . --config=my-config.yaml
```

## Sensor in Docker {#sensor-in-docker}

A complete sensor in Docker: Ubuntu 22.04 with systemd, cron and sshd as on AWS, plus [S3Mock](https://github.com/adobe/S3Mock) as S3 and a fake metadata service. `startup.sh` runs **unchanged**, as in production. The files are in `thorny/deploy/local-test`.

```mermaid
flowchart LR
    subgraph net["Docker network 169.254.169.0/24 + IPv6"]
        SEN["sensor<br/>Ubuntu 22.04, systemd<br/>startup.sh"]
        S3M[("s3mock<br/>169.254.169.10:9090<br/>bucket cthorny-test")]
        IM["imds-mock<br/>169.254.169.254<br/>serves imds/"]
    end
    SEN -->|aws s3 cp| S3M
    SEN -->|public-ipv4, spot/instance-action| IM
    DEV["Mac"] -->|"2222, 2323, 2525, 3389"| SEN
    DEV -->|9090| S3M
```

Differences from the cloud:

| | AWS | local |
|---|---|---|
| Scripts | from the Git tag (GitHub) | from the working copy (`BASE_URL=file:///deploy`) |
| thorny binary | from the release | from `thorny/dist/` (`THORNY_RELEASE_URL=file:///dist`) |
| Window length | 10 minutes | 2 minutes (`ROTATE_MINUTES=2`) |
| Invocation of `startup.sh` | cloud-init (user data) | `post_start` in the Compose file |
| S3 | any S3-compatible bucket | S3Mock |
| Metadata service | IMDS | static files from `imds/` |
| Public IP | real IP | `203.0.113.10` from `imds/latest/meta-data/public-ipv4` |

The sensor container runs as `linux/amd64` so that gotrace runs too. On a Mac with Apple Silicon it is emulated and therefore starts more slowly.

### Starting

```bash
make -C thorny release              # build thorny; repeat after every change to thorny
cd thorny/deploy/local-test
docker compose up -d --build
docker compose exec sensor tail -f /var/log/startup.log   # until "We are operational"
```

The first start takes a few minutes until packages and binaries are installed.

### Inspecting

Look at the bucket from your own machine, using dummy keys so that the real ones are not used:

```bash
s3m() { AWS_ACCESS_KEY_ID=test AWS_SECRET_ACCESS_KEY=test AWS_REGION=us-east-1 \
        aws --endpoint-url http://localhost:9090 s3 "$@"; }
s3m ls --recursive s3://cthorny-test/
```

Inside the sensor (`docker compose exec sensor bash`):

```bash
systemctl status thorny gotrace spot-watch
journalctl -u thorny -f
ls -la /var/spool/gotrace /var/spool/thorny    # files of the current window
cat /var/log/cthorny-upload.log                # output of the cron uploads
```

### Testing {#testing}

| What | How | Expected |
|---|---|---|
| Traffic | `ssh -p 2222 root@localhost`, `nc localhost 2525` (SMTP), `2323` (Telnet), `3389` (LDAP) | one line per session in `/var/spool/thorny/thorny-*.jsonl` |
| Upload | wait; cron runs one minute after each window ends (odd minutes) | pcap and thorny log under `provider=aws/region=eu-central-1a/ip=203-0-113-10/year=…/hour=…/` |
| Spot interruption | `mkdir -p imds/latest/meta-data/spot && echo '{"action":"terminate"}' > imds/latest/meta-data/spot/instance-action` | within approx. 30 s, `termination.txt` appears in the lifecycle folder |
| New lifecycle | `rm -rf imds/latest/meta-data/spot`, then `docker compose down sensor && docker compose up -d` | new folder `<start>/` with `descriptor.txt` (same IP) |

For a new lifecycle, shut down **only the sensor**. A full `docker compose down` also removes S3Mock and with it the bucket contents.

Webhook, inside the sensor (IPv6 only, port 51337, token `testpw`):

```bash
curl -k "https://[::1]:51337/hooks/ping"
curl -k "https://[::1]:51337/hooks/status"
curl -k "https://[::1]:51337/hooks/teardown?token=wrong"    # rejected
curl -k "https://[::1]:51337/hooks/teardown?token=testpw"   # teardown as on a spot warning
curl -k "https://[::1]:51337/hooks/restart?token=testpw"    # reboot: container stops, restart with docker compose up -d
```

### Cleaning up

```bash
docker compose down -v
```

!!! note "Not covered"
    Not tested are cloud-init and `userData.sh.tpl`, the webhook `redeploy` (requires cloud-init) and real spot warnings from AWS, and therefore also whether the 2 minutes are enough there.
