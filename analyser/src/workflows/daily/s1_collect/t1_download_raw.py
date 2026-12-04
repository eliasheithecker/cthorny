import logging
from datetime import date
from pathlib import Path

from utils import Context, date_partition, run_aws_s3
from models.paths import WorkingFiles

log = logging.getLogger(__name__)

DESCRIPTOR_LINK_FILE = "descriptor-link.txt"
DESCRIPTOR_FILE = "descriptor.txt"
TERMINATION_FILE = "termination.txt"  # fehlt, solange der Lebenszyklus läuft


def download_raw(ctx: Context) -> None:
    """Lädt die Rohdaten des UTC-Tages per aws s3 sync aus dem raw-Speicher (s3.raw) nach raw/.

    Layout unterhalb des Prefix siehe docs/pages/reference/data-formats.md:
    1. Alle Dateien der Tagespartition (year=/month=/day=/hour=*/): packets-*.pcap.gz,
       thorny-*.jsonl.gz und descriptor-link.txt. Das lokale Layout spiegelt den Bucket.
    2. Genau die descriptor.txt und termination.txt der Lebenszyklen, auf die die
       descriptor-link.txt des Tages verweisen, nach raw/descriptors/provider=…/region=…/ip=…/<start>/.
       termination.txt fehlt, solange der Lebenszyklus läuft.
    ssh/ und tls/ werden nicht geladen. Mit download.region_filter lässt sich auf Regionen einschränken.
    sync überspringt bereits vorhandene, unveränderte Dateien, ein bestehendes raw/ wird also weiterverwendet.
    """
    raw_dir = ctx.workingPathOf(WorkingFiles.RAW_DIR)
    raw_dir.mkdir(parents=True, exist_ok=True)
    log.debug("raw_dir: %s", raw_dir)
    if not ctx.force_reload and any(raw_dir.iterdir()):
        log.info("raw/ existiert bereits und --force-reload nicht gesetzt, überspringe Download")
        return

    d = ctx.date_of_data
    store = ctx.config.store("raw")
    region_filter = ctx.config.download.region_filter
    log.info("Lade Rohdaten für %s aus %s (Region: %s)", d.isoformat(), store.dir_uri(), region_filter)

    # 1. Tagespartition: '*' passt in aws-Filtern auch auf '/', also alle hour=HH/
    run_aws_s3(
        store, "sync", store.dir_uri(), str(raw_dir),
        "--exclude", "*",
        "--include", f"provider=*/region={region_filter}/ip=*/{date_partition(d)}/*",
    )

    # 2. Verlinkte Deskriptoren
    descriptors_dir = ctx.workingPathOf(WorkingFiles.RAW_DESCRIPTORS_DIR)
    lifecycles = _linked_lifecycles(raw_dir, d)
    descriptor_keys = {f"{lc}/{DESCRIPTOR_FILE}" for lc in lifecycles}
    if lifecycles:
        log.info("Lade Deskriptoren und Terminierungen von %d verlinkten Lebenszyklen nach %s",
                 len(lifecycles), descriptors_dir)
        descriptors_dir.mkdir(parents=True, exist_ok=True)
        run_aws_s3(
            store, "sync", store.dir_uri(), str(descriptors_dir),
            "--exclude", "*",
            *(arg for lc in sorted(lifecycles)
              for name in (DESCRIPTOR_FILE, TERMINATION_FILE)
              for arg in ("--include", f"{lc}/{name}")),
        )
    else:
        log.warning("Keine %s für %s gefunden, lade keine Deskriptoren", DESCRIPTOR_LINK_FILE, d.isoformat())

    day_part = f"{date_partition(d)}/"
    descriptors = sum(1 for key in descriptor_keys if (descriptors_dir / key).is_file())
    terminations = sum(1 for lc in lifecycles if (descriptors_dir / lc / TERMINATION_FILE).is_file())
    handler_logs = sum(1 for p in raw_dir.rglob("thorny-*.jsonl.gz") if day_part in p.as_posix() and p.is_file())
    pcaps = sum(1 for p in raw_dir.rglob("*.pcap.gz") if day_part in p.as_posix() and p.is_file())
    log.info("Rohdaten in %s: %d Deskriptoren (%d terminiert), %d Handler-Logs, %d PCAPs des Tages",
             raw_dir, descriptors, terminations, handler_logs, pcaps)

    if descriptors < len(descriptor_keys):
        missing = sorted(k for k in descriptor_keys if not (descriptors_dir / k).is_file())
        log.warning("%d verlinkte Deskriptoren fehlen im Bucket: %s", len(missing), missing)

    if pcaps == 0:
        log.error("Keine PCAPs für %s gefunden", d.isoformat())
        raise SystemExit(f"Keine PCAPs für {d.isoformat()} in {raw_dir}")


def _linked_lifecycles(raw_dir: Path, d: date) -> set[str]:
    """Bucket-Ordner der Lebenszyklen, auf die die descriptor-link.txt des Tages verweisen.

    Aus raw/provider=p/region=r/ip=i/year=…/hour=HH/descriptor-link.txt mit Zeile <start>
    wird provider=p/region=r/ip=i/<start>. Eine Datei kann mehrere Zeilen haben.
    """
    day_part = f"{date_partition(d)}/"
    keys: set[str] = set()
    for link in raw_dir.rglob(DESCRIPTOR_LINK_FILE):
        if not link.is_file() or day_part not in link.as_posix():
            continue
        prefix = "/".join(link.relative_to(raw_dir).parts[:3])  # provider=…/region=…/ip=…
        for line in link.read_text().splitlines():
            start = line.strip()
            if start:
                keys.add(f"{prefix}/{start}")
    return keys
