<?php

declare(strict_types=1);

namespace Viewer\Source;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Throwable;
use Viewer\Model\Metadata;
use Viewer\Model\Window;
use Viewer\Model\WindowResult;

/**
 * Liest die Ergebnisse des aggregate-Workflows aus dem aggregated-Bucket (s3.aggregated im Analyser),
 * alle Dateien über den FileCache; ein leerer Prefix ist die Wurzel des Buckets:
 *   <prefix>/year=YYYY/month=MM/day=DD/{last_7d,last_31d,last_365d,all}.json  (WindowResult)
 *   <prefix>/year=YYYY/month=MM/day=DD/metadata.json                           (Metadata)
 */
final readonly class S3Source
{
    public const METADATA_FILE = 'metadata.json';
    /** So weit sucht latestDate() zurück */
    public const MAX_LOOKBACK_DAYS = 365;

    public function __construct(
        private S3Client $client,
        private string $bucket,
        private string $prefix,
        private FileCache $cache,
        private int $cacheTtl,
        private int $latestTtl,
    ) {
    }

    /**
     * Jüngster Stichtag mit metadata.json: heute (UTC), sonst der nächste Tag davor, höchstens ein Jahr zurück.
     *
     * @throws SourceException wenn es im ganzen Jahr keinen gibt oder der Bucket nicht erreichbar ist
     */
    public function latestDate(): string
    {
        $date = $this->cache->get('latest:' . $this->describe(), $this->latestTtl, function (): ?string {
            $day = new DateTimeImmutable('today', new DateTimeZone('UTC'));
            for ($i = 0; $i <= self::MAX_LOOKBACK_DAYS; $i++) {
                $d = $day->modify("-$i days")->format('Y-m-d');
                if ($this->exists($this->key($d, self::METADATA_FILE))) {
                    return $d;
                }
            }
            return null;
        });

        return $date ?? throw new SourceException(
            sprintf('Keine %s in den letzten %d Tagen unter %s', self::METADATA_FILE, self::MAX_LOOKBACK_DAYS, $this->describe())
        );
    }

    /** @throws SourceException wenn die Datei fehlt oder nicht lesbar ist */
    public function metadata(string $date): Metadata
    {
        $key = $this->key($date, self::METADATA_FILE);
        $data = $this->json($key) ?? throw new SourceException("Nicht gefunden: {$this->uri($key)}");
        return $this->parse($key, fn () => Metadata::fromArray($data));
    }

    /**
     * @return ?WindowResult null, wenn es die Datei im Bucket nicht gibt
     * @throws SourceException bei ungültigem Inhalt oder Zugriffsfehlern
     */
    public function window(string $date, string $name): ?WindowResult
    {
        if (!in_array($name, Window::NAMES, true)) {
            throw new SourceException("Unbekanntes Fenster '$name'");
        }
        $key = $this->key($date, "$name.json");
        $data = $this->json($key);
        if ($data === null) {
            return null;
        }
        $result = $this->parse($key, fn () => WindowResult::fromArray($data));
        // Inhalt muss zum Pfad passen, sonst würden falsche Ergebnisse unter dem Tag angezeigt
        if ($result->name !== $name || $result->asOf->format('Y-m-d') !== $date) {
            throw new SourceException(sprintf(
                '%s enthält Fenster %s vom %s, erwartet %s vom %s',
                $this->uri($key), $result->name, $result->asOf->format('Y-m-d'), $name, $date,
            ));
        }
        return $result;
    }

    /** Für Fehlermeldungen */
    public function describe(): string
    {
        return rtrim("s3://{$this->bucket}/{$this->prefix}", '/');
    }

    private function key(string $date, string $file): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new SourceException("Ungültiges Datum: $date");
        }
        $key = sprintf('year=%s/month=%s/day=%s/%s', $d->format('Y'), $d->format('m'), $d->format('d'), $file);
        return $this->prefix === '' ? $key : "{$this->prefix}/$key";
    }

    private function uri(string $key): string
    {
        return "s3://{$this->bucket}/$key";
    }

    /** Inhalt als Array aus dem Cache bzw. dem Bucket; null, wenn es das Objekt nicht gibt. */
    private function json(string $key): ?array
    {
        $body = $this->cache->get($key, $this->cacheTtl, fn (): ?string => $this->fetch($key));
        if ($body === null) {
            return null;
        }
        try {
            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SourceException("Ungültiges JSON in {$this->uri($key)}: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * @template T
     * @param callable(): T $build
     * @return T
     */
    private function parse(string $key, callable $build): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            throw new SourceException("Unerwartete Struktur in {$this->uri($key)}: {$e->getMessage()}", previous: $e);
        }
    }

    private function fetch(string $key): ?string
    {
        try {
            return (string) $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $key])['Body'];
        } catch (AwsException $e) {
            if ($this->isNotFound($e)) {
                return null;
            }
            throw new SourceException("Fehler beim Lesen von {$this->uri($key)}: {$e->getAwsErrorMessage()}", previous: $e);
        }
    }

    private function exists(string $key): bool
    {
        try {
            $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
            return true;
        } catch (AwsException $e) {
            if ($this->isNotFound($e)) {
                return false;
            }
            throw new SourceException("Fehler beim Zugriff auf {$this->uri($key)}: {$e->getAwsErrorMessage()}", previous: $e);
        }
    }

    private function isNotFound(AwsException $e): bool
    {
        // HEAD liefert keinen Fehlercode im Body, nur 404; GET liefert NoSuchKey
        return $e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
    }
}
