import csv
import datetime as dt
import json
import logging
from dataclasses import dataclass
from pathlib import Path

from utils import Context
from models.paths import WorkingFiles

log = logging.getLogger(__name__)

DESCRIPTOR_FILE = "descriptor.txt"
TERMINATION_FILE = "termination.txt"

# Spalten von descriptors.csv (mit Header), eine Zeile pro Sensor-IP
SENSOR_COLUMNS = ["ipv4", "hostname", "region", "version", "last_start", "last_end", "running", "lifecycles_completed"]


@dataclass
class Lifecycle:
    """Ein Lebenszyklus aus raw/descriptors/provider=…/region=…/ip=…/<start>/."""

    ipv4: str
    ipv6: str
    hostname: str
    region: str
    version: str  # Release-Tag (THORNY_VERSION), leer ohne version im Deskriptor
    start: dt.datetime
    listen_end: dt.datetime | None  # None ohne termination.txt (läuft noch oder kein sauberer Teardown)


def extract_sensors(ctx: Context) -> None:
    """Fasst die Lebenszyklen aus raw/descriptors je Sensor-IP zusammen.

    Pro IP (D = ctx.date_of_data, UTC):
      hostname, region, version aus dem jüngsten Lebenszyklus (höchster <start>)
      last_start                Start des jüngsten Lebenszyklus
      running                   jüngster Lebenszyklus hat kein listen_end vor Ende von D
      last_end                  listen_end des jüngsten Lebenszyklus, falls nicht running
      lifecycles_completed      Lebenszyklen mit listen_end an D; so zählt jeder Lebenszyklus
                                genau an einem Tag, auch wenn die Auswertung später läuft
    Zusätzlich ips.csv (ipv4, ipv6) und ips_v4.csv für t5_filter_pcap.
    """
    sensors_dir = ctx.workingPathOf(WorkingFiles.SENSORS_DIR)
    if not ctx.force_reload and sensors_dir.exists() and any(sensors_dir.iterdir()):
        log.info("Sensor-Daten bereits extrahiert, überspringe Schritt")
        return

    raw_descriptors_dir = ctx.workingPathOf(WorkingFiles.RAW_DESCRIPTORS_DIR)
    lifecycles = [read_lifecycle(p) for p in sorted(raw_descriptors_dir.rglob(DESCRIPTOR_FILE)) if p.is_file()]
    if not lifecycles:
        log.error("Keine Deskriptoren gefunden")
        raise SystemExit(f"Keine {DESCRIPTOR_FILE} in {raw_descriptors_dir}")

    day_start = dt.datetime.combine(ctx.date_of_data, dt.time(), tzinfo=dt.UTC)
    day_end = day_start + dt.timedelta(days=1)

    by_ip: dict[str, list[Lifecycle]] = {}
    for lc in lifecycles:
        by_ip.setdefault(lc.ipv4, []).append(lc)

    rows = []
    for ipv4, ip_lifecycles in sorted(by_ip.items()):
        latest = max(ip_lifecycles, key=lambda lc: lc.start)
        running = latest.listen_end is None or latest.listen_end >= day_end
        rows.append({
            "ipv4": ipv4,
            "hostname": latest.hostname,
            "region": latest.region,
            "version": latest.version,
            "last_start": _iso(latest.start),
            "last_end": "" if running else _iso(latest.listen_end),
            "running": str(running).lower(),
            "lifecycles_completed": sum(
                1 for lc in ip_lifecycles if lc.listen_end is not None and day_start <= lc.listen_end < day_end
            ),
        })

    sensors_dir.mkdir(parents=True, exist_ok=True)

    descriptors_file = ctx.workingPathOf(WorkingFiles.SENSORS_DESCRIPTORS)
    with descriptors_file.open("w", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=SENSOR_COLUMNS)
        writer.writeheader()
        writer.writerows(rows)
    log.info("%d Lebenszyklen zu %d Sensoren zusammengefasst, gespeichert in %s",
             len(lifecycles), len(rows), descriptors_file)

    ips = sorted({(lc.ipv4, lc.ipv6) for lc in lifecycles})
    ips_file = ctx.workingPathOf(WorkingFiles.SENSORS_IPs)
    with ips_file.open("w", newline="", encoding="utf-8") as f:
        writer = csv.writer(f)
        writer.writerow(["ipv4", "ipv6"])
        writer.writerows(ips)
    log.info("Extrahierte Sensor-IPs gespeichert in %s", ips_file)

    ipv4_file = ctx.workingPathOf(WorkingFiles.SENSORS_IPsV4)
    with ipv4_file.open("w", newline="", encoding="utf-8") as f:
        f.writelines(f"{ipv4}\n" for ipv4 in sorted(by_ip))
    log.info("Extrahierte Sensor-IPv4 gespeichert in %s", ipv4_file)


def read_lifecycle(descriptor_file: Path) -> Lifecycle:
    """Liest descriptor.txt (JSON, ggf. über mehrere Zeilen) und die termination.txt daneben.

    Der Start steht nur im Ordnernamen (<start>), die IP zusätzlich im Ordner ip=a-b-c-d.
    """
    descriptor = json.loads(descriptor_file.read_text(encoding="utf-8"))
    lifecycle_dir = descriptor_file.parent
    ip_from_dir = lifecycle_dir.parent.name.removeprefix("ip=").replace("-", ".")

    termination_file = lifecycle_dir / TERMINATION_FILE
    listen_end = None
    if termination_file.is_file():
        termination = _read_key_values(termination_file)
        if "listen_end" in termination:
            listen_end = _from_unix(termination["listen_end"])
        else:
            log.warning("%s ohne listen_end, Lebenszyklus gilt als nicht beendet", termination_file)

    return Lifecycle(
        ipv4=descriptor.get("ipv4") or ip_from_dir,
        ipv6=descriptor.get("ipv6", ""),
        hostname=descriptor.get("hostname", ""),
        region=descriptor.get("region", ""),
        version=descriptor.get("version", ""),
        start=_from_unix(lifecycle_dir.name),
        listen_end=listen_end,
    )


def _read_key_values(path: Path) -> dict[str, str]:
    """termination.txt: Zeilen der Form key=value."""
    result = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        key, sep, value = line.partition("=")
        if sep:
            result[key.strip()] = value.strip()
    return result


def _from_unix(seconds: str) -> dt.datetime:
    return dt.datetime.fromtimestamp(int(seconds), dt.UTC)


def _iso(ts: dt.datetime) -> str:
    return ts.strftime("%Y-%m-%dT%H:%M:%SZ")
