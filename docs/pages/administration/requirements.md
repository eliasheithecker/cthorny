# Requirements

This page collects everything that must be in place before an installation. The guides for the individual components refer to it. Tools for working on the code are listed under [Local development](../developer/local.md#tools).

| What | Needed for |
|---|---|
| [AWS account and permissions](#aws) | AWS Spot (CLI), AWS Spot one-time (Terraform) |
| [S3 bucket](#s3) | all sensors in the cloud, analyser |
| [Sensor VM](#vm) | all sensors in the cloud |
| [GitHub](#github) | release, sensor boot, analyser installation |
| [Operator workstation](#workstation) | all methods for thorny |
| [SSH key](#ssh-key) | all sensors in the cloud |
| [Analyser server](#analyser) | analyser |
| [Viewer server](#viewer) | viewer |

## AWS account and permissions {#aws}

You need an IAM user with an access key. The deployment is designed to also work with a **restrictive IAM policy**: it needs no custom VPC, no IAM roles and no launch templates, and it sets the tag `Owner=<IAM username>` on every resource at creation time. Under such a policy, typically only resources with this tag can later be modified, deleted or terminated, and the `Owner` tag itself can neither be added nor changed afterwards.

### Required permissions

The following permissions are sufficient, including with an `Owner`-tag-based policy:

| Purpose | Actions | Condition |
|---|---|---|
| Read (AMIs, VPCs, subnets, AZs, instances …) | `ec2:Describe*` | – |
| Launch instance | `ec2:RunInstances` | on instance, volume and spot request only with the `Owner` tag in the request. On image, snapshot, subnet, network interface, security group and key pair without condition |
| Tags at creation | `ec2:CreateTags` | only together with `RunInstances`, `CreateSecurityGroup`, `ImportKeyPair` etc. and with the `Owner` tag |
| Use spot | `iam:CreateServiceLinkedRole` for `AWSServiceRoleForEC2Spot` | only once per account, on the first spot launch |
| Create security group | `ec2:CreateSecurityGroup` | with `Owner` tag |
| Set rules | `ec2:AuthorizeSecurityGroupIngress`, `ec2:AuthorizeSecurityGroupEgress`, `ec2:RevokeSecurityGroupEgress` | on own security groups. Terraform removes the default egress rule and recreates it. |
| Upload SSH key | `ec2:ImportKeyPair` | with `Owner` tag |
| Operation | `ec2:TerminateInstances`, `ec2:GetConsoleOutput`, `ec2:RebootInstances` | own resources only |
| Cleanup | `ec2:DeleteSecurityGroup`, `ec2:DeleteKeyPair` | own resources only |
| Own access keys | `iam:CreateAccessKey`, `iam:DeleteAccessKey`, `iam:UpdateAccessKey` | for your own user only |

!!! tip "Checking permissions without risk"
    Every write EC2 command supports `--dry-run`. `DryRunOperation` means allowed; `UnauthorizedOperation` almost always means the `Owner` tag is missing on one resource type. Terraform does not tag the spot request because `aws_instance` cannot do that. If your policy requires the tag there as well, use the CLI method.

### Permissions the deployment does without

| Not needed | What the deployment does instead |
|---|---|
| `ec2:CreateVpc`, subnets, internet gateways | Sensors run in the **default VPC** of each region. It has no IPv6, so the webhook (IPv6 only) is not reachable. Control happens via SSH. |
| `iam:CreateRole`, `iam:PassRole` | no instance profile: the S3 keys are passed in the user data instead of the SSM Parameter Store |
| `ec2:CreateLaunchTemplate`, `ec2:CreateFleet`, `autoscaling:*` | no auto scaling group. Interrupted spot instances are only replaced by the next `terraform apply`. |
| `fis:*` | spot interruptions are simulated on the instance (see [CLI method](thorny/aws-spot-cli.md#test-teardown)) |
| `ec2:GetSecurityGroupsForVpc` | instances are launched via CLI or Terraform; the launch wizard of the web console (which needs this permission) is not used |

### Regions {#regions}

A region is usable if it is enabled in the account and has a default VPC. In the account used during development, this applied to 33 of the 34 active regions as of 2026-11-30, and all of them offered `t3.small`. `me-south-1` (Bahrain) was not reachable.

```bash
aws ec2 describe-regions --query 'Regions[].RegionName' --output text        # active regions
aws ec2 describe-vpcs --region <region> --filters Name=is-default,Values=true \
  --query 'Vpcs[0].VpcId' --output text                                       # default VPC, not None
```

### Setting up the AWS CLI {#aws-cli}

Install AWS CLI v2 if needed ([installation guide](https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html), on macOS: `brew install awscli`). There is one profile each for AWS (EC2) and the S3 bucket, so that the keys do not get mixed up. Create the access key for AWS in the console: click your username at the top right → *Security credentials* → *Create access key*.

```bash
aws configure --profile cthorny-ec2                   # access key of the IAM user, region eu-central-1
aws sts get-caller-identity --profile cthorny-ec2     # must show .../user/<IAM username>

aws configure --profile cthorny-s3                    # keys of the S3 bucket, region e.g. us-east-1
aws configure set endpoint_url 'https://s3.example.org' --profile cthorny-s3
```

| Profile | Used for | Keys |
|---|---|---|
| `cthorny-ec2` | EC2 on AWS (CLI method, Terraform) | access key of the IAM user |
| `cthorny-s3` | inspecting and testing the bucket | keys of the S3 bucket |

## S3 bucket {#s3}

| Requirement | Why |
|---|---|
| Bucket exists | `startup.sh` does not create one |
| Endpoint reachable **from the Internet** via HTTPS | the sensors run on AWS, not in your internal network |
| Path-style access (`https://<endpoint>/<bucket>/…`) | `startup.sh` configures it for all non-AWS endpoints |
| Dedicated keys, for this bucket only | the keys are stored in plain text on every sensor, see [Secrets](thorny/index.md#secrets) |

Key permissions:

| Who | Needs | Used for |
|---|---|---|
| Sensors | write and read objects | upload of all files; `descriptor-link.txt` is read before being written and extended |
| Analyser | list, read and write objects | `aws s3 sync` of the raw data, upload of the results |

Neither of them needs delete. Keys without delete permission limit the damage if a sensor is compromised.

**Test reachability**, ideally outside your internal network and VPN, e.g. via a mobile hotspot:

```bash
echo test > test.txt
aws --profile cthorny-s3 s3 cp test.txt s3://<bucket>/test.txt
aws --profile cthorny-s3 s3 ls s3://<bucket>/
aws --profile cthorny-s3 s3 rm s3://<bucket>/test.txt
```

| Error | Cause |
|---|---|
| Timeout | endpoint only reachable internally; clarify with the storage operator |
| `MissingContentLength`, `XAmzContentSHA256Mismatch` | newer AWS CLI (≥ 2.23) sends checksums that many non-AWS S3 implementations do not support. Fix: `request_checksum_calculation = when_required` and `response_checksum_validation = when_required` in the CLI config |
| `AuthorizationHeaderMalformed`, signature error | wrong region; ask the storage operator for the correct one and set it as `S3_REGION` (default `us-east-1`) |

## Sensor VM {#vm}

| Requirement | Value in this project | Why |
|---|---|---|
| Operating system | Ubuntu 22.04 | `startup.sh` uses apt, systemd and cloud-init |
| Architecture | x86_64 (amd64) | gotrace is only available for amd64. On arm64 everything except pcap recording works. |
| Size | `t3.small` (2 vCPU, 2 GiB) | gotrace keeps an entire 10-minute window in memory |
| Disk | 16 GiB gp3 | packages, binaries and windows not yet uploaded |
| Public IPv4 | default subnet | part of the S3 path; without it `startup.sh` aborts |
| User data with cloud-init | `userData.sh.tpl` | starts `startup.sh` on every boot |
| Metadata service | IMDSv2 (`HttpTokens=required`) | public IP and spot warning. Without IMDS, `startup.sh` determines the IP via DNS, but there is no spot warning. |

**Inbound network:** allow everything. Whatever the security group blocks never reaches the sensor and is also missing from the pcap. Ports in use on the sensor:

| Port | Service |
|---|---|
| 22, 23, 25, 389 | thorny (SSH, Telnet, SMTP, LDAP) |
| 28763 | real sshd, key login only |
| 51337 | webhook, IPv6 only |

**Outbound network:** at boot and during operation the sensor needs access to:

| Destination | Used for |
|---|---|
| Ubuntu package mirrors | apt |
| `raw.githubusercontent.com`, `github.com` | deploy scripts, thorny release, webhook binary |
| `gitlab.git.nrw` | gotrace |
| `awscli.amazonaws.com` | AWS CLI v2 |
| S3 endpoint | all uploads |
| `8.8.8.8`, `2001:4860:4860::8888` (DNS) | `startup.sh` replaces `resolv.conf` with these name servers |
| `resolver1.opendns.com` | IP detection, only without IMDS |

## GitHub {#github}

- **Public repo:** The sensors and the analyser install script load scripts and release without authentication from `raw.githubusercontent.com` and `github.com`.
- **GitHub Actions** enabled, with write access to releases (`permissions: contents: write` is set in the workflow).
- Permission to push tags, see [Creating a release](../developer/release.md).

## Operator workstation {#workstation}

| Tool | Version | Needed for |
|---|---|---|
| AWS CLI | v2 | CLI method, inspecting the bucket, fetching console logs. Installation: [AWS CLI](https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html) |
| Terraform | ≥ 1.6 | Terraform method. Installation: [Terraform](https://developer.hashicorp.com/terraform/install) |
| ssh, ssh-keygen | – | key pair, access to sensors (port 28763). Part of macOS and Linux ([OpenSSH](https://www.openssh.com/portable.html)) |
| jq | – | `teardown-all.sh`. Installation: [jq](https://jqlang.org/download/) |
| curl, tar | – | Terraform folder from the release (`thorny-terraform.tar.gz`), checking a release, downloading install scripts |

### SSH key {#ssh-key}

The sensors can only be accessed via SSH key on port 28763 (user `ubuntu`); there is no password login. The public key is imported into AWS as a key pair and installed on the instance at the **first boot**. A key changed later only applies to new instances.

| Requirement | Why |
|---|---|
| Type `ed25519` (recommended) or `rsa` (at least 2048 bits) | AWS only imports RSA and ED25519 keys, not e.g. `ecdsa` |
| Public key on **one line** in OpenSSH format (`ssh-ed25519 AAAA… comment`) | this is what `ssh_public_key` (Terraform) and `import-key-pair` (CLI) expect |
| Private key only on the operator's machine | whoever has it is root on every sensor |

**1. Generate the key:**

```bash
ssh-keygen -t ed25519 -C cthorny -f ~/.ssh/cthorny
```

This creates `~/.ssh/cthorny` (private) and `~/.ssh/cthorny.pub` (public). `-C` only sets the comment at the end of the line. When asked for a passphrase, enter one or leave it empty with Enter (same as `-N ''`).

!!! note "Passphrase and `teardown-all.sh`"
    `teardown-all.sh` connects to all sensors in parallel and without input. A key with a passphrase must therefore be loaded into the ssh-agent beforehand: `ssh-add ~/.ssh/cthorny` (on macOS with `--apple-use-keychain`, so that it persists across restarts).

**Or use an existing key.** Derive the public key from the private one, e.g. from a `.pem` from AWS:

```bash
chmod 600 existing-key.pem                         # ssh refuses keys that others can read
ssh-keygen -y -f existing-key.pem > ~/.ssh/cthorny.pub
```

**2. Check:**

```bash
cat ~/.ssh/cthorny.pub          # one line, starts with ssh-ed25519 or ssh-rsa
ssh-keygen -l -f ~/.ssh/cthorny.pub   # type and bit length, e.g. "256 SHA256:… cthorny (ED25519)"
```

**3. Use:**

| Method | Where |
|---|---|
| [Terraform](thorny/aws-spot-terraform.md) | contents of `~/.ssh/cthorny.pub` as `ssh_public_key` in `terraform.tfvars` |
| [CLI](thorny/aws-spot-cli.md#key-pair-and-security-group) | file passed to `aws ec2 import-key-pair --public-key-material fileb://…` |
| Connect | `ssh -i ~/.ssh/cthorny -p 28763 ubuntu@<ip>` |
| Tear down | `./teardown-all.sh ~/.ssh/cthorny` |

## Analyser server {#analyser}

| Requirement | Value |
|---|---|
| Operating system | Debian 13, amd64 or arm64, without Docker |
| Access | root (sudo) |
| RAM | at least `spark.driver_memory` (default `8g`) plus 2–4 GiB |
| Disk | one day of raw data plus intermediate results |
| Network | outbound to S3, GitHub, ISC, DNS; details under [Analyser → Requirements](analyser.md#requirements) |
| zdns | installed by you beforehand, e.g. as `/usr/local/bin/zdns`, see [Analyser → zdns](analyser.md#zdns) |

Python 3.11 to 3.13, Java 21, tshark/mergecap and the AWS CLI v2 you install as well, see [Analyser → Software](analyser.md#software) (with links to the installation guides). `install-analyser.sh` only creates the venv with the Python packages.

## Viewer server {#viewer}

| Requirement | Value |
|---|---|
| Operating system | Debian 13, without Docker (can be the analyser server) |
| Access | root (sudo) |
| Network | inbound: the HTTP port (default 80); outbound: S3 endpoint of the `aggregated` store, GitHub during installation |
| S3 | read-only keys for the `aggregated` store |

nginx and PHP-FPM (≥ 8.2, Debian 13: 8.4) with the extensions `curl`, `xml` and `mbstring` you install yourself, see [Viewer → Software](viewer.md#software) (with links to the installation guides). The viewer is served over plain HTTP; HTTPS needs a reverse proxy in front of it.
