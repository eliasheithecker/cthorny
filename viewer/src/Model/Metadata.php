<?php

declare(strict_types=1);

namespace Viewer\Model;

use DateTimeImmutable;
use UnexpectedValueException;
use Viewer\View\ActorCard;

/**
 * Inhalt von metadata.json: Kennzahlen je Tag der letzten 365 Tage bis as_of;
 * Gegenstück zu AggregatedMetadata in analyser/src/models/aggregated.py.
 * Tage ohne Tagesdatei fehlen in days.
 */
final readonly class Metadata
{
    public const COLUMNS = ['connections_total', 'connections_half_open', 'scanner_groups'];

    /**
     * @param list<string> $types Akteurstypen in der Schreibweise des Viewers (siehe ActorCard::type)
     * @param array<string, array{0: int, 1: int, 2: list<int>}> $days Y-m-d => [total, half_open, Gruppen je Typ]
     */
    public function __construct(
        public DateTimeImmutable $asOf,
        public DateTimeImmutable $generatedAt,
        public array $types,
        public array $days,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $version = (int) ($data['schema_version'] ?? 0);
        if ($version !== WindowResult::SCHEMA_VERSION) {
            throw new UnexpectedValueException(
                sprintf('schema_version %d wird nicht unterstützt (erwartet %d)', $version, WindowResult::SCHEMA_VERSION)
            );
        }
        if (($data['columns'] ?? null) !== self::COLUMNS) {
            throw new UnexpectedValueException('Unerwartete Spalten: ' . json_encode($data['columns'] ?? null));
        }

        $days = [];
        foreach ($data['days'] as $date => [$total, $halfOpen, $groups]) {
            $days[(string) $date] = [(int) $total, (int) $halfOpen, array_map('intval', $groups)];
        }

        return new self(
            asOf: new DateTimeImmutable($data['as_of']),
            generatedAt: new DateTimeImmutable($data['generated_at']),
            types: array_map(self::viewerType(...), $data['types']),
            days: $days,
        );
    }

    /** Typen der Metadaten wie auf den Karten: isc/unknown (id_source) heißen dort ISC/Unknown. */
    public static function viewerType(string $type): string
    {
        return match ($type) {
            'isc' => ActorCard::ISC_TYPE,
            'unknown' => ActorCard::UNKNOWN_TYPE,
            default => $type,
        };
    }

    public function has(string $date): bool
    {
        return isset($this->days[$date]);
    }

    /** @return array{total: int, halfOpen: int}|null */
    public function connections(string $date): ?array
    {
        $day = $this->days[$date] ?? null;
        return $day === null ? null : ['total' => $day[0], 'halfOpen' => $day[1]];
    }

    /** @return array<string, int>|null Anzahl der Scanner-Gruppen je Typ an dem Tag; null ohne Daten */
    public function groupsByType(string $date): ?array
    {
        $day = $this->days[$date] ?? null;
        return $day === null ? null : array_combine($this->types, array_pad($day[2], count($this->types), 0));
    }

    /** Anzahl der Scanner-Gruppen an dem Tag, alle Typen oder nur $type; null ohne Daten. */
    public function groups(string $date, ?string $type): ?int
    {
        $day = $this->days[$date] ?? null;
        if ($day === null) {
            return null;
        }
        if ($type === null) {
            return array_sum($day[2]);
        }
        $index = array_search($type, $this->types, true);
        return $index === false ? 0 : ($day[2][$index] ?? 0);
    }
}
