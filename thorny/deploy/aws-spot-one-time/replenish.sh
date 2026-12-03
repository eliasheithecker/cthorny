#!/usr/bin/env bash
# Replaces interrupted spot sensors: terraform plan, then apply only what creates new sensors.
# Run it by hand or twice a day from a systemd timer (--install-timer). Docs: Administration → thorny →
# Automatic replenishment.
#
#   ./replenish.sh                    plan and apply new sensors (interrupted or added in terraform.tfvars)
#   ./replenish.sh --dry-run          only plan and show what would happen
#   sudo ./replenish.sh --install-timer [--user <name>] [--times 06:00,18:00]
#   sudo ./replenish.sh --uninstall-timer
#
# Safety rule: only "create" of aws_instance.sensor[...] is applied automatically. Anything else in the plan
# (must be replaced, will be destroyed, updated in-place, security groups, key pairs) would terminate running
# sensors without a teardown or changes more than sensors, so it is left to a human:
#   - the missing sensors are still created (targeted plan, checked again by the same rule),
#   - the other changes are listed, and the script exits with 3 (the systemd unit shows as failed).
#
# Exit codes: 0 ok (nothing to do or sensors created), 1 error (e.g. InsufficientInstanceCapacity; the next
# run tries again), 3 the plan contains changes that need a human.
set -euo pipefail

SERVICE=cthorny-replenish
UNIT_DIR=/etc/systemd/system
DEFAULT_TIMES=06:00,18:00
PLAN=replenish.tfplan
SENSOR_PREFIX='aws_instance.sensor['   # addresses of the sensors (compared as a plain prefix, not a regex)

usage() { sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }
log() { echo "==> $*"; }
die() { echo "ERROR: $*" >&2; exit 1; }

mode=run run_user="" times=$DEFAULT_TIMES
while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) mode=dry-run; shift ;;
        --install-timer) mode=install; shift ;;
        --uninstall-timer) mode=uninstall; shift ;;
        --user) run_user="${2:?--user needs a name}"; shift 2 ;;
        --times) times="${2:?--times needs HH:MM[,HH:MM...]}"; shift 2 ;;
        -h|--help) usage 0 ;;
        *) echo "unknown option: $1" >&2; usage 1 ;;
    esac
done

cd "$(dirname "$0")" || exit 1
here=$(pwd -P)

# ---------------------------------------------------------------- timer (root)
if [ "$mode" = uninstall ]; then
    [ "$(id -u)" -eq 0 ] || die "run with sudo"
    systemctl disable --now "$SERVICE.timer" 2>/dev/null || true
    rm -f "$UNIT_DIR/$SERVICE.timer" "$UNIT_DIR/$SERVICE.service"
    systemctl daemon-reload
    log "timer removed"
    exit 0
fi

if [ "$mode" = install ]; then
    [ "$(id -u)" -eq 0 ] || die "run with sudo"
    command -v systemctl >/dev/null || die "systemd not found (Linux only)"
    run_user=${run_user:-${SUDO_USER:-}}
    [ -n "$run_user" ] && [ "$run_user" != root ] || die "--user <name>: the user who owns the state and the AWS profile"
    id "$run_user" >/dev/null 2>&1 || die "user $run_user does not exist"

    calendars=()
    IFS=, read -r -a list <<<"$times"
    for t in "${list[@]}"; do
        [[ "$t" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || die "--times expects HH:MM in UTC, comma-separated, e.g. 06:00,18:00"
        calendars+=("OnCalendar=*-*-* $t:00 UTC")
    done

    log "test run as $run_user (--dry-run)"
    runuser -u "$run_user" -- "$here/replenish.sh" --dry-run \
        || die "the test run failed; fix it (state, terraform.tfvars, AWS profile of $run_user) and try again"

    cat > "$UNIT_DIR/$SERVICE.service" <<EOF
# written by $here/replenish.sh --install-timer
[Unit]
Description=cthorny: replace interrupted spot sensors (terraform apply, new sensors only)
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
User=$run_user
WorkingDirectory=$here
ExecStart=$here/replenish.sh
Environment=TF_IN_AUTOMATION=1
TimeoutStartSec=1h
EOF
    {
        echo "# written by $here/replenish.sh --install-timer"
        echo "[Unit]"
        echo "Description=cthorny: replace interrupted spot sensors ($times UTC)"
        echo
        echo "[Timer]"
        printf '%s\n' "${calendars[@]}"
        echo "Persistent=true"
        echo "Unit=$SERVICE.service"
        echo
        echo "[Install]"
        echo "WantedBy=timers.target"
    } > "$UNIT_DIR/$SERVICE.timer"
    systemctl daemon-reload
    systemctl enable --quiet "$SERVICE.timer"
    systemctl restart "$SERVICE.timer"
    cat <<EOF

Timer installed: $times UTC, as $run_user, in $here
  next runs:   systemctl list-timers $SERVICE.timer
  logs:        journalctl -u $SERVICE
  run now:     sudo systemctl start $SERVICE.service
  remove:      sudo $here/replenish.sh --uninstall-timer
EOF
    exit 0
fi

# ---------------------------------------------------------------- plan and apply
[ "$(id -u)" -ne 0 ] || die "do not run as root: run as the user who owns the state and the AWS profile"
for tool in terraform jq; do
    command -v "$tool" >/dev/null || die "$tool not found"
done
[ -f terraform.tfvars ] || die "terraform.tfvars missing in $here"
[ -f terraform.tfstate ] || die "terraform.tfstate missing in $here: the first apply is done by hand"

umask 077   # plans contain the user data with the S3 keys
# one run at a time (flock is Linux only; Terraform additionally locks the local state)
if command -v flock >/dev/null; then
    exec 9>.replenish.lock
    flock -n 9 || die "another replenish run is active"
fi
tmp=$(mktemp -d)
trap 'rm -rf "$tmp" "$PLAN"' EXIT

export TF_IN_AUTOMATION=1
# common flags right after the subcommand: Terraform ignores flags after a positional argument (the plan file)
tf() { local cmd=$1; shift; terraform "$cmd" -input=false -no-color "$@"; }

tf init -lockfile=readonly >"$tmp/init.log" 2>&1 || { cat "$tmp/init.log" >&2; die "terraform init failed"; }

# plan [extra args]: writes $PLAN, returns 0 (no changes) or 2 (changes); dies on errors
plan() {
    local rc=0
    tf plan -lock-timeout=5m -detailed-exitcode -out="$PLAN" "$@" >"$tmp/plan.log" 2>&1 || rc=$?
    if [ "$rc" -eq 1 ]; then
        cat "$tmp/plan.log" >&2
        die "terraform plan failed"
    fi
    grep -E '^(Plan:|No changes)' "$tmp/plan.log" | sed 's/^/    /' || true
    return "$rc"
}

# changes in $PLAN as "<actions>\t<address>", without no-op and read
changes() {
    terraform show -json "$PLAN" | jq -r '
        .resource_changes[]?
        | select(.change.actions != ["no-op"] and .change.actions != ["read"])
        | "\(.change.actions | join(","))\t\(.address)"'
}
creates() { awk -F'\t' -v p="$SENSOR_PREFIX" '$1 == "create" && index($2, p) == 1 { print $2 }'; }
others() { awk -F'\t' -v p="$SENSOR_PREFIX" '!($1 == "create" && index($2, p) == 1)'; }

apply_plan() {
    if [ "$mode" = dry-run ]; then
        log "dry run: would apply"
        return 0
    fi
    if ! tf apply -lock-timeout=5m "$PLAN" >"$tmp/apply.log" 2>&1; then
        cat "$tmp/apply.log" >&2
        if grep -q InsufficientInstanceCapacity "$tmp/apply.log"; then
            die "no spot capacity in at least one AZ (InsufficientInstanceCapacity); the next run tries again"
        fi
        die "terraform apply failed"
    fi
    grep -E '^(aws_instance\.sensor\[.*\]: Creation complete|Apply complete)' "$tmp/apply.log" || true
}

rc=0
plan || rc=$?
if [ "$rc" -eq 0 ]; then
    log "nothing to do: all sensors are running"
    exit 0
fi

all=$(changes)
new=$(creates <<<"$all")
other=$(others <<<"$all")

if [ -z "$other" ]; then
    if [ -z "$new" ]; then
        log "only output changes"
    else
        log "creating $(wc -l <<<"$new" | tr -d ' ') sensor(s):"
        sed 's/^/    /' <<<"$new"
    fi
    apply_plan
    exit 0
fi

# The plan contains more than new sensors: leave that to a human, but still replace missing sensors.
echo "The plan contains changes that are not applied automatically (see the Terraform docs, 'Read the plan'):" >&2
awk -F'\t' '{ printf "    %-16s %s\n", $1, $2 }' <<<"$other" >&2
if [ -n "$new" ]; then
    log "creating only the new sensors (targeted plan):"
    sed 's/^/    /' <<<"$new"
    targets=()
    while IFS= read -r a; do targets+=("-target=$a"); done <<<"$new"
    rc=0
    plan "${targets[@]}" || rc=$?
    if [ "$rc" -eq 2 ]; then
        still=$(changes | others)
        if [ -n "$still" ]; then
            echo "The targeted plan still contains other changes, applying nothing:" >&2
            awk -F'\t' '{ printf "    %-16s %s\n", $1, $2 }' <<<"$still" >&2
            exit 3
        fi
        apply_plan
    fi
fi
echo "Run 'terraform plan' in $here, check the changes and apply them by hand (teardown first for replaced or destroyed sensors)." >&2
exit 3
