<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/**
 * A customer or product hint (`catalog.*`, and `webhook.test`): `{deliveryId, event, company, recordId, revision, generation, at}`.
 * It is a hint to read, never the data; order by {@see CatalogEvent::getRevision()}.
 */
final class CatalogEvent
{
    /** @var array<string, mixed> */
    private $data;

    /** @param array<string, mixed> $data */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * @param array<string, mixed> $payload
     * @throws \InvalidArgumentException When `event` is missing.
     */
    public static function fromArray(array $payload): self
    {
        if (!isset($payload['event']) || !is_string($payload['event']) || $payload['event'] === '') {
            throw new \InvalidArgumentException('A delivery needs «event».');
        }
        return new self($payload);
    }

    public function getName(): string
    {
        return (string) $this->data['event'];
    }

    public function getDeliveryId(): ?string
    {
        return isset($this->data['deliveryId']) && is_string($this->data['deliveryId']) ? $this->data['deliveryId'] : null;
    }

    /** The customer or product id (null for `catalog.restored`). */
    public function getRecordId(): ?string
    {
        return isset($this->data['recordId']) && is_string($this->data['recordId']) ? $this->data['recordId'] : null;
    }

    public function getRevision(): ?int
    {
        return isset($this->data['revision']) && is_int($this->data['revision']) ? $this->data['revision'] : null;
    }

    public function getGeneration(): ?string
    {
        return isset($this->data['generation']) && is_string($this->data['generation']) ? $this->data['generation'] : null;
    }

    public function getAt(): ?string
    {
        return isset($this->data['at']) && is_string($this->data['at']) ? $this->data['at'] : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }
}
