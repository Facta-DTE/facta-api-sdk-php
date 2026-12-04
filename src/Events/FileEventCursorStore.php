<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/**
 * Keeps each cursor in a small file under a directory you choose (put it OUTSIDE the web root). Fine for one cron
 * job on shared hosting; use a database row when several workers poll. Writes go to a temporary file and are
 * renamed into place, so a crash leaves the old cursor, never half of a new one.
 */
final class FileEventCursorStore implements EventCursorStore
{
    /** @var string */
    private $directory;

    /** @throws \InvalidArgumentException When the directory does not exist and cannot be created. */
    public function __construct(string $directory)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \InvalidArgumentException('Cannot create the cursor directory.');
        }
        $this->directory = rtrim($directory, '/\\');
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $value = trim((string) @file_get_contents($path));
        return preg_match('/^[0-9]{1,18}$/', $value) === 1 ? $value : null;
    }

    public function set(string $key, string $cursor): void
    {
        if (preg_match('/^[0-9]{1,18}$/', $cursor) !== 1) {
            throw new \InvalidArgumentException('A cursor is a decimal string.');
        }
        $path = $this->path($key);
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $cursor, LOCK_EX) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot write the event cursor.');
        }
    }

    private function path(string $key): string
    {
        return $this->directory . '/facta-events-' . substr(hash('sha256', $key), 0, 32) . '.cursor';
    }
}
