# Creating a release

At boot, cloud sensors load everything from **one Git tag**: the deploy scripts directly from the repo, and the thorny binary including its config from the GitHub release for that tag. A new tag is therefore required before the first deployment and after every change to thorny or the deploy scripts.

The [local test](thorny/local.md) does not need a release. There, scripts and binary come from the working copy (`make -C thorny release`).

## What a tag pins down

```mermaid
flowchart LR
    C[Commit] -->|git tag thorny-v0.1.0| T[Tag]
    T -->|GitHub Action| R["Release<br/>thorny-linux-amd64/arm64<br/>aws-config.yaml"]
    T --> RAW["raw.githubusercontent.com<br/>…/thorny-v0.1.0/thorny/deploy/*.sh"]
    R & RAW -->|startup.sh| S[Sensor]
```

| What | From | URL |
|---|---|---|
| Deploy scripts (`startup.sh`, `upload.sh`, …) | repo at the state of the tag | `raw.githubusercontent.com/eliasheithecker/cthorny/<tag>/thorny/deploy/…` |
| thorny binary, sensor config | release for the tag | `github.com/eliasheithecker/cthorny/releases/download/<tag>/…` |
| gotrace | `main` build of the gotrace repo | **not** versioned |

A sensor therefore always runs with exactly one state. A reboot or `redeploy` loads the same state again, even if `main` has changed in the meantime. A new version only becomes active when the sensor starts with the new tag; with Terraform via `thorny_version` (this replaces the instances, see [Terraform](thorny/aws-spot-terraform.md#new-thorny-version)).

## Pushing a tag

```bash
git push                                  # the commit must be on GitHub
git tag thorny-v0.1.0                     # on the commit to be deployed
git push origin thorny-v0.1.0             # starts the action "thorny release"
```

Tags for thorny are named `thorny-vX.Y.Z`. The prefix separates them from future releases of other components in the repo.

| Tag | Release | Example |
|---|---|---|
| `thorny-vX.Y.Z` | regular release | `thorny-v0.1.0` |
| with suffix | pre-release, works the same way | `thorny-v0.2.0-rc.1` |

## What the action does

Pushing a tag `thorny-v*` starts `.github/workflows/thorny-release.yml`:

1. **Test:** `go test ./...` in `thorny/`
2. **Build:** `make release` builds static Linux binaries (`CGO_ENABLED=0`) for amd64 and arm64 into `thorny/dist/` and copies `cmd/aws-config.yaml` alongside.
3. **Check scripts:** `bash -n` on all scripts in `deploy/` and `deploy/services/`, i.e. only a syntax check
4. **Publish:** `gh release create` with `thorny-linux-amd64`, `thorny-linux-arm64` and `aws-config.yaml`. GitHub generates the release notes from the commits. Tags with a suffix are marked as pre-release.

If a step fails, no release is created. The tag still exists, though. After fixing the problem, create a new tag, see below.

## Verify {#verify}

After 1–2 minutes the release appears in the repo under *Releases*. Two requests show whether a sensor can load everything:

```bash
V=thorny-v0.1.0
curl -sL -o /dev/null -w "%{http_code}\n" https://raw.githubusercontent.com/eliasheithecker/cthorny/$V/thorny/deploy/startup.sh
curl -sL -o /dev/null -w "%{http_code}\n" https://github.com/eliasheithecker/cthorny/releases/download/$V/thorny-linux-amd64
```

Both commands must print `200`.

## Do not move tags

!!! warning "A tag is immutable"
    If sensors are already running with a tag, do not delete or re-set it. Otherwise, sensors load a different state after a reboot than before, and the same tag in `descriptor.txt` stands for two different states. For fixes, create a new tag, e.g. `thorny-v0.1.1`.

The tag is recorded in the descriptor of every lifecycle (`"version":"thorny-v0.1.0"`). This makes it possible to trace, for all data in the bucket, which state produced it.
