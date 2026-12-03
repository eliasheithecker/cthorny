#!/usr/bin/env bash
# Lädt die Quality-Control-Listen (s4_analyse/t5, hochgeladen in s6_upload/t2) eines Zeitraums aus dem
# daily-Speicher und merged sie. Benötigt: aws CLI (mit Profil), awk, sort, jq.
#
# Aufruf:
#   download_quality_control.sh [-p profil] [-e endpoint] [-o out_dir] [-c scanners.csv] [-n] s3://<bucket>[/<prefix>] FROM TO
#
#   FROM, TO      YYYY-MM-DD, beide einschließlich
#   -p profil     AWS-Profil (sonst AWS_PROFILE bzw. default)
#   -e endpoint   S3-Endpunkt, z. B. https://<ceph-url> (sonst aus dem Profil)
#   -o out_dir    Zielordner (Standard: ./quality_control_<FROM>_<TO>)
#   -c csv        scanners.csv für covered_now (Standard: analyser/editorial/scanners.csv)
#   -n            nicht herunterladen, nur die schon vorhandenen Dateien in out_dir/s3 mergen
#
# Ausgabe in out_dir:
#   <liste>_raw.tsv  je Liste (isc_not_editorial, hostname_filter_candidates) alle Tageszeilen
#                    untereinander, vorne die Spalte day
#   summary.json     beide Listen zusammengefasst, ein Objekt je Schlüssel (isc_id+domain bzw. domain):
#     hint                   new | extend_existing (related_editorial_ids gesetzt) | covered (covered_now gesetzt)
#     days_seen, first_day, last_day, ip_count_max, fcrdns_valid_count_max, hostname_count,
#     related_editorial_ids  vermuteter Eintrag der scanners.csv, dessen Suffix fehlt oder zu eng ist
#     covered_now            IDs der aktuellen scanners.csv, deren Suffix die Hostnamen inzwischen abdeckt
#     hostnames              alle eindeutigen Hostnamen im Zeitraum, sortiert
#     Sortiert: nicht abgedeckt zuerst, dann days_seen und ip_count_max absteigend.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LISTS=(isc_not_editorial hostname_filter_candidates)

usage() { sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

profile="" endpoint="" out_dir="" download=1
scanners_csv="$(cd "$SCRIPT_DIR/.." && pwd)/editorial/scanners.csv"
while getopts "p:e:o:c:nh" opt; do
    case "$opt" in
        p) profile="$OPTARG" ;;
        e) endpoint="$OPTARG" ;;
        o) out_dir="$OPTARG" ;;
        c) scanners_csv="$OPTARG" ;;
        n) download=0 ;;
        h) usage 0 ;;
        *) usage ;;
    esac
done
shift $((OPTIND - 1))
[[ $# -eq 3 ]] || usage
s3_uri="${1%/}" from="$2" to="$3"

for d in "$from" "$to"; do
    [[ "$d" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || { echo "Ungültiges Datum: $d (YYYY-MM-DD)" >&2; exit 1; }
done
[[ "$from" < "$to" || "$from" == "$to" ]] || { echo "FROM ($from) liegt nach TO ($to)" >&2; exit 1; }
[[ "$s3_uri" == s3://* ]] || { echo "Kein s3://-URI: $s3_uri" >&2; exit 1; }
[[ -f "$scanners_csv" ]] || { echo "scanners.csv nicht gefunden: $scanners_csv" >&2; exit 1; }
command -v jq >/dev/null || { echo "jq nicht gefunden" >&2; exit 1; }
out_dir="${out_dir:-./quality_control_${from}_${to}}"
s3_dir="$out_dir/s3"
mkdir -p "$s3_dir"

# Nächster Tag, BSD-date (macOS) oder GNU-date
next_day() {
    date -j -v+1d -f %Y-%m-%d "$1" +%Y-%m-%d 2>/dev/null || date -d "$1 + 1 day" +%Y-%m-%d
}

days=()
d="$from"
while [[ "$d" < "$to" || "$d" == "$to" ]]; do
    days+=("$d")
    d="$(next_day "$d")"
done

# Pfad eines Tages im Bucket wie utils.s3.date_partition: year=YYYY/month=MM/day=DD
partition() { echo "year=${1:0:4}/month=${1:5:2}/day=${1:8:2}"; }

if (( download )); then
    includes=()
    for d in "${days[@]}"; do includes+=(--include "$(partition "$d")/quality_control/*"); done
    aws_args=()
    [[ -n "$profile" ]] && aws_args+=(--profile "$profile")
    [[ -n "$endpoint" ]] && aws_args+=(--endpoint-url "$endpoint")
    echo "Lade ${#days[@]} Tage ($from bis $to) aus $s3_uri nach $s3_dir"
    aws "${aws_args[@]+"${aws_args[@]}"}" s3 sync "$s3_uri/" "$s3_dir/" --exclude "*" "${includes[@]}"
fi

summary_json="$out_dir/summary.json"
work_dir="$(mktemp -d)"
trap 'rm -rf "$work_dir"' EXIT

for list in "${LISTS[@]}"; do
    raw="$out_dir/${list}_raw.tsv"
    summary="$work_dir/$list.tsv"
    found=0
    : > "$raw"
    for d in "${days[@]}"; do
        f="$s3_dir/$(partition "$d")/quality_control/$list.tsv"
        [[ -f "$f" ]] || continue
        # Kopfzeile nur einmal, jede Zeile mit day davor
        awk -v day="$d" -v header=$(( found == 0 )) -F'\t' -v OFS='\t' '
            NR == 1 { if (header) print "day", $0; next }
            NF > 0  { print day, $0 }
        ' "$f" >> "$raw"
        found=$(( found + 1 ))
    done
    echo "$list: $found von ${#days[@]} Tagen gefunden"
    echo "$found" > "$work_dir/$list.found"
    if (( found == 0 )); then
        rm -f "$raw"
        : > "$summary"
        continue
    fi

    awk -F'\t' -v OFS='\t' -v header_file="$summary.header" '
        # 1. Datei: scanners.csv (id;name;type;url;suffix)
        FNR == NR {
            split($0, c, ";")
            if (FNR > 1 && c[5] != "") { n_suffix++; sid[n_suffix] = c[1]; suf[n_suffix] = tolower(c[5]) }
            next
        }
        # 2. Datei: Rohliste, Schlüsselspalten = alles zwischen day und ip_count
        FNR == 1 {
            for (i = 1; i <= NF; i++) col[$i] = i
            nkeys = col["ip_count"] - 2
            head = ""
            for (i = 2; i <= nkeys + 1; i++) head = head $i OFS
            print head "days_seen", "first_day", "last_day", "ip_count_max", "fcrdns_valid_count_max", \
                "hostname_count", "related_editorial_ids", "covered_now", "hostnames" > header_file
            next
        }
        {
            key = ""
            for (i = 2; i <= nkeys + 1; i++) key = key (i > 2 ? OFS : "") $i
            if (!(key in days)) { keys[++n_keys] = key; first[key] = $1 }
            days[key]++
            last[key] = $1
            if ($col["ip_count"] + 0 > ipmax[key] + 0) ipmax[key] = $col["ip_count"]
            if ($col["fcrdns_valid_count"] + 0 > fcmax[key] + 0) fcmax[key] = $col["fcrdns_valid_count"]
            add_list(rel, key, $col["related_editorial_ids"])
            add_hosts(key, $col["hostnames"])
        }
        function add_list(arr, key, csv,    parts, n, i) {
            n = split(csv, parts, ",")
            for (i = 1; i <= n; i++)
                if (parts[i] != "" && !((key, parts[i]) in seen_rel)) {
                    seen_rel[key, parts[i]] = 1
                    arr[key] = arr[key] (arr[key] == "" ? "" : ",") parts[i]
                }
        }
        function add_hosts(key, csv,    parts, n, i, h, j) {
            n = split(csv, parts, ",")
            for (i = 1; i <= n; i++) {
                h = parts[i]
                if (h == "" || ((key, h) in seen_host)) continue
                seen_host[key, h] = 1
                hcount[key]++
                hosts[key] = hosts[key] (hosts[key] == "" ? "" : ",") h
                # covered_now: endswith wie in t6_join_sources
                for (j = 1; j <= n_suffix; j++)
                    if (length(h) >= length(suf[j]) && substr(h, length(h) - length(suf[j]) + 1) == suf[j] \
                        && !((key, sid[j]) in seen_cov)) {
                        seen_cov[key, sid[j]] = 1
                        covered[key] = covered[key] (covered[key] == "" ? "" : ",") sid[j]
                    }
            }
        }
        END {
            # Vorne drei Sortierspalten, die nach dem sort wieder entfernt werden
            for (k = 1; k <= n_keys; k++) {
                key = keys[k]
                print (covered[key] == "" ? 0 : 1), days[key], ipmax[key] + 0, \
                    key, days[key], first[key], last[key], ipmax[key] + 0, fcmax[key] + 0, hcount[key] + 0, \
                    rel[key], covered[key], hosts[key]
            }
        }
    ' "$scanners_csv" "$raw" \
        | sort -t $'\t' -k1,1n -k2,2nr -k3,3nr -k4,4 | cut -f4- > "$summary.body"
    cat "$summary.header" "$summary.body" > "$summary"
    echo "  -> $raw"
done

# TSV-Zusammenfassung -> Liste von Objekten: Zahlen als Zahlen, kommagetrennte Felder als Arrays,
# leere domain (ISC-IPs ohne Hostname) als null
to_json() {
    jq -R -s '
        def list: if . == "" then [] else split(",") end;
        split("\n") | map(select(length > 0) | split("\t"))
        | if length == 0 then [] else
            .[0] as $head | .[1:]
            | map([$head, .] | transpose | map({(.[0]): .[1]}) | add
                | (.days_seen, .ip_count_max, .fcrdns_valid_count_max, .hostname_count) |= tonumber
                | (.related_editorial_ids, .covered_now) |= list
                | .hostnames |= (list | sort)
                | .domain |= (if . == "" then null else . end)
                | {hint: (if (.covered_now | length) > 0 then "covered"
                          elif (.related_editorial_ids | length) > 0 then "extend_existing"
                          else "new" end)} + .)
          end
    ' "$1"
}

jq -n \
    --arg from "$from" --arg to "$to" --argjson days "${#days[@]}" \
    --arg scanners_csv "$scanners_csv" \
    --argjson isc_found "$(cat "$work_dir/isc_not_editorial.found")" \
    --argjson hostname_found "$(cat "$work_dir/hostname_filter_candidates.found")" \
    --argjson isc "$(to_json "$work_dir/isc_not_editorial.tsv")" \
    --argjson hostname "$(to_json "$work_dir/hostname_filter_candidates.tsv")" \
    '{
        from: $from, to: $to, days_requested: $days, scanners_csv: $scanners_csv,
        isc_not_editorial: {days_found: $isc_found, count: ($isc | length), candidates: $isc},
        hostname_filter_candidates: {days_found: $hostname_found, count: ($hostname | length), candidates: $hostname}
    }' > "$summary_json"
echo "  -> $summary_json"
