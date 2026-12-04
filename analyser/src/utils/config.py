"""Konfiguration aus config.yaml (Vorlage: config.example.yaml).

Pfad: --config, sonst Umgebungsvariable ANALYSER_CONFIG, sonst analyser/config.yaml.
Alle Stellschrauben haben hier ihren Default und sind in der config.yaml optional.
Die S3-Speicher haben keinen Default: jeder benötigte Speicher wird vollständig angegeben, es wird kein AWS-Profil gelesen.
"""

import os
import types
import typing
from collections.abc import Iterable
from dataclasses import MISSING, dataclass, field, fields, is_dataclass
from pathlib import Path
from typing import Literal

import yaml

ENV_VAR = "ANALYSER_CONFIG"
# analyser/config.yaml (diese Datei liegt in analyser/src/utils/)
DEFAULT_FILE = Path(__file__).resolve().parents[2] / "config.yaml"

StoreName = Literal["raw", "daily", "aggregated"]
EDITORIAL_SOURCES = ("local", "url")


class ConfigError(ValueError):
    """Fehlende, unbekannte oder ungültige Einträge in der Konfiguration."""


@dataclass(frozen=True)
class S3Store:
    """Ein S3-Speicher; alle Felder sind Pflicht."""

    endpoint: str  # S3-Endpunkt, z. B. Ceph RadosGW; leer = AWS
    region: str
    path_style: bool  # Bucket im Pfad statt als Subdomain (für Ceph/MinIO true)
    bucket: str
    prefix: str  # Ordner im Bucket; leer = Wurzel des Buckets
    access_key_id: str = field(repr=False)
    secret_access_key: str = field(repr=False)

    def uri(self, *parts: str) -> str:
        """S3-URI im Speicher, z. B. uri("year=2026/month=11/day=16", "daily_result.json")
        -> s3://<bucket>/<prefix>/year=2026/month=11/day=16/daily_result.json"""
        segments = (p.strip("/") for p in (self.prefix, *parts))
        return "s3://" + "/".join([self.bucket, *(s for s in segments if s)])

    def dir_uri(self, *parts: str) -> str:
        """Wie uri(), aber als Ordner mit / am Ende (für sync und cp --recursive)."""
        return self.uri(*parts) + "/"

    def validate(self, name: str) -> None:
        for key in ("region", "bucket", "access_key_id", "secret_access_key"):
            if not getattr(self, key).strip():
                raise ConfigError(f"{name}.{key} darf nicht leer sein")
        if self.endpoint and not self.endpoint.startswith(("http://", "https://")):
            raise ConfigError(f"{name}.endpoint ist keine http(s)-URL: {self.endpoint}")


@dataclass(frozen=True)
class S3Config:
    raw: S3Store | None = None  # Rohdaten der Sensoren (daily liest)
    daily: S3Store | None = None  # Tagesergebnisse (daily schreibt, aggregate liest)
    aggregated: S3Store | None = None  # Fenster + metadata.json (aggregate liest Vortag und schreibt, Viewer liest)


@dataclass(frozen=True)
class DownloadConfig:
    # Zum Testen auf kleineren Daten: Muster für region=..., z. B. "fra1"; "*" = alle Regionen
    region_filter: str = "*"


@dataclass(frozen=True)
class PreProcessConfig:
    # Nur Handler-Logs übernehmen, deren Sitzungsstart ("ts") in UTC auf den ausgewerteten Tag fällt
    filter_by_date: bool = True


@dataclass(frozen=True)
class HalfOpenConfig:
    flow_timeout: float = 90.0  # Sekunden ohne ACK, nach denen ein SYN als halboffen gilt
    min_targets: int = 1  # so viele verschiedene (Ziel-IP, Ziel-Port) braucht ein Scanner mindestens


@dataclass(frozen=True)
class ZdnsConfig:
    result_verbosity: str = "short"
    include_fields: tuple[str, ...] = ("answer",)
    name_servers: tuple[str, ...] = ("1.1.1.1", "1.0.0.1")
    threads: int = 50
    retries: int = 3
    timeout: int = 10  # Sekunden


@dataclass(frozen=True)
class IscConfig:
    # Research-Scanner, deren lastseen in [start, end] liegt; start = end = ausgewerteter Tag
    url: str = "https://isc.sans.edu/api/threatcategory/research/{start}/{end}"
    user_agent: str = "thorny-analyser"
    timeout_seconds: int = 60


@dataclass(frozen=True)
class IdentifyConfig:
    half_open: HalfOpenConfig = field(default_factory=HalfOpenConfig)
    zdns: ZdnsConfig = field(default_factory=ZdnsConfig)
    isc: IscConfig = field(default_factory=IscConfig)


@dataclass(frozen=True)
class EditorialConfig:
    # Redaktionelle Listen (scanners.csv, hostname_keyword.csv, hostname_exclude_list.csv):
    # "local" = aus local_dir lesen, "url" = je Lauf von url/<datei> herunterladen
    source: str = "local"
    local_dir: str = ""  # "" = analyser/editorial; sonst absolut oder relativ zum aktuellen Verzeichnis
    url: str = ""  # Basis-URL ohne Dateiname, nur für source "url"
    timeout_seconds: int = 60

    def validate(self) -> None:
        if self.source not in EDITORIAL_SOURCES:
            raise ConfigError(f"editorial.source: erwartet {' oder '.join(EDITORIAL_SOURCES)}, gefunden {self.source!r}")
        if self.source == "url" and not self.url.startswith(("http://", "https://")):
            raise ConfigError(f"editorial.url: bei source 'url' eine http(s)-URL erwartet, gefunden {self.url!r}")


@dataclass(frozen=True)
class AnalyseConfig:
    analyse_unknown: bool = False  # True = Scanner ohne editorial_id/isc_id als Gruppe "unknown" auswerten


@dataclass(frozen=True)
class CleanupConfig:
    skip: bool = False


@dataclass(frozen=True)
class SparkConfig:
    master: str = "local[*]"
    driver_memory: str = "8g"  # lokal: Treiber = gesamter Prozess


@dataclass(frozen=True)
class Config:
    s3: S3Config = field(default_factory=S3Config)
    download: DownloadConfig = field(default_factory=DownloadConfig)
    pre_process: PreProcessConfig = field(default_factory=PreProcessConfig)
    identify: IdentifyConfig = field(default_factory=IdentifyConfig)
    editorial: EditorialConfig = field(default_factory=EditorialConfig)
    analyse: AnalyseConfig = field(default_factory=AnalyseConfig)
    cleanup: CleanupConfig = field(default_factory=CleanupConfig)
    spark: SparkConfig = field(default_factory=SparkConfig)

    def store(self, name: StoreName) -> S3Store:
        """Benötigter S3-Speicher; load_config hat bereits geprüft, dass er angegeben ist."""
        store = getattr(self.s3, name)
        if store is None:
            raise ConfigError(f"s3.{name} fehlt in der Konfiguration")
        return store


def config_path(arg: Path | None = None) -> Path:
    """--config, sonst ANALYSER_CONFIG, sonst analyser/config.yaml."""
    if arg is not None:
        return arg
    env = os.environ.get(ENV_VAR)
    return Path(env) if env else DEFAULT_FILE


def load_config(path: Path, need: Iterable[StoreName] = ()) -> Config:
    """Liest die config.yaml; die S3-Speicher in need müssen vollständig angegeben sein."""
    if not path.is_file():
        raise ConfigError("Datei nicht gefunden (Vorlage: config.example.yaml)")
    try:
        data = yaml.safe_load(path.read_text())
    except yaml.YAMLError as e:
        raise ConfigError(f"kein gültiges YAML: {e}") from e

    config = _build(Config, data, "")
    config.editorial.validate()
    for name in need:
        config.store(name)  # wirft, wenn er fehlt
    for f in fields(S3Config):
        store = getattr(config.s3, f.name)
        if store is not None:
            store.validate(f"s3.{f.name}")
    return config


def _build(cls: type, data: object, path: str):
    """Baut die Dataclass cls aus dem YAML-Abschnitt data; fehlende Felder behalten ihren Default."""
    if data is None:
        data = {}
    if not isinstance(data, dict):
        raise ConfigError(f"{path or 'Konfiguration'}: Abschnitt erwartet, gefunden {type(data).__name__}")

    names = {f.name for f in fields(cls)}
    unknown = sorted(str(k) for k in data if k not in names)
    if unknown:
        where = f" in {path}" if path else ""
        raise ConfigError(f"Unbekannte Einträge{where}: {', '.join(unknown)}")

    hints = typing.get_type_hints(cls)
    kwargs = {}
    for f in fields(cls):
        name = f"{path}.{f.name}" if path else f.name
        if f.name in data:
            kwargs[f.name] = _value(hints[f.name], data[f.name], name)
        elif f.default is MISSING and f.default_factory is MISSING:
            raise ConfigError(f"{name} fehlt in der Konfiguration")
    return cls(**kwargs)


def _value(tp: type, value: object, name: str):
    """Prüft einen Wert gegen den Feldtyp und wandelt ihn um (Listen -> Tupel, int -> float)."""
    if is_dataclass(tp):
        return _build(tp, value, name)

    origin = typing.get_origin(tp)
    if origin in (types.UnionType, typing.Union):  # z. B. S3Store | None
        if value is None:
            return None
        (inner,) = (a for a in typing.get_args(tp) if a is not type(None))
        return _value(inner, value, name)
    if origin is tuple:  # tuple[str, ...]
        if not isinstance(value, list):
            raise ConfigError(f"{name}: Liste erwartet, gefunden {type(value).__name__}")
        item = typing.get_args(tp)[0]
        return tuple(_value(item, v, f"{name}[{i}]") for i, v in enumerate(value))

    if tp is str and value is None:  # "endpoint:" ohne Wert = leer
        return ""
    if tp is float and isinstance(value, int) and not isinstance(value, bool):
        return float(value)
    if tp is int and isinstance(value, bool) or not isinstance(value, tp):
        raise ConfigError(f"{name}: {tp.__name__} erwartet, gefunden {type(value).__name__} ({value!r})")
    return value
