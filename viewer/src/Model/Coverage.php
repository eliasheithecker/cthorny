<?php

declare(strict_types=1);

namespace Viewer\Model;

/** Zeigt, wie vollständig ein Fenster ist. */
final readonly class Coverage
{
    public function __construct(
        public int $daysExpected,
        public int $daysIncluded,
        public int $daysMissing, // Anzahl der Tage ohne Tagesdatei
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            daysExpected: (int) $data['days_expected'],
            daysIncluded: (int) $data['days_included'],
            daysMissing: (int) $data['days_missing'],
        );
    }

    public function isComplete(): bool
    {
        return $this->daysIncluded >= $this->daysExpected;
    }
}
