# Pipelines

Three GitHub Actions workflows live in `.github/workflows/`:

| Workflow | Trigger | What it does |
|---|---|---|
| [`ci.yml`](#ci) | every push to a branch, every pull request, called by `release.yml` | lint, test and build thorny, the analyser, the viewer and the docs |
| [`release.yml`](release.md#what-the-action-does) | pushing a tag `v*` | runs `ci.yml`, builds all components, publishes one GitHub release |
| [`docs-pages.yml`](#docs-pages) | push to `main` that touches `docs/`, or by hand | builds the docs and publishes them to GitHub Pages |

```mermaid
flowchart LR
    P[git push branch] --> CI[ci.yml]
    T[git push tag v*] --> R[release.yml]
    R -->|workflow_call| CI
    R --> REL[(GitHub release)]
    M[push to main, docs/] --> D[docs-pages.yml] --> GP[(GitHub Pages)]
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
| **analyser** | lint | [ruff](https://docs.astral.sh/ruff/) `check`, rules in `[tool.ruff]` of `analyser/pyproject.toml` | any finding |
| | import check | `python src/main.py --help` | a module cannot be imported (dependency missing, syntax error) |
| | test | `python -m unittest discover -s src` | a test fails (no tests found is fine) |
| | shell | `shellcheck --severity=warning` on `scripts/*.sh` and `deploy/*.sh` | warnings or errors |
| | install script | `bash deploy/install-analyser.sh -h` | the script does not even start |
| **viewer** | composer | `composer validate --strict`, `composer install` | `composer.lock` out of sync with `composer.json`, or dependencies not installable with PHP 8.3 |
| | syntax | `make lint` (`php -l` on all PHP files) | syntax errors |
| | smoke test | config check of `install-viewer.sh`, then `php -S` with an unreachable bucket: a CSS file must be served, `/` must render the error page (500) | autoloading, config loading or templates broken |
| | shell | `shellcheck --severity=warning deploy/*.sh` | warnings or errors |
| | install script | `bash deploy/install-viewer.sh -h` | the script does not even start |
| **docs** | build | `make -C docs build` (`mkdocs build --strict`) | broken links, missing pages in the nav, warnings |

The analyser job uses Python 3.12 and Java 21, the viewer job PHP 8.3: the same versions as an installation on Ubuntu 24.04. `viewer/composer.json` pins the platform to PHP 8.3 (`config.platform.php`), so `composer update` never locks packages that need a newer PHP.

Tag pushes do not start `ci.yml` directly (`branches: ["**"]`); `release.yml` calls it instead, so the checks run once per tag.

### Running the checks locally

| Component | Command | Needs |
|---|---|---|
| thorny | `make -C thorny lint test release` | Go, golangci-lint, shellcheck, terraform |
| analyser | `make -C analyser lint test` | Python 3.12, shellcheck (ruff is installed into `analyser/.venv`) |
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

`docs-pages.yml` builds the site with `make -C docs build` and deploys it to GitHub Pages. It only runs for `main`; on other branches, the `docs` job of `ci.yml` checks the build without publishing it.

One-time setup in the repo: *Settings → Pages → Build and deployment → Source: "GitHub Actions"*.
