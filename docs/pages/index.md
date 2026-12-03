---
hide:
  - navigation
  - footer    # no "Next" link on the start page
---

<h1 class="cthorny-hero">
  <img src="assets/cthorny-logo-light.svg#only-light" alt="cthorny">
  <img src="assets/cthorny-logo-dark.svg#only-dark" alt="cthorny">
</h1>

**cthorny** (*continuously thorny*) observes how Internet scanners behave. Honeypot sensors run permanently in the cloud for this purpose. Their data ends up in S3 storage and is analysed every night. The focus is on **research scanners** such as Censys, Shodan or driftnet: Which protocols do they speak, how deeply do they interact, and which IPs do they come from?

```mermaid
flowchart LR
    I((Internet)) --> S["Sensors<br/>thorny + gotrace<br/>(AWS Spot)"]
    S -->|every 10 min| B[("S3<br/>pcaps + logs")]
    B -->|nightly| A["Analyser<br/>PySpark"]
    A --> R[("S3<br/>daily and<br/>window files")]
    R --> V["Viewer<br/>Scanner Quartett"]
```

## Components

<div class="grid cards" markdown>

-   :material-shield-bug-outline: **thorny**

    ---

    Honeypot written in Go. Responds on SSH (22), Telnet (23), SMTP (25) and LDAP (389) and logs every interaction as JSONL.

    [:octicons-arrow-right-24: Sensor](developer/architecture/thorny/index.md)

-   :material-cloud-upload-outline: **Administration**

    ---

    Installing and running cthorny from a release: Terraform launches the sensors in any AWS regions, an install script sets up the nightly analyser on an Ubuntu server.

    [:octicons-arrow-right-24: Administration](administration/index.md)

-   :material-chart-timeline-variant: **Analyser**

    ---

    Nightly analysis with PySpark. Maps source IPs to scanners, computes interaction levels and writes daily files and time windows (7, 31, 365 days, all time).

    [:octicons-arrow-right-24: Analyser](developer/architecture/analyser/index.md)

-   :material-cards-outline: **Viewer**

    ---

    PHP website ("Scanner Quartett") that shows the aggregated results as one card per scanner.

    [:octicons-arrow-right-24: Viewer](developer/architecture/viewer.md)

</div>

How the parts fit together is described under [Architecture](developer/architecture/index.md).

## Quick start

| I want to … | Command | More |
|---|---|---|
| deploy everything from scratch | step by step: S3, one server, AWS | [Minimal setup deployment](administration/minimal-setup.md) |
| launch sensors on AWS | `terraform apply` in `thorny/deploy/aws-spot-one-time` | [Terraform](administration/thorny/aws-spot-terraform.md) |
| run the analyser every night on a server | `sudo bash install-analyser.sh --config config.yaml --dir /opt/cthorny-analyser` | [Install → Analyser](administration/analyser.md) |
| analyse one day locally | `make -C analyser run ARGS="--date 2026-11-29"` | [Local development](developer/local.md) |
| publish the results on a server | `sudo bash install-viewer.sh --config config.yaml --dir /opt/cthorny-viewer` | [Install → Viewer](administration/viewer.md) |
| look at the results locally | `make -C viewer run` | [Viewer](developer/architecture/viewer.md#running-locally) |
| work on the code | `make -C thorny lint test`, `make -C analyser lint test`, `make -C viewer lint` | [Developer](developer/index.md) |

## Acknowledgements

cthorny was created as a student research internship (*Forschungspraktikum*) in cooperation with the University of Münster.

cthorny builds on two existing projects:

- **thorny** by Juri Hoesselbarth ([juriroemer/thorny](https://github.com/juriroemer/thorny)): the original honeypot, developed further here for continuous operation in the cloud.
- **CAIDA cloud telescope** ([CAIDA/cloudtelescope-public](https://github.com/CAIDA/cloudtelescope-public)): the deploy scripts (bootstrap, upload, spot interruption handling) are based on its `scripts/`.

## License

<div class="grid cards" markdown>

-   :material-scale-balance: **MIT License**

    ---

    cthorny is open source under the MIT License: free to use, modify and distribute, as long as the copyright and license notice are kept.

    [:octicons-arrow-right-24: Read the license on GitHub](https://github.com/eliasheithecker/cthorny/blob/main/LICENSE)

</div>
