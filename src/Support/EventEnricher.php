<?php

declare(strict_types=1);

namespace Facta\Api\Support;

use Facta\Api\Events\BillingEvent;
use Facta\Api\Events\CatalogEvent;
use Facta\Api\Events\EventOutcome;
use Facta\Api\Facta;
use Facta\Api\FactaError;

/**
 * Reads what a key may know about a group of events, in BATCHES: one `GET /v1/dte?codigos=` per at most 100
 * distinct documents (25 with `include=dte`), and one drafts delta read per group of draft events. Never one call
 * per event. A failure is an outcome, never a lost event; after a 429 no further request is made in the group.
 *
 * @internal Use {@see Facta::enrichEvents()}, {@see Facta::pollEvents()} or {@see Facta::handleWebhook()}.
 */
final class EventEnricher
{
    /** How far before the earliest draft event the delta read starts: `at` is when the change was OBSERVED, not when the draft row changed. */
    private const DRAFT_MARGIN_SECONDS = 120;

    /**
     * @param array<int, BillingEvent|CatalogEvent> $events
     * @param array<string, mixed>                  $options `include` (bool: also the Archivo DTE, needs the `download` scope,
     *                                                       25 per read), `maxDraftPages` (default 3).
     * @return EventOutcome[] In the order of `$events`.
     */
    public static function run(Facta $facta, array $events, array $options = []): array
    {
        $withDte = isset($options['include']) && $options['include'] === true;
        $maxDraftPages = isset($options['maxDraftPages']) && is_int($options['maxDraftPages']) && $options['maxDraftPages'] > 0
            ? $options['maxDraftPages']
            : 3;

        $events = array_values($events);
        /** @var array<int, EventOutcome> $outcomes */
        $outcomes = [];
        /** @var array<string, int[]> $byCode */
        $byCode = [];
        /** @var array<string, int[]> $byDraft */
        $byDraft = [];
        $earliestDraft = null;

        foreach ($events as $index => $event) {
            if ($event instanceof CatalogEvent) {
                // A hint to read the customer or product: nothing to hydrate here.
                $outcomes[$index] = new EventOutcome($event, EventOutcome::DISABLED);
                continue;
            }
            if ($event->isDraftEvent()) {
                $id = $event->getBorradorId();
                if ($id === null) {
                    $outcomes[$index] = self::failed($event, EventOutcome::UNAVAILABLE, 'invalid_event', 0, null);
                    continue;
                }
                $byDraft[strtolower($id)][] = $index;
                $at = strtotime($event->getAt());
                if ($at !== false && ($earliestDraft === null || $at < $earliestDraft)) {
                    $earliestDraft = $at;
                }
                continue;
            }
            $code = $event->getCodigoGeneracion();
            if ($code === null) {
                $outcomes[$index] = self::failed($event, EventOutcome::UNAVAILABLE, 'invalid_event', 0, null);
                continue;
            }
            $byCode[strtolower($code)][] = $index;
        }

        if ($byCode === [] && $byDraft === []) {
            return self::inOrder($outcomes, count($events));
        }

        // One status read per client (cached): the reads below exist only when the server says it has them.
        $halt = null;
        try {
            if (!$facta->supports('batchReads')) {
                foreach (array_merge(array_values($byCode), array_values($byDraft)) as $indexes) {
                    foreach ($indexes as $index) {
                        $outcomes[$index] = self::failed($events[$index], EventOutcome::UNAVAILABLE, FactaError::CAPABILITY_UNSUPPORTED, 501, null);
                    }
                }
                return self::inOrder($outcomes, count($events));
            }
        } catch (FactaError $error) {
            $halt = $error;
        }

        $codes = array_keys($byCode);
        foreach (array_chunk($codes, $withDte ? 25 : 100) as $chunk) {
            if ($halt !== null) {
                self::fail($outcomes, $events, $byCode, $chunk, $halt, false);
                continue;
            }
            try {
                $answer = $facta->getDocuments($chunk, $withDte ? ['include' => ['dte']] : []);
            } catch (FactaError $error) {
                self::fail($outcomes, $events, $byCode, $chunk, $error, true);
                $halt = self::stops($error) ? $error : null;
                continue;
            }
            $rows = [];
            foreach ($answer['documentos'] as $row) {
                if (isset($row['codigoGeneracion']) && is_string($row['codigoGeneracion'])) {
                    $rows[strtolower($row['codigoGeneracion'])] = $row;
                }
            }
            $now = self::now();
            foreach ($chunk as $code) {
                foreach ($byCode[$code] as $index) {
                    $event = $events[$index];
                    $outcomes[$index] = isset($rows[$code])
                        ? new EventOutcome($event, EventOutcome::OK, ['documento' => $rows[$code], 'targetSnapshot' => $event instanceof BillingEvent && $event->isTargetSnapshot()], $now)
                        : self::failed($event, EventOutcome::UNAVAILABLE, FactaError::NOT_FOUND, 404, $now);
                }
            }
        }

        if ($byDraft !== []) {
            $ids = array_keys($byDraft);
            if ($halt !== null) {
                self::fail($outcomes, $events, $byDraft, $ids, $halt, false);
            } else {
                $since = gmdate('Y-m-d\TH:i:s\Z', (int) $earliestDraft - self::DRAFT_MARGIN_SECONDS);
                try {
                    $page = $facta->syncDrafts($since, ['maxPages' => $maxDraftPages, 'include' => $withDte ? ['dte'] : []]);
                    $rows = [];
                    foreach ($page['borradores'] as $row) {
                        if (isset($row['borradorId']) && is_string($row['borradorId'])) {
                            $rows[strtolower($row['borradorId'])] = $row;
                        }
                    }
                    $now = self::now();
                    foreach ($ids as $id) {
                        foreach ($byDraft[$id] as $index) {
                            $event = $events[$index];
                            if (isset($rows[$id])) {
                                $outcomes[$index] = new EventOutcome($event, EventOutcome::OK, ['borrador' => $rows[$id]], $now);
                            } elseif ($page['hayMas']) {
                                // The delta read stopped before it reached this draft: ask again, the event is not lost.
                                $outcomes[$index] = self::failed($event, EventOutcome::RETRYABLE, 'draft_page_limit', 0, $now);
                            } else {
                                $outcomes[$index] = self::failed($event, EventOutcome::UNAVAILABLE, FactaError::NOT_FOUND, 404, $now);
                            }
                        }
                    }
                } catch (FactaError $error) {
                    self::fail($outcomes, $events, $byDraft, $ids, $error, true);
                }
            }
        }

        return self::inOrder($outcomes, count($events));
    }

    /**
     * @param array<int, EventOutcome>        $outcomes
     * @param array<int, BillingEvent|CatalogEvent> $events
     * @param array<string, int[]>            $group
     * @param string[]                        $keys
     */
    private static function fail(array &$outcomes, array $events, array $group, array $keys, FactaError $error, bool $attempted): void
    {
        $class = self::classify($error);
        $now = $attempted ? self::now() : null;
        foreach ($keys as $key) {
            foreach ($group[$key] as $index) {
                $outcomes[$index] = self::failed(
                    $events[$index],
                    $class,
                    $error->getErrorCode(),
                    $error->getStatus(),
                    $now,
                    $error->getRetryAfterMs()
                );
            }
        }
    }

    /** A rate limit (or an outage) ends the group: do not spend more requests the server just refused. */
    private static function stops(FactaError $error): bool
    {
        return $error->getStatus() === 429 || $error->getErrorCode() === FactaError::RATE_LIMITED;
    }

    /** `retryable` for a rate limit, an outage or a transport failure; `unavailable` for a refusal that repeating cannot change. */
    private static function classify(FactaError $error): string
    {
        $status = $error->getStatus();
        if (self::stops($error) || $status === 0 || $status >= 500) {
            return EventOutcome::RETRYABLE;
        }
        return EventOutcome::UNAVAILABLE;
    }

    /**
     * @param BillingEvent|CatalogEvent $event
     */
    private static function failed($event, string $class, string $code, int $status, ?string $at, ?int $retryAfterMs = null): EventOutcome
    {
        return new EventOutcome($event, $class, null, $at, ['code' => $code, 'status' => $status], $retryAfterMs);
    }

    /**
     * @param array<int, EventOutcome> $outcomes
     * @return EventOutcome[]
     */
    private static function inOrder(array $outcomes, int $count): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $outcomes[$i];
        }
        return $out;
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
