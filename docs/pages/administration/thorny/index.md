# Deploying thorny

This page describes what all deployment methods have in common: the bootstrap chain, checking whether a sensor is running, and handling secrets. The methods themselves are described on the subpages:

- [Local test](../../developer/thorny-local.md) (Developer): one sensor in Docker, with S3Mock and a fake metadata service
- [AWS Spot (CLI)](aws-spot-cli.md): one instance by hand, without Terraform
- [AWS Spot one-time (Terraform)](aws-spot-terraform.md): many instances in many regions

Both AWS methods require a [release](../../developer/release.md) for the desired Git tag beforehand.

## Bootstrap chain {#bootstrap-chain}

All cloud methods end up in the same sequence: cloud-init runs the user data on **every** boot, and the user data loads `startup.sh` from the Git tag.

```mermaid
flowchart LR
    TF["Terraform / AWS CLI"] -->|user_data| CI["cloud-init<br/>userData.sh.tpl"]
    CI -->|"curl startup.sh @ tag"| ST[startup.sh]
    ST -->|scripts @ tag| SCR["/var/scripts"]
    ST -->|release @ tag| TH[thorny + config]
    ST -->|gitlab.git.nrw| GT[gotrace]
    ST -->|aws s3 cp| S3[("S3: descriptor, ssh, tls")]
    ST -->|systemctl, cron| SVC[services]
```

The user data is `userData.sh.tpl` with the values filled in. `startup.sh` receives seven arguments:

| # | Argument | Example |
|---|---|---|
| 1 | Bucket | `thorny-data` |
| 2 | S3 endpoint | `https://s3.example.org` |
| 3, 4 | Access and secret key | dedicated keys for this bucket only |
| 5 | Webhook password | `openssl rand -hex 24` |
| 6 | Provider | `aws` |
| 7 | Region, the AZ on AWS | `eu-central-1a` |

What `startup.sh` then does in detail is described under [Deploy scripts → Startup](../../developer/architecture/thorny/scripts/start.md).

## Checking whether a sensor is running {#verify}

=== "Without SSH"

    The output of `startup.sh` is in the console log. It is often only complete a few minutes after the boot:

    ```bash
    aws ec2 get-console-output --region <region> --instance-id <id> --latest --output text | tail -n 50
    ```

=== "Via SSH"

    ```bash
    ssh -i ~/.ssh/cthorny -p 28763 ubuntu@<ip>
    sudo tail -n 50 /var/log/cloud-init-output.log   # output of startup.sh
    systemctl status thorny gotrace spot-watch --no-pager
    sudo cat /root/config/aws/config                 # endpoint_url + path style
    ls -l /var/spool/gotrace /var/spool/thorny
    sudo tail -f /var/log/cthorny-upload.log
    ```

=== "In the bucket"

    ```bash
    aws --profile cthorny-s3 s3 ls --recursive s3://<bucket>/provider=aws/
    ```

    - immediately: `…/<start>/descriptor.txt`, plus `ssh/` and `tls/`
    - after the first full window plus 1 minute: `…/hour=…/packets-*.pcap.gz`, `thorny-*.jsonl.gz` and `descriptor-link.txt`

=== "From outside"

    ```bash
    ssh root@<ip>     # port 22 must reach thorny; enter any password
    nc <ip> 25        # SMTP banner "220 … ESMTP Postfix"
    ```

    *EC2 Instance Connect* in the AWS console does not work: it connects to port 22, where thorny responds.

## Secrets {#secrets}

The S3 keys and the webhook password are stored in plain text in several places:

- in the user data, readable by anyone with `ec2:Describe*` in the AWS account and via IMDS (`/latest/user-data`)
- on the instance under `/root/config/` and `/var/lib/cloud/instance/user-data.txt`
- with Terraform, additionally in `terraform.tfvars` and `terraform.tfstate`
- with the CLI method, in the local `userdata.txt`

Therefore:

- use dedicated keys that are valid only for this bucket, ideally without delete permission
- never commit files containing secrets. In `aws-spot-one-time/`, `.gitignore` already excludes them.
- rotate keys after test phases

The SSM Parameter Store with an IAM role for the instance would be better. The deployment does without it so that it also works without the `iam:PassRole` permission.
