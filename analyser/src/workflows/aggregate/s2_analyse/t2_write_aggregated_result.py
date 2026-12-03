import datetime as dt
import logging

from models import (
    MAX_WINDOW_DAYS,
    METADATA_COLUMNS,
    SCHEMA_VERSION,
    WINDOW_DAYS,
    WINDOW_NAMES,
    AggregatedMetadata,
    WindowResult,
)
from models.paths import WorkingFiles
from utils import (
    AGGREGATED_RESULT_KIND,
    DAILY_RESULT_FILE,
    DAILY_RESULT_KIND,
    METADATA_FILE,
    Context,
    read_json,
    results_key,
    window_file,
    write_json,
)

from .t1_aggregate_windows import aggregate_windows, build_metadata

log = logging.getLogger(__name__)

OUTPUT_FILES = (*(window_file(name) for name in WINDOW_NAMES), METADATA_FILE)


def write_aggregated_result(ctx: Context) -> None:
    """
    Berechnet aus den geladenen Tagesdateien (und der all.json des Vortags) die Fenster und die Kennzahlen je Tag
    und speichert sie nach results/aggregated/: <window>.json je Fenster und metadata.json.
    """
    output_dir = ctx.workingPathOf(WorkingFiles.AGGREGATED_RESULTS_DIR)
    if not ctx.force_reload and all((output_dir / f).is_file() for f in OUTPUT_FILES):
        log.info("Aggregated results already exist, skipping step")
        return

    results_dir = ctx.workingPathOf(WorkingFiles.AGGREGATE_S3_RESULTS_DIR)
    as_of = ctx.date_of_data

    daily_files = {}
    for i in range(MAX_WINDOW_DAYS):
        day = as_of - dt.timedelta(days=i)
        path = results_dir / results_key(day, DAILY_RESULT_KIND, DAILY_RESULT_FILE)
        if path.is_file():
            daily_files[day] = path

    previous = None
    previous_file = results_dir / results_key(as_of - dt.timedelta(days=1), AGGREGATED_RESULT_KIND, window_file("all"))
    if previous_file.is_file():
        previous = read_json(previous_file)
        if previous.get("schema_version") != SCHEMA_VERSION:
            log.warning("Vortags-all.json hat schema_version %s statt %s, wird ignoriert",
                        previous.get("schema_version"), SCHEMA_VERSION)
            previous = None

    windows, metadata_days = aggregate_windows(as_of, daily_files, previous)
    generated_at = dt.datetime.now(dt.UTC)

    for name, window in windows.items():
        output_file = output_dir / window_file(name)
        write_json(WindowResult.of(SCHEMA_VERSION, as_of, generated_at, name, window), output_file)
        log.info("Fenster %s gespeichert in %s", name, output_file)

    types, days = build_metadata(metadata_days)
    metadata = AggregatedMetadata(
        schema_version=SCHEMA_VERSION,
        as_of=as_of,
        generated_at=generated_at,
        start=as_of - dt.timedelta(days=WINDOW_DAYS["last_365d"] - 1),
        types=types,
        columns=METADATA_COLUMNS,
        days=days,
    )
    metadata_file = output_dir / METADATA_FILE
    write_json(metadata, metadata_file, compact=True)
    log.info("Metadaten für %d Tage (%d Typen) gespeichert in %s", len(days), len(types), metadata_file)
