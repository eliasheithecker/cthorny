<?php

declare(strict_types=1);

namespace Viewer\Source;

/**
 * Einfacher Datei-Cache für Inhalte aus dem Bucket: ein Eintrag pro Schlüssel, gültig solange die Datei
 * jünger als die angegebene TTL ist. Nicht gefundene Inhalte (null) werden nicht gespeichert.
 */
final readonly class FileCache
{
    public function __construct(private string $dir)
    {
    }

    /** @param callable(): ?string $fetch liefert den Inhalt bei einem Cache-Fehlschlag, null = nicht vorhanden */
    public function get(string $key, int $ttl, callable $fetch): ?string
    {
        $path = $this->path($key);
        $mtime = @filemtime($path);
        if ($mtime !== false && time() - $mtime < $ttl) {
            $content = @file_get_contents($path);
            if ($content !== false) {
                return $content;
            }
        }

        $content = $fetch();
        if ($content !== null) {
            $this->put($path, $content);
        }
        return $content;
    }

    public function describe(): string
    {
        return $this->dir;
    }

    private function put(string $path, string $content): void
    {
        // Ohne beschreibbaren Cache wird trotzdem ausgeliefert, nur jedes Mal neu aus dem Bucket geladen
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            error_log("[viewer] cache: Verzeichnis {$this->dir} kann nicht angelegt werden");
            return;
        }
        // erst in eine temporäre Datei, damit parallele Aufrufe nie eine halbe Datei lesen
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.part';
        if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            error_log("[viewer] cache: $path kann nicht geschrieben werden");
        }
    }

    private function path(string $key): string
    {
        return rtrim($this->dir, '/') . '/' . sha1($key);
    }
}
