# Deployment

| Component | Method | Purpose | Guide |
|---|---|---|---|
| **thorny** | locally in Docker | test scripts and thorny without the cloud | [Local](thorny/local.md) |
| | one spot instance via AWS CLI | proof of concept, troubleshooting | [AWS Spot (CLI)](thorny/aws-spot-cli.md) |
| | spot instances via Terraform | production: any number of sensors in any regions | [AWS Spot one-time (Terraform)](thorny/aws-spot-terraform.md) |
| **Analyser** | – | – | [Analyser](analyser.md) (coming soon) |
| **Viewer** | – | – | [Viewer](viewer.md) (coming soon) |

What needs to be set up beforehand (AWS permissions, S3, VM, tools) is described under [Prerequisites](prerequisites.md).

All methods for thorny go through the same [bootstrap chain](thorny/index.md#bootstrap-chain). They differ in who launches the VM and where it loads scripts and binary from. The two AWS methods require a [release](release.md) for a Git tag beforehand. The local method uses the working copy.

```mermaid
flowchart LR
    subgraph start["Who launches?"]
        DC["docker compose"]
        CLI["aws ec2 run-instances"]
        TF["terraform apply"]
    end
    DC -->|"file://, working copy"| ST[startup.sh]
    CLI -->|"user data, Git tag"| ST
    TF -->|"user data, Git tag"| ST
    ST --> SEN["Sensor<br/>thorny, gotrace, upload"]
    SEN --> S3[("S3Mock / S3")]
```
