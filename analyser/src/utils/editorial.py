"""Redaktionelle Listen: scanners.csv, hostname_keyword.csv, hostname_exclude_list.csv.

Quelle laut config.editorial: "local" liest aus local_dir (Standard analyser/editorial),
"url" lädt <url>/<datei> einmal je Arbeitsverzeichnis nach interim/editorial/ herunter.
"""

import csv
import logging
import urllib.request
from pathlib import Path

from models.paths import WorkingFiles

from .context import Context

log = logging.getLogger(__name__)

# analyser/editorial (diese Datei liegt in analyser/src/utils/)
DEFAULT_DIR = Path(__file__).resolve().parents[2] / "editorial"

SCANNERS_FILE = "scanners.csv"  # id;name;type;url;suffix
HOSTNAME_KEYWORD_FILE = "hostname_keyword.csv"  # Spalte keyword
HOSTNAME_EXCLUDE_FILE = "hostname_exclude_list.csv"  # Spalte exclude

# In diesem Prozess bereits heruntergeladene Dateien: auch mit --force-reload nur einmal je Lauf laden,
# damit alle Schritte dieselbe Version sehen
_downloaded: set[Path] = set()


def editorial_file(ctx: Context, name: str) -> Path:
    """Lokaler Pfad einer redaktionellen Liste; bei source "url" wird sie bei Bedarf heruntergeladen."""
    cfg = ctx.config.editorial
    if cfg.source == "local":
        path = Path(cfg.local_dir) if cfg.local_dir else DEFAULT_DIR
        path = path / name
        if not path.is_file():
            raise FileNotFoundError(f"Redaktionelle Liste nicht gefunden: {path}")
        return path

    path = ctx.workingPathOf(WorkingFiles.EDITORIAL_DIR) / name
    if path in _downloaded or (not ctx.force_reload and path.is_file()):
        log.debug("Redaktionelle Liste %s bereits heruntergeladen: %s", name, path)
        return path
    url = f"{cfg.url.rstrip('/')}/{name}"
    log.info("Lade redaktionelle Liste %s von %s", name, url)
    with urllib.request.urlopen(url, timeout=cfg.timeout_seconds) as response:
        data = response.read()
    path.parent.mkdir(parents=True, exist_ok=True)
    # Erst in eine temporäre Datei schreiben, damit ein abgebrochener Download nicht als fertig gilt
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_bytes(data)
    tmp.replace(path)
    _downloaded.add(path)
    return path


def read_column(path: Path, column: str) -> list[str]:
    """Nicht-leere, eindeutige Werte einer Spalte einer CSV mit Kopfzeile (Reihenfolge bleibt erhalten)."""
    with path.open(newline="") as f:
        reader = csv.DictReader(f)
        if column not in (reader.fieldnames or []):
            raise ValueError(f"Spalte {column!r} fehlt in {path} (gefunden: {reader.fieldnames})")
        values = (row[column].strip() for row in reader if row[column])
        return list(dict.fromkeys(v for v in values if v))


def load_hostname_keywords(ctx: Context) -> list[str]:
    return read_column(editorial_file(ctx, HOSTNAME_KEYWORD_FILE), "keyword")


def load_hostname_exclude_list(ctx: Context) -> list[str]:
    return read_column(editorial_file(ctx, HOSTNAME_EXCLUDE_FILE), "exclude")


def load_editorial_suffixes(ctx: Context) -> list[tuple[str, str]]:
    """(id, suffix) aller Einträge der scanners.csv; suffix kann leer sein."""
    with editorial_file(ctx, SCANNERS_FILE).open(newline="") as f:
        return [
            (row["id"].strip(), (row["suffix"] or "").strip().lower())
            for row in csv.DictReader(f, delimiter=";")
        ]
