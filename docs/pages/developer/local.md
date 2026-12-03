# Local development

Every component has a Makefile with the same targets. All commands run from the repo root.

| Component | Run | Test | Lint | More |
|---|---|---|---|---|
| thorny | `make -C thorny run-dev` | `make -C thorny test` | `make -C thorny lint` | [thorny local test](thorny-local.md) |
| analyser | `make -C analyser run ARGS="--date 2026-11-29"` | `make -C analyser test` | `make -C analyser lint` | [Analyser](architecture/analyser/index.md) |
| viewer | `make -C viewer run` | – | `make -C viewer lint` | [Viewer](architecture/viewer.md#running-locally) |
| docs | `make -C docs` (http://localhost:8000) | `make -C docs build` | – | – |

The same checks run in the [CI](pipelines.md#ci) on every push.

## Tools {#tools}

| Tool | Version | Needed for | Installation (macOS) |
|---|---|---|---|
| Go | per `thorny/go.mod` (1.26) | building and testing thorny | `brew install go` |
| golangci-lint | v2 | `make -C thorny lint` | `brew install golangci-lint` |
| shellcheck | – | `make -C thorny lint`, `make -C analyser lint` | `brew install shellcheck` |
| Terraform | ≥ 1.6 | `make -C thorny lint`, Terraform method | `brew tap hashicorp/tap && brew install hashicorp/tap/terraform` |
| Python | 3.11 or 3.12 for the analyser, 3 for the docs | analyser, docs | `brew install python@3.12` |
| Java | 17 or 21 | Spark (analyser) | `brew install openjdk@21` |
| AWS CLI | v2 | analyser (S3 transfers) | `brew install awscli` |
| zdns | – | analyser (rDNS) | `go install github.com/zmap/zdns/v2@latest` |
| tshark, mergecap | from Wireshark | analyser (pcap) | `brew install wireshark` |
| PHP, Composer | ≥ 8.2 (servers: 8.3), 2 | viewer; without them the viewer Makefile uses Docker (`php:8.4-cli`, `composer:2`) | `brew install php composer` |
| Docker with Compose | Compose ≥ 2.30 (`post_start`) | [thorny local test](thorny-local.md) | Docker Desktop |
| make, git | – | everything | Xcode command line tools |

ruff is not needed globally: `make -C analyser lint` installs it into `analyser/.venv`.

## Analyser config

The analyser reads `analyser/config.yaml` (template: `analyser/config.example.yaml`, not in Git because it contains keys). Another path can be set with `--config <file>` or the environment variable `ANALYSER_CONFIG`.
