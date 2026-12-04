import datetime as dt
import logging

from utils import DAILY_RESULT_FILE, Context, day_key, run_aws_s3, window_file
from models import MAX_WINDOW_DAYS
from models.paths import WorkingFiles

log = logging.getLogger(__name__)


def download_daily_results(ctx: Context) -> None:
    """Lädt per aws s3 sync
    - die Tagesdateien der letzten MAX_WINDOW_DAYS Tage (längstes festes Fenster) bis as_of aus dem daily-Speicher
      nach aggregate/s3_daily/ und
    - das all-Fenster des Vortags (all.json) aus dem aggregated-Speicher nach aggregate/s3_aggregated/
    (Layout jeweils wie unterhalb des Prefix im Bucket).

    Fehlende Tage sind erlaubt und werden später in coverage.days_missing gezählt.
    """
    daily_dir = ctx.workingPathOf(WorkingFiles.AGGREGATE_S3_DAILY_DIR)
    aggregated_dir = ctx.workingPathOf(WorkingFiles.AGGREGATE_S3_AGGREGATED_DIR)
    for d in (daily_dir, aggregated_dir):
        d.mkdir(parents=True, exist_ok=True)
    log.debug("daily_dir: %s, aggregated_dir: %s", daily_dir, aggregated_dir)
    if not ctx.force_reload and (any(daily_dir.iterdir()) or any(aggregated_dir.iterdir())):
        log.info("aggregate/s3_daily/ bzw. s3_aggregated/ existiert bereits und --force-reload nicht gesetzt, "
                 "überspringe Download")
        return

    daily_store = ctx.config.store("daily")
    aggregated_store = ctx.config.store("aggregated")
    as_of = ctx.date_of_data
    days = [as_of - dt.timedelta(days=i) for i in range(MAX_WINDOW_DAYS)]
    previous_day = as_of - dt.timedelta(days=1)
    daily_keys = [day_key(d, DAILY_RESULT_FILE) for d in days]
    previous_key = day_key(previous_day, window_file("all"))

    log.info("Lade Tagesdateien %s bis %s aus %s", days[-1], as_of, daily_store.dir_uri())
    run_aws_s3(
        daily_store, "sync", daily_store.dir_uri(), str(daily_dir),
        "--exclude", "*",
        *(arg for key in daily_keys for arg in ("--include", key)),
    )
    log.info("Lade Aggregat vom %s aus %s", previous_day, aggregated_store.dir_uri())
    run_aws_s3(
        aggregated_store, "sync", aggregated_store.dir_uri(), str(aggregated_dir),
        "--exclude", "*",
        "--include", previous_key,
    )

    daily = sum(1 for key in daily_keys if (daily_dir / key).is_file())
    has_previous = (aggregated_dir / previous_key).is_file()
    log.info("%d von %d Tagesdateien in %s, Vortags-Aggregat %s",
             daily, len(days), daily_dir, "vorhanden" if has_previous else "fehlt")

    if daily == 0 and not has_previous:
        log.error("Weder Tagesdateien noch Vortags-Aggregat für %s gefunden", as_of.isoformat())
        raise SystemExit(f"Keine Tagesdateien und kein Vortags-Aggregat für {as_of.isoformat()} "
                         f"in {daily_dir} bzw. {aggregated_dir}")
