# AWS Spot (CLI)

This guide launches **one** spot instance by hand with the AWS CLI, without Terraform. This is suitable as a proof of concept and for troubleshooting. For operation with many sensors, use [Terraform](aws-spot-terraform.md).

## Prerequisites

- AWS account with the required permissions and the CLI profile `cthorny-ec2`, see [Requirements → AWS](../requirements.md#aws)
- an S3 bucket reachable from the Internet with dedicated keys, see [Requirements → S3](../requirements.md#s3)
- a [release](../../developer/release.md) for the desired tag

Every command below sets the tag `Owner=<IAM username>` **at creation time** via `--tag-specifications`. This way the commands also work with an `Owner`-tag-based IAM policy (see [Requirements → AWS](../requirements.md#aws)).

## 1. Preparation {#preparation}

All files live in a working folder **outside the repo**, because the user data contains secrets:

```bash
mkdir -p ~/cthorny-poc && cd ~/cthorny-poc
```

**Environment** as `~/cthorny-poc/env.sh`. In every new terminal, first run `cd ~/cthorny-poc && source env.sh`.

```bash title="env.sh"
export AWS_PROFILE=cthorny-ec2 AWS_REGION=eu-central-1
OWNER=my-iam-user                # your IAM username
NAME=cthorny-poc-1
AZ=eu-central-1a
KEY=cthorny-poc
SGNAME=cthorny-sensor
TAGS="Tags=[{Key=Owner,Value=$OWNER}]"
NTAGS="Tags=[{Key=Name,Value=$NAME},{Key=Owner,Value=$OWNER}]"

# ID and IP of the running instance with this name
iid()   { aws ec2 describe-instances \
            --filters "Name=tag:Name,Values=$NAME" Name=instance-state-name,Values=pending,running \
            --query 'Reservations[].Instances[].InstanceId' --output text; }
pubip() { aws ec2 describe-instances --instance-ids "$(iid)" \
            --query 'Reservations[0].Instances[0].PublicIpAddress' --output text; }
```

## 2. Key pair and security group {#key-pair-and-security-group}

```bash
ssh-keygen -t ed25519 -N '' -f ~/cthorny-poc/$KEY
aws ec2 import-key-pair --key-name "$KEY" \
  --public-key-material fileb://$HOME/cthorny-poc/$KEY.pub \
  --tag-specifications "ResourceType=key-pair,$TAGS"

VPC=$(aws ec2 describe-vpcs --filters Name=is-default,Values=true --query 'Vpcs[0].VpcId' --output text)
SG=$(aws ec2 create-security-group --group-name "$SGNAME" --description "cthorny sensor" --vpc-id "$VPC" \
  --tag-specifications "ResourceType=security-group,$TAGS" --query GroupId --output text)
aws ec2 authorize-security-group-ingress --group-id "$SG" \
  --ip-permissions 'IpProtocol=-1,IpRanges=[{CidrIp=0.0.0.0/0,Description=telescope}]'
```

The security group lets **everything** in. Whatever it blocks never reaches the instance and is also missing from the pcap. This also leaves the real sshd on port 28763 open, which only allows key login.

## 3. User data {#user-data}

Create `~/cthorny-poc/userdata.txt` and replace the placeholders. This is `userData.sh.tpl` with the values filled in. The single quotes prevent bash from expanding a `$` in the secret.

```text title="userdata.txt"
Content-Type: multipart/mixed; boundary="//"
MIME-Version: 1.0

--//
Content-Type: text/cloud-config; charset="us-ascii"
MIME-Version: 1.0
Content-Transfer-Encoding: 7bit
Content-Disposition: attachment; filename="cloud-config.txt"

#cloud-config
cloud_final_modules:
- [scripts-user, always]

--//
Content-Type: text/x-shellscript; charset="us-ascii"
MIME-Version: 1.0
Content-Transfer-Encoding: 7bit
Content-Disposition: attachment; filename="001.txt"

#!/bin/bash
VERSION='v0.2.0'
curl -fsSL "https://raw.githubusercontent.com/eliasheithecker/cthorny/$VERSION/thorny/deploy/startup.sh" \
  | THORNY_VERSION="$VERSION" bash -s -- '<bucket>' '<https://s3.…>' '<ACCESS_KEY>' '<SECRET_KEY>' '<WEBHOOK_PW>' 'aws' 'eu-central-1a'

--//--
```

- `cloud_final_modules: scripts-user, always` makes the script run on **every** boot, not just the first.
- The last argument must equal `$AZ`.
- Generate the webhook password with `openssl rand -hex 24`. `startup.sh` inserts it via `sed`, so `/` and `&` are not allowed.

## 4. Launching the instance {#launch-instance}

```bash
SG=$(aws ec2 describe-security-groups --filters Name=group-name,Values=$SGNAME --query 'SecurityGroups[0].GroupId' --output text)
SUBNET=$(aws ec2 describe-subnets --filters Name=default-for-az,Values=true Name=availability-zone,Values=$AZ \
  --query 'Subnets[0].SubnetId' --output text)
AMI=$(aws ec2 describe-images --owners 099720109477 \
  --filters 'Name=name,Values=ubuntu/images/hvm-ssd*/ubuntu-jammy-22.04-amd64-server-*' Name=state,Values=available \
  --query 'sort_by(Images,&CreationDate)[-1].ImageId' --output text)
echo "SG=$SG SUBNET=$SUBNET AMI=$AMI"      # none of the values may be None

run() { aws ec2 run-instances "$@" \
  --image-id "$AMI" --instance-type t3.small --key-name "$KEY" \
  --subnet-id "$SUBNET" --security-group-ids "$SG" --associate-public-ip-address \
  --block-device-mappings 'DeviceName=/dev/sda1,Ebs={VolumeSize=16,VolumeType=gp3,DeleteOnTermination=true}' \
  --instance-market-options 'MarketType=spot,SpotOptions={SpotInstanceType=one-time,InstanceInterruptionBehavior=terminate}' \
  --metadata-options HttpTokens=required,HttpEndpoint=enabled \
  --user-data file://userdata.txt \
  --tag-specifications "ResourceType=instance,$NTAGS" "ResourceType=volume,$NTAGS" \
                       "ResourceType=network-interface,$NTAGS" "ResourceType=spot-instances-request,$NTAGS" \
  --query 'Instances[0].InstanceId' --output text; }

run --dry-run      # expected: DryRunOperation … would have succeeded
run                # actually launches
aws ec2 wait instance-running --instance-ids "$(iid)" && pubip
```

| Setting | Meaning |
|---|---|
| `099720109477` | Canonical's AWS account; the search is for the latest Ubuntu 22.04 for x86_64 (gotrace is only available for amd64) |
| `SpotInstanceType=one-time`, `InstanceInterruptionBehavior=terminate` | spot without a custom maximum price, terminated on interruption |
| `HttpTokens=required` | IMDSv2 only; `lib.sh` fetches a token for this |
| no `--iam-instance-profile` | no permissions; S3 access works via the keys |

| Error | Solution |
|---|---|
| `UnauthorizedOperation` | check the tags, including those on the key pair and security group |
| `InsufficientInstanceCapacity` | different AZ: change `AZ` in `env.sh` **and** the last argument in `userdata.txt`, look up `SUBNET` again |

Then check whether the sensor is running: see [Verify](index.md#verify). For SSH use `ssh -i ~/cthorny-poc/$KEY -p 28763 ubuntu@$(pubip)`.

## 5. Testing the teardown {#test-teardown}

**By hand**, on the instance:

```bash
sudo /var/scripts/teardown.sh
sudo cat /root/config/termination.txt
```

**Simulating a spot interruption:** AWS FIS does not work with these permissions. Instead, `spot-watch.sh` gets a fake metadata address that serves an interruption warning. This tests the same path (spot-watch → teardown) as a real interruption:

```bash
sudo systemctl stop spot-watch
mkdir -p /tmp/imds/latest/meta-data/spot
echo '{"action":"terminate","time":"2099-01-01T00:00:00Z"}' > /tmp/imds/latest/meta-data/spot/instance-action
python3 -m http.server 8169 --bind 127.0.0.1 --directory /tmp/imds >/dev/null 2>&1 &

sudo IMDS_URL=http://127.0.0.1:8169 /var/scripts/spot-watch.sh   # starts teardown.sh and exits
kill %1
sudo cat /root/config/termination.txt
```

`python3 -m http.server` does not support `PUT`. `lib.sh` therefore gets no token and falls back to IMDSv1. Afterwards, start a new lifecycle with `sudo reboot`.

Whether AWS really sends the warning and whether the 2 minutes are enough is only shown by a real interruption: then `termination.txt` must be in the bucket.

## 6. Cleaning up {#cleanup}

**Run `sudo /var/scripts/teardown.sh` on the instance first.** `terminate-instances` does not trigger a spot warning, and the data since the last upload would be lost.

```bash
ID=$(iid)
aws ec2 terminate-instances --instance-ids "$ID"
aws ec2 wait instance-terminated --instance-ids "$ID"

# only if no further instances will follow:
aws ec2 delete-security-group --group-id "$SG"
aws ec2 delete-key-pair --key-name "$KEY"
```

The one-time spot request ends with the instance, and the volume is deleted along with it. Stopping (`stop-instances`) is not possible with `InstanceInterruptionBehavior=terminate`.

- **Costs:** A spot `t3.small` costs a few cents per hour. Outgoing traffic from AWS to an S3 endpoint outside AWS costs about $0.09 per GB.
- **AWS access key:** delete or deactivate it after the PoC.
- **Secrets:** see [Secrets](index.md#secrets).
