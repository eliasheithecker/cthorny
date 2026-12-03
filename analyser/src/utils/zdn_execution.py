import logging
import subprocess
from importlib.resources import as_file, files
from pathlib import Path

from .config import ZdnsConfig

log = logging.getLogger(__name__)

# multiple.ini liegt im Paket neben dieser Datei
MULTIPLE_INI = files(__package__) / "multiple.ini"


def execute_zdns(input_file: Path, output_file: Path, log_file: Path, cfg: ZdnsConfig) -> None:
    # erst in eine .part-Datei schreiben, damit ein abgebrochener Lauf nicht als fertig gilt
    part_file = output_file.with_name(output_file.name + ".part")
    with as_file(MULTIPLE_INI) as multiple_ini:
        command = [
            "zdns", "MULTIPLE",
            f"--multi-config-file={multiple_ini}",
            f"--input-file={input_file}",
            f"--output-file={part_file}",
            f"--result-verbosity={cfg.result_verbosity}",
            f"--include-fields={','.join(cfg.include_fields)}",
            f"--name-servers={','.join(cfg.name_servers)}",
            f"--threads={cfg.threads}",
            f"--retries={cfg.retries}",
            f"--timeout={cfg.timeout}",
            f"--log-file={log_file}",
        ]
        log.debug("zdns command: %s", command)
        subprocess.run(command, check=True)

    part_file.replace(output_file)
    log.debug("PTR-Records gespeichert in %s (zdns-Log: %s)", output_file, log_file)
