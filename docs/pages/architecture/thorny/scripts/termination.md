# Termination

A lifecycle ends cleanly when `teardown.sh` runs: it stops recording, uploads everything and writes `termination.txt` as the last file. The teardown is triggered in one of three ways:

| Trigger | When | Who |
|---|---|---|
| `spot-watch.sh` | AWS announces a spot interruption | automatic |
| Webhook `teardown` | `https://[<ipv6>]:51337/hooks/teardown?token=…` | operator, IPv6 only |
| `teardown-all.sh` | before `terraform destroy` or replacing instances | operator, via SSH |

## Spot interruption

AWS can reclaim a spot instance at any time and announces this about **2 minutes** in advance via the metadata service. `spot-watch.sh` runs as the service `spot-watch.service` and polls `meta-data/spot/instance-action` every 5 s. Normally IMDS responds with 404, and with 200 once the interruption is scheduled. spot-watch then starts `teardown.sh` and exits.

```mermaid
sequenceDiagram
    participant A as AWS (IMDS)
    participant W as spot-watch.sh
    participant D as teardown.sh
    participant U as upload.sh
    participant S as S3
    A-->>W: 200 instance-action (approx. 2 min before the end)
    W->>D: start
    D->>D: stop thorny + gotrace → listen_end
    D->>U: FINAL=1
    U->>S: all files, including the window that just ended
    U->>S: descriptor-link.txt
    D->>S: termination.txt (listen_end, termination_end)
    Note over A: AWS terminates the instance
```

## What teardown.sh does

1. **Only once:** A lock (`/root/config/teardown.lock`) and `teardownState` ensure that the teardown runs only once per lifecycle, even if spot-watch and the webhook trigger at the same time. A second call exits immediately.
2. **Stop services:** thorny and gotrace receive `SIGTERM`, followed by `SIGKILL` after 20 s. thorny still logs all open sessions. gotrace immediately writes the current window as `.pcap.gz`, but does not exit on its own afterwards and is killed after 20 s. By then the data has already been written. At this point `listen_end` is reached.
3. **Final upload:** `FINAL=1 upload.sh` treats all windows as completed and uploads everything (see [Upload](upload.md#final-upload)).
4. **Completion:** `termination.txt` with `listen_end` and `termination_end` to `<lifecycle>/termination.txt`. It is always the last file of a lifecycle. Afterwards, `teardownState` is set to `finished`.

In the local test, this takes about 30 s from the warning to `termination.txt`: up to 5 s polling, up to 20 s for gotrace, the rest is upload. That leaves plenty of buffer within the 2 minutes.

After the teardown the instance keeps running, but without recording. Only a reboot starts a new lifecycle.

## When data is lost

| Event | Teardown? | Loss |
|---|---|---|
| Spot interruption | yes, automatic | none |
| Webhook `teardown`, `teardown-all.sh` | yes | none |
| `terminate-instances`, `terraform destroy` | **no**, does not trigger a spot warning | everything since the last upload, up to ~11 min |
| Crash, hardware failure | no | up to ~11 min |
| Reboot (webhook `restart`) | no, new lifecycle | usually none: the files stay on disk and are uploaded after the boot. The old lifecycle, however, has no `termination.txt`. |

So if `termination.txt` is missing in the bucket, the lifecycle ended without a clean teardown.

## Testing

Without a real interruption, the same path (spot-watch → teardown) can be checked like this:

- **locally:** create a file `spot/instance-action` in the fake metadata service, see [Local](../../../deployment/thorny/local.md#testing)
- **on AWS:** start spot-watch with a fake `IMDS_URL` that serves a warning, see [AWS Spot (CLI)](../../../deployment/thorny/aws-spot-cli.md#test-teardown)
