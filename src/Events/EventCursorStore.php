<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/**
 * Where {@see \Facta\Api\Facta::pollEvents()} keeps its position between runs (a cron job has no memory).
 * Back it with a file, a database row or Redis. The SDK writes a cursor only AFTER your handler returned for
 * every event up to it, so a crash re-delivers; never before.
 */
interface EventCursorStore
{
    /** The last committed cursor for `$key`, or null the first time. */
    public function get(string $key): ?string;

    /** Commits `$cursor` (a decimal string) for `$key`. */
    public function set(string $key, string $cursor): void;
}
