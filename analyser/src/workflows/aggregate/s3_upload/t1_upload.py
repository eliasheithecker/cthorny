import logging

from models import WorkingFiles
from utils import AGGREGATED_RESULT_KIND, S3_PROFILE, Context, results_prefix_uri, run_aws_s3

from ..s2_analyse.t2_write_aggregated_result import OUTPUT_FILES

log = logging.getLogger(__name__)


def upload_aggregated_result(ctx: Context) -> None:
    """Lädt results/aggregated/ (<window>.json je Fenster + metadata.json) nach
    s3://<bucket>/results/year=<YYYY>/month=<MM>/day=<DD>/aggregated/ hoch.

    Bereits vorhandene Dateien im Bucket werden überschrieben.
    """
    result_dir = ctx.workingPathOf(WorkingFiles.AGGREGATED_RESULTS_DIR)
    missing = [f for f in OUTPUT_FILES if not (result_dir / f).is_file()]
    if missing:
        log.warning("Aggregierte Dateien fehlen in %s: %s", result_dir, missing)
        raise FileNotFoundError(f"Aggregierte Dateien fehlen in {result_dir}: {missing}")

    target = results_prefix_uri(ctx.date_of_data, AGGREGATED_RESULT_KIND)
    log.info("Lade %s nach %s hoch (Profil: %s)", result_dir, target, S3_PROFILE or "aus Umgebung")
    run_aws_s3(
        "cp", str(result_dir), target, "--recursive",
        "--exclude", "*", *(arg for f in OUTPUT_FILES for arg in ("--include", f)),
    )
    log.info("%d aggregierte Dateien hochgeladen nach %s", len(OUTPUT_FILES), target)
