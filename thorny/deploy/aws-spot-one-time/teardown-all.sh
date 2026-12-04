#!/usr/bin/env bash
# Runs teardown.sh on every sensor in the Terraform state (final upload + termination.txt).
# Use it before `terraform destroy` and before changes that replace instances (e.g. thorny_version):
# terminating an instance does not trigger the spot warning, so spot-watch never notices.
#   ./teardown-all.sh <ssh-private-key> [sensor ...]   e.g. ./teardown-all.sh ~/.ssh/cthorny eu-central-1-0
set -uo pipefail
cd "$(dirname "$0")" || exit 1

key=${1:?usage: $0 <ssh-private-key> [sensor ...]}
shift
only=$(printf '%s\n' "$@" | jq -R 'select(. != "")' | jq -s .)   # [] = all sensors

terraform output -json sensors \
  | jq -r --argjson only "$only" \
      'to_entries[] | select(($only | length) == 0 or (.key | IN($only[]))) | "\(.key) \(.value.public_ip)"' \
  | {
      while read -r name ip; do
        (
          if out=$(ssh -n -i "$key" -p 28763 -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 \
                     ubuntu@"$ip" 'sudo /var/scripts/teardown.sh && sudo cat /root/config/termination.txt' 2>&1); then
            status=ok
          else
            status=FAILED
          fi
          printf '== %s (%s): %s\n%s\n' "$name" "$ip" "$status" "$(sed 's/^/   /' <<<"$out")"
        ) &
      done
      wait
    }
