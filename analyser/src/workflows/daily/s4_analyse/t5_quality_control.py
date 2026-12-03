import logging
from pathlib import Path

import pandas as pd

from utils import Context, load_editorial_suffixes, registered_domain, related_editorial_ids
from models.paths import WorkingFiles

log = logging.getLogger(__name__)

# Spalten je Gruppe in beiden Listen (nach den Schlüsselspalten)
VALUE_COLUMNS = ["ip_count", "hostname_count", "fcrdns_valid_count", "related_editorial_ids", "hostnames"]


def quality_control(ctx: Context) -> None:
    """
    Schreibt zwei Kandidatenlisten zur Erweiterung der scanners.csv, je eine Zeile pro Domain:

    isc_not_editorial.tsv           ISC-Research-Scanner ohne Treffer in scanners.csv
      isc_id | domain | ip_count | hostname_count | fcrdns_valid_count | related_editorial_ids | hostnames
      (IPs ohne Hostname: domain leer, eine Zeile je isc_id)

    hostname_filter_candidates.tsv  passed_hostname_filter, aber weder in scanners.csv noch bei ISC
      domain | ip_count | hostname_count | fcrdns_valid_count | related_editorial_ids | hostnames

    domain = Domain unter dem öffentlichen Suffix (tldextract), related_editorial_ids = vermutlich
    zugehöriger Eintrag der scanners.csv, dessen Suffix fehlt oder zu eng ist. Listen kommagetrennt.
    """
    input_file = ctx.workingPathOf(WorkingFiles.ALL_SCANNER_JOINED_VALIDATED)
    isc_output_file = ctx.workingPathOf(WorkingFiles.QC_ISC_NOT_EDITORIAL)
    hostname_output_file = ctx.workingPathOf(WorkingFiles.QC_HOSTNAME_FILTER_CANDIDATES)

    if not ctx.force_reload and isc_output_file.exists() and hostname_output_file.exists():
        log.info("Quality control lists already exist, skipping step")
        return
    Path(isc_output_file.parent).mkdir(parents=True, exist_ok=True)
    log.debug("output_dir created: %s", isc_output_file.parent)

    scanners = pd.read_csv(input_file, sep="\t", dtype=str, keep_default_na=False)
    scanners["hostname"] = scanners["hostname"].str.strip().str.lower()
    scanners["domain"] = scanners["hostname"].map(registered_domain)
    scanners["fcrdns_valid"] = scanners["fcrdns_valid"].str.lower() == "true"

    not_editorial = scanners["editorial_id"] == ""
    has_isc = scanners["isc_id"] != ""
    passed_filter = scanners["passed_hostname_filter"].str.lower() == "true"

    editorial_suffixes = load_editorial_suffixes(ctx)
    isc = summarize(scanners[not_editorial & has_isc], ["isc_id", "domain"], editorial_suffixes)
    write_tsv(isc, isc_output_file)
    log.info("%d ISC candidate groups saved to %s", len(isc), isc_output_file)

    hostname = summarize(scanners[not_editorial & ~has_isc & passed_filter], ["domain"], editorial_suffixes)
    write_tsv(hostname, hostname_output_file)
    log.info("%d hostname filter candidate groups saved to %s", len(hostname), hostname_output_file)


def summarize(rows: pd.DataFrame, keys: list[str], editorial_suffixes: list[tuple[str, str]]) -> pd.DataFrame:
    """Eine Zeile je keys mit Anzahlen, vermutetem Editorial-Eintrag und allen Hostnamen."""
    if rows.empty:
        return pd.DataFrame(columns=[*keys, *VALUE_COLUMNS])

    groups = (
        rows.groupby(keys, sort=False)
        .agg(
            ip_count=("ip", "nunique"),
            hostname_count=("hostname", lambda h: h[h != ""].nunique()),
            fcrdns_valid_count=("fcrdns_valid", "sum"),
            hostnames=("hostname", lambda h: ",".join(sorted(set(h) - {""}))),
        )
        .reset_index()
    )
    groups["related_editorial_ids"] = groups["domain"].map(
        lambda d: ",".join(related_editorial_ids(d, editorial_suffixes))
    )
    return (
        groups[[*keys, *VALUE_COLUMNS]]
        .sort_values(["ip_count", *keys], ascending=[False, *[True] * len(keys)])
        .reset_index(drop=True)
    )


def write_tsv(df: pd.DataFrame, path: Path) -> None:
    df.to_csv(str(path), sep="\t", index=False, header=True)
