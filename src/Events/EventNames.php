<?php

declare(strict_types=1);

namespace Facta\Api\Events;

/**
 * The event catalogue, one list per family. The billing names are the ones of `GET /v1/eventos` and of
 * webhooks registered with `eventos: [...]`; the catalogue names are the older customer and product hints.
 */
final class EventNames
{
    /** A document changed state (signed, rejected, sealed...). The envelope carries `codigoGeneracion`. */
    public const DOCUMENT = [
        'dte.signed', 'dte.rejected', 'dte.sealed', 'dte.abandoned', 'dte.invalidated',
    ];

    /** An event (invalidation, contingency, return) that points at a target document through `codigoGeneracion`. */
    public const DOCUMENT_EVENT = [
        'contingency.sealed', 'invalidation.sealed', 'return.signed', 'return.rejected', 'return.sealed',
    ];

    /** A draft of this key changed. The envelope carries `borradorId` and `revision`. */
    public const DRAFT = [
        'draft.created', 'draft.updated', 'draft.claimed', 'draft.returned', 'draft.issuing', 'draft.pending',
        'draft.issued', 'draft.discarded', 'draft.cancelled', 'draft.expired',
    ];

    /** Customer and product hints (the webhook body is `{deliveryId, event, company, recordId, revision, generation, at}`). */
    public const CATALOG = [
        'catalog.customer.created', 'catalog.customer.updated', 'catalog.customer.deactivated', 'catalog.customer.deleted',
        'catalog.product.created', 'catalog.product.updated', 'catalog.product.deactivated', 'catalog.product.deleted',
        'catalog.restored',
    ];

    /** @return string[] Every billing event name (documents, their events and drafts). */
    public static function billing(): array
    {
        return array_merge(self::DOCUMENT, self::DOCUMENT_EVENT, self::DRAFT);
    }

    public static function isBilling(string $name): bool
    {
        return in_array($name, self::billing(), true);
    }

    public static function isDraft(string $name): bool
    {
        return in_array($name, self::DRAFT, true);
    }

    public static function isCatalog(string $name): bool
    {
        return in_array($name, self::CATALOG, true);
    }

    /** True for the events about something that happened TO a document (a return, an invalidation, a contingency). */
    public static function isDocumentEvent(string $name): bool
    {
        return in_array($name, self::DOCUMENT_EVENT, true);
    }
}
