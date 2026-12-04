<?php

declare(strict_types=1);

namespace Facta\Api\Tests;

use Facta\Api\FactaError;
use Facta\Api\Tests\Support\ClientCase;
use Facta\Api\Tests\Support\FakeTransport;

final class BatchReadsTest extends ClientCase
{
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

    /** @return string[] */
    private static function codes(int $count, int $from = 0): array
    {
        $codes = [];
        for ($i = $from; $i < $from + $count; $i++) {
            $codes[] = sprintf('8F6A3B2C-1D4E-4F50-9A7B-%012X', $i);
        }
        return $codes;
    }

    /** @return string[] */
    private static function askedCodes(FakeTransport $fake, int $index): array
    {
        parse_str((string) parse_url($fake->requests[$index]['url'], PHP_URL_QUERY), $query);
        return explode(',', (string) $query['codigos']);
    }

    public function testGetDocumentsChunksAtOneHundred(): void
    {
        $fake = new FakeTransport([
            self::status(),
            self::ok(['documentos' => [['codigoGeneracion' => 'a']], 'noEncontrados' => ['x1'], 'siguiente' => null]),
            self::ok(['documentos' => [['codigoGeneracion' => 'b']], 'noEncontrados' => [], 'siguiente' => null]),
            self::ok(['documentos' => [['codigoGeneracion' => 'c']], 'noEncontrados' => ['x2'], 'siguiente' => null]),
        ]);
        $result = $this->client($fake)->getDocuments(self::codes(250));

        $this->assertSame(3, $result['solicitudes']);
        $this->assertCount(4, $fake->requests, 'one status read plus ceil(250 / 100) reads');
        $this->assertSame([100, 100, 50], [count(self::askedCodes($fake, 1)), count(self::askedCodes($fake, 2)), count(self::askedCodes($fake, 3))]);
        $this->assertSame(['x1', 'x2'], $result['noEncontrados']);
        $this->assertCount(3, $result['documentos']);
        $this->assertStringNotContainsString('include=', $fake->requests[1]['url']);
    }

    public function testIncludeDteChunksAtTwentyFive(): void
    {
        $page = self::ok(['documentos' => [], 'noEncontrados' => [], 'siguiente' => null]);
        $fake = new FakeTransport([self::status(), $page, $page, $page]);
        $result = $this->client($fake)->getDocuments(self::codes(60), ['include' => ['dte']]);

        $this->assertSame(3, $result['solicitudes']);
        $this->assertSame([25, 25, 10], [count(self::askedCodes($fake, 1)), count(self::askedCodes($fake, 2)), count(self::askedCodes($fake, 3))]);
        $this->assertStringContainsString('include=dte', $fake->requests[1]['url']);
    }

    public function testRepeatedCodesInAnyCaseAreAskedOnce(): void
    {
        $fake = new FakeTransport([self::status(), self::ok(['documentos' => [], 'noEncontrados' => [], 'siguiente' => null])]);
        $codes = self::codes(2);
        $this->client($fake)->getDocuments([$codes[0], strtolower($codes[0]), $codes[1]]);
        $this->assertCount(2, self::askedCodes($fake, 1));
    }

    public function testNoCodesMakeNoRequest(): void
    {
        $fake = new FakeTransport([]);
        $this->assertSame(['documentos' => [], 'noEncontrados' => [], 'solicitudes' => 0], $this->client($fake)->getDocuments([]));
        $this->assertSame([], $fake->requests);
    }

    public function testABadCodeIsRefusedBeforeAnyRequest(): void
    {
        $fake = new FakeTransport([]);
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->client($fake)->getDocuments([self::CG, 'nope']);
        } finally {
            $this->assertSame([], $fake->requests);
        }
    }

    public function testAServerWithoutBatchReadsIsATypedError(): void
    {
        $fake = new FakeTransport([self::status(false)]);
        try {
            $this->client($fake)->getDocuments([self::CG]);
            $this->fail('expected FactaError');
        } catch (FactaError $error) {
            $this->assertSame(FactaError::CAPABILITY_UNSUPPORTED, $error->getErrorCode());
            $this->assertSame(501, $error->getStatus());
        }
        $this->assertCount(1, $fake->requests, 'only the status read');
    }

    public function testTheCapabilityIsReadOncePerClient(): void
    {
        $page = self::ok(['documentos' => [], 'noEncontrados' => [], 'siguiente' => null]);
        $fake = new FakeTransport([self::status(), $page, $page]);
        $client = $this->client($fake);
        $client->getDocuments([self::CG]);
        $client->getDocuments([self::CG]);
        $this->assertSame('/v1/status', self::path($fake, 0));
        $this->assertCount(3, $fake->requests);
    }

    public function testSyncDraftsFollowsPagesAndKeepsTheCheckpoint(): void
    {
        $fake = new FakeTransport([
            self::status(),
            self::ok(['borradores' => [['borradorId' => 'd1']], 'siguiente' => 'opaque-1', 'cambiadosHasta' => 'cp-1']),
            self::ok(['borradores' => [['borradorId' => 'd2']], 'siguiente' => null, 'cambiadosHasta' => 'cp-2']),
        ]);
        $result = $this->client($fake)->syncDrafts('2026-12-01T00:00:00Z');

        $this->assertSame(['d1', 'd2'], array_column($result['borradores'], 'borradorId'));
        $this->assertSame('cp-2', $result['cambiadosHasta']);
        $this->assertFalse($result['hayMas']);
        $this->assertSame(2, $result['solicitudes']);
        $this->assertStringContainsString('cambiadosDesde=2026-12-01T00%3A00%3A00Z', $fake->requests[1]['url']);
        $this->assertStringContainsString('cambiadosDesde=opaque-1', $fake->requests[2]['url']);
        $this->assertStringContainsString('limite=200', $fake->requests[1]['url']);
    }

    public function testSyncDraftsIsBoundedAndSaysThereIsMore(): void
    {
        $more = self::ok(['borradores' => [], 'siguiente' => 'next', 'cambiadosHasta' => 'cp']);
        $fake = new FakeTransport([self::status(), $more, $more]);
        $result = $this->client($fake)->syncDrafts('cp0', ['maxPages' => 2]);
        $this->assertTrue($result['hayMas']);
        $this->assertSame(2, $result['solicitudes']);
        $this->assertCount(3, $fake->requests);
    }

    public function testSyncDraftsWithDteUsesThePageCapOf25(): void
    {
        $fake = new FakeTransport([self::status(), self::ok(['borradores' => [], 'siguiente' => null, 'cambiadosHasta' => 'cp'])]);
        $this->client($fake)->syncDrafts(null, ['include' => ['dte']]);
        $url = $fake->requests[1]['url'];
        $this->assertStringContainsString('include=dte', $url);
        $this->assertStringContainsString('limite=25', $url);
        $this->assertStringContainsString('cambiadosDesde=1970', $url);
    }

    public function testListDraftsKeepsItsOldShape(): void
    {
        $fake = new FakeTransport([self::ok(['borradores' => [], 'siguiente' => null])]);
        $this->assertSame(['borradores' => [], 'siguiente' => null], $this->client($fake)->listDrafts());
    }

    public function testBatchConfirmationsChunkAtOneHundred(): void
    {
        $answer = static function (int $n): \Facta\Api\Http\Response {
            return self::ok(['resultados' => array_fill(0, $n, ['ok' => true]), 'confirmadas' => $n, 'fallidas' => 0]);
        };
        $fake = new FakeTransport([self::status(), $answer(100), $answer(50)]);
        $items = [];
        foreach (self::codes(150) as $code) {
            $items[] = ['codigoGeneracion' => $code, 'where' => 'mi servidor', 'bytes' => 'json ' . $code];
        }
        $result = $this->client($fake)->confirmDocumentsStorage($items);

        $this->assertSame(2, $result['solicitudes']);
        $this->assertSame(150, $result['confirmadas']);
        $this->assertCount(150, $result['resultados']);
        $body = self::bodyOf($fake, 1);
        $this->assertCount(100, $body['confirmaciones']);
        $this->assertSame(['codigoGeneracion', 'donde', 'sha256'], array_keys($body['confirmaciones'][0]));
        $this->assertSame(hash('sha256', 'json ' . self::codes(1)[0]), $body['confirmaciones'][0]['sha256']);
        $this->assertSame('POST', $fake->requests[1]['method']);
        $this->assertSame('/v1/dte/storage-confirmations', self::path($fake, 1));
    }

    public function testABadConfirmationSendsNothing(): void
    {
        $fake = new FakeTransport([]);
        $client = $this->client($fake);
        try {
            $client->confirmDocumentsStorage([
                ['codigoGeneracion' => self::CG, 'where' => 'x', 'bytes' => 'a'],
                ['codigoGeneracion' => self::CG, 'where' => '', 'bytes' => 'a'],
            ]);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame([], $fake->requests);
        }
    }

    public function testPerDocumentMethodsAreUnchanged(): void
    {
        $fake = new FakeTransport([self::ok(['estado' => 'sellado'])]);
        $this->client($fake)->getDocumentStatus(self::CG);
        $this->assertSame('/v1/dte/' . self::CG, self::path($fake, 0));
        $this->assertCount(1, $fake->requests, 'no status read, no capability gate');
    }
}
