import logging

from utils import Context, QUALITY_CONTROL_DIR, day_key, run_aws_s3
from models import WorkingFiles

log = logging.getLogger(__name__)

QUALITY_CONTROL_FILES = [
    WorkingFiles.QC_ISC_NOT_EDITORIAL,
    WorkingFiles.QC_HOSTNAME_FILTER_CANDIDATES,
]


def upload_quality_control(ctx: Context) -> None:
    """Lädt die Kandidatenlisten der Qualitätskontrolle (s4_analyse/t5) in den daily-Speicher (s3.daily) nach
    <prefix>/year=<YYYY>/month=<MM>/day=<DD>/quality_control/<datei>.tsv hoch.

    Bereits vorhandene Dateien im Bucket werden überschrieben.
    """
    files = [ctx.workingPathOf(f) for f in QUALITY_CONTROL_FILES]
    missing = [f for f in files if not f.exists()]
    if missing:
        log.warning("Quality control files do not exist: %s", missing)
        raise FileNotFoundError(f"Quality control files do not exist: {missing}")

    store = ctx.config.store("daily")
    for file in files:
        target = store.uri(day_key(ctx.date_of_data, f"{QUALITY_CONTROL_DIR}/{file.name}"))
        log.info("Lade %s nach %s hoch", file, target)
        run_aws_s3(store, "cp", str(file), target)
    log.info("Quality-Control-Listen hochgeladen")
