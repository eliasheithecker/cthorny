# Creating a release

All components are released together: **one Git tag** `vX.Y.Z` produces **one GitHub release** that holds the artifacts of every component and one install script per component. Sensors, analyser servers and (later) the viewer are deployed from such a release.

The [local test](thorny-local.md) and `make -C analyser run` do not need a release. They use the working copy.

## What a tag pins down

```mermaid
flowchart LR
    C[Commit] -->|git tag v0.2.0| T[Tag]
    T -->|"GitHub Action release.yml"| R["Release v0.2.0<br/>thorny-linux-*, aws-config.yaml<br/>analyser.tar.gz, zdns-linux-*<br/>install-analyser.sh, …"]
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
| analyser | `install-analyser.sh` | the administrator, see [Install → Analyser](../administration/analyser.md) |
| | `analyser-config.example.yaml` | template for the analyser's `config.yaml`, matches the code of this tag |
| | `analyser.tar.gz` | `install-analyser.sh` (source, editorial lists, `pyproject.toml` with the tag as version) |
| | `zdns-linux-amd64`, `zdns-linux-arm64` | `install-analyser.sh` ([zdns](https://github.com/zmap/zdns), version pinned in `release.yml`) |
| all | `SHA256SUMS` | install scripts verify their downloads against it |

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

**Before tagging**, check whether the analyser's config structure changed (keys added, renamed or removed). The analyser rejects unknown keys, so administrators must adapt their `config.yaml` on upgrade. Keep `analyser/config.example.yaml` up to date and mention the change in the release notes.

Tags before the shared release were named `thorny-vX.Y.Z` (only thorny). Their releases stay as they are; Terraform still accepts these tags.

## What the action does

Pushing a tag `v*` starts `.github/workflows/release.yml`:

```mermaid
flowchart LR
    CI["ci<br/>(ci.yml)"] --> BT[build-thorny]
    CI --> BA[build-analyser]
    BT & BA --> P[publish]
```

1. **ci:** runs the complete [CI](pipelines.md#ci) (lint, tests, builds of thorny, analyser and docs). If anything fails, no release is created.
2. **build-thorny:** `make release` builds static Linux binaries (`CGO_ENABLED=0`) for amd64 and arm64 and copies `cmd/aws-config.yaml` alongside.
3. **build-analyser:**
    - packs all tracked files of `analyser/` with `git archive` into `analyser.tar.gz` (without entries marked `export-ignore` in `analyser/.gitattributes`) and sets the version from the tag,
    - writes the tag into `install-analyser.sh` as its default version,
    - publishes `config.example.yaml` as `analyser-config.example.yaml`,
    - builds zdns (`ZDNS_VERSION` at the top of `release.yml`) for amd64 and arm64.
4. **publish:** collects all artifacts, writes `SHA256SUMS` and runs `gh release create`. The release notes contain a table of the install scripts plus the notes GitHub generates from the commits. Tags with a suffix are marked as pre-release.

If a step fails, no release is created. The tag still exists, though. After fixing the problem, create a new tag, see below.

A further component (e.g. the viewer) is added as another `build-*` job with its own prefixed assets (`viewer.tar.gz`, `install-viewer.sh`, `viewer-config.example.yaml`) and an entry in `publish.needs`.

## Verify {#verify}

After a few minutes the release appears in the repo under *Releases*. Three requests show whether sensors and the analyser can load everything:

```bash
V=v0.2.0
curl -sL -o /dev/null -w "%{http_code}\n" https://raw.githubusercontent.com/eliasheithecker/cthorny/$V/thorny/deploy/startup.sh
curl -sL -o /dev/null -w "%{http_code}\n" https://github.com/eliasheithecker/cthorny/releases/download/$V/thorny-linux-amd64
curl -sL -o /dev/null -w "%{http_code}\n" https://github.com/eliasheithecker/cthorny/releases/download/$V/install-analyser.sh
```

All three commands must print `200`.

## Do not move tags

!!! warning "A tag is immutable"
    If sensors or analysers are already running with a tag, do not delete or re-set it. Otherwise, a sensor loads a different state after a reboot than before, and the same tag in `descriptor.txt` stands for two different states. For fixes, create a new tag, e.g. `v0.2.1`.

The tag is recorded in the descriptor of every sensor lifecycle (`"version":"v0.2.0"`). This makes it possible to trace, for all data in the bucket, which state produced it.
