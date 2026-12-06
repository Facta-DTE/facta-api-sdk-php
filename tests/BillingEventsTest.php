<?php

declare(strict_types=1);

namespace Facta\Api\Tests;

use Facta\Api\EventCursorExpiredError;
use Facta\Api\Events\BillingEvent;
use Facta\Api\Events\CatalogEvent;
use Facta\Api\Events\EventOutcome;
use Facta\Api\Events\FileEventCursorStore;
use Facta\Api\Events\MemoryEventCursorStore;
use Facta\Api\FactaError;
use Facta\Api\MemoryWebhookReplayStore;
use Facta\Api\Tests\Support\ClientCase;
use Facta\Api\Tests\Support\FakeTransport;
use Facta\Api\Webhook;
use Facta\Api\WebhookVerificationError;

final class BillingEventsTest extends ClientCase
{
    private const SECRET = 'whsec_test';

    private static function status(bool $batch = true, int $events = 1): \Facta\Api\Http\Response
    {
        $capabilities = [];
        if ($batch) {
            $capabilities['batchReads'] = true;
        }
        if ($events > 0) {
            $capabilities['billingEvents'] = $events;
        }
        return self::ok(['ok' => true, 'ambiente' => '00', 'capabilities' => $capabilities]);
    }

    private static function code(int $i): string
    {
        return sprintf('8F6A3B2C-1D4E-4F50-9A7B-%012X', $i);
    }

    /** @return array<string, mixed> */
    private static function envelope(int $i, string $event = 'dte.sealed', array $extra = []): array
    {
        return $extra + [
            'event' => $event,
            'eventId' => sprintf('11111111-2222-4333-8444-%012d', $i),
            'cursor' => (string) $i,
            'at' => '2026-12-03T10:00:00.000Z',
            'ambiente' => '00',
            'estado' => 'sellado',
            'tipoDte' => '01',
            'codigoGeneracion' => self::code($i),
            'origin' => 'api',
        ];
    }

    /** @param array<int, array<string, mixed>> $events */
    private static function page(array $events, string $next, bool $more = false): \Facta\Api\Http\Response
    {
        return self::ok(['eventos' => $events, 'siguiente' => $next, 'head' => $next, 'hasMore' => $more, 'retentionFloor' => null]);
    }

    private static function documents(array $codes): \Facta\Api\Http\Response
    {
        return self::ok([
            'documentos' => array_map(static function (string $code): array {
                return ['codigoGeneracion' => $code, 'estado' => 'sellado'];
            }, $codes),
            'noEncontrados' => [],
            'siguiente' => null,
        ]);
    }

    private static function signed(string $secret, string $body, int $t): string
    {
        return Webhook::sign($secret, $body, $t);
    }

    // --- listEvents ---------------------------------------------------------------------------------

    public function testListEventsBuildsTheQueryAndTypesTheAnswer(): void
    {
        $fake = new FakeTransport([self::status(), self::page([self::envelope(5, 'dte.rejected', ['mhCode' => '096'])], '5', true)]);
        $page = $this->client($fake)->listEvents('4', ['eventos' => ['dte.sealed', 'dte.rejected'], 'tiposDte' => ['01'], 'incluirBorradores' => false], 50);

        $url = $fake->requests[1]['url'];
        $this->assertStringContainsString('/v1/events?since=4&limit=50', $url);
        $this->assertStringNotContainsString('/v1/eventos', $url); // the Spanish alias is not called
        // The wire properties stay Spanish: `eventos` (filter, and the list in the answer), `siguiente`, `tiposDte`.
        $this->assertStringContainsString('eventos=dte.sealed%2Cdte.rejected', $url);
        $this->assertStringContainsString('incluirBorradores=false', $url);
        $this->assertTrue($page->hasMore());
        $this->assertSame('5', $page->getNext());
        $event = $page->getEvents()[0];
        $this->assertInstanceOf(BillingEvent::class, $event);
        $this->assertSame('dte.rejected', $event->getName());
        $this->assertSame('5', $event->getCursor());
        $this->assertSame('096', $event->getMhCode());
        $this->assertSame(self::code(5), $event->getCodigoGeneracion());
        $this->assertFalse($event->isDraftEvent());
        $this->assertNull($event->getDeliveryId());
    }

    public function testWithoutSinceTheLogStartsAtTheHead(): void
    {
        $fake = new FakeTransport([self::status(), self::page([], '77')]);
        $this->client($fake)->listEvents();
        $this->assertStringNotContainsString('since=', $fake->requests[1]['url']);
    }

    public function testAnExpiredCursorIsATypedExceptionWithTheHead(): void
    {
        $fake = new FakeTransport([self::status(), self::error(410, 'event_cursor_expired', 'old', '{"retentionFloor":"90","head":"500"}')]);
        try {
            $this->client($fake)->listEvents('3');
            $this->fail('expected EventCursorExpiredError');
        } catch (EventCursorExpiredError $error) {
            $this->assertSame('event_cursor_expired', $error->getErrorCode());
            $this->assertSame(410, $error->getStatus());
            $this->assertSame('500', $error->getHead());
            $this->assertSame('90', $error->getRetentionFloor());
            $this->assertInstanceOf(FactaError::class, $error);
        }
    }

    public function testAServerWithoutBillingEventsIsATypedError(): void
    {
        $fake = new FakeTransport([self::status(true, 0)]);
        try {
            $this->client($fake)->listEvents('1');
            $this->fail('expected FactaError');
        } catch (FactaError $error) {
            $this->assertSame(FactaError::CAPABILITY_UNSUPPORTED, $error->getErrorCode());
        }
        $this->assertCount(1, $fake->requests);
    }

    public function testBadFiltersAndCursorsAreRefusedLocally(): void
    {
        $fake = new FakeTransport([]);
        $client = $this->client($fake);
        foreach ([
            static function ($c): void {
                $c->listEvents('abc');
            },
            static function ($c): void {
                $c->listEvents('1', ['eventos' => ['dte.invented']]);
            },
            static function ($c): void {
                $c->listEvents('1', ['color' => ['x']]);
            },
            static function ($c): void {
                $c->listEvents('1', [], 201);
            },
        ] as $call) {
            try {
                $call($client);
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $fake->requests);
    }

    // --- pollEvents ---------------------------------------------------------------------------------

    public function testTheFirstPollStartsFromNowAndHandlesNothing(): void
    {
        $fake = new FakeTransport([self::status(), self::page([], '900')]);
        $store = new MemoryEventCursorStore();
        $seen = [];
        $result = $this->client($fake)->pollEvents(static function (EventOutcome $o) use (&$seen): void {
            $seen[] = $o;
        }, $store, ['cursorKey' => 'k']);
        $this->assertSame([], $seen);
        $this->assertSame('900', $store->get('k'));
        $this->assertSame(0, $result['handled']);
    }

    public function testPollEnrichesInBatchesAndCommitsAfterTheHandler(): void
    {
        $events = [];
        for ($i = 1; $i <= 230; $i++) {
            $events[] = self::envelope($i);
        }
        $codes = array_map([self::class, 'code'], range(1, 230));
        $fake = new FakeTransport([
            self::status(),
            self::page(array_slice($events, 0, 200), '200', true),
            self::documents(array_slice($codes, 0, 100)),
            self::documents(array_slice($codes, 100, 100)),
            self::page(array_slice($events, 200), '230', false),
            self::documents(array_slice($codes, 200)),
        ]);
        $store = new MemoryEventCursorStore();
        $store->set('k', '0');
        $outcomes = [];
        $result = $this->client($fake)->pollEvents(static function (EventOutcome $o) use (&$outcomes): void {
            $outcomes[] = $o;
        }, $store, ['cursorKey' => 'k', 'limit' => 200]);

        $this->assertSame(230, $result['handled']);
        $this->assertSame(2, $result['pages']);
        $this->assertSame('230', $store->get('k'));
        $this->assertCount(6, $fake->requests, 'status + 2 event pages + ceil(200/100) + ceil(30/100) document reads, never one per event');
        $this->assertSame(EventOutcome::OK, $outcomes[0]->getEnrichment());
        $this->assertSame(self::code(1), $outcomes[0]->getData()['documento']['codigoGeneracion']);
        $this->assertNotNull($outcomes[0]->getFetchedAt());
    }

    public function testPollWithoutEnrichmentMakesOnlyThePageReads(): void
    {
        $fake = new FakeTransport([self::status(), self::page([self::envelope(1), self::envelope(2)], '2')]);
        $store = new MemoryEventCursorStore();
        $store->set('k', '0');
        $outcomes = [];
        $this->client($fake)->pollEvents(static function (EventOutcome $o) use (&$outcomes): void {
            $outcomes[] = $o;
        }, $store, ['cursorKey' => 'k', 'enrich' => false]);
        $this->assertCount(2, $fake->requests);
        $this->assertSame(EventOutcome::DISABLED, $outcomes[1]->getEnrichment());
        $this->assertNull($outcomes[1]->getData());
    }

    public function testAHandlerThatThrowsKeepsWhatWasAlreadyHandled(): void
    {
        $fake = new FakeTransport([self::status(), self::page([self::envelope(1), self::envelope(2), self::envelope(3)], '3')]);
        $store = new MemoryEventCursorStore();
        $store->set('k', '0');
        $calls = 0;
        try {
            $this->client($fake)->pollEvents(static function (EventOutcome $o) use (&$calls): void {
                $calls++;
                if ($calls === 3) {
                    throw new \RuntimeException('db down');
                }
            }, $store, ['cursorKey' => 'k', 'enrich' => false]);
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertSame('2', $store->get('k'), 'the third event is delivered again next run');
    }

    public function testPollIsBoundedByMaxPages(): void
    {
        $fake = new FakeTransport([self::status(), self::page([], '10', true), self::page([], '20', true)]);
        $store = new MemoryEventCursorStore();
        $store->set('k', '0');
        $result = $this->client($fake)->pollEvents(static function (EventOutcome $o): void {
        }, $store, ['cursorKey' => 'k', 'maxPages' => 2, 'enrich' => false]);
        $this->assertSame(2, $result['pages']);
        $this->assertTrue($result['hasMore']);
        $this->assertSame('20', $store->get('k'));
    }

    public function testAnExpiredStoredCursorSurfacesTheTypedError(): void
    {
        $fake = new FakeTransport([self::status(), self::error(410, 'event_cursor_expired', 'old', '{"head":"9"}')]);
        $store = new MemoryEventCursorStore();
        $store->set('k', '1');
        $this->expectException(EventCursorExpiredError::class);
        $this->client($fake)->pollEvents(static function (EventOutcome $o): void {
        }, $store, ['cursorKey' => 'k']);
    }

    public function testTheFileStoreKeepsACursorBetweenRuns(): void
    {
        $dir = sys_get_temp_dir() . '/facta-cursors-' . bin2hex(random_bytes(4));
        $store = new FileEventCursorStore($dir);
        $this->assertNull($store->get('a'));
        $store->set('a', '123456789012345678');
        $this->assertSame('123456789012345678', (new FileEventCursorStore($dir))->get('a'));
        $this->assertNull($store->get('b'));
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }

    // --- Enrichment ---------------------------------------------------------------------------------

    /** @return array<int, BillingEvent> */
    private static function events(int $count, string $event = 'dte.sealed'): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $out[] = BillingEvent::fromArray(self::envelope($i, $event));
        }
        return $out;
    }

    public function testEnrichmentUsesOneReadPerHundredDocuments(): void
    {
        $codes = array_map([self::class, 'code'], range(1, 230));
        $fake = new FakeTransport([self::status(), self::documents(array_slice($codes, 0, 100)), self::documents(array_slice($codes, 100, 100)), self::documents(array_slice($codes, 200))]);
        $outcomes = $this->client($fake)->enrichEvents(self::events(230));
        $this->assertCount(4, $fake->requests);
        $this->assertCount(230, $outcomes);
        $this->assertSame(230, count(array_filter($outcomes, static function (EventOutcome $o): bool {
            return $o->isEnriched();
        })));
    }

    public function testManyEventsOfTheSameDocumentAreOneRead(): void
    {
        $events = [];
        for ($i = 1; $i <= 5; $i++) {
            $events[] = BillingEvent::fromArray(self::envelope(1, $i % 2 === 0 ? 'dte.signed' : 'dte.sealed', ['eventId' => sprintf('11111111-2222-4333-8444-%012d', $i)]));
        }
        $fake = new FakeTransport([self::status(), self::documents([self::code(1)])]);
        $outcomes = $this->client($fake)->enrichEvents($events);
        $this->assertCount(2, $fake->requests);
        $this->assertCount(5, $outcomes);
    }

    public function testIncludeDteReadsTwentyFiveAtATime(): void
    {
        $codes = array_map([self::class, 'code'], range(1, 60));
        $fake = new FakeTransport([self::status(), self::documents(array_slice($codes, 0, 25)), self::documents(array_slice($codes, 25, 25)), self::documents(array_slice($codes, 50))]);
        $this->client($fake)->enrichEvents(self::events(60), ['include' => true]);
        $this->assertCount(4, $fake->requests);
        $this->assertStringContainsString('include=dte', $fake->requests[1]['url']);
    }

    private static function draftEvent(string $id, int $i): BillingEvent
    {
        return BillingEvent::fromArray([
            'event' => 'draft.issued', 'eventId' => sprintf('11111111-2222-4333-8444-%012d', $i), 'cursor' => (string) $i,
            'at' => '2026-12-03T10:00:00.000Z', 'ambiente' => '00', 'estado' => 'emitido', 'borradorId' => $id, 'revision' => 2,
        ]);
    }

    private static function draftId(int $i): string
    {
        return sprintf('7a6a3b2c-1d4e-4f50-9a7b-%012x', $i);
    }

    public function testDraftEventsUseOneReadPerHundredIds(): void
    {
        $events = [];
        for ($i = 1; $i <= 230; $i++) {
            $events[] = self::draftEvent(self::draftId($i), $i);
        }
        $page = static function (int $from, int $to, array $missing = []): \Facta\Api\Http\Response {
            $rows = [];
            for ($i = $from; $i <= $to; $i++) {
                if (!in_array($i, $missing, true)) {
                    $rows[] = ['borradorId' => strtoupper(self::draftId($i)), 'estado' => 'en_revision'];
                }
            }
            return self::ok(['borradores' => $rows, 'noEncontrados' => array_map([self::class, 'draftId'], $missing)]);
        };
        $fake = new FakeTransport([self::status(), $page(1, 100), $page(101, 200), $page(201, 230, [230])]);
        $outcomes = $this->client($fake)->enrichEvents($events);

        $this->assertCount(4, $fake->requests, 'status + ceil(230 / 100) id reads, never one per event');
        $this->assertStringContainsString('/v1/drafts?ids=', $fake->requests[1]['url']);
        $this->assertStringNotContainsString('cambiadosDesde', $fake->requests[1]['url']);
        $this->assertSame(EventOutcome::OK, $outcomes[0]->getEnrichment());
        $this->assertSame('en_revision', $outcomes[0]->getData()['borrador']['estado']);
        $this->assertSame(EventOutcome::UNAVAILABLE, $outcomes[229]->getEnrichment());
        $this->assertSame('not_found', $outcomes[229]->getError()['code']);
    }

    public function testDraftIdsWithIncludeDteAreReadTwentyFiveAtATime(): void
    {
        $events = [];
        for ($i = 1; $i <= 30; $i++) {
            $events[] = self::draftEvent(self::draftId($i), $i);
        }
        $empty = self::ok(['borradores' => [], 'noEncontrados' => []]);
        $fake = new FakeTransport([self::status(), $empty, $empty]);
        $this->client($fake)->enrichEvents($events, ['include' => true]);
        $this->assertCount(3, $fake->requests);
        $this->assertStringContainsString('include=dte', $fake->requests[1]['url']);
    }

    public function testGetDraftsChunksAndKeepsPerDraftMethodsUnchanged(): void
    {
        $ids = array_map([self::class, 'draftId'], range(1, 120));
        $empty = self::ok(['borradores' => [], 'noEncontrados' => ['x']]);
        $fake = new FakeTransport([self::status(), $empty, $empty]);
        $result = $this->client($fake)->getDrafts(array_merge($ids, [strtoupper($ids[0])]));
        $this->assertSame(2, $result['solicitudes']);
        $this->assertSame(['x', 'x'], $result['noEncontrados']);
        parse_str((string) parse_url($fake->requests[1]['url'], PHP_URL_QUERY), $query);
        $this->assertCount(100, explode(',', (string) $query['ids']));
    }

    public function testGetDraftsRefusesABadIdAndNeedsTheCapability(): void
    {
        try {
            $this->client(new FakeTransport([]))->getDrafts(['nope']);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
        }
        $fake = new FakeTransport([self::status(false)]);
        $this->expectException(FactaError::class);
        $this->client($fake)->getDrafts([self::draftId(1)]);
    }

    public function testDocumentsAndDraftsTogetherAreTwoReads(): void
    {
        $events = self::events(3);
        $events[] = BillingEvent::fromArray([
            'event' => 'draft.created', 'eventId' => '11111111-2222-4333-8444-000000000099', 'cursor' => '99',
            'at' => '2026-12-03T10:00:00.000Z', 'ambiente' => '00', 'borradorId' => self::draftId(1),
        ]);
        $fake = new FakeTransport([
            self::status(),
            self::documents([self::code(1), self::code(2), self::code(3)]),
            self::ok(['borradores' => [['borradorId' => self::draftId(1)]], 'noEncontrados' => []]),
        ]);
        $this->client($fake)->enrichEvents($events);
        $this->assertCount(3, $fake->requests);
    }

    public function testARateLimitMakesTheRestRetryableWithoutMoreRequests(): void
    {
        $fake = new FakeTransport([
            self::status(),
            FakeTransport::json(429, '{"error":{"code":"rate_limited","message":"m","details":null}}', ['retry-after' => '12']),
        ]);
        $outcomes = $this->client($fake)->enrichEvents(self::events(230));
        $this->assertCount(2, $fake->requests, 'after the 429 no second chunk is read');
        foreach ($outcomes as $outcome) {
            $this->assertSame(EventOutcome::RETRYABLE, $outcome->getEnrichment());
            $this->assertSame(12000, $outcome->getRetryAfterMs());
            $this->assertSame('rate_limited', $outcome->getError()['code']);
            $this->assertInstanceOf(BillingEvent::class, $outcome->getEvent());
        }
    }

    public function testAForbiddenReadKeepsTheEventAsUnavailable(): void
    {
        $fake = new FakeTransport([self::status(), self::error(403, 'forbidden_scope')]);
        $outcomes = $this->client($fake)->enrichEvents(self::events(2));
        $this->assertSame(EventOutcome::UNAVAILABLE, $outcomes[0]->getEnrichment());
        $this->assertSame(403, $outcomes[0]->getError()['status']);
    }

    public function testAnUnknownDocumentIsUnavailableNotAnError(): void
    {
        $fake = new FakeTransport([self::status(), self::ok(['documentos' => [], 'noEncontrados' => [strtolower(self::code(1))], 'siguiente' => null])]);
        $outcomes = $this->client($fake)->enrichEvents(self::events(1));
        $this->assertSame(EventOutcome::UNAVAILABLE, $outcomes[0]->getEnrichment());
        $this->assertSame('not_found', $outcomes[0]->getError()['code']);
    }

    public function testAnOutageIsRetryable(): void
    {
        $fake = new FakeTransport([self::status(), self::error(400, 'invalid_request')]);
        $this->assertSame(EventOutcome::UNAVAILABLE, $this->client($fake)->enrichEvents(self::events(1))[0]->getEnrichment());

        $fake = new FakeTransport([self::status(), FakeTransport::failure(), FakeTransport::failure(), FakeTransport::failure(), FakeTransport::failure()]);
        $this->assertSame(EventOutcome::RETRYABLE, $this->client($fake)->enrichEvents(self::events(1))[0]->getEnrichment());
    }

    public function testWithoutBatchReadsEnrichmentIsUnavailableAndReadsNothingElse(): void
    {
        $fake = new FakeTransport([self::status(false)]);
        $outcomes = $this->client($fake)->enrichEvents(self::events(10));
        $this->assertCount(1, $fake->requests);
        $this->assertSame(EventOutcome::UNAVAILABLE, $outcomes[9]->getEnrichment());
        $this->assertSame('capability_unsupported', $outcomes[9]->getError()['code']);
    }

    // --- Webhooks -----------------------------------------------------------------------------------

    private static function delivery(array $envelope): string
    {
        return (string) json_encode(['deliveryId' => '99999999-2222-4333-8444-000000000001'] + $envelope);
    }

    public function testAWebhookIsVerifiedThenEnrichedByDefault(): void
    {
        $body = self::delivery(self::envelope(7));
        $now = time();
        $fake = new FakeTransport([self::status(), self::documents([self::code(7)])]);
        $got = null;
        $outcome = $this->client($fake)->handleWebhook($body, self::signed(self::SECRET, $body, $now), self::SECRET, static function (EventOutcome $o) use (&$got): void {
            $got = $o;
        });
        $this->assertSame($outcome, $got);
        $this->assertSame(EventOutcome::OK, $outcome->getEnrichment());
        $this->assertSame('99999999-2222-4333-8444-000000000001', $outcome->getEvent()->getDeliveryId());
        $this->assertCount(2, $fake->requests);
    }

    public function testEnrichFalseMakesNoRequestAtAll(): void
    {
        $body = self::delivery(self::envelope(7));
        $fake = new FakeTransport([]);
        $outcome = $this->client($fake)->handleWebhook($body, self::signed(self::SECRET, $body, time()), self::SECRET, static function (EventOutcome $o): void {
        }, ['enrich' => false]);
        $this->assertSame(EventOutcome::DISABLED, $outcome->getEnrichment());
        $this->assertSame([], $fake->requests);
    }

    public function testABadSignatureNeverReachesTheHandlerNorTheNetwork(): void
    {
        $body = self::delivery(self::envelope(7));
        $fake = new FakeTransport([]);
        $called = false;
        try {
            $this->client($fake)->handleWebhook($body, self::signed('whsec_other', $body, time()), self::SECRET, static function (EventOutcome $o) use (&$called): void {
                $called = true;
            });
            $this->fail('expected WebhookVerificationError');
        } catch (WebhookVerificationError $e) {
            $this->assertSame('bad_signature', $e->getReason());
        }
        $this->assertFalse($called);
        $this->assertSame([], $fake->requests);
    }

    public function testACatalogueHintIsNotEnriched(): void
    {
        $body = '{"deliveryId":"d1","event":"catalog.customer.updated","company":"co","recordId":"r1","revision":42,"generation":null,"at":"2026-10-26T12:00:00.000Z"}';
        $fake = new FakeTransport([]);
        $outcome = $this->client($fake)->handleWebhook($body, self::signed(self::SECRET, $body, time()), self::SECRET, static function (EventOutcome $o): void {
        });
        $this->assertInstanceOf(CatalogEvent::class, $outcome->getEvent());
        $this->assertSame(EventOutcome::DISABLED, $outcome->getEnrichment());
        $this->assertSame([], $fake->requests);
    }

    public function testReplayIsRememberedOnlyAfterTheHandlerSucceeds(): void
    {
        $body = self::delivery(self::envelope(7));
        $header = self::signed(self::SECRET, $body, time());
        $store = new MemoryWebhookReplayStore();
        $client = $this->client(new FakeTransport([]));
        $options = ['enrich' => false, 'store' => $store];

        try {
            $client->handleWebhook($body, $header, self::SECRET, static function (EventOutcome $o): void {
                throw new \RuntimeException('boom');
            }, $options);
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertFalse($store->has('99999999-2222-4333-8444-000000000001'));
        }
        $client->handleWebhook($body, $header, self::SECRET, static function (EventOutcome $o): void {
        }, $options);
        $this->assertTrue($store->has('99999999-2222-4333-8444-000000000001'));
        try {
            $client->handleWebhook($body, $header, self::SECRET, static function (EventOutcome $o): void {
            }, $options);
            $this->fail('expected WebhookVerificationError');
        } catch (WebhookVerificationError $e) {
            $this->assertSame('replayed', $e->getReason());
        }
    }

    // --- Registration -------------------------------------------------------------------------------

    public function testCatalogueWebhooksStillRegisterWithoutAStatusRead(): void
    {
        $fake = new FakeTransport([self::ok(['id' => 'w1'], 201)]);
        $this->client($fake)->createWebhook(['url' => 'https://example.com/h', 'eventos' => ['catalog.customer.updated']]);
        $this->assertCount(1, $fake->requests);
        $this->assertSame(['url' => 'https://example.com/h', 'eventos' => ['catalog.customer.updated']], self::bodyOf($fake));
    }

    public function testBillingWebhooksCarryTheirFilters(): void
    {
        $fake = new FakeTransport([self::status(), self::ok(['id' => 'w1'], 201)]);
        $this->client($fake)->createWebhook([
            'url' => 'https://example.com/h',
            'eventos' => ['dte.sealed', 'draft.issued'],
            'ambientes' => ['00'],
            'tiposDte' => ['01', '03'],
            'origenes' => ['api'],
            'incluirBorradores' => true,
        ]);
        $body = self::bodyOf($fake, 1);
        $this->assertSame(['00'], $body['ambientes']);
        $this->assertSame(['01', '03'], $body['tiposDte']);
        $this->assertTrue($body['incluirBorradores']);
    }

    public function testBillingWebhooksNeedTheCapability(): void
    {
        $fake = new FakeTransport([self::status(true, 0)]);
        try {
            $this->client($fake)->updateWebhook('8f6a3b2c-1d4e-4f50-9a7b-0c1d2e3f4a5b', ['tiposDte' => ['01']]);
            $this->fail('expected FactaError');
        } catch (FactaError $error) {
            $this->assertSame(FactaError::CAPABILITY_UNSUPPORTED, $error->getErrorCode());
        }
        $this->assertCount(1, $fake->requests);
    }

    public function testBadFilterTypesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client(new FakeTransport([]))->createWebhook(['url' => 'https://example.com/h', 'incluirBorradores' => 'yes']);
    }
}
