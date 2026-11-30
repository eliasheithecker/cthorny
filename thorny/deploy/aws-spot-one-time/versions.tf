terraform {
  required_version = ">= 1.6"

  required_providers {
    aws = {
      source = "hashicorp/aws"
      # v6: every resource and data source has its own `region` argument,
      # so one provider manages all regions in a single state.
      version = "~> 6.0"
    }
  }
}

provider "aws" {
  profile = var.aws_profile
  region  = var.home_region # only for provider-level calls, resources set their own region

  # Sent with every create call. The IAM policy only allows creating
  # instances, volumes, security groups and key pairs with Owner=<username>.
  default_tags {
    tags = local.common_tags
  }
}
