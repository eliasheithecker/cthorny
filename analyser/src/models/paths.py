from enum import StrEnum


class WorkingFiles(StrEnum):
    RAW_DIR = "raw"
    RAW_DESCRIPTORS_DIR = "raw/descriptors"
    HANDLERS_DIR = "interim/handlers"
    HANDLER_FLAT_HEADERS_DIR = "interim/handlers_flat_headers"
    HANDLER_LOGS_SSH = "clean/ssh_handler_logs.json"
    HANDLER_LOGS_TELNET = "clean/telnet_handler_logs.json"
    HANDLER_LOGS_LDAP = "clean/ldap_handler_logs.json"
    HANDLER_LOGS_SMTP = "clean/smtp_handler_logs.json"
    TMP_PCAPS_DIR = "interim/tmp_pcap"
    PCAPS_FILE = "interim/pcap/merged_all.pcap"
    SENSORS_DIR = "interim/sensors"
    SENSORS_DESCRIPTORS = "interim/sensors/descriptors.csv"
    SENSORS_IPsV4 = "interim/sensors/ips_v4.csv"
    SENSORS_IPs = "interim/sensors/ips.csv"
    SENSORS_METADATA = "interim/sensors/sensor_metadata.tsv"
    SYN_ACK_EVENTS_DIR = "interim/syn_ack_events"
    TCP_HANDSHAKE_MIN = "interim/syn_ack_events/tcp_handshake_min.tsv"
    HALF_OPEN_EVENTS = "interim/syn_ack_events/half_open_events.tsv"
    HALF_OPEN_SCANNERS = "interim/syn_ack_events/half_open_scanners.txt"
    ZDNS_RDNS_INPUT_ALL = "interim/rDNS/ZDNS_rDNS_input_all.csv"
    ALL_SCANNER_PTR_RECORDS_RAW = "interim/rDNS/all_scanners_ptr_records_raw.jsonl"
    ALL_SCANNER_PTR_RECORDS_FLAT = "interim/rDNS/all_scanners_ptr_records_flat.jsonl"
    ZDNS_PTR_LOG = "interim/rDNS/zdns_ptr.log"
    EDITORIAL_DIR = "interim/editorial"  # heruntergeladene redaktionelle Listen (editorial.source: url)
    ISC_RESEARCH_SCANNER = "interim/isc/isc_research_scanners.tsv"
    ALL_SCANNER_JOINED = "interim/scanners/all_scanners_joined.tsv"
    ZDNS_FCRDNS_INPUT = "interim/rDNS/ZDNS_FCrDNS_input_all.csv"
    ALL_SCANNER_FCRDNS_RECORDS_RAW = "interim/rDNS/all_scanners_FCrDNS_records_raw.jsonl"
    ZDNS_FCRDNS_LOG = "interim/rDNS/zdns_FCrDNS.log"
    ALL_SCANNER_JOINED_VALIDATED = "interim/scanners/all_scanners_joined_validated.tsv"
    EVENT_LEVELS = "interim/events/event_levels.tsv"
    SCANNER_GROUPS = "interim/scanners/scanner_groups.tsv"
    SCANNER_IPS = "interim/scanners/scanner_ips.tsv"
    SCANNER_GROUPS_TRAFFIC = "interim/scanners/scanner_groups_traffic.tsv"
    DAILY_RESULT_JSON = "results/daily_result.json"
    QC_ISC_NOT_EDITORIAL = "results/quality_control/isc_not_editorial.tsv"
    QC_HOSTNAME_FILTER_CANDIDATES = "results/quality_control/hostname_filter_candidates.tsv"
    # aggregate-Workflow
    AGGREGATE_S3_DAILY_DIR = "aggregate/s3_daily"  # Spiegel des daily-Speichers (Tagesdateien der Fenster)
    AGGREGATE_S3_AGGREGATED_DIR = "aggregate/s3_aggregated"  # Spiegel des aggregated-Speichers (all.json des Vortags)
    AGGREGATED_RESULTS_DIR = "results/aggregated"  # <window>.json je Fenster + metadata.json

