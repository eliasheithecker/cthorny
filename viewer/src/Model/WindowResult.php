<?php

declare(strict_types=1);

namespace Viewer\Model;

use DateTimeImmutable;
use UnexpectedValueException;

/** Inhalt einer <window>.json; Gegenstück zu WindowResult in analyser/src/models/aggregated.py. */
final readonly class WindowResult
{
    public const SCHEMA_VERSION = 1;

    public function __construct(
        public int $schemaVersion,
        public DateTimeImmutable $asOf,
        public DateTimeImmutable $generatedAt,
        public string $name,
        public Window $window,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $version = (int) ($data['schema_version'] ?? 0);
        if ($version !== self::SCHEMA_VERSION) {
            throw new UnexpectedValueException(
                sprintf('schema_version %d wird nicht unterstützt (erwartet %d)', $version, self::SCHEMA_VERSION)
            );
        }
        if (!in_array($data['window'] ?? null, Window::NAMES, true)) {
            throw new UnexpectedValueException("Unbekanntes Fenster '" . ($data['window'] ?? '') . "'");
        }

        return new self(
            schemaVersion: $version,
            asOf: new DateTimeImmutable($data['as_of']),
            generatedAt: new DateTimeImmutable($data['generated_at']),
            name: $data['window'],
            // Die Felder des Fensters stehen flach in der Datei
            window: Window::fromArray($data),
        );
    }
}
