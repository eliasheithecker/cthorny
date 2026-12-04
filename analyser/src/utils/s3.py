import logging
import os
import subprocess
import tempfile
from datetime import date
from pathlib import Path

from .config import S3Store

log = logging.getLogger(__name__)

# Tagesergebnis im daily-Speicher: <prefix>/year=…/month=…/day=…/daily_result.json
DAILY_RESULT_FILE = "daily_result.json"
# Im aggregated-Speicher je Stichtag: <window>.json je Fenster, dazu metadata.json
METADATA_FILE = "metadata.json"


def date_partition(d: date) -> str:
    """Datumsteil der Bucket-Pfade, z. B. year=2026/month=11/day=16 (ohne Slash am Ende)."""
    return f"year={d.year}/month={d.month:02d}/day={d.day:02d}"


def day_key(d: date, filename: str) -> str:
    """Pfad einer Datei eines Tages unterhalb des Prefix, z. B. year=2026/month=11/day=16/daily_result.json"""
    return f"{date_partition(d)}/{filename}"


def window_file(name: str) -> str:
    """Dateiname eines Fensters im aggregated-Speicher, z. B. last_7d.json"""
    return f"{name}.json"


def run_aws_s3(store: S3Store, subcommand: str, *args: str) -> None:
    """Führt `aws s3 <subcommand> <args>` gegen den Speicher store aus.

    Endpunkt, Region, Adressierung und Zugangsdaten kommen ausschließlich aus store:
    AWS_*-Variablen der Umgebung, Profile und ~/.aws/ werden nicht verwendet.
    """
    command = ["aws", "s3", subcommand, *args]
    # Bei DEBUG gibt aws den Fortschritt und jede übertragene Datei direkt im Terminal aus, sonst nur Fehler
    if not log.isEnabledFor(logging.DEBUG):
        command += ["--no-progress", "--only-show-errors"]
    if store.endpoint:
        command += ["--endpoint-url", store.endpoint]
    log.debug("aws command: %s", command)

    with tempfile.TemporaryDirectory(prefix="analyser-aws-") as tmp:
        config_file = Path(tmp) / "config"
        config_file.write_text(
            "[default]\n"
            f"region = {store.region}\n"
            "s3 =\n"
            f"    addressing_style = {'path' if store.path_style else 'auto'}\n"
        )
        subprocess.run(command, check=True, env=_aws_env(store, config_file))


def _aws_env(store: S3Store, config_file: Path) -> dict[str, str]:
    env = {k: v for k, v in os.environ.items() if not k.startswith("AWS_")}
    env.update(
        AWS_ACCESS_KEY_ID=store.access_key_id,
        AWS_SECRET_ACCESS_KEY=store.secret_access_key,
        AWS_REGION=store.region,
        AWS_DEFAULT_REGION=store.region,
        AWS_CONFIG_FILE=str(config_file),
        AWS_SHARED_CREDENTIALS_FILE=os.devnull,
    )
    return env
