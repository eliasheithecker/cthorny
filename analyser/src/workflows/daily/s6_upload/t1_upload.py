import logging

from utils import Context, DAILY_RESULT_FILE, day_key, run_aws_s3
from models import WorkingFiles

log = logging.getLogger(__name__)


def upload_daily_result(ctx: Context) -> None:
    """Lädt die daily_result.json in den daily-Speicher (s3.daily) nach
    <prefix>/year=<YYYY>/month=<MM>/day=<DD>/daily_result.json hoch.

    Eine bereits vorhandene Datei im Bucket wird überschrieben.
    """
    daily_result_file = ctx.workingPathOf(WorkingFiles.DAILY_RESULT_JSON)
    if not daily_result_file.exists():
        log.warning("DailyResult JSON file does not exist: %s", daily_result_file)
        raise FileNotFoundError(f"DailyResult JSON file does not exist: {daily_result_file}")

    store = ctx.config.store("daily")
    target = store.uri(day_key(ctx.date_of_data, DAILY_RESULT_FILE))
    log.info("Lade %s nach %s hoch", daily_result_file, target)
    run_aws_s3(store, "cp", str(daily_result_file), target)
    log.info("DailyResult hochgeladen: %s", target)
