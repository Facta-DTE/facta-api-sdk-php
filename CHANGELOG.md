# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package follows
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Documentation

- README examples for `observaciones` and `apendice` on a remission note (04) and for the sheet-only `representacion['observaciones']`. No code change: requests are plain arrays and the server validates these fields. Needs the Facta server change for observations on every type; do not release before it reaches production.

## [0.4.0] - 2026-12-04

### Added

- **Batch reads** (need `capabilities.batchReads`, otherwise `FactaError::CAPABILITY_UNSUPPORTED`). `getDocuments($codes, ['include' => ['dte']])` (`GET /v1/dte?codigos=`, 100 codes per request, 25 with `include`; answers for rejected documents; `noEncontrados`), `getDrafts($ids, $options)` (`GET /v1/drafts?ids=`, 100 per request, 50 with `contenido`/`envelope`, 25 with `dte`; real state of claimed drafts; `noEncontrados`), `syncDrafts($since, $options)` (`GET /v1/drafts?cambiadosDesde=`, bounded paging, `cambiadosHasta` checkpoint, `include` of `dte`), `confirmDocumentsStorage($items)` (`POST /v1/dte/storage-confirmations`, 100 per request) and `listDrafts()` options `changedSince` and `include` as a list. `listDrafts()` adds `cambiadosHasta` only when the server sends it. The per-document methods are unchanged and not deprecated; the docs prefer the list methods for loops.
- **Billing events** (need `capabilities.billingEvents`). `listEvents($since, $filters, $limit)` returning an `EventPage` of typed `BillingEvent` objects, `EventCursorExpiredError` for `410 event_cursor_expired` (`getHead()`, `getRetentionFloor()`), `pollEvents($handler, $store, $options)` with a bounded page loop and a caller-supplied `EventCursorStore` (`FileEventCursorStore` for cron on shared hosting, `MemoryEventCursorStore`), `CatalogEvent`, `EventNames`. Webhook registration accepts `ambientes`, `tiposDte`, `origenes` and `incluirBorradores` (backward compatible: a catalogue-only webhook makes no extra request).
- **`handleWebhook($rawBody, $signature, $secret, $handler, ['enrich' => true])`** verifies first, then hands the handler an `EventOutcome` (`enrichment`: `ok`, `disabled`, `unavailable`, `retryable`). Enrichment is on by default and batched (one `GET /v1/dte?codigos=` per at most 100 documents, one `GET /v1/drafts?ids=` per at most 100 draft ids); `'enrich' => false` makes no request. A 429 stops further requests and marks the events `retryable` with `getRetryAfterMs()`; no event is ever dropped on 403, 404 or 429. `enrichEvents($events)` enriches a queue.
- `capabilities()` and `supports($name)` read the capability map of `/v1/status` once per client. `FactaError::CAPABILITY_UNSUPPORTED` (local, status 501) and `FactaError::EVENT_CURSOR_EXPIRED`.
- **English event route.** `listEvents()` and `pollEvents()` now call `GET /v1/events` (the recommended route); the server keeps `GET /v1/eventos` as a compatibility alias that answers the same. Method signatures, options, scopes (`query`/`dte:read`, `draft`/`drafts:read`), keys and the response are unchanged, and so are the wire properties (`eventos`, `siguiente`, `tiposDte`, `origenes`, `incluirBorradores`, `hasMore`, `head`, `retentionFloor`). `tests/fixtures/openapi.yaml` adds the `GET /v1/events` operation only; the Spanish alias stays in the snapshot and is deliberately not wrapped.
- No WebSocket client in this release (webhooks and cursor polling only); no new dependency. Webhooks, `listEvents()` and `pollEvents()` do not need the server's WebSocket stream (the TypeScript SDK's `subscribeEvents`, gated on `capabilities.billingEventStream`).

## [0.3.0] - 2026-12-04

Stable release of the 0.3.0 beta line. Per-line notes are now in production; install with `composer require facta-dte/api:^0.3`.

### Changed

- `sign()` now forwards an optional `items` list found in the array it receives (for per-line `nota`) beside `prepareToken` and `documento`; without it the request is unchanged.

## [0.3.0-beta.1] - 2026-12-03

**Pre-release.** `composer require facta-dte/api:^0.3@beta`; 0.2.0 stays the stable release. `nota` needs the per-line notes API: on staging now, on production with the next API promotion.

### Added

- **Per-line notes (`items[].nota`).** Documented for the upcoming API change:
  optional plain text (up to 300 characters and 3 line breaks) travels in
  `issue()` and draft requests and prints only on Facta's sheet, never in the
  signed DTE, Hacienda payload or Archivo DTE. An explicit empty string clears
  the default note of a readable catalogue product for that sale. Documented
  the encrypted product default and the two-step API's prepare refusal; the
  current PHP `sign()` helper remains unchanged.

### Documentation

- README (English and Spanish): `items[].codigo` and `observaciones` are printed on Facta's graphical representation (a «Código» column on the letter, the code beside the description on the 58 / 80 mm ticket, «Observaciones» on both when not empty). No code or API behaviour change.

## [0.2.0] - 2026-11-14

First stable release since 0.1.0: the sum of 0.2.0-rc.1 to rc.3 and the notes below, matching the production API promoted on 2026-11-14. Every call, constant, option and return shape of 0.1.0 keeps working; the one behaviour change is under «Changed». Install with `composer require facta-dte/api` (no prerelease constraint needed).

### Added

- **Pending documents.** `listPendingDocuments($filters)` (`GET /v1/dte/pendientes`) lists documents Facta signed whose number is spent but that Hacienda has not answered; `retryDocument($code)` (`POST /v1/dte/{code}/reintentar`, sends the sign key) finishes one with the same signed bytes, never a new document. A `202` `estado: pendiente` is a result, not an error.
- **Global discount.** `descuentoGlobal` (`['modo' => 'monto'|'porcentaje', 'valor' => ...]`) travels untouched on `issue()`, `prepare()`, `createDraft()`, `updateDraft()` and `issueDraft()` for 01, 03, 11 and 14; the new `DescuentoGlobal` value object (`DescuentoGlobal::monto()`, `::porcentaje()`) checks the shape it can check without the server, plain arrays work too. On 05/06 the server answers `global_discount_not_supported`. `status()` passes through `capabilities.descuentoGlobal`.
- **Non-taxed lines (`noGravado`).** A charge (positive) or credit (negative) that does not affect the tax base (Manual Funcional v2.0 §XII) travels as its own `items[]` entry `['descripcion', 'noGravado', 'tipoItem', 'codigo'?]` on 01, 03, 05, 06 and 11; the new `NonTaxedLine` value object (`NonTaxedLine::BIEN`, `::SERVICIO`, `::AMBOS`) checks its shape, plain arrays work too. `issue()`, `prepare()`, `createDraft()`, `updateDraft()` and `issueDraft()` now check those lines before sending (`Support\NonTaxedLines`), only when one is present: `non_taxed_not_supported` outside the five types, `invalid_request` with `details.field` in the server's order — a bad amount (0, not finite, at or above 1e11 in absolute value, over 8 decimals), `cantidad` / `precioUni` / `montoDescu` / `tipoVenta` / `productId` / `applyIncomeWithholding` present on the line (even as `null`), a `uniMedida` other than 99, a missing `descripcion` or `tipoItem`, a non-string `codigo`, a `numeroDocumento` outside a note (05/06) —, and `non_taxed_requires_sale_line` when no sale line has `cantidad × precioUni − montoDescu` above zero; a present `noGravado`, even `null`, makes the line non-taxed, as on the server; a local refusal has status 0 and `details['local']` true, nothing is sent. `totales.totalNoGravado` and `capabilities.noGravado` pass through. In an export every good or service sold is a sale line at 0 %; only a charge that is not a sale goes as `noGravado`.
- **FSE per-line income withholding** documented and pinned: `incomeWithholding: ['mode' => 'per_line']` plus `items[].applyIncomeWithholding` travel untouched, `status()` passes through `capabilities.fseIncomeWithholdingPerLine`, and every `fse_withholding_*` refusal is a named, final `FactaError` code. The SDK does not pre-check the selection; the server owns the rules.
- **Drafts warn about unknown fields.** `createDraft()` (create and idempotent replay) and `updateDraft()` results gain `unknownFields` and `factaWarning` when the server reports `campo_desconocido` in `advertencias` / `Facta-Warning`, exactly as `issue()` already did. The ignored field is not stored in the draft: fix it and save a new version. A refused draft already exposed them through `FactaError::getUnknownFields()` / `getFactaWarning()`.
- **Signed but not transmitted.** `FactaError::isSignedNotTransmitted()` and `signedNotTransmitted()` read the `503 service_unavailable` the server answers when a document was signed (number spent) but not sent to Hacienda: `codigoGeneracion`, `numeroControl`, `estado` (`firmado_sin_transmitir`), `confirmado`, `siguientePaso`. Do not issue again: finish it with `retryDocument()`. `spent()` also returns the pair for this answer.
- Error codes `document_not_retryable` and `retry_in_progress` (409), the six `fse_withholding_*` codes (400) `global_discount_not_supported` (400) and the three non-taxed codes `non_taxed_requires_sale_line`, `non_taxed_not_supported` and `non_taxed_total_negative` (400), as `FactaError` constants.

### Changed

- The SDK no longer repeats a signed-but-not-transmitted `503`: under the same `Idempotency-Key` the server replays that answer, so the extra attempts only delayed the error. Every other `service_unavailable` is still retried as before.

## [0.2.0-rc.3] - 2026-11-01

Additive only: every existing call, type and default keeps working. Follows the TypeScript SDK (Facta-DTE/facta-api-sdk#73).

### Added

- **The temporary copy and the storage confirmation.** Facta keeps an encrypted temporary copy of every sealed document and deletes it **2 days after the document is marked as stored**, or **30 days after sealing** if nobody marks it. New: `listUnconfirmedDocuments()` (`GET /v1/storage/unconfirmed`), `confirmDocumentStorage($code, ['where' => ..., 'sha256' => ...|'bytes' => ...])` (`POST /v1/dte/{code}/storage-confirmation`; throws `storage_unsupported` without posting on a server that does not advertise `capabilities.storageConfirmation`) and `storeAndConfirmUnconfirmed(['store' => callable, ...])`, which downloads each document, hands it to your callable and confirms with the SHA-256 of the stored bytes; it returns a report and never throws for one document.
- `FactaError::TEMPORARY_COPY_EXPIRED` (410), `NOTHING_TO_REPAIR_FROM` (409) and `STORAGE_HASH_MISMATCH` (422). None is retried.
- `getStorageStatus()` passes through `capabilities.storageConfirmation` and `sinConfirmar`; `getDocumentCopies()` passes through `confirmado`.
- `tests/fixtures/openapi.yaml` refreshed with the two routes and the three codes (`ContractParityTest`).

No `/byos` report gate exists in this SDK (BYOS destinations are not implemented yet), so the `=== 1` capability bug fixed in the TypeScript SDK has no counterpart here.

- `Facta::PRODUCTION_BASE_URL` names the existing production endpoint and aliases `Facta::DEFAULT_BASE_URL`; the production default and opt-in `Facta::STAGING_BASE_URL` remain unchanged.

## [0.2.0-rc.2] - 2026-10-29

**Release candidate** (pre-release tag; the stable release stays at 0.1.0). Additive only: every call, constant, option and return shape of 0.1.0 and 0.2.0-rc.1 keeps working (`tests/BackwardCompatTest.php`). Matches the staging API of 29-Oct-2026.

### Added

- `items[].montoDescu` (discount of a line in money), `pagos` with the new `Pago` value object (plain arrays still work), `items[].tipoVenta` with the `SaleType` constants, and `aplicarRetencionIva` (01, 03) / `aplicarPercepcionIva` (03). The request is still a plain array that travels untouched: the server owns every rule.
- `campo_desconocido` warnings: `issue()`, `prepare()`, `sign()` and `issueDraft()` results gain `unknownFields` (`campo`, `mensaje`, `sugerencia`) and `factaWarning` (the parsed `Facta-Warning` header) only when there is something to report. `FactaError::getUnknownFields()` reads `details.advertencias` and `getFactaWarning()` the header. Unknown fields stay warnings: they are never rejected.
- `Facta::STAGING_BASE_URL`. The default base URL is still production.
- `FactaError` takes an optional sixth constructor argument (the header); existing calls are unchanged.

## [0.2.0-rc.1] - 2026-10-28

**Release candidate.** Tagged as a pre-release: Composer's default `stable` stability and constraints such as `^0.1` do not select it. Install it explicitly with `composer require facta-dte/api:0.2.0-rc.1`. The stable release stays at 0.1.0 until the shared data key is in production. The notes below are the planned 0.2.0 notes.

The shared data key: the server resolves catalogue ids and reads the catalogue in every mode, so the
SDK carries no copy of it. Follows the TypeScript SDK 0.6.0.

### Changed

- **Catalogue reads always call the API** (`listCustomers()` ... `searchProducts()`). They no longer
  read `/v1/status` first, no longer need `unlockKey`, and no longer throw `unauthorized`
  (`local_snapshot_unsupported` / `unlock_key_missing`) for a company whose catalogue is encrypted at rest.
- **`customerId` / `productId` in `issue()` and `prepare()` travel untouched.** The same gate no
  longer refuses them. An unknown id is the server's `not_found` (`details.reason` `catalog_unknown_id`).
- **No `X-Facta-Request-Fingerprint` header** on `issue()` / `prepare()`: the SDK does not rewrite the
  body, so the server's idempotency claim hashes it. `Json\Fingerprint` stays for other uses.
- `diagnose()` no longer reports a `catalog-sync` check. The guidance of `catalog_encrypted` no longer
  says the catalogue can be read with the unlock key.

### Added

- Error codes the server now returns: `catalog_revision_conflict`, `catalog_record_inactive`,
  `catalog_search_too_broad`, `catalog_cursor_expired`, `data_grant_unavailable`, `data_grant_revoked`,
  `data_epoch_stale`, `inbox_retired` (constants on `FactaError`).
- **Drafts** (scope `draft`): `createDraft()`, `listDrafts()`, `getDraft()`, `getDraftByKey()`, `updateDraft()` (`version` sent as `If-Match`), `cancelDraft()` and `issueDraft()` (carries the sign key, answers like `issue()` plus `borradorId`). Constants for the draft codes (`DRAFTS_NOT_READY`, `VERSION_MISMATCH`, `DRAFT_CLAIMED`, `DRAFT_ISSUING`, `DRAFT_ISSUED`, `DRAFT_NOT_ISSUABLE`, `ITEM_FINAL`, `ID_CONFLICT`, `INBOX_CAP_REACHED`, `CONTENT_HASH_MISMATCH`, `CATALOG_WRITE_TEST_KEY`).
- Every code the server can answer is a `FactaError` constant, including `MH_AUTH_FAILED` (424), `PAID_PLAN_REQUIRED` (402) and the Drive broker codes. `CATALOG_SNAPSHOT_RETIRED` is removed: the server never sent it.
- `tests/ContractParityTest.php` pins the SDK to a snapshot of the staging contract (`tests/fixtures/openapi.yaml`): error codes both ways, the retry set (the TypeScript one) and every route wrapped or deliberately not wrapped.
- `ifMatch` option on `updateCustomer()` / `updateProduct()`, and `revision` on single catalogue records
  read or written on a company that shares its data key (from `Facta-Catalog-Revision` / `ETag`).
- `listCatalogChanges()` for `GET /v1/catalog/changes?since=`.
- `FactaError::WEBHOOK_LIMIT_REACHED`, `WEBHOOK_DUPLICATE`; `Webhook::EVENTS`; `WebhookVerificationError` (with `getReason()`) thrown by `Webhook::constructEvent()`.
- `data_grant_unavailable` and `data_epoch_stale` (503) are retried like the other transient codes; `data_grant_revoked` (403) is final.
- Webhooks: `createWebhook()`, `listWebhooks()`, `getWebhook()`, `updateWebhook()`, `deleteWebhook()`,
  `rotateWebhookSecret()`, `testWebhook()`, and the receiver-side `Webhook::verify()` /
  `Webhook::constructEvent()` / `Webhook::sign()` with `WebhookReplayStore` / `MemoryWebhookReplayStore`.

## [0.1.0] - 2026-10-20

### Changed

- `status()` returns an associative array, like every other method (it returned a `\stdClass`).

### Not yet

- Local catalog snapshots, BYOS destinations and the restart-safe archive: they need the unlock
  key. Until then, reading an encrypted catalog or issuing with `customerId` / `productId`
  against one throws `unauthorized` (`details.reason`).

### Added

- Tier 1, everything that needs only HTTP: `region()`, `servedRegion()`, `diagnose()`,
  `issue()` (caller-owned `idempotencyKey`, `deliver`), `prepare()` / `sign()`,
  `getDocumentStatus()`, `listDocuments()`, byte-exact `downloadDocument()` (`json`, `pdf`,
  `ticket`), `invalidate()`, `registerReturn()`, `deliverEmail()`, `deliverWhatsApp()`,
  `getDelivery()`, `waitForDelivery()`, `getStorageStatus()`, `getDocumentCopies()`,
  `retryDocumentStorage()`, `listHolding()`, `getContract()` and the catalog reads and
  writes (`listCustomers()` ... `deactivateProduct()`).
- `X-Facta-Request-Fingerprint` (fingerprint-v1 of the unresolved request, `entrega` included) on
  `POST /v1/dte` and `POST /v1/dte/prepare` only.
- Storage receipts are checked against the contract and against the bytes in the same answer; a
  receipt that does not match is replaced by `storageErrorCode`.
- Live integration against the staging API: `scripts/live-integration.php`, its guards and report
  (`scripts/live/`), and the workflow `sdk-live-integration.yml` with a sticky pull-request comment.
- Package skeleton: `facta-dte/api`, namespace `Facta\Api`, PHP 7.4 and later,
  no required Composer dependency.
- `Facta` client with `status()` (`GET /v1/status`) and the internal request loop:
  retries of `idempotency_in_flight` and `mh_unreachable` honouring `Retry-After`,
  per-attempt timeouts, `x-region`, `X-Facta-Key` and `X-Facta-Sign-Key` (only on
  the routes that sign), one `Idempotency-Key` per call reused across retries.
- `FactaError` with the error codes of the TypeScript SDK and secret redaction.
- HTTP transports: cURL, PHP streams (fallback without `ext-curl`) and PSR-18.
- `Json\Jcs` (RFC 8785) and `Json\Fingerprint::v1()`, validated against the shared
  conformance vectors of `facta-api-sdk`.
- `autoload.php` and `scripts/build-zip.php` for installs without Composer.
