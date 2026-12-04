from dataclasses import dataclass
from datetime import date
from pathlib import Path

from pyspark.sql import SparkSession

from models.paths import WorkingFiles

from .config import Config


@dataclass(frozen=True)
class Context:
    root_path: Path  # Wurzel des Arbeitsverzeichnisses, z. B. aus --working-tmp-dir
    spark: SparkSession  # eine Session für den gesamten Lauf, siehe utils.spark
    date_of_data: date
    config: Config  # aus config.yaml, siehe utils.config
    force_reload: bool = False # Wenn True, werden Zwischenergebnisse ignoriert und neu erzeugt

    def workingPathOf(self, file: WorkingFiles) -> Path:
        """Vollständiger Pfad zu einem Eintrag aus WorkingFiles."""
        return self.root_path / file
