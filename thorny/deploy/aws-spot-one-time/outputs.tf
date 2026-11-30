output "sensors" {
  description = "All sensors: key => instance ID, AZ, public IP."
  value = {
    for k, i in aws_instance.sensor : k => {
      id        = i.id
      az        = i.availability_zone
      public_ip = i.public_ip
    }
  }
}

output "ssh" {
  description = "SSH command per sensor (real sshd on port 28763)."
  value       = { for k, i in aws_instance.sensor : k => "ssh -p 28763 ubuntu@${i.public_ip}" }
}

output "availability_zones" {
  description = "AZs per region that are used for the sensors (round-robin)."
  value       = local.azs
}
