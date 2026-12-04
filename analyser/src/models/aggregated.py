"""Aggregierte Dateien, berechnet aus den Tagesdateien (siehe daily.py).

Pro Stichtag eine Datei je Fenster (<window>.json, WindowResult) und eine metadata.json (AggregatedMetadata).
last_7d, last_31d und last_365d werden aus den Tagesdateien des Fensters berechnet. all wird fortlaufend
aus der all.json des Vortags und der neuen Tagesdatei fortgeschrieben;
dafür sind alle Felder so gewählt, dass sie sich aus Vorstand + neuem Tag ergeben
(Summe, Maximum, Vereinigung, Minimum/Maximum eines Datums, Zähler oder jüngster Stand).
Damit haben alle Fenster dieselbe Struktur.
"""

import datetime as dt
from dataclasses import dataclass
from typing import Literal

from .common import ActorId, ProtocolResult
from .daily import DailyTraffic
from .levels import Protocol

# Länge der festen Fenster in Tagen, jeweils einschließlich as_of
WINDOW_DAYS = {"last_7d": 7, "last_31d": 31, "last_365d": 365}
MAX_WINDOW_DAYS = max(WINDOW_DAYS.values())
# Alle Fenster; all = gesamter Zeitraum seit der ersten Tagesdatei, fortlaufend fortgeschrieben
WindowName = Literal["last_7d", "last_31d", "last_365d", "all"]
WINDOW_NAMES: tuple[WindowName, ...] = (*WINDOW_DAYS, "all")
# Spalten je Tag in AggregatedMetadata.days
METADATA_COLUMNS = ["connections_total", "connections_half_open", "scanner_groups"]


@dataclass
class Coverage:
    """Zeigt, wie vollständig ein Fenster ist."""

    days_expected: int  # Anzahl der Tage im Fenster
    days_included: int  # Anzahl der Tage mit vorhandener Tagesdatei
    days_missing: int  # Anzahl der Tage ohne Tagesdatei


@dataclass
class WindowSensor:
    """Ein Sensor (eine öffentliche IP) im Zeitfenster; Schlüssel ist ipv4."""

    ipv4: str
    hostname: str  # jüngster Stand
    region: str  # jüngster Stand
    version: str | None  # jüngster Stand; None ohne version (auch Tagesdateien von vor diesem Feld)
    last_start: dt.datetime  # jüngster Stand
    last_end: dt.datetime | None  # jüngster Stand; None, solange der Sensor läuft
    running: bool  # jüngster Stand
    lifecycles_completed: int  # Summe der Tageswerte
    connections_total: int  # Summe der Tageswerte
    connections_full: int  # Summe der Tageswerte
    connections_half_open: int  # Summe der Tageswerte


@dataclass
class WindowScannerInstance:
    """Eine Scanner-IP einer Gruppe im Zeitfenster; Schlüssel ist ip (innerhalb der Gruppe)."""

    ip: str
    hostname: str | None  # jüngster Stand
    dns_status: str  # jüngster Stand
    fcrdns_valid: bool  # jüngster Stand
    isc_id: str | None  # jüngster Stand
    first_seen: dt.date  # erster Tag im Fenster, an dem die IP in der Gruppe war
    last_seen: dt.date  # letzter Tag im Fenster, an dem die IP in der Gruppe war
    days_seen: int  # Anzahl der Tage im Fenster, an denen die IP in der Gruppe war


@dataclass
class WindowActor:
    """Eine Scanner-Gruppe im Zeitfenster; Schlüssel ist id_source + id."""

    id: ActorId
    id_source: Literal["editorial", "isc", "unknown"]
    editorial_suffix: str | None  # jüngster Stand
    editorial_type: str | None  # jüngster Stand
    isc_ids: list[str]  # Vereinigung über alle Tage
    first_seen: dt.date  # erster Tag im Fenster, an dem die Gruppe beobachtet wurde
    last_seen: dt.date  # letzter Tag im Fenster, an dem die Gruppe beobachtet wurde
    days_seen: int  # Anzahl der Tage im Fenster mit Beobachtung
    # Vereinigung der Tages-instances über ip, sortiert nach ip; leer bei "unknown" (wie in der Tagesdatei)
    instances: list[WindowScannerInstance]
    protocols: dict[Protocol, ProtocolResult]  # Maxima über alle Tage, Score daraus neu berechnet
    # sensors_hit vereinigt, connections_* summiert, max_conn_* als Maximum der Tageswerte
    # (*_day: höchster Wert an einem einzelnen Tag, *_1h: höchster Wert in einer Stunde)
    traffic: DailyTraffic


@dataclass
class Window:
    """Ergebnis eines Zeitfensters."""

    start: dt.date  # erster Tag des Fensters
    end: dt.date  # letzter Tag des Fensters, entspricht as_of
    coverage: Coverage
    sensors: list[WindowSensor]  # alle Sensoren aus den Tagesdateien des Fensters
    actors: list[WindowActor]  # im Fenster beobachtete Scanner-Gruppen


@dataclass
class WindowResult:
    """Inhalt von <window>.json: ein Fenster an einem Stichtag (Felder von Window flach übernommen)."""

    schema_version: int  # Version dieser Datenstruktur
    as_of: dt.date  # letzter Tag, der in das Fenster einfließt
    generated_at: dt.datetime  # Zeitpunkt der Erzeugung dieser Datei (UTC)
    window: WindowName
    start: dt.date
    end: dt.date
    coverage: Coverage
    sensors: list[WindowSensor]
    actors: list[WindowActor]

    @classmethod
    def of(cls, schema_version: int, as_of: dt.date, generated_at: dt.datetime, name: WindowName,
           window: Window) -> "WindowResult":
        return cls(
            schema_version=schema_version, as_of=as_of, generated_at=generated_at, window=name,
            start=window.start, end=window.end, coverage=window.coverage,
            sensors=window.sensors, actors=window.actors,
        )


@dataclass
class AggregatedMetadata:
    """
    Inhalt von metadata.json: Kennzahlen je Tag des last_365d-Fensters, kompakt als Tupel.

    days: Tag -> [connections_total, connections_half_open, scanner_groups] (Reihenfolge wie columns);
          nur Tage mit Tagesdatei. connections_* = Summe über alle Sensoren des Tages,
          scanner_groups = Anzahl der Gruppen je Typ, Reihenfolge wie types.
    types: editorial_type der Gruppe, ohne editorial_type deren id_source ("isc", "unknown"); sortiert.
    """

    schema_version: int  # Version dieser Datenstruktur
    as_of: dt.date  # letzter Tag
    generated_at: dt.datetime  # Zeitpunkt der Erzeugung dieser Datei (UTC)
    start: dt.date  # erster Tag des Zeitraums (wie last_365d)
    types: list[str]
    columns: list[str]
    days: dict[dt.date, list]
