<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/**
 * What a handler receives: the event, and, unless enrichment is off, what the key may read about it.
 *
 * `enrichment` is exactly one of:
 *   - `ok`          `data` holds the read (`['documento' => row]` or `['borrador' => row]`);
 *   - `disabled`    you asked for `'enrich' => false` (or the event is a catalogue hint): no request was made;
 *   - `unavailable` the read cannot be answered for this event (the server lacks the route, the key lacks the
 *                   scope, the document or draft is gone): do not retry blindly;
 *   - `retryable`   a rate limit (429), an outage or a draft page that did not reach the draft: the event is
 *                   NOT lost, read it again later (`retryAfterMs`, when the server said how long).
 *
 * `data` is the latest snapshot, not the state at the time of the event. A failed enrichment never hides the event.
 */
final class EventOutcome
{
    public const OK = 'ok';
    public const DISABLED = 'disabled';
    public const UNAVAILABLE = 'unavailable';
    public const RETRYABLE = 'retryable';

    /** @var BillingEvent|CatalogEvent */
    private $event;
    /** @var string */
    private $enrichment;
    /** @var array<string, mixed>|null */
    private $data;
    /** @var string|null */
    private $fetchedAt;
    /** @var array{code: string, status: int}|null */
    private $error;
    /** @var int|null */
    private $retryAfterMs;

    /**
     * @param BillingEvent|CatalogEvent $event
     * @param array<string, mixed>|null $data
     * @param array{code: string, status: int}|null $error
     */
    public function __construct($event, string $enrichment, ?array $data = null, ?string $fetchedAt = null, ?array $error = null, ?int $retryAfterMs = null)
    {
        $this->event = $event;
        $this->enrichment = $enrichment;
        $this->data = $data;
        $this->fetchedAt = $fetchedAt;
        $this->error = $error;
        $this->retryAfterMs = $retryAfterMs;
    }

    /** @return BillingEvent|CatalogEvent */
    public function getEvent()
    {
        return $this->event;
    }

    public function getEnrichment(): string
    {
        return $this->enrichment;
    }

    /** @return array<string, mixed>|null */
    public function getData(): ?array
    {
        return $this->data;
    }

    /** When the read was made (UTC ISO 8601), or null when none was. */
    public function getFetchedAt(): ?string
    {
        return $this->fetchedAt;
    }

    /**
     * The sanitized error code and HTTP status of a failed read (never a message, never a header).
     *
     * @return array{code: string, status: int}|null
     */
    public function getError(): ?array
    {
        return $this->error;
    }

    public function getRetryAfterMs(): ?int
    {
        return $this->retryAfterMs;
    }

    public function isEnriched(): bool
    {
        return $this->enrichment === self::OK;
    }
}
