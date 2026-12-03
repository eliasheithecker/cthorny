# Upload

During operation, gotrace and thorny write their data to disk in time windows. `upload.sh` uploads each completed window to the bucket exactly once and then deletes it locally.

## Time windows

gotrace (`split_time: "10m"`) and thorny (`rotateMinutes: 10`) start a new file at the same full 10-minute boundaries (UTC): :00, :10, :20 and so on. The file name contains the start of the window as Unix time, e.g. `packets-1794996600.pcap.gz` and `thorny-1794996600.jsonl`. `startup.sh` sets both values from `ROTATE_MINUTES`.

cron starts `upload.sh` one minute after each boundary (`1-59/10`, i.e. :01, :11, :21 …). Only **completed** windows are uploaded, i.e. files with `<unix> + 600 <= now`. Nobody writes to such a file anymore. The one-minute gap gives gotrace time to finish writing the file. A file that was not finished yet is picked up on the next run.

```mermaid
gantt
    dateFormat HH:mm
    axisFormat %H:%M
    section Windows
    10:00–10:10 :a1, 10:00, 10m
    10:10–10:20 :a2, 10:10, 10m
    10:20–10:30 :a3, 10:20, 10m
    section Upload
    Window 10:00 :milestone, 10:11, 0m
    Window 10:10 :milestone, 10:21, 0m
```

`ROTATE_MINUTES` must divide 60 without remainder, otherwise cron and windows do not line up.

## What upload.sh does

```mermaid
sequenceDiagram
    participant C as cron
    participant U as upload.sh
    participant S as S3
    C->>U: 10:11:00
    U->>U: flock (never two uploads at once)
    U->>U: packets-10:00.pcap.gz completed → rewrite.sh
    U->>S: packets-10:00.pcap.gz → hour=10/
    U->>U: thorny-10:00.jsonl → gzip
    U->>S: thorny-10:00.jsonl.gz → hour=10/
    U->>S: descriptor-link.txt → hour=10/ (once per partition)
    U->>U: delete local files
    Note over U: files from 10:10 stay (window still open)
```

1. **Lock:** `flock` on `/run/cthorny-upload.lock`. If an upload is already running, the script waits up to 90 s and then gives up.
2. **pcaps:** For each completed window, `rewrite.sh` replaces the private IP with the public one (see below). Then the file is uploaded.
3. **thorny logs:** Completed windows are compressed with gzip and uploaded.
4. **Partition:** The target is `…/year=YYYY/month=MM/day=DD/hour=HH/`, computed from `<unix>` in UTC.
5. **Errors:** If an upload fails, the file stays and is picked up on the next run. Only what has been uploaded is deleted locally.
6. **Linking:** Into every partition that received something in this run, the script writes `descriptor-link.txt` with the lifecycle's start time, once per lifecycle. It reads the existing file first. If two lifecycles of the same IP share an hour, both start times are listed. A marker in `/root/config/linked/` prevents the same partition from being written more than once.

Each run ends with a line in `/var/log/cthorny-upload.log`:

```text
2026-11-18T10:11:04Z upload done: 2 files, 1 partitions, 0 failures (FINAL=0)
```

## Final upload (FINAL=1) {#final-upload}

During the [teardown](termination.md), `teardown.sh` calls the upload with `FINAL=1` after thorny and gotrace have been stopped. Every window then counts as completed, including the one that just ended. If gotrace left an uncompressed `.pcap` behind when stopping, it is compressed first.

## rewrite.sh: replacing the private IP

On AWS, GCP and Azure the interface only knows the instance's private IP; public traffic arrives via NAT. gotrace therefore records the private IP. Before upload, `rewrite.sh` replaces it via `tcprewrite` with the public IPv4 from `ip4.txt`, both as source and as destination address, because thorny also sends replies. If this fails, the file is uploaded unchanged and the error is logged.

thorny does not need this: it writes the public IP directly as `sensor_ip` into every log line.

## Why rotate instead of sync?

Each file is transferred exactly once and does not change afterwards. A sync would upload growing files in full again and again. Traffic between regions is charged per GB, and open pcaps are not compressed yet. In addition, a reader in the bucket could see half-written files.

Where the files end up in the bucket is described under [Data formats](../../../../reference/data-formats.md#s3-layout).
