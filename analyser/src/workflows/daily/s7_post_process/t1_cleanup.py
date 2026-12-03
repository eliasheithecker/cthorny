from utils import Context, cleanup_working_dir


def cleanup(ctx: Context) -> None:
    """Löscht das Arbeitsverzeichnis des Tages; abschaltbar über cleanup.skip in der config.yaml."""
    cleanup_working_dir(ctx)
