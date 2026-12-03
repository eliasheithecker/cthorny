# Developer

This part is for everyone working on the code of cthorny. Running cthorny is described under [Administration](../administration/index.md).

| Page | Contents |
|---|---|
| [Architecture](architecture/index.md) | how sensors, analyser and viewer fit together, and how each of them works inside |
| [Local development](local.md) | tools, Makefile targets, the [thorny local test](thorny-local.md) in Docker |
| [Pipelines](pipelines.md) | CI on every push, release workflow, docs deployment |
| [Creating a release](release.md) | tagging a version and what ends up in the GitHub release |

## Repository layout

| Directory | Language | Contents |
|---|---|---|
| `thorny/` | Go, Bash, Terraform | honeypot (`cmd/`, `internal/`) and deploy scripts (`deploy/`) |
| `analyser/` | Python, PySpark | nightly analysis (`src/`), editorial lists (`editorial/`), install script (`deploy/`) |
| `viewer/` | PHP | website ("Scanner Quartett"), install script (`deploy/`) |
| `docs/` | MkDocs | this documentation (`pages/`) |
| `.github/workflows/` | YAML | [pipelines](pipelines.md) |
