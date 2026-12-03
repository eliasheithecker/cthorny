<?php

declare(strict_types=1);

namespace Viewer\Model;

use DateTimeImmutable;

/** Ergebnis eines Zeitfensters (die Fenster-Felder einer <window>.json). */
final readonly class Window
{
    /** Alle bekannten Fenster in Anzeigereihenfolge; rollierende Fenster zuerst, dann all. */
    public const NAMES = ['last_7d', 'last_31d', 'last_365d', 'all'];

    /** Anzeigenamen der Fenster */
    public const LABELS = [
        'last_7d' => '7 days',
        'last_31d' => '31 days',
        'last_365d' => '365 days',
        'all' => 'All time',
    ];

    /**
     * @param list<WindowSensor> $sensors
     * @param list<WindowActor> $actors
     */
    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public Coverage $coverage,
        public array $sensors,
        public array $actors,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            start: new DateTimeImmutable($data['start']),
            end: new DateTimeImmutable($data['end']),
            coverage: Coverage::fromArray($data['coverage']),
            sensors: array_map(WindowSensor::fromArray(...), $data['sensors']),
            actors: array_map(WindowActor::fromArray(...), $data['actors']),
        );
    }

    /** Anzahl der Sensoren; ein Eintrag pro Sensor-IP. */
    public function sensorIpCount(): int
    {
        return count($this->sensors);
    }
}
