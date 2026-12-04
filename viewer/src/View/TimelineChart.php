<?php

declare(strict_types=1);

namespace Viewer\View;

/**
 * Diagramm über dem Zeitstrahl, Spalte für Spalte deckungsgleich mit den Tageszellen:
 *   - Verbindungen gestapelt (unten halboffen, darüber voll): leichte Fläche, Linie und Punkt je Tag,
 *     Skala = größte Tagessumme im Zeitstrahl
 *   - Scanner-Gruppen als einfache Linien mit Punkten, eine je Typ (bzw. nur der gefilterte Typ),
 *     eigene Skala = größter Wert dieser Linien im Zeitstrahl
 * Kurven sind monoton geglättet (kein Überschwingen unter 0 oder über einen Tageswert hinaus).
 * Tage ohne Daten unterbrechen Flächen und Linien. Die Werte stehen im Tooltip der Tageszelle,
 * die Maxima in der Legende; das SVG selbst nimmt keine Klicks an (pointer-events: none).
 */
final class TimelineChart
{
    /** Breite einer Tageszelle in px, muss zu .track .day in timeline.css passen */
    public const CELL = 21;
    /** Höhe der Zeichenfläche in px, muss zu --chart-height in timeline.css passen */
    public const HEIGHT = 96;
    /** Abstand nach oben und unten, damit Linien und Punkte nicht abgeschnitten werden */
    private const PAD = 5;
    /** Halbe Breite eines Abschnitts, der nur aus einem Tag besteht */
    private const STUB = 4;
    /** Horizontale Gitterlinien (Anteile der Höhe) */
    private const GRID = [0.25, 0.5, 0.75, 1.0];

    /**
     * @param list<array{available: bool, total: ?int, halfOpen: ?int, groupsByType: ?array<string, int>}> $days
     * @param list<string> $series Typen der Gruppen-Linien
     */
    public static function svg(array $days, array $series): string
    {
        $max = self::maxima($days, $series);
        $width = count($days) * self::CELL;
        $yConn = fn (int $v): float => self::y($v, max(1, $max['total']));
        $yGroups = fn (int $v): float => self::y($v, max(1, $max['groups']));

        $grid = '';
        foreach ([0.0, ...self::GRID] as $share) { // 0 = Grundlinie
            $grid .= 'M0,' . self::n(self::yShare($share)) . "H$width";
        }

        $areas = $lines = $dots = '';
        $groupLines = array_fill_keys($series, '');
        $groupDots = array_fill_keys($series, '');
        foreach (self::segments($days) as $segment) {
            $half = $total = [];
            $groups = array_fill_keys($series, []);
            foreach ($segment as $i => $d) {
                $x = ($i + 0.5) * self::CELL;
                $half[] = [$x, $yConn($d['halfOpen'])];
                $total[] = [$x, $yConn($d['total'])];
                foreach ($series as $type) {
                    $groups[$type][] = [$x, $yGroups($d['groupsByType'][$type] ?? 0)];
                }
            }

            $areas .= '<path class="conn-half" d="' . self::area($half, null) . '"/>'
                . '<path class="conn-full" d="' . self::area($total, $half) . '"/>';
            $lines .= '<path class="conn-half-line" d="' . self::line($half) . '"/>'
                . '<path class="conn-full-line" d="' . self::line($total) . '"/>';
            $dots .= self::dots($half, 'conn-half-dot') . self::dots($total, 'conn-full-dot');
            foreach ($series as $type) {
                $groupLines[$type] .= self::line($groups[$type]);
                $groupDots[$type] .= self::dots($groups[$type], '');
            }
        }

        // Gruppen-Linien über den Verbindungen; Farbe über die type-*-Klasse (--type)
        $groupSvg = '';
        foreach ($series as $type) {
            $class = Html::e(ActorCard::classForType($type));
            $groupSvg .= "<g class=\"groups $class\"><path class=\"groups-line\" d=\"{$groupLines[$type]}\"/>{$groupDots[$type]}</g>";
        }

        return sprintf(
            '<svg class="chart" width="%d" height="%d" viewBox="0 0 %d %d" aria-hidden="true">'
            . '<path class="grid" d="%s"/>%s%s%s%s</svg>',
            $width, self::HEIGHT, $width, self::HEIGHT, $grid, $areas, $lines, $dots, $groupSvg,
        );
    }

    /**
     * Größte Werte im Zeitstrahl: Tagessumme der Verbindungen und größter Wert der gezeichneten Gruppen-Linien.
     *
     * @param list<string> $series
     * @return array{total: int, groups: int}
     */
    public static function maxima(array $days, array $series): array
    {
        $total = $groups = 0;
        foreach ($days as $d) {
            $total = max($total, $d['total'] ?? 0);
            foreach ($series as $type) {
                $groups = max($groups, $d['groupsByType'][$type] ?? 0);
            }
        }
        return ['total' => $total, 'groups' => $groups];
    }

    /**
     * Zusammenhängende Abschnitte von Tagen mit Daten, Schlüssel = Index im Zeitstrahl.
     *
     * @return list<array<int, array>>
     */
    private static function segments(array $days): array
    {
        $segments = [];
        $current = [];
        foreach ($days as $i => $d) {
            if ($d['available']) {
                $current[$i] = $d;
            } elseif ($current !== []) {
                $segments[] = $current;
                $current = [];
            }
        }
        if ($current !== []) {
            $segments[] = $current;
        }
        return $segments;
    }

    /**
     * Glatte Kurve durch die Punkte als Bezier-Abschnitte [p0, c1, c2, p1] (monotone kubische Interpolation
     * nach Fritsch-Carlson). Ein einzelner Punkt wird zu einem kurzen waagrechten Stück.
     *
     * @param list<array{0: float, 1: float}> $p
     * @return list<array{0: array, 1: array, 2: array, 3: array}>
     */
    private static function curve(array $p): array
    {
        if (count($p) === 1) {
            [$x, $y] = $p[0];
            $p = [[$x - self::STUB, $y], [$x + self::STUB, $y]];
        }
        $n = count($p);
        $slopes = [];
        for ($i = 0; $i < $n - 1; $i++) {
            $slopes[] = ($p[$i + 1][1] - $p[$i][1]) / ($p[$i + 1][0] - $p[$i][0]);
        }

        $t = [$slopes[0]];
        for ($i = 1; $i < $n - 1; $i++) {
            $t[] = $slopes[$i - 1] * $slopes[$i] <= 0 ? 0.0 : ($slopes[$i - 1] + $slopes[$i]) / 2;
        }
        $t[] = $slopes[$n - 2];
        for ($i = 0; $i < $n - 1; $i++) {
            if ($slopes[$i] == 0) {
                $t[$i] = $t[$i + 1] = 0.0;
                continue;
            }
            $a = $t[$i] / $slopes[$i];
            $b = $t[$i + 1] / $slopes[$i];
            $s = $a * $a + $b * $b;
            if ($s > 9) {
                $tau = 3 / sqrt($s);
                $t[$i] = $tau * $a * $slopes[$i];
                $t[$i + 1] = $tau * $b * $slopes[$i];
            }
        }

        $segments = [];
        for ($i = 0; $i < $n - 1; $i++) {
            $dx = ($p[$i + 1][0] - $p[$i][0]) / 3;
            $segments[] = [
                $p[$i],
                [$p[$i][0] + $dx, $p[$i][1] + $t[$i] * $dx],
                [$p[$i + 1][0] - $dx, $p[$i + 1][1] - $t[$i + 1] * $dx],
                $p[$i + 1],
            ];
        }
        return $segments;
    }

    /** Pfad der Kurve; $continue = an einen bestehenden Pfad anschließen (L statt M). */
    private static function path(array $segments, bool $continue = false): string
    {
        $d = ($continue ? 'L' : 'M') . self::pt($segments[0][0]);
        foreach ($segments as [, $c1, $c2, $p1]) {
            $d .= 'C' . self::pt($c1) . ' ' . self::pt($c2) . ' ' . self::pt($p1);
        }
        return $d;
    }

    /** @param list<array{0: array, 1: array, 2: array, 3: array}> $segments */
    private static function reversed(array $segments): array
    {
        return array_map(fn ($s) => [$s[3], $s[2], $s[1], $s[0]], array_reverse($segments));
    }

    private static function line(array $points): string
    {
        return self::path(self::curve($points));
    }

    /** Fläche unter der Kurve $upper bis zur Kurve $lower (null = Grundlinie). */
    private static function area(array $upper, ?array $lower): string
    {
        $top = self::curve($upper);
        $d = self::path($top);
        if ($lower === null) {
            $last = $top[array_key_last($top)][3];
            $first = $top[0][0];
            return $d . 'L' . self::pt([$last[0], self::yShare(0.0)]) . 'L' . self::pt([$first[0], self::yShare(0.0)]) . 'Z';
        }
        return $d . self::path(self::reversed(self::curve($lower)), true) . 'Z';
    }

    private static function dots(array $points, string $class): string
    {
        $attr = $class === '' ? '' : " class=\"$class\"";
        return implode('', array_map(
            fn ($p) => sprintf('<circle%s cx="%s" cy="%s" r="2.5"/>', $attr, self::n($p[0]), self::n($p[1])),
            $points,
        ));
    }

    private static function y(?int $value, int $max): float
    {
        return self::yShare(($value ?? 0) / $max);
    }

    /** y-Koordinate für einen Anteil der Zeichenhöhe (0 = Grundlinie, 1 = oben) */
    private static function yShare(float $share): float
    {
        return self::HEIGHT - self::PAD - $share * (self::HEIGHT - 2 * self::PAD);
    }

    private static function pt(array $p): string
    {
        return self::n($p[0]) . ',' . self::n($p[1]);
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }
}
