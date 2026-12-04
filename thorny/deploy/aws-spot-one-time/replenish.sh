#!/usr/bin/env bash
# Replaces interrupted spot sensors: terraform plan, and apply it only if it does nothing but create sensors.
# Anything else in the plan (replace, destroy, update, security groups, key pairs) would terminate running
# sensors without a teardown, so it is left to a human: the script applies nothing and exits with 3.
# Docs: Administration → thorny → Automatic replenishment. Needs terraform and jq.
#
#   ./replenish.sh                    plan and apply if it only creates sensors
#   ./replenish.sh --dry-run          only plan and show what would happen
#   sudo ./replenish.sh --install-timer [--user <name>]   systemd timer, 06:00 and 18:00 UTC
#
# Exit codes: 0 ok, 1 error (the next run tries again), 3 the plan needs a human.
set -euo pipefail

SERVICE=cthorny-replenish
PLAN=replenish.tfplan

mode=run run_user=${SUDO_USER:-}
while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) mode=dry-run; shift ;;
        --install-timer) mode=install; shift ;;
        --user) run_user=$2; shift 2 ;;
        -h|--help) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "unknown option: $1" >&2; exit 1 ;;
    esac
done

cd "$(dirname "$0")"
here=$(pwd -P)

if [ "$mode" = install ]; then
    [ -n "$run_user" ] || { echo "--user <name>: the user who owns the state and the AWS profile" >&2; exit 1; }
    cat > "/etc/systemd/system/$SERVICE.service" <<EOF
[Unit]
Description=cthorny: replace interrupted spot sensors
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
User=$run_user
WorkingDirectory=$here
ExecStart=$here/replenish.sh
EOF
    cat > "/etc/systemd/system/$SERVICE.timer" <<EOF
[Unit]
Description=cthorny: replace interrupted spot sensors (06:00 and 18:00 UTC)

[Timer]
OnCalendar=*-*-* 06,18:00:00 UTC
Persistent=true

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload
    systemctl enable --now "$SERVICE.timer"
    echo "==> timer installed (as $run_user), logs: journalctl -u $SERVICE"
    exit 0
fi

umask 077   # the plan contains the user data with the S3 keys
trap 'rm -f "$PLAN"' EXIT
export TF_IN_AUTOMATION=1
terraform init -input=false -no-color >/dev/null

rc=0
terraform plan -input=false -no-color -detailed-exitcode -out="$PLAN" || rc=$?
[ "$rc" -ne 1 ] || exit 1
[ "$rc" -ne 0 ] || { echo "==> nothing to do: all sensors are running"; exit 0; }

# every change except "create aws_instance.sensor[...]"
other=$(terraform show -json "$PLAN" | jq -r '
    .resource_changes[]?
    | select(.change.actions != ["no-op"] and .change.actions != ["read"])
    | select((.change.actions == ["create"] and (.address | startswith("aws_instance.sensor["))) | not)
    | "\(.change.actions | join(","))\t\(.address)"')
if [ -n "$other" ]; then
    echo "The plan contains changes that are not applied automatically:" >&2
    echo "$other" | sed 's/^/    /' >&2
    echo "Run 'terraform plan' in $here, check it and apply by hand (teardown first for replaced or destroyed sensors)." >&2
    exit 3
fi

if [ "$mode" = dry-run ]; then
    echo "==> dry run: would apply the plan above"
    exit 0
fi
terraform apply -input=false -no-color "$PLAN"
