import logging
from pathlib import Path

from utils import Context
from models.paths import WorkingFiles

from pyspark.sql import DataFrame
from pyspark.sql import functions as F

from .t3_analyse_traffic import read_connection_attempts, read_half_open_events

log = logging.getLogger(__name__)

# Spalten von descriptors.csv (mit Header, eine Zeile pro Sensor-IP), siehe s2_pre_process/t3_extract_sensors
SENSOR_FIELDS = ["ipv4", "hostname", "region", "version", "last_start", "last_end", "running", "lifecycles_completed"]
SENSOR_KEY = "ipv4"


def sensor_metadata(ctx: Context) -> None:
    """
    Erweitert die Sensoren (eine Zeile pro IP) um die Verbindungen, die am Sensor ankamen.

    Zählweise wie in t3_analyse_traffic: Jedes SYN ohne ACK-Flag ist ein Verbindungsversuch,
    halboffen sind die SYNs aus half_open_events (kein ACK innerhalb von identify.half_open.flow_timeout),
    voll (mit ACK) ist der Rest. Zuordnung allein über die Sensor-IP.

    Ausgabe (eine Zeile pro Sensor-IP):
      ipv4 | hostname | region | version | last_start | last_end | running | lifecycles_completed |
      connections_total | connections_full | connections_half_open
    Sensoren ohne Verbindungen bekommen 0.
    """
    descriptors_input_file = ctx.workingPathOf(WorkingFiles.SENSORS_DESCRIPTORS)
    handshake_input_file = ctx.workingPathOf(WorkingFiles.TCP_HANDSHAKE_MIN)
    half_open_events_input_file = ctx.workingPathOf(WorkingFiles.HALF_OPEN_EVENTS)
    output_file = ctx.workingPathOf(WorkingFiles.SENSORS_METADATA)

    if not ctx.force_reload and output_file.exists():
        log.info("Sensor metadata already exists, skipping step")
        return
    Path(output_file.parent).mkdir(parents=True, exist_ok=True)
    log.debug("output_dir created: %s", output_file.parent)

    sensors = load_sensors(ctx, descriptors_input_file)

    connections = assign_to_sensor(
        read_connection_attempts(ctx, handshake_input_file), sensors, "connection attempts"
    )
    half_open = assign_to_sensor(
        read_half_open_events(ctx, half_open_events_input_file), sensors, "half-open events"
    )

    totals = connections.groupBy(SENSOR_KEY).agg(F.count("*").alias("connections_total"))
    half_open_totals = half_open.groupBy(SENSOR_KEY).agg(F.count("*").alias("connections_half_open"))

    result = (
        sensors
        .join(totals, on=SENSOR_KEY, how="left")
        .join(half_open_totals, on=SENSOR_KEY, how="left")
        # Sensor ohne Verbindungen -> 0
        .fillna(0, subset=["connections_total", "connections_half_open"])
        .withColumn("connections_full", F.col("connections_total") - F.col("connections_half_open"))
        .select(
            *SENSOR_FIELDS,
            "connections_total",
            "connections_full",
            "connections_half_open",
        )
        .orderBy(F.col("connections_total").desc(), SENSOR_KEY)
    )

    result.toPandas().to_csv(
        str(output_file),
        sep="\t",
        index=False,
        header=True,
    )
    log.info("Sensor metadata saved to %s", output_file)


def load_sensors(ctx: Context, path: Path) -> DataFrame:
    """Liest descriptors.csv (alle Spalten als String, leeres last_end/version -> null)."""
    return (
        ctx.spark.read
        .option("header", "true")
        .csv(str(path))
        .select(*SENSOR_FIELDS)
    )


def assign_to_sensor(events: DataFrame, sensors: DataFrame, label: str) -> DataFrame:
    """Behält die Events, deren sensor_ip ein bekannter Sensor ist, mit dessen ipv4 als Schlüssel."""
    known = F.broadcast(sensors.select(F.col(SENSOR_KEY).alias("sensor_ip")).distinct())
    joined = events.join(known.withColumn("known", F.lit(True)), on="sensor_ip", how="left")

    unassigned = joined.filter(F.col("known").isNull()).count()
    if unassigned:
        log.warning("%d %s ohne passenden Sensor-Descriptor werden ignoriert", unassigned, label)

    return joined.filter(F.col("known")).select(F.col("sensor_ip").alias(SENSOR_KEY))
