# Pipelines

Two GitHub Actions workflows live in `.github/workflows/`:

| Workflow | Trigger | What it does |
|---|---|---|
| [`ci.yml`](#ci) | every push to a branch, every pull request, called by `release.yml` | lint, test, build and pack thorny, the analyser, the viewer and the docs |
| [`release.yml`](release.md#what-the-action-does) | pushing a tag `v*` | runs `ci.yml` with the tag, publishes the packed assets as one GitHub release and the docs to [GitHub Pages](#docs-pages) |

```mermaid
flowchart LR
    P[git push branch] --> CI[ci.yml]
    T[git push tag v*] --> R[release.yml]
    R -->|workflow_call| CI
    R --> REL[(GitHub release)]
    R --> GP[(GitHub Pages)]
```

## CI {#ci}

`ci.yml` has one job per component. The jobs run in parallel and independently, so a failure in one component does not hide the results of the others.

| Job | Step | Command | Fails when |
|---|---|---|---|
| **thorny** | format | `gofmt -l .` | a file is not formatted with `gofmt` |
| | vet | `go vet ./...` | suspicious constructs |
| | lint | [golangci-lint](https://golangci-lint.run/) v2, standard linters (errcheck, govet, ineffassign, staticcheck, unused), config `thorny/.golangci.yml` | any finding |
| | test | `go test ./...` | a test fails |
| | build | `make release` | the static Linux binaries for amd64/arm64 do not build |
| | shell | `shellcheck --severity=warning` on `deploy/**/*.sh` | warnings or errors in the deploy scripts |
| | Terraform | `terraform fmt -check`, `terraform init -backend=false`, `terraform validate` in `deploy/aws-spot-one-time` | unformatted or invalid Terraform |
| | package | `thorny-terraform.tar.gz` from the tracked files of `deploy/aws-spot-one-time` | the folder cannot be packed or the tag cannot be set |
| **analyser** | lint | [ruff](https://docs.astral.sh/ruff/) `check`, rules in `[tool.ruff]` of `analyser/pyproject.toml` | any finding |
| | import check | `python src/main.py --help` | a module cannot be imported (dependency missing, syntax error) |
| | test | `python -m unittest discover -s src` | a test fails (no tests found is fine) |
| | shell | `shellcheck --severity=warning` on `scripts/*.sh` and `deploy/*.sh` | warnings or errors |
| | install script | `bash deploy/install-analyser.sh -h` | the script does not even start |
| | package | `analyser.tar.gz`, `install-analyser.sh`, config template | packing fails |
| **viewer** | composer | `composer validate --strict`, `composer install` | `composer.lock` out of sync with `composer.json`, or dependencies not installable with PHP 8.4 |
| | syntax | `make lint` (`php -l` on all PHP files) | syntax errors |
| | shell | `shellcheck --severity=warning deploy/*.sh` | warnings or errors |
| | install script | `bash deploy/install-viewer.sh -h` | the script does not even start |
| | package | `viewer.tar.gz` (`composer install --no-dev`, logos), `install-viewer.sh`, config template | packing fails |
| **docs** | build | `make -C docs build` (`mkdocs build --strict`) | broken links, missing pages in the nav, warnings |

The analyser job uses Python 3.13 and Java 21, the viewer job PHP 8.4: the same versions as an installation on Debian 13. `viewer/composer.json` pins the platform to PHP 8.3 (`config.platform.php`), the oldest supported PHP, so `composer update` never locks packages that need a newer PHP.

Every run packs the release assets into `<component>/dist/`, with the placeholder version `v0.0.0-dev`. So anything a release could fail on already fails in the pull request. Only when `release.yml` calls `ci.yml` with a tag (input `tag`) are the assets built with that version and uploaded as artifacts.

Tag pushes do not start `ci.yml` directly (`branches: ["**"]`); `release.yml` calls it instead, so the checks run once per tag.

### Running the checks locally

| Component | Command | Needs |
|---|---|---|
| thorny | `make -C thorny lint test release` | Go, golangci-lint, shellcheck, terraform |
| analyser | `make -C analyser lint test` | Python 3.11 to 3.13 (the Makefile uses `python3.12`, override with `SYSTEM_PYTHON=`), shellcheck (ruff is installed into `analyser/.venv`) |
| viewer | `make -C viewer lint` | PHP (otherwise Docker), shellcheck optional |
| docs | `make -C docs build` | Python 3 |

Installation of the tools: [Local development → Tools](local.md#tools).

### Exceptions to the lint rules

Every exception is documented in the config file where it is made:

| Where | Rule | Why |
|---|---|---|
| analyser, `__init__.py` | ruff `F401` (unused import) | the packages re-export their steps and helpers (`from .x import y`) |
| analyser | ruff `E712` (comparison to `True`) | PySpark: `F.col("x") == True` builds a column expression; `is True` does not work there |

## Docs Pages {#docs-pages}

The docs are only published with a release. The `docs` job of `ci.yml` builds the site with `make -C docs build` on every push; called by `release.yml` it builds it with the tag and uploads it (kept for one day). After the GitHub release exists, the `pages` job of `release.yml` deploys it. GitHub Pages therefore always shows the docs of the latest release, also for pre-releases.

The header shows which docs these are: below the GitHub link stands the release tag, e.g. `v0.2.0`, or *development version* for local builds and CI builds of branches. The tag comes from the environment variable `CTHORNY_VERSION` (`extra.cthorny_version` in `docs/mkdocs.yml`, shown by `docs/overrides/partials/source.html`), e.g. `CTHORNY_VERSION=v0.2.0 make -C docs run`. The stars, forks and latest release that Material would otherwise load from GitHub are not shown there, so the tag cannot be confused with the latest release on GitHub.

One-time setup in the repo:

- *Settings → Pages → Build and deployment → Source: "GitHub Actions"*,
- *Settings → Environments → github-pages → Deployment branches and tags*: add the tag rule `v*`. By default only the default branch may deploy to Pages, so the `pages` job would fail for a tag.
