<?php

declare(strict_types=1);

namespace Viewer\View;

use Viewer\Http\Route;

final class Html
{
    public static function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Link auf die Seite mit geänderten Parametern; null entfernt einen Parameter.
     * Tag und Fenster bilden den Pfad (/2026-11-30/last_31d), alles andere die Query (?sort=…&type=…).
     * Ohne Tag geht der Link auf / (mit Fenster als Query), das auf den jüngsten Tag weiterleitet.
     * Standardwerte (Fenster all, Sortierung nach Score) erscheinen nicht in der Query.
     */
    public static function url(array $current, array $overrides): string
    {
        $query = array_merge($current, $overrides);
        $path = '/';
        if (($query['date'] ?? null) !== null) {
            $path .= $query['date'] . '/' . ($query['window'] ?? Route::DEFAULT_WINDOW);
            unset($query['date'], $query['window']);
        }
        if (($query['window'] ?? null) === Route::DEFAULT_WINDOW) {
            unset($query['window']);
        }
        if (($query['sort'] ?? null) === ActorCard::DEFAULT_SORT) {
            unset($query['sort']);
        }
        $query = array_filter($query, fn ($v) => $v !== null && $v !== '');
        return $path . ($query === [] ? '' : '?' . http_build_query($query));
    }

    public static function number(int $n): string
    {
        return number_format($n, 0, '.', ',');
    }

    /** Prozent mit höchstens zwei Nachkommastellen, z. B. 100%, 56.61%. */
    public static function percent(int $part, int $whole): string
    {
        if ($whole === 0) {
            return '–';
        }
        return rtrim(rtrim(number_format(100 * $part / $whole, 2, '.', ''), '0'), '.') . '%';
    }
}
