<?php

declare(strict_types=1);

namespace Viewer;

use Aws\S3\S3Client;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Viewer\Source\FileCache;
use Viewer\Source\S3Source;

/**
 * Konfiguration aus config.yaml (Vorlage: config.example.yaml); Pfad über VIEWER_CONFIG änderbar.
 * Endpunkt, Region, Bucket und Zugangsdaten stehen ausschließlich dort, es wird kein AWS-Profil gelesen.
 */
final class Config
{
    public const DEFAULT_FILE = 'config.yaml';

    /** Links in Kopf- und Fußzeile (wie in den Docs) */
    public const DOCS_URL = 'https://eliasheithecker.github.io/cthorny/';
    public const REPO_URL = 'https://github.com/eliasheithecker/cthorny';

    /** @throws RuntimeException bei fehlender oder unvollständiger Konfiguration */
    public static function source(): S3Source
    {
        $config = self::load();
        $s3 = $config['s3'] ?? [];
        $cache = $config['cache'] ?? [];

        $options = [
            'version' => 'latest',
            'region' => self::string($s3, 'region', 's3.region'),
            'use_path_style_endpoint' => (bool) ($s3['path_style'] ?? false),
            'credentials' => [
                'key' => self::string($s3, 'access_key_id', 's3.access_key_id'),
                'secret' => self::string($s3, 'secret_access_key', 's3.secret_access_key'),
            ],
        ];
        $endpoint = trim((string) ($s3['endpoint'] ?? ''));
        if ($endpoint !== '') {
            if (filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
                throw new RuntimeException("s3.endpoint ist keine gültige URL: $endpoint");
            }
            $options['endpoint'] = $endpoint;
        }

        return new S3Source(
            client: new S3Client($options),
            bucket: self::string($s3, 'bucket', 's3.bucket'),
            prefix: trim((string) ($s3['prefix'] ?? 'results'), '/'),
            cache: new FileCache(self::path((string) ($cache['dir'] ?? '.cache'))),
            cacheTtl: (int) ($cache['ttl'] ?? 86400),
            latestTtl: (int) ($cache['latest_ttl'] ?? 3600),
        );
    }

    /** @return array<string, mixed> */
    private static function load(): array
    {
        $file = self::path(getenv('VIEWER_CONFIG') ?: self::DEFAULT_FILE);
        if (!is_readable($file)) {
            throw new RuntimeException("Konfiguration nicht gefunden: $file (Vorlage: config.example.yaml)");
        }
        $config = Yaml::parseFile($file);
        if (!is_array($config)) {
            throw new RuntimeException("Konfiguration ist leer oder ungültig: $file");
        }
        return $config;
    }

    /** Pflichtfeld als nicht leerer String */
    private static function string(array $section, string $key, string $name): string
    {
        $value = trim((string) ($section[$key] ?? ''));
        if ($value === '') {
            throw new RuntimeException("$name fehlt in der Konfiguration");
        }
        return $value;
    }

    /** Pfade relativ zu viewer/ auflösen */
    private static function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : dirname(__DIR__) . '/' . $path;
    }
}
