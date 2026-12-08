# Facta DTE API client for PHP

PHP client for the [Facta DTE](https://factadte.com) API, El Salvador's electronic
invoicing service. It talks to the API over HTTPS; **it never signs a document and never
computes tax**. Signing, totals, IVA, correlatives and validation happen on the server.

> **Events:** webhooks (`handleWebhook()`), `listEvents()` and `pollEvents()` work without the server's WebSocket stream (announced as `capabilities.billingEventStream`); this SDK has no WebSocket client.

> **Status: tier 1 (stable release 0.4.0).** Install with
> `composer require facta-dte/api:^0.4`. Everything that needs only
> HTTP is implemented: issuing, prepare/sign, queries, downloads, invalidation, returns,
> delivery, managed storage, the catalog, the catalogue changes feed and webhooks (see
> [Methods](#methods)). The catalogue is always read through the API, also when the company
> keeps it encrypted and shares its data key with your API key. What needs local storage is
> **not** there yet: BYOS destinations and the restart-safe archive.

* Package: `facta-dte/api`, namespace `Facta\Api`, MIT licence.
* **PHP 7.4 or later**, clean on 8.0 to 8.5 (no deprecation notices).
* **No required dependency and no required extension** beyond PHP core
  (`json`, `hash`). `ext-curl` is used when present; otherwise PHP streams
  (`allow_url_fopen`, plus `ext-openssl` for HTTPS). A PSR-18 client can be injected.
* TLS verification is never disabled.

## Install

### With Composer

```bash
composer require facta-dte/api
```

```php
require __DIR__ . '/vendor/autoload.php';
```

### Without Composer (ZIP, FTP, cPanel)

Download `facta-api-php-vX.Y.Z.zip` from the GitHub Release, unzip it and upload the
`facta-api-php/` folder next to your script (or anywhere PHP can read):

```php
require_once __DIR__ . '/facta-api-php/autoload.php';
```

No Composer, no extension to install. If you only have Composer on another machine, run
`composer require facta-dte/api` there and upload the generated `vendor/` folder.

## Use

```php
use Facta\Api\Facta;
use Facta\Api\FactaError;

$facta = new Facta([
    'apiKey'  => getenv('FACTA_API_KEY'),    // facta_test_... (environment 00) or facta_live_... (01)
    'signKey' => getenv('FACTA_SIGN_KEY'),   // factask_..., sent only on routes that sign
    // 'timeoutMs' => 60000,
    // 'maxRetries' => 3,
]);

try {
    $result = $facta->issue(
        ['tipoDte' => '01', 'items' => [['descripcion' => 'Servicio', 'cantidad' => 1, 'precioUni' => 11.30]]],
        ['idempotencyKey' => 'order-1234']   // yours: reuse it to retry safely, even after a crash
    );
    echo $result['estado'], ' ', $result['codigoGeneracion'], "\n";   // sellado ...
} catch (FactaError $e) {
    echo $e->getErrorCode(), ' (HTTP ', $e->getStatus(), '): ', $e->getMessage(), "\n";
}
```

The server computes every amount, signs and transmits; the SDK only sends your request.
Answers come back as plain associative arrays with the API's own field names and `estado`
values. Requests are PHP arrays too: a list becomes a JSON array, an associative array a JSON
object, and `new \stdClass()` is an empty object `{}`.

### Discounts, several payments, VAT class and warnings

```php
use Facta\Api\DescuentoGlobal;
use Facta\Api\Facta;
use Facta\Api\Pago;
use Facta\Api\SaleType;

$facta = new Facta([
    'apiKey'  => getenv('FACTA_API_KEY'),            // facta_test_... created in staging.factadte.com
    'baseUrl' => Facta::STAGING_BASE_URL,            // the default stays production
]);
$result = $facta->issue([
    'tipoDte' => '03',
    'receptor' => ['customerId' => $customerId],
    'items' => [
        ['descripcion' => 'Cafe', 'cantidad' => 2, 'precioUni' => 30, 'montoDescu' => 5],   // discount of the line, in money
        ['descripcion' => 'Libro', 'cantidad' => 1, 'precioUni' => 10, 'tipoVenta' => SaleType::EXENTA],
    ],
    'pagos' => [new Pago('01', 25), new Pago('02', 40, 'VOUCHER-0042')],   // must add up to the total, to the cent
    'descuentoGlobal' => DescuentoGlobal::porcentaje(10),   // the whole sale; 01, 03, 11, 14
    'aplicarRetencionIva' => true,    // 01 and 03 only; never automatic
    // 'aplicarPercepcionIva' => true // 03 only
]);
foreach ($result['unknownFields'] ?? [] as $warning) {
    error_log('Facta ignored ' . $warning['campo'] . ' (did you mean ' . ($warning['sugerencia'] ?? '?') . ')');
}
```

`Facta::PRODUCTION_BASE_URL` names the production endpoint and is the same value as the backward-compatible `Facta::DEFAULT_BASE_URL`. The client uses production by default; set `baseUrl` to `Facta::STAGING_BASE_URL` to opt in to staging, or provide a custom absolute HTTP(S) URL.

* `montoDescu` is the discount of one line in money, in the same VAT basis as `precioUni`.
* `pagos` takes 1 to 10 rows (01, 03, 11, 14), not together with `formaPago`, not on 05/06, not on credit.
  `Pago` is optional: plain arrays work too.
* `tipoVenta` (`gravada` default, `exenta`, `no_sujeta`) is yours to choose and valid in 01, 03, 05, 06.
* `items[].codigo` (your SKU or internal code) and `observaciones` (free text, up to 3000 characters) are part of
  the signed document and are **printed on Facta's graphical representation** (the PDF and the ticket): the letter
  has a separate «Código» column (a line without a code shows «—»; the column is absent when no line has one), the
  58 / 80 mm ticket prints the code beside the description, and both print «Observaciones» below the lines when
  the field is not empty. With `productId`, the catalogue product's code is used. A document with no code and no
  observations prints as before; the donation (15), retention (07) and return-event sheets do not print the code.
  Nothing changes in the request.
* **Observations on every type** (needs the Facta server version that ships them; a 05/06 keeps its reason as the
  observation). `observaciones` (up to 3000 characters) is signed and sent to Hacienda on 01, 03, 04, 07, 11 and 14;
  `apendice` takes up to 10 rows `['campo' => ..., 'etiqueta' => ..., 'valor' => ...]` (`campo` up to 25 characters,
  `etiqueta` 50, `valor` 150) on every type, 04 and 07 included. `representacion['observaciones']` is a **sheet-only**
  observation: it prints in the PDF's «Observaciones» box and never enters the signed document. It is allowed on 01,
  03, 04, 07, 11 and 14, refused on 05/06, and sending it together with `observaciones` is `400 validation_failed`
  (the server decides; the PHP SDK does not validate it locally).

  ```php
  // A remission note (04): a signed observation and an appendix row.
  $facta->issue([
      'tipoDte' => '04',
      'receptor' => ['nombre' => 'Comercial Ejemplo', 'tipoDocumento' => '36', 'numDocumento' => '05110606161016', 'bienTitulo' => '04'],
      'items' => [['descripcion' => 'Caja de repuestos', 'cantidad' => 2, 'precioUni' => 25, 'tipoItem' => 1]],
      'observaciones' => 'Prueba sintética NR · OC-0000',
      'apendice' => [['campo' => 'OC', 'etiqueta' => 'Orden de compra', 'valor' => 'OC-0001']],
  ]);

  // A sale with a sheet-only note (printed on the PDF, absent from the JSON sent to Hacienda).
  $facta->issue([
      'tipoDte' => '01',
      'items' => [['descripcion' => 'Café', 'cantidad' => 1, 'precioUni' => 2.5]],
      'representacion' => ['observaciones' => 'Gracias por su visita'],
  ]);
  ```
* `descuentoGlobal` is the discount of the **whole sale** (01, 03, 11, 14), after the line discounts:
  `DescuentoGlobal::porcentaje(10)` (10 %, also `resumen.porcentajeDescuento`) or `DescuentoGlobal::monto(12.50)`
  (dollars, in the same VAT basis as `precioUni`: VAT included on 01, net on 03 and 11), or the plain array
  `['modo' => 'monto'|'porcentaje', 'valor' => ...]`. Facta spreads it over the sale classes; VAT, withholdings,
  `totalPagar` and the sum of `pagos` are computed on the discounted amounts. On a note (05, 06) it is
  `global_discount_not_supported`; above the subtotal it is `invalid_request` (`details.field`, `details.subtotal`).
  `status()['capabilities']['descuentoGlobal']` says whether the server reads it (an older one ignores it and
  warns `campo_desconocido`).
* **FSE (14) income withholding on some lines only:** send `'incomeWithholding' => ['mode' => 'per_line']`
  instead of `aplicarReteRenta`, and an explicit boolean `applyIncomeWithholding` on **every** line; the rate
  applies to the sum of the marked lines after their discounts. Available when
  `status()['capabilities']['fseIncomeWithholdingPerLine']` is true. The two forms exclude each other; the server
  explains each refusal with one of the `fse_withholding_*` codes (`FactaError::FSE_WITHHOLDING_*`). The SDK does
  not pre-check them. The treatment of an independent purchase of goods mixed with services is still pending
  DGII confirmation: confirm it with your accountant.
* **Unknown fields are always a warning, never an error.** A request field Facta DTE does not know is ignored and
  is not part of the document; the answer says so in `advertencias` (`campo_desconocido`, with `campo` and
  `sugerencia`). The SDK also lists them in `unknownFields` and parses the `Facta-Warning` header into
  `factaWarning` (`['code' => ..., 'count' => ...]`), on `issue()`, `prepare()`, `sign()`, `createDraft()`, `updateDraft()` and `issueDraft()`, only when
  there is something to report. On a failure, `FactaError::getUnknownFields()` and `getFactaWarning()` read them.
  Check the first answer of your integration: an ignored field is a discount or a payment the document does not carry.

### Per-line notes (`items[].nota`)

Pass an optional `nota` string on an
invoice line. Facta prints it below that line's description on the customer's
letter or ticket (where supported), including custom templates. It is **only
for the printed sheet**: never part of the signed DTE, never transmitted to Hacienda, and
never included in the receiver's Archivo DTE or JSON download link. A sheet
rebuilt from the Archivo DTE alone cannot recover the note.

```php
$result = $facta->issue([
    'tipoDte' => '01',
    'items' => [
        ['descripcion' => 'Instalación', 'cantidad' => 1, 'precioUni' => 50,
         'nota' => "Incluye cable de repuesto.\nEntregar por la tarde."],
        ['productId' => $productId, 'cantidad' => 1, 'nota' => ''],
    ],
], ['idempotencyKey' => 'order-1235']);
```

* Plain text only: up to 300 characters and 3 line breaks, without other
  control characters. The server validates it.
* If a line names a `productId` and omits `nota`, Facta inherits the product's
  default note when the API can read it. An explicit string overrides it;
  `''` clears the default for that sale. Product defaults can be set with
  `createProduct()` or `updateProduct()` using `nota` in the encrypted catalogue
  with shared data-key access.
* Supported document types: 01, 03, 04, 05, 06, 11 and 14. The same field works
  in `createDraft()` and `updateDraft()`; issuing the draft carries the note to
  its printed representation. The signed amounts and document remain the same.
* The two-step HTTP API refuses `items[].nota` on `prepare` (including an
  inherited product default) and accepts separate notes in `items` on
  `/v1/dte/sign`. `sign()` forwards an optional `items` list of the array you
  pass it (add it beside the prepared result: `$prepared['items'] = [...]`), or use
  `issue()` or drafts. Never put notes inside `documento`.

### Non-taxed lines (`noGravado`)

A charge or credit that does not affect the tax base («Cargos/Abonos que no afectan la base imponible»,
Manual Funcional del Sistema de Transmisión v2.0 §XII) is its **own line** on 01, 03, 05, 06 and 11. A loan
instalment is the usual case: the interest is a sale (exempt here), the repaid capital is not.

```php
use Facta\Api\NonTaxedLine;

if (empty($facta->status()['capabilities']['noGravado'])) {
    throw new RuntimeException('This API does not accept noGravado lines yet.');
}
$result = $facta->issue([
    'tipoDte'  => '03',
    'receptor' => ['customerId' => $customerId],
    'items'    => [
        ['descripcion' => 'Intereses de la cuota 7', 'cantidad' => 1, 'precioUni' => 1250, 'tipoItem' => 2, 'tipoVenta' => 'exenta'],
        new NonTaxedLine('Capital', 50000, NonTaxedLine::SERVICIO, 'CAP'),
        // or the plain array ['descripcion' => 'Capital', 'noGravado' => 50000, 'tipoItem' => 2, 'codigo' => 'CAP']
    ],
], ['idempotencyKey' => 'loan-77-instalment-7']);
$result['totales']['totalNoGravado']; // 50000, already inside totalPagar
```

* The line is `descripcion`, `noGravado` (> 0 charge, < 0 credit; never 0, below 1e11 in absolute value, at most 8 decimals), `tipoItem`
  (1 bien, 2 servicio, 3 ambos; **required**, Facta never picks it) and an optional `codigo`. It cannot carry
  `cantidad`, `precioUni`, `montoDescu`, `tipoVenta` or `productId` (`invalid_request` naming the field), not even
  as `null` (json_encode() sends it); `uniMedida` may be left out, and if sent it must be 99.
* Facta writes it as the Manual says (cantidad 1, `uniMedida` 99, `precioUni` 0, every sale column and tax 0) and
  adds it **only** to `resumen.totalNoGravado` and `totalPagar`; VAT, subtotal, discounts and the withholding and
  perception bases do not move. `pagos` must add up to the new total to pay.
* At least one sale line (gravada, exenta or no sujeta) above zero is required (`non_taxed_requires_sale_line`);
  on 14 it is `non_taxed_not_supported`. The SDK checks both, and the line shape, **before sending**
  (`FactaError` with that code, status 0, `details['local']` true), so nothing is reserved. Credits that leave
  the total below zero are `non_taxed_total_negative` from the server. None of these spends a number.
* **Exports (11):** every good or service you sell is a sale line, taxed at 0 %. Only a charge that is **not** a
  sale, such as reimbursing a courier cost paid for the buyer, goes as `noGravado`:

```php
'items' => [
    ['descripcion' => 'Software development, October', 'cantidad' => 1, 'precioUni' => 4800, 'tipoItem' => 2],
    ['descripcion' => 'Reembolso de gastos de courier', 'noGravado' => 35.4, 'tipoItem' => 2],
],
```

* Credit (05) and debit (06) notes accept their own non-taxed lines too. The same line works in `prepare()`,
  `createDraft()`, `updateDraft()` and `issueDraft()`.

### Methods

| Method | Route | Notes |
| --- | --- | --- |
| `status()` | `GET /v1/status` | Health, environment, limits. |
| `region()` / `servedRegion()` | none | The pinned `x-region`; the region that served the last answer. No discovery call. |
| `diagnose($options)` | `/v1/status`, `/v1/storage/status` | Readiness report. Checks that need local storage say "not available in this SDK version yet". |
| `issue($request, $options)` | `POST /v1/dte` | `idempotencyKey`, `deliver`. `customerId` / `productId` are resolved by the server. |
| `prepare($request)` / `sign($prepared)` | `POST /v1/dte/prepare`, `/sign` | Two-step issuing. `documento` stays the decoded object tree (see below). |
| `getDocumentStatus($code)` | `GET /v1/dte/{code}` | Also answers for rejected documents. |
| `listPendingDocuments($filters)` | `GET /v1/dte/pendientes` | Signed documents Hacienda has not answered. Look here BEFORE issuing again. `estado`, `tipoDte`, `limit`, `cursor`. |
| `retryDocument($code)` | `POST /v1/dte/{code}/reintentar` | Finishes a pending document with the SAME signed bytes; never signs or numbers. Sends the sign key. Safe to repeat. |
| `listDocuments($filters)` | `GET /v1/dte` | One page; pass `siguiente` back as `cursor`. |
| `downloadDocument($code, $kind, $options)` | `GET /v1/dte/{code}/file` | `json` (Archivo DTE), `pdf`, `ticket`. Exact bytes, never re-serialized. |
| `invalidate($code, $request)` | `POST .../invalidate` | Sends the sign key. |
| `registerReturn($code, $request)` | `POST .../return` | Sends the sign key. |
| `deliverEmail()` / `deliverWhatsApp()` / `getDelivery()` / `waitForDelivery()` | `.../entrega` | Token from `issue(..., ['deliver' => ...])`. |
| `getStorageStatus()` / `getDocumentCopies()` / `retryDocumentStorage()` | `/v1/storage/...` | Facta Storage coverage and repair. The status carries `capabilities.storageConfirmation` and `sinConfirmar`; copies carry `confirmado`. |
| `listUnconfirmedDocuments($options)` | `GET /v1/storage/unconfirmed` | Sealed documents that still depend on Facta's temporary copy, oldest deletion first. `limit`, `cursor`. |
| `confirmDocumentStorage($code, $confirmation)` | `POST /v1/dte/{code}/storage-confirmation` | Tell Facta you stored the JSON: `['where' => ..., 'sha256' => ...]` or `['where' => ..., 'bytes' => $json]`. |
| `storeAndConfirmUnconfirmed($options)` | the three above + `.../file` | Drains the list through your `store` callable and returns a report (never throws for one document). |
| `listCustomers()` ... `searchProducts()` | `/v1/customers`, `/v1/products` | Always through the API, in every catalogue mode. Single records carry `revision` when the company shares its data key. |
| `createCustomer()` ... `deactivateProduct()` | same | Needs `catalog:write` and the company's «administrar desde el API» switch. `updateCustomer` / `updateProduct` accept `ifMatch` (the `revision` you read). |
| `listCatalogChanges($since, $options)` | `GET /v1/catalog/changes?since=` | Ids and revisions of what changed; `catalog_cursor_expired` means read everything again. |
| `getDocuments($codes, $options)` | `GET /v1/dte?codigos=` | Many documents at once: 100 codes per call (25 with `['include' => ['dte']]`). Also answers for rejected ones; unknown or foreign codes come back in `noEncontrados`. Needs `capabilities.batchReads`. |
| `syncDrafts($since, $options)` | `GET /v1/drafts?cambiadosDesde=` | Only the drafts that changed since a checkpoint (`cambiadosHasta`), paged, bounded, optionally with each issued draft's Archivo DTE. `listDrafts()` also takes `changedSince` and `include`. |
| `getDrafts($ids, $options)` | `GET /v1/drafts?ids=` | Many drafts of this key by id: 100 per call (50 with `contenido`/`envelope`, 25 with `dte`), real state even while a person has one open, unknown ids in `noEncontrados`. Needs `capabilities.batchReads`. |
| `confirmDocumentsStorage($items)` | `POST /v1/dte/storage-confirmations` | Storage confirmations, 100 per call, one result per item. |
| `listEvents($since, $filters, $limit)` / `pollEvents($handler, $store, $options)` | `GET /v1/events` | The billing event log (ids and states, 30 days): one page, or a bounded poll with your cursor store. `event_cursor_expired` is `EventCursorExpiredError`. Needs `capabilities.billingEvents`. |
| `handleWebhook($body, $signature, $secret, $handler, $options)` / `enrichEvents($events)` | none / the batch reads above | Verifies a delivery, then hands your handler an `EventOutcome`; see «Events» below. |
| `capabilities()` / `supports($name)` | `GET /v1/status` | The server's capability map, read once per client. |
| `createWebhook()` / `listWebhooks()` / `getWebhook()` / `updateWebhook()` / `deleteWebhook()` / `rotateWebhookSecret()` / `testWebhook()` | `/v1/webhooks...` | Scope `catalog:read` for catalogue events; billing events add `query` or `draft` (see «Events»). The secret is shown once. |
| `createDraft()` / `listDrafts()` / `getDraft()` / `getDraftByKey()` / `updateDraft()` / `cancelDraft()` / `issueDraft()` | `/v1/drafts...` | Scope `draft` (`issueDraft` also `issue` and the sign key). Leave an invoice for a person of the company to review and issue. See below. |
| `Webhook::verify()` / `Webhook::constructEvent()` | none | Verifies `Facta-Signature` on your receiver (see below). |
| `listHolding()` / `getContract()` | `/v1/dte/holding`, `/v1/openapi.json` | |

Per-call options accepted by every method: `timeoutMs`, `headers`; the writing ones also
`idempotencyKey`. An unknown option throws `InvalidArgumentException`, so a typo is not silently
ignored.

#### The temporary copy and the storage confirmation

Facta keeps an encrypted temporary copy of every sealed document. It is a safety net, not your
archive: it is deleted **2 days after the document is marked as stored**, or **30 days after
sealing** if nobody marks it. The company owner is mailed from day one (production only). Once it
is gone, reads that depended on it answer `temporary_copy_expired` (410), and
`retryDocumentStorage()` answers `nothing_to_repair_from` (409). Look in your own storage.

Store the JSON where you keep your books and say so. The simplest way is to let the SDK drain the
list daily:

```php
$report = $facta->storeAndConfirmUnconfirmed([
    'where' => 'disco-contabilidad',            // used when store() returns nothing
    'store' => function (array $files, array $document): ?string {
        // $files: codigoGeneracion, json (the Archivo DTE, exactly as downloaded), pdf (or null), sha256.
        // Return only when the bytes are durably stored; throw if they are not.
        file_put_contents('/books/' . $files['codigoGeneracion'] . '.json', $files['json']);
        return null;
    },
]);
// $report['stopped'] is 'complete', 'limit', 'too_many_failures', 'fatal' or 'list_failed'.
// $report['remaining'] and $report['firstDeletionAt'] say what is still waiting and until when.
```

Or confirm one document yourself, with the hash of the bytes you stored:

```php
$facta->confirmDocumentStorage($code, ['where' => 'disco-contabilidad', 'bytes' => $json]);
```

A document issued by the API is checked against the file Facta can rebuild (`verificado => true`; a
wrong hash is `storage_hash_mismatch` (422) and nothing is recorded). One issued from the app cannot be
checked and is kept as `informado => true`. Confirming twice is safe (`yaConfirmado => true`). A server that
does not advertise `capabilities.storageConfirmation` makes `confirmDocumentStorage()` throw
`storage_unsupported` without posting anything; such a server deletes no temporary copy.

#### Idempotency and retries

`issue()` mints one `Idempotency-Key` per call (or uses yours) and every retry resends the same
bytes with the same key. Since 0.2.0 the SDK no longer sends `X-Facta-Request-Fingerprint`: it
does not rewrite your request any more, so the server's own idempotency claim hashes the body.

#### prepare / sign

`prepare()` returns the plain members of the answer as an array, but `documento` is the decoded
`\stdClass` tree, on purpose: an empty object `{}` inside it must not turn into `[]` when it goes
back to `sign()`. Pass the array to `sign()` unchanged. If you store it between the two calls, use
`json_encode` and `json_decode($text)` (objects), never `json_decode($text, true)`.

#### Catalog references

`customerId` / `productId` in a request travel untouched and the **server** resolves them, in
every catalogue mode (plain, readable, or encrypted at rest and shared with the key). An id that
does not exist (or is deactivated) is `not_found` with `details.reason` `catalog_unknown_id`.
Reads (`listCustomers()`, `getProduct()`, ...) always call the API; no `unlockKey` is needed.

```php
$facta->issue(['tipoDte' => '01', 'receptor' => ['customerId' => $customerId],
               'items' => [['productId' => $productId, 'cantidad' => 1]]]);
```

#### Editing with a revision

On a company that shares its data key, a record you read carries `revision`. Pass it back as
`ifMatch` to apply the edit only if nobody changed the record meanwhile; otherwise you get
`catalog_revision_conflict` and `details->revisionActual`:

```php
$customer = $facta->getCustomer($id);
try {
    $facta->updateCustomer($id, ['telefono' => '22223333'], ['ifMatch' => $customer['revision']]);
} catch (FactaError $e) {
    if ($e->getErrorCode() === FactaError::CATALOG_REVISION_CONFLICT) { /* read again and re-apply */ }
}
```

Without `ifMatch` the last write wins per field you send.

#### Changes feed and webhooks

```php
$since = 0; $generation = null;
do {
    $page = $facta->listCatalogChanges($since, $generation !== null ? ['generation' => $generation] : []);
    foreach ($page['cambios'] as $change) { /* tipo, registroId, registroRevision, operacion */ }
    $since = $page['siguiente']; $generation = $page['generacion'];
} while ($page['hayMas']);
// catalog_cursor_expired (HTTP 410): read everything again from since = 0
```

A webhook is a hint to read, never the data (ids, a revision and a timestamp). Verify the RAW
body with the secret you got once from `createWebhook()`:

```php
use Facta\Api\MemoryWebhookReplayStore;   // use your own WebhookReplayStore across workers
use Facta\Api\Webhook;

$event = Webhook::constructEvent($secret, $_SERVER['HTTP_FACTA_SIGNATURE'] ?? null,
    file_get_contents('php://input'), ['store' => $store]);   // throws on a bad signature, a stale
// timestamp (> 300 s) or a replayed deliveryId; answer 2xx for a repeated delivery, order by revision
```

The retired sealed inbox (`POST /v1/catalog/changes` and `/v1/catalog/changes/{id}`) answers `410 inbox_retired`.

#### Following many documents: lists first

The per-document methods (`getDocumentStatus()`, `getDraft()`, `confirmDocumentStorage()`, `downloadDocument()`) stay supported and are not deprecated: they are the natural way to look up ONE document. To follow many, prefer the list methods, which cost a fixed number of requests per cycle against the key's hourly and daily ceiling:

| Instead of... | Use | Requests |
|---|---|---|
| `getDocumentStatus()` in a loop | `getDocuments($codes)` | `ceil(N / 100)` |
| `getDraft()` per draft | `getDrafts($ids)` | `ceil(N / 100)` |
| `listDrafts()` + `getDraft()` per draft, then `downloadDocument()` | `syncDrafts($checkpoint, ['include' => ['dte']])` | one per page of 25 |
| `confirmDocumentStorage()` per document | `confirmDocumentsStorage($items)` | `ceil(N / 100)` |
| one `downloadDocument('json')` per row after a listing | `listDocuments(['include' => ['dte']])` or `getDocuments($codes, ['include' => ['dte']])` | one per 25 rows |

```php
$found = $facta->getDocuments($codes);                  // ['documentos', 'noEncontrados', 'solicitudes']
$sync  = $facta->syncDrafts($checkpoint);               // first time: an ISO 8601 date, or null for everything
$checkpoint = $sync['cambiadosHasta'];                   // keep it; ['hayMas'] says the bounded loop stopped early
```

These calls need `capabilities.batchReads`; against an older server they throw `FactaError::CAPABILITY_UNSUPPORTED` (status 501) after one status read.

#### Events: webhooks, or polling from a cron job

Billing events tell you that something changed, with ids and states only (`dte.signed`, `dte.sealed`, `dte.rejected`, `dte.invalidated`, `contingency.sealed`, `invalidation.sealed`, `return.*`, and `draft.*`). They are kept 30 days and each has an `eventId` (deduplicate on it: delivery is at least once) and a `cursor`, a decimal string.

Register by name and narrow with filters (the catalogue webhooks you already have keep working untouched):

```php
$hook = $facta->createWebhook([
    'url' => 'https://example.com/facta-hook',
    'eventos' => ['dte.sealed', 'dte.rejected'],
    'tiposDte' => ['01', '03'],          // also: ambientes, origenes, incluirBorradores (draft events)
]);                                       // keep $hook['secreto']
```

Receive them. `handleWebhook()` verifies the raw body first and throws `WebhookVerificationError` if it cannot be trusted; then your handler gets an `EventOutcome`. A handler that throws leaves the delivery unremembered, so Facta's retry is not taken for a replay.

```php
$facta->handleWebhook(
    file_get_contents('php://input'),
    $_SERVER['HTTP_FACTA_SIGNATURE'] ?? null,
    $secret,
    function (Facta\Api\Events\EventOutcome $outcome): void {
        $event = $outcome->getEvent();                 // BillingEvent (or CatalogEvent for catalogue hints)
        if ($outcome->isEnriched()) {
            $document = $outcome->getData()['documento'];   // or ['borrador'] for draft events
        }                                               // getEnrichment(): ok | disabled | unavailable | retryable
    },
    ['enrich' => true, 'store' => $replayStore]         // enrich is the default
);
```

**Enrichment.** By default the SDK reads the document or draft when an event arrives and hands you the event together with the data your key may read. Webhooks and the event log carry only identifiers and states. If you already have the data, or you only need to know that the state changed, set `'enrich' => false`: it is the best way to save requests, because it avoids the extra read, and then the SDK makes no request beyond the event pages themselves. Enrichment is batched (one `GET /v1/dte?codigos=` per at most 100 distinct documents, one `GET /v1/drafts?ids=` per at most 100 draft ids, never one call per event) and uses the current state, not necessarily the state at the moment of the event. A failed read never drops the event: `unavailable` (the key lacks the scope, the document or draft is gone, the server lacks `batchReads`) or `retryable` (a 429, whose `getRetryAfterMs()` you should respect, or an outage). After a 429 no further request is made. A webhook request carries one event; to enrich a burst with one call per 100, queue the events and call `enrichEvents($events)`. Catching up on lost events and polling also spend requests: watch the `RateLimit-*` headers and wait `Retry-After` on a 429.

**Shared hosting: webhooks first.** A request cannot hold a socket open on shared hosting or FPM, and this release has no WebSocket client. Prefer a webhook. If your host cannot receive one, poll from cron with a persistent cursor:

```php
$store = new Facta\Api\Events\FileEventCursorStore('/home/me/private/facta-cursors');   // outside the web root
$facta->pollEvents(function ($outcome) { /* write to your database, idempotent on getEventId() */ }, $store, [
    'filters' => ['eventos' => ['dte.sealed']],
    'maxPages' => 10,                  // bounded per run; the result says ['hasMore']
    'enrich' => false,
]);
```

The cursor moves only after your handler returned, so a crash re-delivers; the first run starts from now. `listEvents()` gives one page by hand. A cursor older than 30 days throws `EventCursorExpiredError`: read your documents again, then `$store->set($key, $e->getHead())`.

#### Drafts

A draft is an invoice your program leaves for a person of the company to review and issue in the Facta DTE app. No control number is spent until somebody issues it (or you do, with `issueDraft()`). Bodies and answers use the API's own member names.

```php
$draft = $facta->createDraft(
    ['tipoDte' => '01', 'receptor' => ['customerId' => $customerId], 'items' => [['productId' => $productId, 'cantidad' => 1]], 'referencia' => 'order-77'],
    ['idempotencyKey' => 'order-77']
);                                                        // $draft['borradorId'], ['version'], ['totales']
$page  = $facta->listDrafts(['state' => 'pendiente', 'reference' => 'order-77']);   // ['borradores', 'siguiente']
$same  = $facta->getDraftByKey('order-77');               // draft -> invoice without the generation code
$facta->updateDraft($draft['borradorId'], $draft['version'], $request);               // If-Match: version
$issued = $facta->issueDraft($draft['borradorId'], $draft['version'], $request, ['idempotencyKey' => 'issue-77']);
$facta->cancelDraft($draft['borradorId']);                // only while pending and closed
```

Drafts warn about unknown fields like `issue()` does (`unknownFields`, `factaWarning`, also on a replay with the same
`idempotencyKey` and on `updateDraft()`), but **the ignored field is not stored in the draft**: the draft keeps the
request as the server resolved it. Fix the field and save a new version with `updateDraft()` before it is issued.

`drafts_not_ready` (409): the owner has not opened Facta with their vault since the company began sharing
its data key; ask them to open it once and repeat. `version_mismatch`, `draft_claimed`, `draft_issuing`,
`draft_issued`, `draft_not_issuable`, `item_final` (409) are about the draft's state and are never retried
(`draft_issuing` / `draft_claimed` spent nothing).

#### Production keys and companies still in test

A production key (`facta_live_`) is refused with `environment_not_allowed` (403) on emission and on the
company-level routes (customers, products, webhooks, the change feed, drafts, destinations, templates)
while the company is still in the test environment; a test key is always allowed. A read-only key hears
`forbidden_scope` before `catalog_encrypted`, and `details.hint` of `catalog_encrypted` says whether the key
lacks access to the shared data or the catalogue is not shared.

### Options

| Option | Meaning |
| --- | --- |
| `apiKey` | Required. `facta_test_...` or `facta_live_...`. |
| `signKey` | `factask_...`. Sent only to the routes that sign or transmit (`POST /v1/dte`, `/v1/dte/sign`, `.../invalidate`, `.../return`, `.../reintentar`, `/v1/drafts/{id}/issue`). A `factauk_` unlock key is refused here. |
| `unlockKey` | `factauk_...`. Reserved for the next tier (BYOS destinations and the archive); never sent to the server and not needed for the catalogue. |
| `baseUrl` | API root (default: the public Facta API). |
| `timeoutMs` | Budget of one attempt, default `60000`. |
| `maxRetries` | Extra attempts for retryable errors, default `3`. |
| `region` | Functions region sent as `x-region`; `false` sends none. Defaults to `FACTA_API_REGION`, then the built-in region. |
| `transport` | A `Facta\Api\Http\Transport`, e.g. `new Psr18Transport($client, $requestFactory, $streamFactory)`. |
| `caBundle` | Path to a CA bundle, for servers with an outdated certificate store. |

### Errors and retries

Every failure is a `Facta\Api\FactaError`. Branch on `getErrorCode()` (the strings are the
same as in the TypeScript SDK: `mh_rejected`, `validation_failed`, `idempotency_key_reuse`,
`network_error`, ...), never on the message. The client retries exactly the
codes the TypeScript SDK retries: `idempotency_in_flight`, `mh_unreachable`, `service_unavailable`,
`correlative_unavailable`, `storage_unavailable`, `data_grant_unavailable`, `data_epoch_stale` and `network_error` (a connection failure or
timeout), up to `maxRetries` extra attempts, waiting for `Retry-After` when the server sends it.
Every attempt resends the same bytes with the same `Idempotency-Key`, so a retry cannot issue twice.
When the attempts run out the last error is thrown; any other code is final.

**Signed but not transmitted.** One `503 service_unavailable` is different: the document IS (or may be) signed
and its control number spent, but it was not sent to Hacienda from that request. `isSignedNotTransmitted()` is
true and `signedNotTransmitted()` returns `codigoGeneracion`, `numeroControl`, `estado`
(`firmado_sin_transmitir`), `confirmado` and `siguientePaso`. **Do not issue again**, with this key or another:
it would be a second sale. The same request with the same `Idempotency-Key` only replays that answer, so the SDK
does not repeat it. Finish the document with the retry route:

```php
try {
    $result = $facta->issue($request, ['idempotencyKey' => 'order-1234']);
} catch (FactaError $e) {
    $pending = $e->signedNotTransmitted();
    if ($pending === null) {
        throw $e;
    }
    // Keep $pending['codigoGeneracion'] with the order, then (now or later):
    $result = $facta->retryDocument($pending['codigoGeneracion']);   // same signed bytes; 'sellado' or 'pendiente'
}
```

`listPendingDocuments()` lists every document in that state; look there before issuing again after any uncertain
answer (a `contingencia`, a timeout, a `503`).

Secrets (API key, sign key, unlock key) are removed from messages and `details`.

### Old servers and TLS

If HTTPS fails because the server's certificate store is outdated, pass the path of a current
CA bundle (for example the one published by curl) in `caBundle`. Verification is never turned off.

### Fingerprint and JSON helpers

```php
use Facta\Api\Json\Fingerprint;

// fingerprint-v1: lowercase hex SHA-256 of the RFC 8785 (JCS) form of the request.
$fingerprint = Fingerprint::v1($jsonRequestText);
```

`Facta\Api\Json\Jcs` is a dependency-free RFC 8785 implementation (numbers follow ECMAScript
`Number::toString`, independent of `serialize_precision`; keys sort by UTF-16 code units).
It is validated against the conformance vectors shared with the TypeScript SDK.

## Live test against staging

`.github/workflows/sdk-live-integration.yml` ("PHP SDK live integration (staging API, test
environment)") runs `php scripts/live-integration.php` against the **staging** API in
environment 00 on every pull request that is ready for review, and by hand
(`workflow_dispatch`: `emit-test-fe`, or `emit-enabled-dte-fixtures`). It issues one FE of
$0.01 (more with the fixture matrix), replays it, queries and lists it, downloads the Archivo DTE,
PDF and ticket, checks the managed copies byte for byte and, if an inbox is configured, the
e-mail delivery. The result is a sticky comment on the pull request ("PHP SDK staging live
test"). Steps that need local storage are listed as "Not in this SDK version".

Configuration, in the repository's `staging-live-test` **environment** (or as organization
secrets with the same names):

| Secret | Meaning |
| --- | --- |
| `STAGING_FACTA_API_KEY` | A `facta_test_...` key of the CI company. |
| `STAGING_FACTA_SIGN_KEY` | Its `factask_...` signing key. |
| `STAGING_FACTA_UNLOCK_KEY` | Its `factauk_...` key. Validated, unused until tier 2. |
| `STAGING_FACTA_DTE_FIXTURES_JSON` | Optional: fixtures for 03, 05, 06, 11, 14 (same format as the TypeScript SDK). |
| `STAGING_FACTA_DELIVERY_EMAIL` | Optional test inbox for the e-mail delivery check. |

The API URL is fixed in the workflow. If a secret is missing the run **fails** with "Required
integration input is unavailable: NAME"; it never passes silently. The guards (test key, exact
staging URL, known mode, run younger than the 22 h idempotency window) and the report renderer
are covered by offline unit tests, and the whole script is exercised against a fake API.

## Development

```bash
composer install
composer test        # PHPUnit; deprecations, notices and warnings fail the run
composer phpstan
composer compat      # PHPCompatibility, PHP 7.4 and later
composer build-zip   # dist/facta-api-php-vX.Y.Z.zip
```

See `CLAUDE.md` for the rules of this repository.

## En español

Cliente PHP para la API de Facta DTE (facturación electrónica de El Salvador). **No firma ni
calcula impuestos**: eso lo hace el servidor.

* **Requisitos:** PHP 7.4 o superior. No necesita extensiones especiales ni dependencias;
  usa `curl` si está disponible y, si no, los flujos nativos de PHP.
* **Con Composer:** `composer require facta-dte/api` y `require 'vendor/autoload.php';`.
* **Sin Composer (hosting compartido, cPanel, FTP):** descargue `facta-api-php-vX.Y.Z.zip` de
  la página de versiones, descomprímalo, suba la carpeta `facta-api-php/` y use
  `require_once 'facta-api-php/autoload.php';`.
* **Estado:** nivel 1. Todo lo que solo necesita HTTP está implementado: emitir (`issue()`,
  `prepare()`/`sign()`), consultar, descargar el Archivo DTE y el PDF, invalidar, eventos de
  retorno, envío por correo y WhatsApp, almacenamiento de Facta y catálogo. **Aún no** están los destinos propios (BYOS) ni el archivo local: necesitan la clave de
  desbloqueo y llegan en una versión posterior. Desde 0.2.0 el catálogo se lee siempre por el API
  (también cifrado y compartido con su llave), `customerId`/`productId` los resuelve el servidor,
  y hay lectura de cambios (`listCatalogChanges`) y webhooks con verificación de firma.
* **Copia temporal:** Facta guarda una copia temporal cifrada de cada documento sellado y la borra
  2 días después de que usted lo marque como guardado, o 30 días después de sellarlo si nadie lo
  marca. Guarde el JSON en su almacenamiento y avise con `confirmDocumentStorage()`, o deje que
  `storeAndConfirmUnconfirmed()` lo haga cada día con su función `store`. `listUnconfirmedDocuments()`
  muestra qué falta y cuándo se borra.
* **Prueba en vivo:** el flujo de GitHub Actions `sdk-live-integration.yml` emite una factura de
  prueba de $0.01 en el ambiente 00 del API de staging en cada pull request listo para
  revisión. Usa los secretos `STAGING_FACTA_API_KEY`, `STAGING_FACTA_SIGN_KEY` y
  `STAGING_FACTA_UNLOCK_KEY` (opcionales: `STAGING_FACTA_DTE_FIXTURES_JSON` y
  `STAGING_FACTA_DELIVERY_EMAIL`) del entorno `staging-live-test`; si falta uno, la ejecución
  falla en lugar de pasar en silencio.
* **Descuento global y retención de renta por línea (FSE):** `descuentoGlobal` (`DescuentoGlobal::monto()` o
  `::porcentaje()`, o el arreglo `['modo' => ..., 'valor' => ...]`) en 01, 03, 11 y 14; en 05/06 el servidor
  responde `global_discount_not_supported`. En la FSE, `incomeWithholding => ['mode' => 'per_line']` con
  `applyIncomeWithholding` en cada línea. `status()['capabilities']` dice si el servidor los admite.
* **Observaciones en todos los tipos:** `observaciones` (hasta 3000 caracteres) viaja firmada a Hacienda en 01, 03, 04,
  07, 11 y 14; `apendice` admite hasta 10 filas `['campo' => ..., 'etiqueta' => ..., 'valor' => ...]` en todos los
  tipos, incluidos el 04 y el 07. `representacion['observaciones']` es una observación **solo para la hoja**: se
  imprime en el PDF y nunca entra en el documento firmado; no se admite en 05/06 y mandarla junto con
  `observaciones` es `400 validation_failed`. Requiere la versión del servidor de Facta que las incluye.
* **Notas por línea (`items[].nota`):** envíelas en `issue()`
  o en un borrador. Se imprimen debajo del producto y nunca llegan a Hacienda ni al
  Archivo DTE. Hasta 300 caracteres y 3 saltos de línea; una cadena vacía elimina
  la nota predeterminada del producto para esa venta. Consulte
  [Per-line notes](#per-line-notes-itemsnota).
* **`codigo` y `observaciones` en la hoja:** el `items[].codigo` de cada línea y las `observaciones` del documento
  viajan en el DTE firmado y se imprimen en la representación gráfica de Facta (PDF y ticket): la carta lleva una
  columna «Código» propia (una línea sin código muestra «—»; si ninguna trae código, la columna no aparece), el
  ticket de 58 / 80 mm imprime el código junto a la descripción, y ambos imprimen «Observaciones» cuando no van
  vacías. Con `productId` se usa el código del producto del catálogo. La petición no cambia.
* **Líneas no gravadas (`noGravado`):** un cargo (positivo) o abono (negativo) que no afecta la base imponible
  es una línea propia en 01, 03, 05, 06 y 11: `new NonTaxedLine('Capital', 50000, NonTaxedLine::SERVICIO, 'CAP')`
  o el arreglo `['descripcion' => ..., 'noGravado' => ..., 'tipoItem' => ...]` (`tipoItem` obligatorio). Solo
  mueve `totalNoGravado` y `totalPagar`. Necesita al menos una línea de venta con valor
  (`non_taxed_requires_sale_line`) y en el 14 es `non_taxed_not_supported`; el SDK lo revisa antes de enviar. En
  una exportación, todo lo vendido es una línea de venta al 0 %; solo un cargo que no es venta (un reembolso) va
  como `noGravado`.
* **Borradores:** `createDraft()` y `updateDraft()` también avisan de campos desconocidos (`unknownFields`,
  `factaWarning`). El campo ignorado no queda en el borrador: corríjalo y guarde una versión nueva.
* **Lecturas por lote y eventos de facturación:** `getDocuments($codigos)` consulta hasta 100 documentos por solicitud
  (25 con `include => ['dte']`; los rechazados también; los que no existen salen en `noEncontrados`),
  `syncDrafts($desde)` trae solo los borradores que cambiaron desde su punto de control (`cambiadosHasta`) y
  `getDrafts($ids)` lee borradores por id (100 por solicitud) y `confirmDocumentsStorage()` confirma el almacenamiento de 100 en 100. Los métodos por documento siguen igual y no
  están obsoletos; para varios documentos, prefiera las listas. Los eventos (`dte.sealed`, `draft.issued`...) solo
  traen identificadores y estados: regístrelos con `createWebhook(['eventos' => [...], 'tiposDte' => [...]])` y
  recíbalos con `handleWebhook()`, que verifica la firma primero. **Por defecto el SDK consulta el documento o
  borrador cuando recibe un evento y se lo entrega junto con el evento** (en lote: una consulta por cada 100
  documentos y otra por cada 100 borradores por id, nunca una por evento). Si usted ya tiene los datos o solo necesita saber que cambió el estado,
  configure `'enrich' => false`: es la mejor forma de ahorrar solicitudes, porque evita la consulta adicional.
  Los datos consultados reflejan el estado actual, no necesariamente el del momento del evento; un 429 o una
  consulta que no se pudo hacer nunca borra el evento (`retryable` / `unavailable`). En hosting compartido use
  webhooks; si no puede recibirlos, `pollEvents()` desde un cron con un `FileEventCursorStore` (el cursor avanza
  solo después de que su función terminó). No hay cliente WebSocket en PHP. Un cursor de más de 30 días lanza
  `EventCursorExpiredError`.
* **Firmado sin transmitir:** si `FactaError::isSignedNotTransmitted()` es verdadero, el documento ya está firmado
  y su correlativo gastado. **No emita otro**: termine ese documento con
  `retryDocument($e->signedNotTransmitted()['codigoGeneracion'])`. `listPendingDocuments()` lista los pendientes.
* Si el servidor tiene certificados desactualizados, indique la ruta de un paquete de
  certificados en la opción `caBundle`. La verificación TLS nunca se desactiva.

## Licence

MIT. See `LICENSE`.
