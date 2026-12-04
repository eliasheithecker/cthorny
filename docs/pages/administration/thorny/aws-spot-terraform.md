# AWS Spot one-time (Terraform)

The Terraform deployment in `thorny/deploy/aws-spot-one-time` launches any number of sensors as spot instances in any AWS regions. How many run in which region is defined in **one** variable:

```hcl
instances = {
  "eu-central-1" = 2
  "us-east-1"    = 1
}
```

Every sensor boots via the same [bootstrap chain](index.md#bootstrap-chain) as with the [CLI method](aws-spot-cli.md). This page describes what the operator has to do: for the first deployment, during operation, for changes and for tearing everything down.

!!! abstract "Summary"
    ```bash
    cd ~/cthorny-terraform                         # folder from the release (thorny-terraform.tar.gz) or the repo
    cp terraform.tfvars.example terraform.tfvars   # once, then fill in
    terraform init                                 # once
    terraform plan -out=sensors.tfplan             # check what will happen
    terraform apply sensors.tfplan                 # apply exactly this plan
    ./teardown-all.sh ~/.ssh/cthorny               # before every replacement or teardown
    ```

## What gets created

```mermaid
flowchart TB
    TF["terraform apply<br/>one state, one provider"] --> R1 & R2
    subgraph R1["eu-central-1 (default VPC)"]
        SG1["Security group<br/>cthorny-sensor"]
        KP1["Key pair<br/>cthorny-sensor"]
        I10["cthorny-eu-central-1-0<br/>eu-central-1a"]
        I11["cthorny-eu-central-1-1<br/>eu-central-1b"]
    end
    subgraph R2["us-east-1 (default VPC)"]
        SG2["Security group"]
        KP2["Key pair"]
        I20["cthorny-us-east-1-0<br/>us-east-1a"]
    end
```

| Resource | Count | Details |
|---|---|---|
| Security group `cthorny-sensor` | 1 per region | inbound everything (IPv4 and IPv6), outbound everything, in the default VPC |
| Key pair `cthorny-sensor` | 1 per region | imports `ssh_public_key` |
| EC2 instance `cthorny-<region>-<n>` | according to `instances` | spot (one-time, terminated on interruption), Ubuntu 22.04 amd64 (latest Canonical AMI), `t3.small`, 16 GiB gp3, IMDSv2 only |

- **One apply for all regions:** Since AWS provider v6, every resource has its own `region` argument. That is why **one** provider with **one** state is enough. Security group and key pair are only created in regions with at least one sensor.
- **AZs:** The sensors of a region are distributed round-robin across the AZs that offer the instance type (`-0` → first AZ, `-1` → second …). Without `subnet_id` the instance lands in the default subnet of that AZ and automatically gets a public IPv4. The AZ is passed to `startup.sh` as the region, so the S3 path contains `region=eu-central-1b`.
- **Tags:** `Owner=<IAM user>` and `Project=cthorny` are attached via `default_tags` to everything that is created, right at creation time.
- **User data:** from `userData.sh.tpl` in the same folder.

## First deployment

### 1. Check prerequisites

Everything required is listed under [Requirements](../requirements.md). Before the first run, tick off this list:

- [ ] Terraform ≥ 1.6, AWS CLI v2, jq and ssh are installed ([Operator workstation](../requirements.md#workstation))
- [ ] `aws sts get-caller-identity --profile cthorny-ec2` shows the IAM user ([Setting up the AWS CLI](../requirements.md#aws-cli))
- [ ] the bucket is reachable from the Internet, and there are dedicated keys for it ([S3 bucket](../requirements.md#s3))
- [ ] an SSH key exists, e.g. `~/.ssh/cthorny` and `~/.ssh/cthorny.pub` ([Operator workstation](../requirements.md#workstation))
- [ ] the release for the desired version exists, and both `curl` checks return `200` ([Creating a release](../../developer/release.md#verify))
- [ ] the desired regions are enabled in the account and have a default VPC ([Regions](../requirements.md#regions))

### 2. Prepare the folder {#folder}

All Terraform commands run in one folder. The state is stored there as well. Get the folder either from the release or from a clone of the repo:

=== "From the release (recommended)"

    Every release contains the folder as `thorny-terraform.tar.gz`, including `teardown-all.sh` and `replenish.sh`. Its `terraform.tfvars.example` already has `thorny_version` set to this release.

    ```bash
    V=v0.2.0
    mkdir -p ~/cthorny-terraform && cd ~/cthorny-terraform
    curl -fsSL https://github.com/eliasheithecker/cthorny/releases/download/$V/thorny-terraform.tar.gz | tar -xz
    terraform init
    ```

=== "From the repo"

    ```bash
    cd thorny/deploy/aws-spot-one-time
    terraform init
    ```

    Code and `thorny_version` can then drift apart: the code is whatever is checked out, the sensors boot the tag in `thorny_version`.

`init` downloads the AWS provider in the version from `.terraform.lock.hcl` into `.terraform/`. This is only needed once, and again after a change to `versions.tf`.

### 3. Fill in terraform.tfvars

```bash
cp terraform.tfvars.example terraform.tfvars
```

`terraform.tfvars` contains secrets and is excluded from the repo via `.gitignore`. The values in detail:

| Variable | Source | Example |
|---|---|---|
| `thorny_version` | tag of the release | `"v0.2.0"` |
| `instances` | your decision: which regions, how many sensors | `{ "eu-central-1" = 1, "us-east-1" = 2 }` |
| `ssh_public_key` | contents of `~/.ssh/cthorny.pub`, one line | `"ssh-ed25519 AAAA… cthorny"` |
| `s3_bucket` | name of the bucket, without `s3://` | `"thorny-data"` |
| `s3_endpoint` | full URL of the S3 endpoint | `"https://s3.example.org"` |
| `s3_access_key`, `s3_secret_key` | dedicated keys for the bucket | |
| `webhook_pw` | `openssl rand -hex 24` | |
| `owner` | your IAM username (`aws sts get-caller-identity`) | `"my-iam-user"` |

```hcl title="terraform.tfvars"
thorny_version = "v0.2.0"

instances = {
  "eu-central-1" = 1
  "us-east-1"    = 2
}

ssh_public_key = "ssh-ed25519 AAAA... cthorny"

s3_bucket     = "thorny-data"
s3_endpoint   = "https://s3.example.org"
s3_access_key = "…"
s3_secret_key = "…"
webhook_pw    = "…"

owner = "my-iam-user"
```

All other variables have suitable defaults, see [Variables](#variables). For the first test, **one** sensor in one region is enough.

### 4. Check the plan

```bash
terraform plan -out=sensors.tfplan
```

The plan shows what Terraform would do and changes nothing. With `-out` it is saved, so that `apply` later executes exactly this plan and nothing that has changed in the meantime.

For the first deployment, the end must read:

```text
Plan: <N> to add, 0 to change, 0 to destroy.
```

Here `N` = number of sensors + 2 × number of regions (security group and key pair). For the example above that is 3 + 2 × 2 = **7**.

It is also worth looking at:

- `availability_zone` of each instance, to make sure the sensors are distributed across the AZs
- `Changes to Outputs`, where `availability_zones` shows the AZs per region

If the plan aborts with an error, see [Troubleshooting](#troubleshooting).

### 5. Create

```bash
terraform apply sensors.tfplan
```

Terraform creates security groups and key pairs, then all instances in parallel. It waits until each instance is `running`. This usually takes one to two minutes. After that, each instance boots for about three more minutes until `startup.sh` has finished.

A saved plan can only be applied once. For every further change, start again with `plan -out`.

### 6. Check that all sensors are running {#check-sensors}

**Overview:**

```bash
terraform output sensors     # ID, AZ and public IP per sensor
terraform output ssh         # SSH command per sensor
```

**Boot log of all sensors**, about 3–5 minutes after the `apply`. Every sensor should report `We are operational`:

```bash
terraform output -json sensors | jq -r 'to_entries[] | "\(.key) \(.value.id) \(.value.az)"' |
while read -r name id az; do
  echo "== $name"
  aws ec2 get-console-output --profile cthorny-ec2 --region "${az%?}" --instance-id "$id" --latest --output text |
    grep -E "We are operational|ERROR|failed|aborting" | tail -n 3
done
```

`${az%?}` turns the AZ into the region (`eu-central-1a` → `eu-central-1`). The console log is sometimes only complete a few minutes later.

**Services via SSH:**

```bash
for ip in $(terraform output -json sensors | jq -r '.[].public_ip'); do
  echo "== $ip: $(ssh -n -i ~/.ssh/cthorny -p 28763 -o StrictHostKeyChecking=accept-new ubuntu@$ip \
    'systemctl is-active thorny gotrace spot-watch | tr "\n" " "')"
done
```

Expected is `active active active` per sensor.

**Bucket**, immediately after the boot and then after the first full 10-minute window plus one minute:

```bash
aws --profile cthorny-s3 s3 ls --recursive s3://<bucket>/provider=aws/ | grep -c descriptor.txt   # = number of sensors
aws --profile cthorny-s3 s3 ls --recursive s3://<bucket>/provider=aws/ | grep -E "pcap.gz|jsonl.gz" | tail
```

Further checks, e.g. from outside on port 22, are listed under [Verify](index.md#verify).

## Ongoing operation

### Regularly: replenish interrupted sensors {#replenish}

When AWS reclaims a spot instance, `spot-watch.sh` uploads the data and writes `termination.txt`. Then the instance is terminated. The one-time spot request is thereby closed, and AWS does **not** launch a replacement. Only the next `apply` creates one.

!!! tip "Automatically, twice a day"
    `replenish.sh` does the following steps from a systemd timer and applies only plans that create sensors, see [Automatic replenishment](replenish.md).

By hand, regularly, e.g. daily:

```bash
terraform plan -out=sensors.tfplan
```

Terraform notices terminated instances and schedules them again:

```text
# aws_instance.sensor["us-east-1-1"] will be created
Plan: 1 to add, 0 to change, 0 to destroy.
```

If it only says `to add` and `0 to destroy`, replenishing is safe:

```bash
terraform apply sensors.tfplan
```

The replacement has the same name and the same AZ, but a new lifecycle and usually a new IP. Whether the interrupted sensor was shut down cleanly is shown by its lifecycle folder in the bucket: `termination.txt` must be there.

!!! info "Why sensors get interrupted"
    Interruptions almost always happen because AWS reclaims **capacity**, not because of the price. With `spot_max_price = null` the upper limit is the on-demand price, which the spot price practically never reaches. Whether a replacement can start depends on whether spot capacity is currently available in the AZ. Otherwise the `apply` aborts with `InsufficientInstanceCapacity`, and you try again later.

### Read the plan before applying it {#read-the-plan}

| The plan says | Meaning | Action |
|---|---|---|
| `will be created` | new or interrupted sensor | apply |
| `must be replaced` | running sensor is terminated and recreated | teardown for this sensor **first** |
| `will be destroyed` | sensor or region is removed | teardown for this sensor **first** |
| `will be updated in-place` | only tags change | apply |

Sensors are replaced when their user data changes: a new `thorny_version`, different S3 values, a different webhook password or a different AZ. A different AZ can happen without any action on your part: if AWS offers the instance type in an additional AZ, the order shifts. New Ubuntu AMIs, on the other hand, do not replace anything (`ignore_changes = [ami]`); they only apply to new instances.

### Teardown before terminating {#teardown-before-terminating}

!!! danger "Always teardown before terminating"
    `terraform destroy` and replacing instances do **not** trigger a spot warning. spot-watch notices nothing, and the data since the last upload (up to ~11 minutes) is lost.

```bash
./teardown-all.sh ~/.ssh/cthorny                                    # all sensors
./teardown-all.sh ~/.ssh/cthorny eu-central-1-1 us-east-1-0         # only these
```

The script connects in parallel via SSH (port 28763) to the sensors from `terraform output sensors`, runs `/var/scripts/teardown.sh` and shows `termination.txt`:

```text
== eu-central-1-0 (192.0.2.10): ok
   listen_end=1795003320
   termination_end=1795003341
```

After the teardown, thorny and gotrace no longer record anything, but the instance keeps running. Therefore run `apply` or `destroy` right afterwards. If a sensor shows `FAILED`, read the message below it. Usually it is not reachable via SSH because it is still booting or already terminated.

### Keeping an eye on costs

Each sensor incurs a spot `t3.small`, plus about $0.09/GB of outgoing traffic if the S3 endpoint is outside AWS. The spot price varies by region. After the first few days, check how much a sensor uploads per window:

```bash
aws --profile cthorny-s3 s3 ls --recursive --summarize --human-readable \
  s3://<bucket>/provider=aws/region=eu-central-1a/ | tail -n 2
```

## Changes

### Adding sensors

1. Increase `instances` or add a region.
2. `terraform plan -out=sensors.tfplan`: only `to add` should appear.
3. `terraform apply sensors.tfplan`

New sensors get the next numbers and AZs; existing ones stay unchanged.

### Removing sensors or regions

Within a region, Terraform always removes the sensors with the **highest** numbers. For `us-east-1` going from 3 to 1, that is `us-east-1-2` and `us-east-1-1`.

1. Teardown for exactly these sensors: `./teardown-all.sh ~/.ssh/cthorny us-east-1-2 us-east-1-1`
2. Decrease `instances`. Setting a region to `0` or deleting its entry also removes its security group and key pair.
3. `terraform plan -out=sensors.tfplan`: only these sensors may be `will be destroyed`.
4. `terraform apply sensors.tfplan`

### New thorny version {#new-thorny-version}

A new version **replaces all instances**: spot instances with `InstanceInterruptionBehavior=terminate` cannot be stopped and therefore cannot be restarted with new user data either.

1. [Create a release](../../developer/release.md) and verify it.
2. If the folder comes from the release: extract the new `thorny-terraform.tar.gz` over it. Only code and templates are replaced; `terraform.tfvars`, the state and `.terraform/` stay. Run `terraform init` if `versions.tf` changed.
3. `./teardown-all.sh ~/.ssh/cthorny`
4. Change `thorny_version` in `terraform.tfvars`.
5. `terraform plan -out=sensors.tfplan`: every sensor `must be replaced`, i.e. `N to add, N to destroy`.
6. `terraform apply sensors.tfplan`
7. [Check](#check-sensors) as for the first deployment. The new `descriptor.txt` contains the new version.

The same procedure applies when S3 values or the webhook password change, e.g. when rotating the keys.

### New SSH key

Change `ssh_public_key` and run a plan. In the plan, only the key pairs should be `must be replaced`, not the instances. Running instances keep the old key, because it is only installed on the first boot. Only new instances get the new one. So only delete the old private key once all sensors have been replaced.

## Tearing down {#tearing-down}

Stops and deletes all sensors. The data in the bucket stays.

1. If [automatic replenishment](replenish.md) is set up, stop its timer first ([Stopping](replenish.md#stop)); otherwise it launches the sensors again after the destroy.
2. `./teardown-all.sh ~/.ssh/cthorny` and check that every sensor reports `ok`.
3. Tear down:
   ```bash
   terraform plan -destroy -out=destroy.tfplan    # shows "0 to add, 0 to change, N to destroy"
   terraform apply destroy.tfplan
   ```
4. Check that nothing is left: `terraform state list` outputs nothing.
5. In the bucket, every lifecycle has a `termination.txt`.

The one-time spot requests end with the instances, and the volumes are deleted along with them. Only the folder with `terraform.tfvars` should remain for the next deployment.

## Troubleshooting {#troubleshooting}

| Message | Cause | Solution |
|---|---|---|
| `UnauthorizedOperation` | wrong profile, or `owner` does not match the IAM user | `aws sts get-caller-identity --profile cthorny-ec2`, check `owner` |
| `InsufficientInstanceCapacity` | no spot capacity in this AZ at the moment | `apply` again later, different `instance_type` or different region |
| `MaxSpotInstanceCountExceeded`, `VcpuLimitExceeded` | spot quota of the region exhausted (`t3.small` = 2 vCPU) | fewer sensors in this region, request an increase from the account admin |
| `InvalidKeyPair.Duplicate`, `InvalidGroup.Duplicate` | a key pair or security group `cthorny-sensor` already exists in the region, e.g. from the CLI method | delete the old resource or change `name_prefix` |
| `No availability zone in … offers t3.small` | instance type not available in the region | different `instance_type` or remove the region |
| `Invalid value for variable` | a validation in `variables.tf` fails, e.g. special characters in the secret | read the message, fix the value |
| `OptInRequired`, timeout for a region | region not enabled or not reachable | remove the region from `instances` |
| `Saved plan is stale` | the state has changed since the `plan` | plan again |
| no `We are operational` in the console log | `startup.sh` aborted | read the full log: typical causes are `download failed` (release missing) or upload errors (S3 not reachable) |
| `teardown-all.sh`: `Connection timed out` | sensor is still booting or already terminated | try again later, or check in the plan whether it will be recreated |

## Variables {#variables}

| Variable | Default | Meaning |
|---|---|---|
| `instances` | – | sensors per region, e.g. `{ "eu-central-1" = 2 }` |
| `thorny_version` | – | Git tag, e.g. `v0.2.0` |
| `ssh_public_key` | – | public SSH key, one line |
| `s3_bucket`, `s3_endpoint`, `s3_access_key`, `s3_secret_key` | – | S3 bucket and its keys |
| `webhook_pw` | – | letters and digits only, at least 16 characters |
| `instance_type` | `t3.small` | x86_64 only, because gotrace is only available for amd64 |
| `root_volume_size` | `16` | GiB |
| `spot_max_price` | `null` | maximum price in USD/h, `null` = on-demand price |
| `ami_name_filter` | Ubuntu 22.04 amd64 | name filter for Canonical AMIs |
| `name_prefix` | `cthorny` | prefix for the Name tag, security group and key pair |
| `aws_profile` | `cthorny-ec2` | AWS CLI profile |
| `owner` | – | value of the `Owner` tag, must be your IAM username |
| `home_region` | `eu-central-1` | region of the provider itself, irrelevant for the sensors |

The secrets end up in the user data inside double quotes of a Bash script. That is why the variables check that no characters such as `$`, `"` or `` ` `` occur.

## State

The state is stored locally in `terraform.tfstate` in this folder. It contains the IDs of all resources and the user data including the secrets.

- **Work from one machine only.** With [automatic replenishment](replenish.md#where), that is the server running the timer. A local state is not locked. Two operators each with their own state would create duplicate sensors or delete each other's resources.
- **Back it up**, but encrypted, because it contains secrets. If you lose it, you can no longer manage the instances with Terraform. Cleaning up is then only possible by hand via the tag `Project=cthorny`.
- **Never commit it.** `.gitignore` excludes `*.tfstate*` and `*.tfplan`. Saved plans also contain secrets.

## Restricted AWS accounts

The deployment is built to work with the restricted permissions described under [Requirements → AWS](../requirements.md#aws). For Terraform this means:

- **Tags:** `Owner` is applied via `default_tags` at creation time to the instance, root volume, security group and key pair. `aws_instance` cannot tag the spot request. If your policy requires the tag on the spot request as well, use the [CLI method](aws-spot-cli.md), which tags it.
- **`aws_instance` instead of a launch template or auto scaling group:** interrupted instances are only replaced by the next `apply`.
- **Default VPC:** no custom networks, no `subnet_id`, no IPv6.
- **Do not change `owner`:** do not modify it after the first `apply`. With an `Owner`-tag policy, a changed tag locks you out of the existing resources.

## Files

| File | Contents |
|---|---|
| `versions.tf` | Terraform and provider version, provider with `default_tags` |
| `variables.tf` | all variables with validations |
| `main.tf` | lookups (AMI, AZs), security group, key pair, instances |
| `outputs.tf` | `sensors`, `ssh`, `availability_zones` |
| `userData.sh.tpl` | user data template (cloud-init → `startup.sh`) |
| `terraform.tfvars.example` | template for `terraform.tfvars` |
| `teardown-all.sh` | teardown on all or individual sensors via SSH |
| `replenish.sh` | plan + apply of new sensors only, systemd timer, see [Automatic replenishment](replenish.md) |
| `.terraform.lock.hcl` | pinned provider version, belongs in the repo |
