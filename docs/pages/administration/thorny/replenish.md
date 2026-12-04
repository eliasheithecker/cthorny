# Automatic replenishment

Spot sensors are **one-time** instances: when AWS reclaims one, it is terminated and AWS does not launch a replacement. Only the next `terraform apply` creates a new sensor in its place (see [Terraform → Replenish interrupted sensors](aws-spot-terraform.md#replenish)). Doing that by hand every day is easy to forget, so `replenish.sh` does it **twice a day** from a systemd timer.

The script does not simply run `terraform apply -auto-approve`. That would also apply changes that terminate *running* sensors without a [teardown](aws-spot-terraform.md#teardown-before-terminating), and their last data window would be lost. Instead, it applies a plan only if it does nothing but create sensors, and leaves everything else to a human.

## What the script does {#rules}

```mermaid
flowchart TD
    P["terraform plan"] --> N{changes?}
    N -->|no| OK0["exit 0: all sensors running"]
    N -->|yes| C{"only create of<br/>aws_instance.sensor[…]?"}
    C -->|yes| A["apply the plan"] --> OK1["exit 0"]
    C -->|no| E3["apply nothing, exit 3"]
```

| The plan contains | Example | The script |
|---|---|---|
| nothing | all sensors running | does nothing, exit 0 |
| only `will be created` for sensors | a sensor was interrupted; `instances` was raised in `terraform.tfvars` | applies, exit 0 |
| anything else: `must be replaced`, `will be destroyed`, `updated in-place`, security groups, key pairs | new `thorny_version`, AZ order shifted, `instances` lowered, new region, new SSH key | applies nothing, lists the changes, exit 3 |
| an error | `InsufficientInstanceCapacity`, expired AWS keys | exit 1; the next run tries again |

Exit code 3 marks the systemd unit as failed. It means: run `terraform plan` yourself, read it ([Read the plan before applying it](aws-spot-terraform.md#read-the-plan)), do the teardown where needed and apply by hand. Until then the script replaces **no** sensors, so do it soon.

!!! info "Interrupted sensors need no teardown"
    When AWS interrupts a sensor, `spot-watch.sh` has already uploaded its data and written `termination.txt` before the instance was terminated. Creating the replacement is therefore always safe.

## Where it runs {#where}

The timer runs on a Linux server with systemd, e.g. the [analyser server](../analyser.md). Because the Terraform state is a local file and must only be used from **one** machine (see [Terraform → State](aws-spot-terraform.md#state)), this server becomes the place for **all** Terraform work: plans, changes, `teardown-all.sh` and `destroy` happen there from now on.

| Needed on the server | Why |
|---|---|
| Terraform ≥ 1.6 ([installation](https://developer.hashicorp.com/terraform/install)), `jq` ([installation](https://jqlang.org/download/)) | plan, apply, reading the plan |
| Terraform folder of the release | `thorny-terraform.tar.gz`: the Terraform code, `replenish.sh`, `teardown-all.sh`; no repo clone needed |
| `terraform.tfvars` and `terraform.tfstate` | moved from the operator workstation |
| AWS profile `cthorny-ec2` (or `aws_profile`) of the user | the provider reads `~/.aws/credentials` of the user the timer runs as |
| SSH key of the sensors (optional) | only for `teardown-all.sh` |

## Setup {#setup}

**1. Install the tools.** On Debian 13 (or Ubuntu), Terraform from the HashiCorp repository (other systems: [Terraform](https://developer.hashicorp.com/terraform/install), [jq](https://jqlang.org/download/)):

```bash
sudo apt-get install -y jq gnupg curl
curl -fsSL https://apt.releases.hashicorp.com/gpg | sudo gpg --dearmor -o /usr/share/keyrings/hashicorp.gpg
echo "deb [signed-by=/usr/share/keyrings/hashicorp.gpg] https://apt.releases.hashicorp.com $(. /etc/os-release && echo "$VERSION_CODENAME") main" \
  | sudo tee /etc/apt/sources.list.d/hashicorp.list
sudo apt-get update && sudo apt-get install -y terraform
```

**2. Download the Terraform folder** of the deployed release, as the user the timer will run as (not root). The release contains it as `thorny-terraform.tar.gz`; its `terraform.tfvars.example` already has `thorny_version` set to this release.

```bash
V=v0.2.0
mkdir -p ~/cthorny-terraform
curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/$V/thorny-terraform.tar.gz \
  | tar -xz -C ~/cthorny-terraform
```

**3. AWS credentials** for this user, the same keys as on the workstation:

```bash
mkdir -p ~/.aws && chmod 700 ~/.aws
cat >> ~/.aws/credentials <<'EOF'
[cthorny-ec2]
aws_access_key_id = AKIA...
aws_secret_access_key = ...
EOF
chmod 600 ~/.aws/credentials
```

**4. Move state and variables** from the workstation. Before that, make sure no `terraform apply` is running there.

```bash
# on the workstation
cd thorny/deploy/aws-spot-one-time
scp terraform.tfvars terraform.tfstate <server>:cthorny-terraform/
```

**5. Check** on the server that Terraform sees the same sensors (`No changes`, or only sensors to be created):

```bash
cd ~/cthorny-terraform
chmod 600 terraform.tfvars terraform.tfstate
terraform init
terraform plan
```

Then **remove state and variables from the workstation** (keep an encrypted backup only), so that nobody works with an outdated state by accident.

**6. Install the timer** (06:00 and 18:00 UTC, as the user who calls `sudo`, or `--user <name>`):

```bash
./replenish.sh --dry-run                # shows what the next run would do
sudo ./replenish.sh --install-timer
```

## Operation {#operation}

| Task | Command |
|---|---|
| next runs | `systemctl list-timers cthorny-replenish.timer` |
| logs | `journalctl -u cthorny-replenish` |
| failed runs (exit 1 or 3) | `systemctl status cthorny-replenish.service` |
| run now | `sudo systemctl start cthorny-replenish.service` |
| what would happen | `./replenish.sh --dry-run` |
| change times | edit `OnCalendar=` in `/etc/systemd/system/cthorny-replenish.timer`, then `sudo systemctl daemon-reload` |
| pause or remove the timer | see [Stopping](#stop) |

If the server was off at a scheduled time, systemd runs the missed run after the next boot (`Persistent=true`).

**Manual changes** (new `thorny_version`, more regions, teardown) are made on the server as described under [Terraform](aws-spot-terraform.md#changes). They do not conflict with the timer: Terraform locks the state. Planned replacements are best done right after a timer run.

**Updating the Terraform code** to a new release: extract its `thorny-terraform.tar.gz` over the folder. The archive contains only code and templates, so `terraform.tfvars`, `terraform.tfstate` and `.terraform/` are kept. Then raise `thorny_version` in `terraform.tfvars` and follow [New thorny version](aws-spot-terraform.md#new-thorny-version); until you do, every timer run stops at exit 3 as described above.

```bash
V=v0.3.0
curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/$V/thorny-terraform.tar.gz \
  | tar -xz -C ~/cthorny-terraform
cd ~/cthorny-terraform && terraform init    # only needed if the provider version changed
```

## Stopping {#stop}

Stop the timer **before** you tear down sensors with `terraform destroy`: afterwards every sensor in `terraform.tfvars` is missing from the state, so the next plan only contains `will be created`, and the timer would launch all sensors again.

Pause (interrupted sensors are no longer replaced):

```bash
sudo systemctl disable --now cthorny-replenish.timer
```

Resume with `sudo systemctl enable --now cthorny-replenish.timer`. Remove it completely:

```bash
sudo systemctl disable --now cthorny-replenish.timer
sudo rm /etc/systemd/system/cthorny-replenish.service /etc/systemd/system/cthorny-replenish.timer
sudo systemctl daemon-reload
```

The Terraform folder with `terraform.tfstate` stays; it is still the record of the running sensors.

## Example output

```text
Plan: 1 to add, 0 to change, 0 to destroy.
…
aws_instance.sensor["us-east-1-1"]: Creation complete after 14s
Apply complete! Resources: 1 added, 0 changed, 0 destroyed.
```

With other changes in the plan:

```text
The plan contains changes that are not applied automatically:
    delete,create	aws_instance.sensor["eu-central-1-1"]
Run 'terraform plan' in /home/ops/cthorny-terraform, check it and apply by hand (teardown first for replaced or destroyed sensors).
```
