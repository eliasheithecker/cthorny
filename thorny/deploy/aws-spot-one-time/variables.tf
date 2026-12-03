# ------------------------------------------------------------------ deployment

variable "instances" {
  description = "Number of spot sensors per AWS region, e.g. { \"eu-central-1\" = 2, \"us-east-1\" = 1 }. 0 or a missing region means no sensor there."
  type        = map(number)

  validation {
    condition     = alltrue([for r, n in var.instances : can(regex("^[a-z]{2}(-[a-z]+)+-[0-9]$", r)) && n >= 0 && floor(n) == n])
    error_message = "Keys must be region names (e.g. eu-central-1), values whole numbers >= 0."
  }
}

variable "thorny_version" {
  description = "Git tag whose scripts and release are deployed, e.g. v0.2.0. Changing it replaces all instances."
  type        = string

  validation {
    condition     = can(regex("^(thorny-)?v[0-9]", var.thorny_version)) # thorny-v…: tags before the shared release
    error_message = "Expected a release tag like v0.2.0."
  }
}

variable "instance_type" {
  description = "EC2 instance type, x86_64 only (gotrace is amd64 only)."
  type        = string
  default     = "t3.small"
}

variable "root_volume_size" {
  description = "Root volume in GiB (gp3)."
  type        = number
  default     = 16
}

variable "spot_max_price" {
  description = "Maximum spot price in USD per hour. null = on-demand price as the cap."
  type        = string
  default     = null
}

variable "ami_name_filter" {
  description = "Name filter for Canonical's Ubuntu AMIs. The newest match per region is used."
  type        = string
  default     = "ubuntu/images/hvm-ssd*/ubuntu-jammy-22.04-amd64-server-*"
}

variable "ssh_public_key" {
  description = "Public SSH key (one line, e.g. ssh-ed25519 AAAA...) for ubuntu@<ip> -p 28763. Imported as a key pair into every region."
  type        = string
}

variable "name_prefix" {
  description = "Prefix for the Name tag, security group and key pair."
  type        = string
  default     = "cthorny"
}

# ------------------------------------------------------------------ AWS account

variable "aws_profile" {
  description = "AWS CLI profile with the keys of the IAM user."
  type        = string
  default     = "cthorny-ec2"
}

variable "home_region" {
  description = "Region of the provider itself. Does not affect where sensors run."
  type        = string
  default     = "eu-central-1"
}

variable "owner" {
  description = "Value of the Owner tag. Must equal the IAM username, otherwise every create call is denied."
  type        = string
}

# ------------------------------------------------------------------ secrets (startup.sh arguments)
# The template puts these in double quotes in a bash script, so they must not
# contain characters bash would interpret.

variable "s3_bucket" {
  description = "Bucket in the (Uni) S3."
  type        = string
}

variable "s3_endpoint" {
  description = "Full URL of the S3 API, e.g. https://s3.example.org."
  type        = string

  validation {
    condition     = can(regex("^https?://", var.s3_endpoint))
    error_message = "Must start with https:// (or http://)."
  }
}

variable "s3_access_key" {
  type      = string
  sensitive = true

  validation {
    condition     = can(regex("^[A-Za-z0-9+/=_.-]+$", var.s3_access_key))
    error_message = "Only letters, digits and + / = _ . - are allowed (bash quoting in the user data)."
  }
}

variable "s3_secret_key" {
  type      = string
  sensitive = true

  validation {
    condition     = can(regex("^[A-Za-z0-9+/=_.-]+$", var.s3_secret_key))
    error_message = "Only letters, digits and + / = _ . - are allowed (bash quoting in the user data)."
  }
}

variable "webhook_pw" {
  description = "Webhook password, e.g. from `openssl rand -hex 24`."
  type        = string
  sensitive   = true

  validation {
    # startup.sh inserts it with sed s/…/…/, so no / or &.
    condition     = can(regex("^[A-Za-z0-9]{16,}$", var.webhook_pw))
    error_message = "At least 16 letters or digits."
  }
}
