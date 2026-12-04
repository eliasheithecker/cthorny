"""Helfer für die Qualitätskontrolle: Kandidaten für scanners.csv nach Domain gruppieren."""

import tldextract

# Dateinamen der Kandidatenlisten, lokal unter results/quality_control/ und im daily-Speicher
# unter <prefix>/year=…/month=…/day=…/quality_control/
QUALITY_CONTROL_DIR = "quality_control"
QC_ISC_FILE = "isc_not_editorial.tsv"
QC_HOSTNAME_FILE = "hostname_filter_candidates.tsv"

# Nur die mitgelieferte Kopie der Public Suffix List: kein Netzwerk, kein Cache, deterministisch
_EXTRACT = tldextract.TLDExtract(cache_dir=None, suffix_list_urls=())


def registered_domain(hostname: str) -> str:
    """Domain direkt unter dem öffentlichen Suffix, z. B. scan-1.shadowserver.io -> shadowserver.io.

    Ohne bekannten öffentlichen Suffix (z. B. interne Namen) wird der ganze Hostname zurückgegeben,
    damit solche Namen nicht unter einer gemeinsamen leeren Domain landen. Leerer Hostname -> "".
    """
    hostname = hostname.strip().lower().rstrip(".")
    if not hostname:
        return ""
    ext = _EXTRACT(hostname)
    if ext.domain and ext.suffix:
        return f"{ext.domain}.{ext.suffix}"
    return hostname


def related_editorial_ids(domain: str, editorial_suffixes: list[tuple[str, str]]) -> list[str]:
    """Editorial-IDs, zu denen die Domain vermutlich gehört, obwohl kein Suffix greift:

    - der Suffix des Eintrags liegt unter derselben Domain (Suffix zu eng,
      z. B. bochum: ports-measurements.softsec.ruhr-uni-bochum.de vs. node3-scan.casa-hpc.ruhr-uni-bochum.de)
    - das Domain-Label entspricht der ID (Eintrag ohne Suffix, z. B. shadowserver -> shadowserver.io)

    editorial_suffixes: (id, suffix) aus utils.editorial.load_editorial_suffixes
    """
    if not domain:
        return []
    label = domain.split(".")[0]
    return sorted({
        editorial_id
        for editorial_id, suffix in editorial_suffixes
        if (suffix and registered_domain(suffix) == domain) or editorial_id.lower() == label
    })
