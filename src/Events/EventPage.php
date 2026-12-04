<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/** One page of `GET /v1/eventos`. An empty page may still say {@see EventPage::hasMore()}: keep following `siguiente`. */
final class EventPage
{
    /** @var BillingEvent[] */
    private $events;
    /** @var string */
    private $next;
    /** @var string */
    private $head;
    /** @var bool */
    private $hasMore;
    /** @var string|null */
    private $retentionFloor;

    /** @param BillingEvent[] $events */
    public function __construct(array $events, string $next, string $head, bool $hasMore, ?string $retentionFloor)
    {
        $this->events = $events;
        $this->next = $next;
        $this->head = $head;
        $this->hasMore = $hasMore;
        $this->retentionFloor = $retentionFloor;
    }

    /** @return BillingEvent[] */
    public function getEvents(): array
    {
        return $this->events;
    }

    /** Send it as `since` on the next call. */
    public function getNext(): string
    {
        return $this->next;
    }

    /** The company's last cursor. */
    public function getHead(): string
    {
        return $this->head;
    }

    public function hasMore(): bool
    {
        return $this->hasMore;
    }

    /** The highest cursor retention already removed (events are kept 30 days). */
    public function getRetentionFloor(): ?string
    {
        return $this->retentionFloor;
    }
}
