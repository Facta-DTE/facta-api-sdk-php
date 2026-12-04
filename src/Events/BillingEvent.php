<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/**
 * One billing event: ids and states, never a document. The same envelope travels in a webhook (plus
 * `deliveryId`) and in `GET /v1/eventos`. Nothing here is the document itself: read it with
 * {@see \Facta\Api\Facta::getDocuments()} or let {@see \Facta\Api\Facta::handleWebhook()} enrich it.
 *
 * Deduplicate on {@see BillingEvent::getEventId()}: a delivery is at-least-once.
 */
final class BillingEvent
{
    /** @var array<string, mixed> */
    private $data;

    /** @param array<string, mixed> $data The decoded envelope. */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * @param array<string, mixed> $envelope
     * @throws \InvalidArgumentException When the envelope lacks `event`, `eventId`, `cursor`, `at` or `ambiente`.
     */
    public static function fromArray(array $envelope): self
    {
        foreach (['event', 'eventId', 'cursor', 'at', 'ambiente'] as $name) {
            if (!isset($envelope[$name]) || !is_string($envelope[$name]) || $envelope[$name] === '') {
                throw new \InvalidArgumentException('A billing event needs «' . $name . '».');
            }
        }
        return new self($envelope);
    }

    /** The event name, normally one of {@see EventNames::billing()}; a name a newer server adds is passed through. */
    public function getName(): string
    {
        return (string) $this->data['event'];
    }

    /** Identifies the business transition on every channel (webhook and feed). */
    public function getEventId(): string
    {
        return (string) $this->data['eventId'];
    }

    /** Position in `GET /v1/eventos`, a decimal STRING (never an int: it can exceed what a float holds exactly). */
    public function getCursor(): string
    {
        return (string) $this->data['cursor'];
    }

    /** When it happened (UTC, milliseconds). */
    public function getAt(): string
    {
        return (string) $this->data['at'];
    }

    /** "00" (tests) or "01" (production). */
    public function getAmbiente(): string
    {
        return (string) $this->data['ambiente'];
    }

    /** Present only on a webhook delivery; identical on every retry of the same delivery. */
    public function getDeliveryId(): ?string
    {
        return $this->str('deliveryId');
    }

    public function getEstado(): ?string
    {
        return $this->str('estado');
    }

    public function getTipoDte(): ?string
    {
        return $this->str('tipoDte');
    }

    /** The document (for `return.*`, `invalidation.*` and `contingency.*`, the TARGET document), upper case. */
    public function getCodigoGeneracion(): ?string
    {
        return $this->str('codigoGeneracion');
    }

    public function getNumeroControl(): ?string
    {
        return $this->str('numeroControl');
    }

    /** The generation code of the invalidation, contingency or return event itself. */
    public function getEventoId(): ?string
    {
        return $this->str('eventoId');
    }

    public function getBorradorId(): ?string
    {
        return $this->str('borradorId');
    }

    /** The draft's version. */
    public function getRevision(): ?int
    {
        return isset($this->data['revision']) && is_int($this->data['revision']) ? $this->data['revision'] : null;
    }

    /** The two or three digit Hacienda code of a rejection (never its text). */
    public function getMhCode(): ?string
    {
        return $this->str('mhCode');
    }

    /** "api", "app", "operator" or "unknown". */
    public function getOrigin(): ?string
    {
        return $this->str('origin');
    }

    public function isDraftEvent(): bool
    {
        return strpos($this->getName(), 'draft.') === 0;
    }

    /** True when the envelope points at a document (every non-draft event does). */
    public function hasDocument(): bool
    {
        return $this->getCodigoGeneracion() !== null;
    }

    /** True for `return.*`, `invalidation.sealed` and `contingency.sealed`: the document read is the target's snapshot, not the event's own document. */
    public function isTargetSnapshot(): bool
    {
        return EventNames::isDocumentEvent($this->getName());
    }

    /** @return array<string, mixed> The envelope exactly as received. */
    public function toArray(): array
    {
        return $this->data;
    }

    private function str(string $name): ?string
    {
        return isset($this->data[$name]) && is_string($this->data[$name]) ? $this->data[$name] : null;
    }
}
