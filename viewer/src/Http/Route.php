<?php

declare(strict_types=1);

namespace Viewer\Http;

use DateTimeImmutable;
use Viewer\Model\Window;

/**
 * Auswertung der Adresse /<tag>/<fenster>, z. B. /2026-11-30/last_31d.
 *
 *   /                    -> latest: Weiterleitung auf den jüngsten Tag (Fenster aus ?window=, sonst all)
 *   /?date=…&window=…    -> redirect auf /<tag>/<fenster> (Datumsfeld)
 *   /<tag>               -> redirect auf /<tag>/all
 *   /<tag>/<fenster>     -> page
 *   alles andere         -> notFound
 */
final readonly class Route
{
    public const DEFAULT_WINDOW = 'all';

    public const PAGE = 'page';
    public const LATEST = 'latest';
    public const REDIRECT = 'redirect';
    public const NOT_FOUND = 'not-found';

    private function __construct(
        public string $kind,
        public ?string $date = null,
        public string $window = self::DEFAULT_WINDOW,
    ) {
    }

    /** @param array<string, mixed> $get Query-Parameter */
    public static function parse(string $path, array $get): self
    {
        $segments = array_values(array_filter(explode('/', $path), fn (string $s) => $s !== ''));
        if (($segments[0] ?? null) === 'index.php') {
            array_shift($segments);
        }

        if ($segments === []) {
            $date = self::param($get, 'date');
            $window = self::param($get, 'window') ?? self::DEFAULT_WINDOW;
            if (($date !== null && !self::isValidDate($date)) || !self::isValidWindow($window)) {
                return new self(self::NOT_FOUND);
            }
            return $date === null ? new self(self::LATEST, null, $window) : new self(self::REDIRECT, $date, $window);
        }

        $date = $segments[0];
        $window = $segments[1] ?? self::DEFAULT_WINDOW;
        if (count($segments) > 2 || !self::isValidDate($date) || !self::isValidWindow($window)) {
            return new self(self::NOT_FOUND);
        }
        return new self(count($segments) === 1 ? self::REDIRECT : self::PAGE, $date, $window);
    }

    public static function isValidDate(string $date): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $d !== false && $d->format('Y-m-d') === $date;
    }

    public static function isValidWindow(string $window): bool
    {
        return in_array($window, Window::NAMES, true);
    }

    private static function param(array $get, string $name): ?string
    {
        $value = $get[$name] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }
}
