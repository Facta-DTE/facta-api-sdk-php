<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/** Keeps cursors for the life of the process: for tests and long-running workers, NOT for cron jobs. */
final class MemoryEventCursorStore implements EventCursorStore
{
    /** @var array<string, string> */
    private $cursors = [];

    public function get(string $key): ?string
    {
        return $this->cursors[$key] ?? null;
    }

    public function set(string $key, string $cursor): void
    {
        $this->cursors[$key] = $cursor;
    }
}
