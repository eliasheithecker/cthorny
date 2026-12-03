import logging

from models import WorkingFiles
from utils import Context, date_partition, run_aws_s3

from ..s2_analyse.t2_write_aggregated_result import OUTPUT_FILES

log = logging.getLogger(__name__)


def upload_aggregated_result(ctx: Context) -> None:
    """Lädt results/aggregated/ (<window>.json je Fenster + metadata.json) in den aggregated-Speicher
    (s3.aggregated) nach <prefix>/year=<YYYY>/month=<MM>/day=<DD>/ hoch.

    Bereits vorhandene Dateien im Bucket werden überschrieben.
    """
    result_dir = ctx.workingPathOf(WorkingFiles.AGGREGATED_RESULTS_DIR)
    missing = [f for f in OUTPUT_FILES if not (result_dir / f).is_file()]
    if missing:
        log.warning("Aggregierte Dateien fehlen in %s: %s", result_dir, missing)
        raise FileNotFoundError(f"Aggregierte Dateien fehlen in {result_dir}: {missing}")

    store = ctx.config.store("aggregated")
    target = store.dir_uri(date_partition(ctx.date_of_data))
    log.info("Lade %s nach %s hoch", result_dir, target)
    run_aws_s3(
        store, "cp", str(result_dir), target, "--recursive",
        "--exclude", "*", *(arg for f in OUTPUT_FILES for arg in ("--include", f)),
    )
    log.info("%d aggregierte Dateien hochgeladen nach %s", len(OUTPUT_FILES), target)
