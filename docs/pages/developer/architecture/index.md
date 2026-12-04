# Architecture

cthorny consists of three parts that are connected only through an S3 bucket. The **sensors** write raw data, the **analyser** reads it and writes results, and the **viewer** displays the results. No component calls another one directly.

```mermaid
flowchart LR
    subgraph AWS["AWS, any regions"]
        direction TB
        S1["Sensor<br/>eu-central-1a"]
        S2["Sensor<br/>us-east-1b"]
        S3n["Sensor<br/>…"]
    end
    subgraph Bucket["S3"]
        RAW[("Raw data<br/>pcaps, thorny logs, descriptors")]
        RES[("Results<br/>daily and window files")]
    end
    GH["GitHub<br/>tag + release"] -.->|"scripts, binary<br/>at boot"| AWS
    TF["Terraform"] -.->|launches| AWS
    S1 & S2 & S3n -->|every 10 min| RAW
    RAW -->|nightly| AN["Analyser<br/>PySpark"]
    AN --> RES
    RES --> VI["Viewer<br/>PHP"]
```

| Component | Language | Location in repo | Runs | More |
|---|---|---|---|---|
| thorny | Go | `thorny/cmd`, `thorny/internal` | on every sensor, permanently | [Go application](thorny/go-application.md) |
| gotrace | Go | separate repo (gitlab.git.nrw) | on every sensor, permanently | [Sensor](thorny/index.md) |
| Deploy scripts | Bash | `thorny/deploy` | on every sensor, at boot and via cron | [Deploy scripts](thorny/scripts/index.md) |
| Terraform | HCL | `thorny/deploy/aws-spot-one-time` | on the operator's machine | [Deployment](../../administration/thorny/aws-spot-terraform.md) |
| Analyser | Python, PySpark | `analyser/` | once per night | [Analyser](analyser/index.md) |
| Viewer | PHP | `viewer/` | web server | [Viewer](viewer.md) |

## Sensor

A sensor is an Ubuntu VM with a public IPv4 address that accepts all incoming traffic. It is a **telescope**, because gotrace records every packet, and a **honeypot** at the same time, because thorny responds on SSH (22), Telnet (23), SMTP (25) and LDAP (389). Both start a new file every 10 minutes, and a cron job uploads completed files to the bucket. Sensors run as AWS spot instances. When AWS announces an interruption, the sensor uploads everything within the remaining 2 minutes.

Details: [Sensor](thorny/index.md), [Go application](thorny/go-application.md), [Deploy scripts](thorny/scripts/index.md).

## Analyser

Every night, the analyser evaluates the previous UTC day. It maps source IPs to known scanners, rates how deeply they interacted with the protocols and writes a daily file. A second workflow combines the daily files into time windows (7, 31 and 365 days, plus all time).

Details: [Analyser](analyser/index.md).

## Viewer

The viewer is a PHP website without a database. It reads the aggregated results and shows each scanner group as a card ("Scanner Quartett").

Details: [Viewer](viewer.md).

## Versioning

All components share one version: a Git tag `vX.Y.Z` and the GitHub release built from it.

- A sensor always runs with exactly one tag. At boot, it loads the deploy scripts from this tag and, via the matching release, the thorny binary and its config. A reboot therefore brings back the same state, even if `main` has changed in the meantime. Only gotrace is not versioned; it always comes from the `main` build of its own repo.
- The analyser is installed from the release of a tag (source, install script) and stays on that version until it is upgraded. zdns is not part of the release; the administrator chooses and installs it.

How a release is created is described under [Creating a release](../release.md).

## Origin

thorny comes from earlier work by Juri Hoesselbarth (Go module `github.com/juriroemer/thorny`) and was developed further for continuous operation in the cloud. The deploy scripts are based on [CAIDA cloudtelescope-public](https://github.com/CAIDA/cloudtelescope-public).
