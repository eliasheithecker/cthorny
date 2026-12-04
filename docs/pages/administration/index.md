# Administration

This part is for everyone running cthorny: setting up the sensors, the analyser server and the viewer, keeping them running and upgrading them. Working on the code is described under [Developer](../developer/index.md).

Everything is deployed from a **release**: a Git tag `vX.Y.Z` with one GitHub release that contains the artifacts and install scripts of all components (see [Creating a release](../developer/release.md)). Use the same release for all components.

| Component | Runs on | Method | Guide |
|---|---|---|---|
| **thorny** (sensors) | AWS spot instances | one spot instance via AWS CLI: proof of concept, troubleshooting | [AWS Spot (CLI)](thorny/aws-spot-cli.md) |
| | | spot instances via Terraform: any number of sensors in any regions | [AWS Spot one-time (Terraform)](thorny/aws-spot-terraform.md) |
| | | interrupted sensors replaced twice a day by a systemd timer | [Automatic replenishment](thorny/replenish.md) |
| **Analyser** | one Ubuntu 24.04 server, without Docker | `install-analyser.sh` from the release, runs nightly as a systemd timer | [Analyser](analyser.md) |
| **Viewer** | one Ubuntu 24.04 server, without Docker (can be the analyser server) | `install-viewer.sh` from the release: an nginx site with PHP-FPM, plain HTTP | [Viewer](viewer.md) |

!!! tip "New here?"
    The [Minimal setup deployment](minimal-setup.md) is a step-by-step tutorial: one S3 storage with three buckets, one Ubuntu server for Terraform, analyser and viewer, and one AWS account for the sensors.

What needs to be set up beforehand (AWS permissions, S3, VMs, tools) is described under [Requirements](requirements.md).

```mermaid
flowchart LR
    REL["GitHub release vX.Y.Z"]
    REL -->|"thorny_version / THORNY_VERSION"| SEN["Sensors<br/>(AWS Spot)"]
    REL -->|install-analyser.sh| AN["Analyser server<br/>(Ubuntu 24.04)"]
    SEN -->|every 10 min| RAW[("S3: raw")]
    RAW -->|nightly| AN
    AN --> RES[("S3: daily, aggregated")]
    REL -->|install-viewer.sh| V["Viewer<br/>(nginx + PHP-FPM)"]
    RES --> V
```

## thorny

All methods for thorny go through the same [bootstrap chain](thorny/index.md#bootstrap-chain). They differ in who launches the VM. Both AWS methods load scripts and binary from the release of a Git tag. For testing the deploy scripts without the cloud, there is the [local test](../developer/thorny-local.md) in Docker (Developer), which uses the working copy instead.

```mermaid
flowchart LR
    subgraph start["Who launches?"]
        DC["docker compose<br/>(local test)"]
        CLI["aws ec2 run-instances"]
        TF["terraform apply"]
    end
    DC -->|"file://, working copy"| ST[startup.sh]
    CLI -->|"user data, Git tag"| ST
    TF -->|"user data, Git tag"| ST
    ST --> SEN["Sensor<br/>thorny, gotrace, upload"]
    SEN --> S3[("S3Mock / S3")]
```
