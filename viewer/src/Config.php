<?php

declare(strict_types=1);

namespace Viewer;

use Aws\S3\S3Client;
use Viewer\Source\FileCache;
use Viewer\Source\S3Source;

/** Konfiguration über Umgebungsvariablen. */
final class Config
{
    public const DEFAULT_BUCKET = 'thorny-data';
    public const DEFAULT_PREFIX = 'results';
    /** Region, wenn weder VIEWER_S3_REGION noch das Profil eine angeben (wie die aws CLI für S3) */
    public const FALLBACK_REGION = 'us-east-1';

    /** Gültigkeit der zwischengespeicherten Dateien aus dem Bucket */
    public const CACHE_TTL = 86400;
    /** Gültigkeit des zuletzt gefundenen Stichtags; danach wird erneut im Bucket gesucht */
    public const LATEST_TTL = 3600;

    /** Links in Kopf- und Fußzeile (wie in den Docs) */
    public const DOCS_URL = 'https://eliasheithecker.github.io/cthorny/';
    public const REPO_URL = 'https://github.com/eliasheithecker/cthorny';

    /**
     * Ergebnisse aus dem S3-Bucket des Analysers:
     *   VIEWER_S3_BUCKET    Bucket (Standard thorny-data)
     *   VIEWER_S3_PREFIX    Ordner der Ergebnisse im Bucket (Standard results)
     *   VIEWER_S3_PROFILE   AWS-Profil aus ~/.aws; leer = AWS_PROFILE bzw. default
     *   VIEWER_S3_ENDPOINT  S3-Endpunkt; leer = endpoint_url des Profils, sonst AWS
     *   VIEWER_S3_REGION    Region; leer = region des Profils, sonst us-east-1
     *   VIEWER_CACHE_DIR    Ablage des Caches (Standard: <tmp>/cthorny-viewer)
     * Wie die aws CLI liest der Viewer endpoint_url und region aus ~/.aws/config (bzw. AWS_CONFIG_FILE),
     * die Zugangsdaten holt das SDK über das Profil.
     */
    public static function source(): S3Source
    {
        $profile = self::env('VIEWER_S3_PROFILE');
        $settings = self::profileSettings($profile ?? self::env('AWS_PROFILE') ?? 'default');

        $options = [
            'version' => 'latest',
            'region' => self::env('VIEWER_S3_REGION') ?? $settings['region'] ?? self::FALLBACK_REGION,
        ];
        if ($profile !== null) {
            $options['profile'] = $profile;
        }
        $endpoint = self::env('VIEWER_S3_ENDPOINT') ?? $settings['endpoint_url'] ?? null;
        if ($endpoint !== null) {
            // S3-kompatibler Speicher (z. B. Ceph RadosGW): Bucket im Pfad statt als Subdomain
            $options['endpoint'] = $endpoint;
            $options['use_path_style_endpoint'] = true;
        }

        return new S3Source(
            client: new S3Client($options),
            bucket: self::env('VIEWER_S3_BUCKET') ?? self::DEFAULT_BUCKET,
            prefix: trim(self::env('VIEWER_S3_PREFIX') ?? self::DEFAULT_PREFIX, '/'),
            cache: new FileCache(self::env('VIEWER_CACHE_DIR') ?? sys_get_temp_dir() . '/cthorny-viewer'),
            cacheTtl: self::CACHE_TTL,
            latestTtl: self::LATEST_TTL,
        );
    }

    /**
     * Einstellungen eines Profils aus der AWS-Konfigurationsdatei ([profile <name>] bzw. [default]);
     * leer, wenn es Datei oder Profil nicht gibt.
     *
     * @return array<string, string>
     */
    private static function profileSettings(string $profile): array
    {
        $file = self::env('AWS_CONFIG_FILE') ?? (self::env('HOME') ?? '') . '/.aws/config';
        if (!is_readable($file)) {
            return [];
        }
        $ini = @parse_ini_file($file, true, INI_SCANNER_RAW) ?: [];
        $section = $ini[$profile === 'default' ? 'default' : "profile $profile"] ?? $ini[$profile] ?? [];
        return array_filter(
            array_map(fn ($v) => is_string($v) ? trim($v) : '', $section),
            fn (string $v) => $v !== '',
        );
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return $value === false || $value === '' ? null : $value;
    }
}
