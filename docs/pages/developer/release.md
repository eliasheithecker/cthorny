# Creating a release

All components are released together: **one Git tag** `vX.Y.Z` produces **one GitHub release** that holds the artifacts of every component and one install script per component. Sensors, the analyser and the viewer are deployed from such a release.

The [local test](thorny-local.md) and `make -C analyser run` do not need a release. They use the working copy.

## What a tag pins down

```mermaid
flowchart LR
    C[Commit] -->|git tag v0.2.0| T[Tag]
    T -->|"GitHub Action release.yml"| R["Release v0.2.0<br/>thorny-linux-*, aws-config.yaml<br/>analyser.tar.gz<br/>install-analyser.sh, …"]
    T --> RAW["raw.githubusercontent.com<br/>…/v0.2.0/thorny/deploy/*.sh"]
    R & RAW -->|startup.sh| S[Sensor]
    R -->|install-analyser.sh| A[Analyser server]
```

Asset names carry no version, because the tag is already part of the download URL `https://github.com/eliasheithecker/cthorny/releases/download/<tag>/<asset>`. Every release therefore has the same file names, and scripts only need the tag.

| Component | Asset | Used by |
|---|---|---|
| thorny | `thorny-linux-amd64`, `thorny-linux-arm64` | `startup.sh` on the sensor |
| | `aws-config.yaml` | `startup.sh` (thorny config for the sensor) |
| | deploy scripts | not an asset: loaded from the repo at the tag (`raw.githubusercontent.com/…/<tag>/thorny/deploy/…`) |
| | `thorny-terraform.tar.gz` | the administrator: the Terraform folder `deploy/aws-spot-one-time` (with `teardown-all.sh`, `replenish.sh`), `thorny_version` in `terraform.tfvars.example` set to the tag; see [Terraform → Prepare the folder](../administration/thorny/aws-spot-terraform.md#folder) |
| analyser | `install-analyser.sh` | the administrator, see [Install → Analyser](../administration/analyser.md) |
| | `analyser-config.example.yaml` | template for the analyser's `config.yaml`, matches the code of this tag |
| | `analyser.tar.gz` | `install-analyser.sh` (source, editorial lists, `pyproject.toml` with the tag as version) |
| viewer | `install-viewer.sh` | the administrator, see [Install → Viewer](../administration/viewer.md) |
| | `viewer-config.example.yaml` | template for the viewer's `config.yaml` |
| | `viewer.tar.gz` | `install-viewer.sh` (ready to run: source, `vendor/` without dev packages, logos in `public/assets/`) |

Only gotrace (sensor) is not versioned; it always comes from the `main` build of its own repo.

## Pushing a tag

```bash
git push                        # the commit must be on GitHub, and CI must be green
git tag v0.2.0                  # on the commit to be deployed
git push origin v0.2.0          # starts the action "release"
```

| Tag | Release | Example |
|---|---|---|
| `vX.Y.Z` | regular release | `v0.2.0` |
| with suffix | pre-release, works the same way | `v0.2.0-rc.1` |

The version in `analyser/pyproject.toml` does not need to be bumped: the action writes the tag into the packaged `pyproject.toml` (`v0.2.0-rc.1` → `0.2.0-rc.1`, which pip normalises to `0.2.0rc1`).

**Before tagging**, check whether the config structure of the analyser or the viewer changed (keys added, renamed or removed). The analyser rejects unknown keys, and the viewer fails on a config that does not fit, so administrators must adapt their `config.yaml`. Keep `analyser/config.example.yaml` and `viewer/config.example.yaml` up to date and mention the change in the release notes.

Tags before the shared release were named `thorny-vX.Y.Z` (only thorny). Their releases stay as they are; Terraform still accepts these tags.

## What the action does

Pushing a tag `v*` starts `.github/workflows/release.yml`:

```mermaid
flowchart LR
    CI["ci<br/>(ci.yml, tag as input)"] --> P[publish] --> D[pages]
```

1. **ci:** runs the complete [CI](pipelines.md#ci) with the tag as input: lint, tests, builds and packing of thorny, analyser, viewer and the docs. These are the same steps as on every push, only with the tag as version; at the end each component job uploads its assets:
    - **thorny:** static Linux binaries (`CGO_ENABLED=0`) for amd64 and arm64, `cmd/aws-config.yaml`, and `thorny-terraform.tar.gz` (the tracked files of `deploy/aws-spot-one-time`, the tag as `thorny_version` in its `terraform.tfvars.example`),
    - **analyser:** `analyser.tar.gz` (all tracked files of `analyser/` via `git archive`, without entries marked `export-ignore` in `analyser/.gitattributes`, version from the tag), `install-analyser.sh` with the tag as its default version, `config.example.yaml` as `analyser-config.example.yaml`; zdns is not part of the release, the administrator provides it ([Analyser → zdns](../administration/analyser.md#zdns)),
    - **viewer:** `viewer.tar.gz` (all tracked files of `viewer/`, `composer install --no-dev` with PHP 8.3, the PHP of Ubuntu 24.04, and the logos from `make assets` in `public/assets/`), `install-viewer.sh` with the tag as its default version, `config.example.yaml` as `viewer-config.example.yaml`,
    - **docs:** the site with the tag below the GitHub link in the header.
2. **publish:** collects the assets of all components and runs `gh release create`. The release notes contain a table of the install scripts plus the notes GitHub generates from the commits. Tags with a suffix are marked as pre-release.
3. **pages:** deploys the docs of this tag to GitHub Pages, see [Pipelines → Docs Pages](pipelines.md#docs-pages).

If a step fails, no release is created. The tag still exists, though. After fixing the problem, create a new tag, see below.

A further component gets a job in `ci.yml` that packs its own prefixed assets (`<component>.tar.gz`, `install-<component>.sh`, `<component>-config.example.yaml`) into `<component>/dist/` and uploads them as artifact `assets-<component>` with `if: inputs.tag`.

## Verify {#verify}

After a few minutes the release appears in the repo under *Releases*. Four requests show whether sensors, analyser and viewer can load everything:

```bash
V=v0.2.0
curl -sL -o /dev/null -w "%{http_code}\n" https://raw.githubusercontent.com/eliasheithecker/cthorny/$V/thorny/deploy/startup.sh
curl -sL -o /dev/null -w "%{http_code}\n" https://github.com/eliasheithecker/cthorny/releases/download/$V/thorny-linux-amd64
curl -sL -o /dev/null -w "%{http_code}\n" https://github.com/eliasheithecker/cthorny/releases/download/$V/install-analyser.sh
curl -sL -o /dev/null -w "%{http_code}\n" https://github.com/eliasheithecker/cthorny/releases/download/$V/install-viewer.sh
```

All four commands must print `200`.

## Do not move tags

!!! warning "A tag is immutable"
    If sensors or analysers are already running with a tag, do not delete or re-set it. Otherwise, a sensor loads a different state after a reboot than before, and the same tag in `descriptor.txt` stands for two different states. For fixes, create a new tag, e.g. `v0.2.1`.

The tag is recorded in the descriptor of every sensor lifecycle (`"version":"v0.2.0"`). This makes it possible to trace, for all data in the bucket, which state produced it.
