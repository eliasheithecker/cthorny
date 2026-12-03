<?php

declare(strict_types=1);

namespace Viewer\View;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use Viewer\Model\Metadata;
use Viewer\Model\Window;

/**
 * Zeitstrahl über die letzten 365 Tage bis heute (unabhängig vom gewählten Stichtag):
 * ein Eintrag pro Kalendertag mit Kennzahlen aus metadata.json, gewähltem Stichtag und Fensterband.
 */
final readonly class Timeline
{
    /** Anzahl der Tage im Zeitstrahl, einschließlich heute */
    public const DAYS = 365;

    /**
     * @param list<array{
     *     date: string, day: int, weekend: bool, available: bool, inWindow: bool, selected: bool,
     *     month: ?string, yearStart: bool, total: ?int, halfOpen: ?int, groups: ?int,
     *     groupsByType: ?array<string, int>
     * }> $days month: Beschriftung am Monatsanfang, yearStart: 1. Januar (Trennlinie im Zeitstrahl);
     *     total/halfOpen/groups: Kennzahlen des Tages (groups mit Typfilter), groupsByType: Gruppen je Typ;
     *     jeweils null ohne Tagesdatei
     * @param list<string> $series Typen, die als Linie gezeichnet werden: nur der gefilterte, sonst alle
     * @param list<string> $types alle Typen der Metadaten (Reihenfolge der Tooltip-Zeilen)
     */
    public function __construct(
        public array $days,
        public ?string $prev, // vorheriger Tag mit Daten im Zeitstrahl
        public ?string $next, // nächster Tag mit Daten im Zeitstrahl
        public string $first, // erster Tag des Zeitstrahls
        public string $latest, // jüngster Stichtag mit Ergebnissen
        public bool $selectedVisible, // gewählter Stichtag liegt im Zeitstrahl
        public ?string $type, // Typfilter der Gruppen-Linien, null = alle
        public array $series,
        public array $types,
    ) {
    }

    /** @param ?Window $window null, wenn es für den Tag keine Daten gibt (dann ohne Fensterband) */
    public static function build(Metadata $meta, string $asOf, ?Window $window, ?string $type, DateTimeImmutable $today): self
    {
        $windowStart = $window?->start->format('Y-m-d');
        $windowEnd = $window?->end->format('Y-m-d');
        $start = $today->modify('-' . (self::DAYS - 1) . ' days');

        $days = [];
        $available = [];
        foreach (new DatePeriod($start, new DateInterval('P1D'), $today->modify('+1 day')) as $day) {
            $d = $day->format('Y-m-d');
            $first = $days === [];
            $monthStart = $day->format('j') === '1';
            $connections = $meta->connections($d);
            if ($connections !== null) {
                $available[] = $d;
            }
            $days[] = [
                'date' => $d,
                'day' => (int) $day->format('j'),
                'weekend' => (int) $day->format('N') >= 6,
                'available' => $connections !== null,
                'inWindow' => $window !== null && $d >= $windowStart && $d <= $windowEnd,
                'selected' => $d === $asOf,
                // Jahr nur am Anfang und im Januar, sonst nur der Monat
                'month' => $first || $monthStart
                    ? $day->format($first || $day->format('n') === '1' ? 'M Y' : 'M')
                    : null,
                'yearStart' => !$first && $day->format('z') === '0',
                'total' => $connections['total'] ?? null,
                'halfOpen' => $connections['halfOpen'] ?? null,
                'groups' => $meta->groups($d, $type),
                'groupsByType' => $meta->groupsByType($d),
            ];
        }

        $before = array_filter($available, fn (string $d) => $d < $asOf);
        $after = array_filter($available, fn (string $d) => $d > $asOf);
        $first = $start->format('Y-m-d');

        return new self(
            days: $days,
            prev: $before === [] ? null : $before[array_key_last($before)],
            next: $after === [] ? null : $after[array_key_first($after)],
            first: $first,
            latest: $meta->asOf->format('Y-m-d'),
            selectedVisible: $asOf >= $first && $asOf <= $today->format('Y-m-d'),
            type: $type,
            series: $type === null ? $meta->types : [$type],
            types: $meta->types,
        );
    }

    /**
     * Daten für den Tooltip im Browser (JSON): Typen mit CSS-Klasse und je Tag null (ohne Daten)
     * oder [total, halfOpen, [Gruppen je Typ in der Reihenfolge von types]].
     */
    public function tooltipData(): array
    {
        return [
            'filter' => $this->type,
            'types' => array_map(fn (string $t) => ['name' => $t, 'cls' => ActorCard::classForType($t)], $this->types),
            'days' => array_map(fn (array $d) => [
                'date' => $d['date'],
                'values' => $d['available']
                    ? [$d['total'], $d['halfOpen'], array_values(array_map(fn ($t) => $d['groupsByType'][$t] ?? 0, $this->types))]
                    : null,
            ], $this->days),
        ];
    }

    /** Text für den Tooltip eines Tages ohne JavaScript (title-Attribut). */
    public static function title(array $day): string
    {
        if (!$day['available']) {
            return "{$day['date']} – no data";
        }
        return sprintf(
            '%s · %s connections (%s half-open) · %s scanner groups',
            $day['date'],
            Html::number($day['total']),
            Html::number($day['halfOpen']),
            Html::number($day['groups']),
        );
    }
}
