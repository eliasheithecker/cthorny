# Minimal setup deployment

This tutorial walks through a complete cthorny deployment from scratch with the smallest possible setup:

- **one S3 storage** (any S3-compatible service, e.g. Ceph or MinIO) with three buckets,
- **one Debian 13 server** that runs Terraform, the analyser and the viewer,
- **one AWS account** in which the sensors run as spot instances.

Each step only explains what is needed to get going and links to the main page for the details. At the end, one sensor collects data, the analyser evaluates it every night, the viewer shows the results, and interrupted sensors are replaced automatically twice a day.

```mermaid
flowchart LR
    subgraph AWS["AWS account"]
        S["Sensor<br/>(spot instance)"]
    end
    subgraph S3["S3 storage (s3.example.org)"]
        RAW[("cthorny-raw")]
        DAY[("cthorny-daily")]
        AGG[("cthorny-aggregated")]
    end
    subgraph SRV["Debian server (server.example.org)"]
        TF["Terraform<br/>+ replenish timer"]
        AN["Analyser<br/>nightly timer"]
        V["Viewer<br/>nginx + PHP"]
    end
    TF -->|launches, 2× a day| S
    S -->|every 10 min| RAW
    RAW --> AN --> DAY & AGG
    DAY --> AN
    AGG --> V
    U((Browser)) --> V
```

## Example values

The tutorial uses these values throughout. Replace them with your own.

| What | Example value |
|---|---|
| Release | `v0.2.0` |
| S3 endpoint | `https://s3.example.org`, region `us-east-1`, path-style |
| Buckets | `cthorny-raw`, `cthorny-daily`, `cthorny-aggregated` |
| Server | `server.example.org`, Debian 13, 4 vCPU, 16 GiB RAM, 100 GiB disk, login user `ops` with sudo |
| AWS | IAM user `cthorny-ops`, sensors in `eu-central-1` |
| Install locations | `~/cthorny-terraform`, `/opt/cthorny-analyser`, `/opt/cthorny-viewer` |

All commands run on the server as `ops`. Everything is deployed from one [release](../developer/release.md): the sensors, the Terraform folder, the analyser and the viewer all come from `v0.2.0`.

```bash
V=v0.2.0
BASE=https://github.com/eliasheithecker/cthorny/releases/download/$V
```

Keep these two variables set in your shell; later steps use them.

## 1. Prepare the server

For S3, AWS and the sensors you need the AWS CLI ([installation](https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html)), Terraform ([installation](https://developer.hashicorp.com/terraform/install)) and `jq` ([installation](https://jqlang.org/download/)). The software of the analyser and the viewer follows in steps 6 and 7. On Debian 13:

```bash
sudo apt-get update && sudo apt-get install -y curl unzip jq gnupg

# AWS CLI v2
curl -fsSL "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" -o /tmp/awscliv2.zip
unzip -q /tmp/awscliv2.zip -d /tmp && sudo /tmp/aws/install

# Terraform from the HashiCorp repository
curl -fsSL https://apt.releases.hashicorp.com/gpg | sudo gpg --dearmor -o /usr/share/keyrings/hashicorp.gpg
echo "deb [signed-by=/usr/share/keyrings/hashicorp.gpg] https://apt.releases.hashicorp.com $(. /etc/os-release && echo "$VERSION_CODENAME") main" \
  | sudo tee /etc/apt/sources.list.d/hashicorp.list
sudo apt-get update && sudo apt-get install -y terraform
```

Size the server for the analyser: Spark takes `spark.driver_memory` (default 8 GiB) plus a buffer. Details: [Requirements → Analyser server](requirements.md#analyser).

## 2. S3: three buckets and their keys

The components only talk to each other through S3:

| Bucket | Written by | Read by | Contents |
|---|---|---|---|
| `cthorny-raw` | sensors | analyser | pcaps and honeypot logs, every 10 minutes ([layout](../reference/data-formats.md#s3-layout)) |
| `cthorny-daily` | analyser | analyser | one result file per day |
| `cthorny-aggregated` | analyser | viewer | time windows (7, 31, 365 days, all) |

**Create the buckets** with keys that are allowed to do so (often the storage admin's keys or a web console):

```bash
aws configure --profile cthorny-s3-admin          # access key, secret key, region us-east-1
aws configure set s3.addressing_style path --profile cthorny-s3-admin
aws configure set request_checksum_calculation when_required --profile cthorny-s3-admin
aws configure set response_checksum_validation when_required --profile cthorny-s3-admin

for b in cthorny-raw cthorny-daily cthorny-aggregated; do
  aws s3 mb "s3://$b" --endpoint-url https://s3.example.org --profile cthorny-s3-admin
done
```

The two checksum settings avoid errors of newer AWS CLI versions with many non-AWS S3 services ([details](requirements.md#s3)).

**Keys:** ideally one key pair per component, each with only the permissions it needs. The sensor keys are stored in plain text on every sensor, so they should only reach `cthorny-raw`.

| Keys for | Bucket permissions | Used in |
|---|---|---|
| sensors | `cthorny-raw`: read and write objects | `terraform.tfvars` (step 4) |
| analyser | `cthorny-raw`: list, read · `cthorny-daily` and `cthorny-aggregated`: list, read, write | analyser `config.yaml` (step 6) |
| viewer | `cthorny-aggregated`: list, read | viewer `config.yaml` (step 7) |

None of them needs delete. If your storage only offers one key pair, it works with that too, but a compromised sensor then exposes all buckets.

**Check that the endpoint is reachable from the Internet**, since the sensors run on AWS: [Requirements → S3 bucket](requirements.md#s3).

## 3. AWS account

The sensors are launched by Terraform with an IAM user's access key. The deployment also works with restrictive policies that only allow resources tagged `Owner=<IAM username>`; the permissions are listed under [Requirements → AWS](requirements.md#aws).

1. Create the IAM user `cthorny-ops` with these permissions and an access key (console → *Security credentials* → *Create access key*).
2. Store the key on the server and check it:

    ```bash
    aws configure --profile cthorny-ec2               # access key, secret key, region eu-central-1
    aws sts get-caller-identity --profile cthorny-ec2 # must show .../user/cthorny-ops
    ```

3. Make sure the region is enabled and has a default VPC: [Requirements → Regions](requirements.md#regions).
4. Create the SSH key for the sensors (login on port 28763 only with this key):

    ```bash
    ssh-keygen -t ed25519 -C cthorny -f ~/.ssh/cthorny -N ''
    ```

More on keys: [Requirements → SSH key](requirements.md#ssh-key).

## 4. Launch the sensors with Terraform

**Download the Terraform folder** of the release. It contains the Terraform code plus `teardown-all.sh` and `replenish.sh` ([details](thorny/aws-spot-terraform.md#folder)):

```bash
mkdir -p ~/cthorny-terraform && cd ~/cthorny-terraform
curl -fsSL $BASE/thorny-terraform.tar.gz | tar -xz
terraform init
cp terraform.tfvars.example terraform.tfvars
chmod 600 terraform.tfvars
```

**Fill in `terraform.tfvars`.** `thorny_version` is already set to the release; for the start, one sensor is enough:

```hcl title="~/cthorny-terraform/terraform.tfvars"
thorny_version = "v0.2.0"

instances = {
  "eu-central-1" = 1
}

ssh_public_key = "ssh-ed25519 AAAA... cthorny"   # cat ~/.ssh/cthorny.pub

s3_bucket     = "cthorny-raw"
s3_endpoint   = "https://s3.example.org"
s3_access_key = "<sensor access key>"
s3_secret_key = "<sensor secret key>"

webhook_pw = "<openssl rand -hex 24>"

owner = "cthorny-ops"                             # IAM username, becomes the Owner tag
```

All variables: [Terraform → Variables](thorny/aws-spot-terraform.md#variables).

**Plan and create:**

```bash
terraform plan -out=sensors.tfplan   # expected: Plan: 3 to add (instance, security group, key pair)
terraform apply sensors.tfplan
```

**Check** after about five minutes that the sensor has booted, and after another ten minutes that data arrives in the bucket:

```bash
terraform output ssh
aws s3 ls --recursive s3://cthorny-raw/ --endpoint-url https://s3.example.org --profile cthorny-s3-admin | head
```

You should see a lifecycle folder with `descriptor.txt` and, after the first window, `packets-*.pcap.gz` and `thorny-*.jsonl.gz`. More checks: [Terraform → Check that all sensors are running](thorny/aws-spot-terraform.md#check-sensors).

!!! warning "The state lives on this server"
    `terraform.tfstate` in `~/cthorny-terraform` is the only record of your sensors. Back it up encrypted, never commit it, and do all Terraform work on this server: [Terraform → State](thorny/aws-spot-terraform.md#state).

## 5. Replace interrupted sensors automatically

AWS can reclaim a spot instance at any time; the sensor uploads its data and terminates, and only the next `terraform apply` launches a replacement. `replenish.sh` does that twice a day, and only applies plans that create sensors ([what it does](thorny/replenish.md#rules)):

```bash
cd ~/cthorny-terraform
./replenish.sh --dry-run                                  # "nothing to do: all sensors are running"
sudo ./replenish.sh --install-timer                       # 06:00 and 18:00 UTC, runs as ops
```

Details and operation: [Automatic replenishment](thorny/replenish.md).

## 6. Install the analyser

The analyser runs every night and evaluates the previous UTC day: it reads `cthorny-raw` and writes `cthorny-daily` and `cthorny-aggregated`.

**Software:** the install script installs nothing. Install Python, Java, tshark and the AWS CLI, and build zdns and copy it to `/usr/local/bin/zdns`, as described in [Analyser → Software](analyser.md#software).

**Install** with a nightly run at 03:00 UTC:

```bash
cd ~ && curl -fLO $BASE/install-analyser.sh
sudo bash install-analyser.sh --dir /opt/cthorny-analyser --time 03:00
```

The script downloads the analyser, creates its venv and the user `cthorny`, and sets up the timer. Details: [Install → Analyser](analyser.md).

**Config** from the same release (the analyser rejects keys that do not belong to its version):

```bash
curl -fLO $BASE/analyser-config.example.yaml
sudo install -m 600 -o cthorny -g cthorny analyser-config.example.yaml /opt/cthorny-analyser/config.yaml
sudoedit /opt/cthorny-analyser/config.yaml
```

Fill in the three stores with the analyser keys; everything else can stay at the defaults:

```yaml title="/opt/cthorny-analyser/config.yaml (s3 section)"
s3:
  raw:
    endpoint: https://s3.example.org
    region: us-east-1
    path_style: true
    bucket: cthorny-raw
    prefix: ""
    access_key_id: "<analyser access key>"
    secret_access_key: "<analyser secret key>"
  daily:
    endpoint: https://s3.example.org
    region: us-east-1
    path_style: true
    bucket: cthorny-daily
    prefix: ""
    access_key_id: "<analyser access key>"
    secret_access_key: "<analyser secret key>"
  aggregated:
    endpoint: https://s3.example.org
    region: us-east-1
    path_style: true
    bucket: cthorny-aggregated
    prefix: ""
    access_key_id: "<analyser access key>"
    secret_access_key: "<analyser secret key>"
```

The first useful run is the night **after the first full UTC day** with sensor data. You do not have to do anything for it; to analyse a day by hand, see [Analyser → Operation](analyser.md#operation).

## 7. Install the viewer

The viewer reads `cthorny-aggregated` and shows the results as cards.

**Software:** nginx and PHP-FPM (8.4 on Debian 13), see [Viewer → Software](viewer.md#software):

```bash
sudo apt-get install -y nginx php-fpm php-curl php-xml php-mbstring
```

**Install** on port 80 (plain HTTP; for HTTPS, put a reverse proxy in front of it):

```bash
cd ~ && curl -fLO $BASE/install-viewer.sh
sudo bash install-viewer.sh --dir /opt/cthorny-viewer
```

**Config** from the same release:

```bash
curl -fLO $BASE/viewer-config.example.yaml
sudo install -m 640 -o root -g www-data viewer-config.example.yaml /opt/cthorny-viewer/config.yaml
sudoedit /opt/cthorny-viewer/config.yaml
```

```yaml title="/opt/cthorny-viewer/config.yaml (s3 section)"
s3:
  endpoint: https://s3.example.org
  region: us-east-1
  path_style: true
  bucket: cthorny-aggregated
  prefix: ""
  access_key_id: "<viewer access key>"
  secret_access_key: "<viewer secret key>"
```

Leave the `cache` section as it is. Details: [Install → Viewer](viewer.md).

!!! note "Error page until the first analysis"
    As long as `cthorny-aggregated` is empty, the viewer shows its error page. This is expected; after the first analyser run, `http://server.example.org/` shows the cards.

## 8. Check after the first night

| Check | Command | Expected |
|---|---|---|
| sensor running | `cd ~/cthorny-terraform && ./replenish.sh --dry-run` | `nothing to do: all sensors are running` |
| replenish timer | `systemctl list-timers cthorny-replenish.timer` | next run at 06:00 or 18:00 UTC |
| analyser ran | `journalctl -u cthorny-analyser -n 20 --no-pager` | ends with `Fertig. Alle Schritte und Workflows abgeschlossen.` |
| results in S3 | `aws s3 ls --recursive s3://cthorny-aggregated/ --endpoint-url https://s3.example.org --profile cthorny-s3-admin` | `last_7d.json`, …, `metadata.json` for the day |
| viewer | open `http://server.example.org/` | cards of the scanner groups |

## What runs where

| Component | Where | Schedule | Logs |
|---|---|---|---|
| sensor | AWS spot instance in `eu-central-1` | permanently, uploads every 10 min | console log, `ssh -i ~/.ssh/cthorny -p 28763 ubuntu@<ip>` |
| replenish | server, `~/cthorny-terraform`, user `ops` | 06:00 and 18:00 UTC | `journalctl -u cthorny-replenish` |
| analyser | server, `/opt/cthorny-analyser`, user `cthorny` | 03:00 UTC | `journalctl -u cthorny-analyser` |
| viewer | server, `/opt/cthorny-viewer`, nginx + PHP-FPM, user `www-data` | on request | `/var/log/nginx/error.log` |

## Next steps

| I want to … | See |
|---|---|
| add sensors or regions | change `instances`, then plan and apply: [Terraform → Changes](thorny/aws-spot-terraform.md#changes) |
| upgrade to a new release | sensors: [New thorny version](thorny/aws-spot-terraform.md#new-thorny-version) · analyser: [Upgrading](analyser.md#upgrade) · viewer: [Upgrading](viewer.md#upgrade) |
| understand a plan before applying it | [Read the plan before applying it](thorny/aws-spot-terraform.md#read-the-plan) |
| stop or remove everything | [Shutting everything down](#shut-down) |
| understand how it works | [Architecture](../developer/architecture/index.md) |

## Shutting everything down {#shut-down}

In this order, each on its detail page:

1. **Replenish timer:** [stop it](thorny/replenish.md#stop) first, otherwise it relaunches the sensors.
2. **Sensors:** [tear them down](thorny/aws-spot-terraform.md#tearing-down) (`teardown-all.sh`, then destroy); their last data is uploaded before.
3. **Analyser:** [pause](analyser.md#stop) or [uninstall](analyser.md#uninstall) it, e.g. after it has analysed the last day.
4. **Viewer:** [take it offline](viewer.md#stop) or [uninstall](viewer.md#uninstall) it.
5. **Buckets:** the data stays in S3. Delete the buckets yourself if you no longer need it.

To only pause the project, do steps 1 to 3 with *pause* for the analyser: without sensors there are no AWS costs and no new data to analyse, and the viewer keeps showing the existing results.
