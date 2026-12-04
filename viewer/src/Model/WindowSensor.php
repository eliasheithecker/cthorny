<?php

declare(strict_types=1);

namespace Viewer\Model;

use DateTimeImmutable;

/** Ein Sensor (eine öffentliche IP) im Zeitfenster; Schlüssel ist ipv4. */
final readonly class WindowSensor
{
    public function __construct(
        public string $ipv4,
        public string $hostname, // jüngster Lebenszyklus
        public string $region, // jüngster Lebenszyklus
        public ?string $version, // Release-Tag des jüngsten Lebenszyklus; null, wenn unbekannt
        public DateTimeImmutable $lastStart, // Start des jüngsten Lebenszyklus
        public ?DateTimeImmutable $lastEnd, // Ende des jüngsten Lebenszyklus; null, solange er läuft
        public bool $running,
        public int $lifecyclesCompleted, // im Fenster beendete Lebenszyklen
        public int $connectionsTotal,
        public int $connectionsFull,
        public int $connectionsHalfOpen,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            ipv4: $data['ipv4'],
            hostname: $data['hostname'],
            region: $data['region'],
            version: $data['version'] ?? null,
            lastStart: new DateTimeImmutable($data['last_start']),
            lastEnd: $data['last_end'] === null ? null : new DateTimeImmutable($data['last_end']),
            running: (bool) $data['running'],
            lifecyclesCompleted: (int) $data['lifecycles_completed'],
            connectionsTotal: (int) $data['connections_total'],
            connectionsFull: (int) $data['connections_full'],
            connectionsHalfOpen: (int) $data['connections_half_open'],
        );
    }
}
