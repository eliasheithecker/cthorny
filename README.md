> [!NOTE]
> Experimental and work in progress – things may still change.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="./assets/cthorny-logo-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="./assets/cthorny-logo-light.svg">
    <img alt="cthorny" src="./assets/cthorny-logo-light.svg" width="360">
  </picture>
</p>

<h3 align="center">
  📖 <a href="https://eliasheithecker.github.io/cthorny/">Read the documentation</a>
</h3>

# cthorny (continuously thorny)

cthorny observes how Internet scanners behave, with a focus on **research scanners** such as Censys, Shodan or driftnet: Which protocols do they speak, how deeply do they interact, and which IPs do they come from?

To find out, cthorny runs sensors permanently on AWS spot instances in many regions. Each sensor is both a **telescope** that records every incoming packet and a **honeypot** that answers on SSH, Telnet, SMTP and LDAP and logs what the client does. The sensors upload their data to S3 every 10 minutes. Every night, the analyser maps the source IPs to known scanners and rates their interaction depth, and the viewer shows the results as one card per scanner group.

| Component | Language | What it does |
|---|---|---|
| [`thorny/`](thorny/) | Go, Bash, Terraform | Honeypot (SSH, Telnet, SMTP, LDAP) plus deploy scripts that turn a cloud VM into a sensor |
| [`analyser/`](analyser/) | Python, PySpark | Nightly analysis: maps source IPs to scanners and aggregates them into time windows |
| [`viewer/`](viewer/) | PHP | Website ("Scanner Quartett") that shows the results as one card per scanner group |
| [`docs/`](docs/) | MkDocs | Technical documentation |

## Quick start

Follow the **[Minimal setup deployment](https://eliasheithecker.github.io/cthorny/administration/minimal-setup/)** tutorial ([source](docs/pages/administration/minimal-setup.md)). It walks through a complete deployment from scratch: one S3 storage, one Ubuntu 24.04 server for Terraform, the analyser and the viewer, and one AWS account for the sensors.

Releases (`vX.Y.Z`) contain all components and one install script per component: `install-analyser.sh` for a nightly analyser and `install-viewer.sh` for the website, both on Ubuntu 24.04.

## Documentation

Online: **<https://eliasheithecker.github.io/cthorny/>**

Locally:

```bash
make -C docs      # http://localhost:8000
```

The docs are split by audience:

- **Developer:** architecture, local development, pipelines (CI, release), creating a release
- **Administration:** requirements, installing and running thorny (AWS CLI, Terraform), the analyser and the viewer
- **Reference:** data formats, files on the sensor

## Acknowledgements

cthorny was created as a student research internship (*Forschungspraktikum*) in cooperation with the University of Münster.

cthorny builds on two existing projects:

- **thorny** by Juri Hoesselbarth ([juriroemer/thorny](https://github.com/juriroemer/thorny)): the original honeypot, developed further here for continuous operation in the cloud.
- **CAIDA cloud telescope** ([CAIDA/cloudtelescope-public](https://github.com/CAIDA/cloudtelescope-public)): the deploy scripts (bootstrap, upload, spot interruption handling) are based on its `scripts/`.

## License

[MIT](LICENSE)
