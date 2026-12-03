import re

from pyspark.sql import DataFrame
from pyspark.sql import functions as F
from pyspark.sql.window import Window

# Keywords und Ausschlüsse kommen aus editorial/hostname_keyword.csv und editorial/hostname_exclude_list.csv,
# siehe utils.editorial


def _case_insensitive_pattern(words: list[str]) -> str:
    """Baut ein case-insensitives Regex, das matcht, sobald eines der Wörter als Substring vorkommt."""
    escaped = sorted({re.escape(w.strip()) for w in words if w.strip()})
    return "(?i)(" + "|".join(escaped) + ")"


def filter_hostnames(
    sdf: DataFrame,
    keywords: list[str],
    exclude_list: list[str],
    hostname_col: str = "hostname",
    output_col: str = "passed_hostname_filter",
) -> DataFrame:
    """Markiert jede Zeile mit `output_col` = True, wenn der Hostname den Filter besteht.

    Ein Hostname besteht den Filter, wenn er
      - nicht leer ist,
      - mindestens ein Keyword enthält,
      - genau einmal im DataFrame vorkommt und
      - keinen Eintrag aus `exclude_list` enthält.
    Alle anderen Zeilen erhalten False. Es werden keine Zeilen entfernt.
    Ohne Keywords besteht kein Hostname, ohne Ausschlüsse wird nichts ausgeschlossen.
    """
    hostname = F.col(hostname_col)
    has_hostname = hostname.isNotNull() & (F.trim(hostname) != "")
    is_unique = F.count(hostname).over(Window.partitionBy(hostname)) == 1

    has_keyword = hostname.rlike(_case_insensitive_pattern(keywords)) if keywords else F.lit(False)
    is_excluded = hostname.rlike(_case_insensitive_pattern(exclude_list)) if exclude_list else F.lit(False)

    passed = has_hostname & has_keyword & ~is_excluded & is_unique
    return sdf.withColumn(output_col, F.coalesce(passed, F.lit(False)))
