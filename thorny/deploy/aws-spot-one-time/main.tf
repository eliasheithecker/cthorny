locals {
  common_tags = {
    Owner   = var.owner
    Project = var.name_prefix
  }

  # Regions with at least one sensor. Security group and key pair only exist there.
  regions = { for r, n in var.instances : r => n if n > 0 }

  # One entry per sensor: "eu-central-1-0" => { region, index }
  sensors = merge([
    for r, n in local.regions : {
      for i in range(n) : "${r}-${i}" => { region = r, index = i }
    }
  ]...)

  # AZs of a region that offer the instance type, sorted for a stable assignment.
  azs = {
    for r in keys(local.regions) : r => sort(setintersection(
      data.aws_availability_zones.region[r].names,
      data.aws_ec2_instance_type_offerings.region[r].locations,
    ))
  }

  # Sensors are spread round-robin over the AZs: index 0 -> first AZ, 1 -> second, ...
  sensor_az = {
    for k, s in local.sensors : k =>
    length(local.azs[s.region]) > 0 ? local.azs[s.region][s.index % length(local.azs[s.region])] : null
  }
}

# ------------------------------------------------------------------ lookups per region

data "aws_ami" "ubuntu" {
  for_each = local.regions
  region   = each.key

  most_recent = true
  owners      = ["099720109477"] # Canonical

  filter {
    name   = "name"
    values = [var.ami_name_filter]
  }
  filter {
    name   = "architecture"
    values = ["x86_64"]
  }
  filter {
    name   = "state"
    values = ["available"]
  }
}

data "aws_availability_zones" "region" {
  for_each = local.regions
  region   = each.key

  state = "available"
  filter {
    name   = "zone-type"
    values = ["availability-zone"] # no Local or Wavelength Zones
  }
}

data "aws_ec2_instance_type_offerings" "region" {
  for_each = local.regions
  region   = each.key

  location_type = "availability-zone"
  filter {
    name   = "instance-type"
    values = [var.instance_type]
  }
}

# ------------------------------------------------------------------ per region
# The account cannot create VPCs, so everything runs in the default VPC.

resource "aws_security_group" "sensor" {
  for_each = local.regions
  region   = each.key

  name        = "${var.name_prefix}-sensor"
  description = "cthorny sensor: telescope, all inbound traffic"
  # no vpc_id -> default VPC

  # Telescope: gotrace sees everything, thorny answers on 22/23/25/389.
  # Real sshd listens on 28763 (key login only).
  ingress {
    description      = "telescope"
    protocol         = "-1"
    from_port        = 0
    to_port          = 0
    cidr_blocks      = ["0.0.0.0/0"]
    ipv6_cidr_blocks = ["::/0"]
  }

  egress {
    protocol         = "-1"
    from_port        = 0
    to_port          = 0
    cidr_blocks      = ["0.0.0.0/0"]
    ipv6_cidr_blocks = ["::/0"]
  }

  tags = { Name = "${var.name_prefix}-sensor" }
}

resource "aws_key_pair" "sensor" {
  for_each = local.regions
  region   = each.key

  key_name   = "${var.name_prefix}-sensor"
  public_key = var.ssh_public_key
}

# ------------------------------------------------------------------ sensors

resource "aws_instance" "sensor" {
  for_each = local.sensors
  region   = each.value.region

  ami               = data.aws_ami.ubuntu[each.value.region].id
  instance_type     = var.instance_type
  availability_zone = local.sensor_az[each.key] # no subnet_id -> default subnet of this AZ (public IPv4 on launch)
  key_name          = aws_key_pair.sensor[each.value.region].key_name

  vpc_security_group_ids = [aws_security_group.sensor[each.value.region].id]

  instance_market_options {
    market_type = "spot"
    spot_options {
      spot_instance_type             = "one-time"
      instance_interruption_behavior = "terminate"
      max_price                      = var.spot_max_price
    }
  }

  # IMDSv2 only, lib.sh fetches a token
  metadata_options {
    http_endpoint = "enabled"
    http_tokens   = "required"
  }

  root_block_device {
    volume_size           = var.root_volume_size
    volume_type           = "gp3"
    delete_on_termination = true
  }

  # Same template as for the other providers. region = AZ (path segment region=… in S3).
  user_data = templatefile("${path.module}/userData.sh.tpl", {
    s3_bucket      = var.s3_bucket
    s3_location    = var.s3_endpoint
    s3_access_key  = var.s3_access_key
    s3_secret_key  = var.s3_secret_key
    webhook_pw     = var.webhook_pw
    region         = local.sensor_az[each.key]
    thorny_version = var.thorny_version
  })
  # A spot instance with interruption behavior "terminate" cannot be stopped,
  # so new user data (e.g. a new thorny_version) means a new instance.
  user_data_replace_on_change = true

  # Owner must also be on the root volume when it is created.
  volume_tags = merge(local.common_tags, { Name = "${var.name_prefix}-${each.key}" })

  tags = {
    Name          = "${var.name_prefix}-${each.key}"
    ThornyVersion = var.thorny_version
  }

  lifecycle {
    # A new Ubuntu AMI must not replace running sensors. New instances
    # (more sensors, after an interruption) get the newest AMI anyway.
    ignore_changes = [ami]

    precondition {
      condition     = local.sensor_az[each.key] != null
      error_message = "No availability zone in ${each.value.region} offers ${var.instance_type}."
    }
  }
}
