# Plugin API Reference

Exact contract for `Plugin_Abstract`, `Plugin_Interface`, `Plugin_Exception`, `Plugin_Lock`, and supporting classes in ShipStream Middleware and ShipStream WMS.

## Lifecycle & Subscription Hooks

Override these methods on your `Plugin` class as needed:

| Method | Return | Purpose |
| --- | --- | --- |
| `hasActivation(): bool` | `bool` | Return `true` if the plugin performs setup on activation (enables the Reinstall button in WMS). |
| `activate(): array` | `string[]` | Called when a subscription is activated (e.g., register third-party webhooks). Return user-facing info/warning messages. Throw `Plugin_Exception` on failure. |
| `deactivate(): array` | `string[]` | Called when a subscription is deactivated (e.g., unregister webhooks). Return user-facing messages. |
| `reinstall(): array` | `string[]` | Non-destructively refresh external state (e.g., update webhook/callback URLs). |
| `beforeSubscriptionSave(MWE_Plugin_Model_Subscription $subscription): void` | `void` | Validate or normalize subscription settings before save in WMS. Throw `Mage_Core_Exception` to cancel the save. Note: non-user saves like `deactivateSelf()` also trigger this, so check what changed. |
| `beforeSubscriptionDelete(): array` | `string[]` | Release external resources before a subscription is deleted. Throw `Mage_Core_Exception` only for retryable failures. |
| `isPackedOrderStatusSupported(): bool` | `bool` | Return `true` if your plugin handles ShipStream's `"packed"` order status (opts out of the merchant's legacy "Report Packed Orders as Complete" compatibility mode). |
| `deactivateSelf(): void` (`final`) | `void` | Deactivate the current subscription programmatically (no-op with warning log in middleware). |

---

## ShipStream Merchant API (`call`)

```php
final public function call($method, $args = []): mixed
```

Invokes any [ShipStream Merchant API](https://docs.shipstream.io) method. Runs over JSON-RPC in middleware and directly in-process in WMS. Throws `Plugin_Exception` on API or transport errors.

```php
$inventory = $this->call('inventory.list', ['SKU-A']);
$order = $this->call('order.info', [$uniqueId]);
```

---

## HTTP Client (`getHttpClient`)

```php
final public function getHttpClient(array $options): \GuzzleHttp\Client
```

Always use `getHttpClient()` for outbound HTTP requests. Reuse a client instance per unique `base_uri`.

- **Required option**: `'base_uri' => 'https://api.example.com/'`
- **Defaults applied automatically**:
  - `allow_redirects => false`
  - `connect_timeout => 2.0`
  - `timeout => 30`
  - `max_retry_attempts => 1` (via `GuzzleRetryMiddleware`)
- **Middleware injected automatically**:
  - `GuzzleRetryMiddleware` (retries transient 429/5xx responses)
  - `http_errors` (throws Guzzle exceptions on 4xx/5xx unless `http_errors => false`)
  - `User-Agent` header identifying ShipStream & plugin
  - `X-ShipStream-RequestId` correlation header
  - Debug request/response logging to `logs/http_client.log` with duration when debug mode is enabled
  - Exchange archiving with automatic secret redaction (in WMS production)

```php
$client = $this->getHttpClient([
    'base_uri' => 'https://api.example.com/v1/',
    'headers' => ['Authorization' => 'Bearer ' . $this->getConfig('api_key')],
]);
$response = $client->get('orders', ['query' => ['status' => 'open']]);
$data = json_decode($response->getBody()->getContents(), TRUE, 512, JSON_THROW_ON_ERROR);
```

---

## State Management (`getState`, `setState`)

```php
final public function setState(array|string $data, mixed $value = NULL, mixed $ifEquals = NULL): mixed
final public function getState(array|string $keys, bool $detailed = FALSE): mixed
```

Persistent, subscription-namespaced key-value storage for small bounded metadata (cursors, webhook IDs, OAuth tokens, last sync timestamps). **Do not** store unbounded per-order keys.

- **Delete a key**: pass `NULL` as the value (`$this->setState('webhook_id', NULL)`).
- **Compare-and-swap (CAS)**: pass `$ifEquals` so the write only succeeds if the stored value currently equals `$ifEquals`.
- **Batch read/write**: pass an associative array to `setState(['k1' => 'v1', 'k2' => 'v2'])` or a list of keys to `getState(['k1', 'k2'])`.
- **Detailed read**: `$this->getState('cursor', TRUE)` returns `['value' => ..., 'updated_at' => ..., 'update_count' => ...]`.

```php
$this->setState('last_sync', ['timestamp' => time()]);
$lastSync = $this->getState('last_sync');
```

---

## Caching (`loadCache`, `saveCache`, `cacheTimestamp`, `removeCache`)

```php
final public function loadCache($key): mixed          // Returns FALSE on cache miss
final public function saveCache($key, $data, $lifeTime = FALSE): void
final public function cacheTimestamp($key): ?int      // Unix timestamp or NULL on miss
final public function removeCache($key): void
```

- Values are JSON-encoded; only cache JSON-serializable data.
- `loadCache()` returns `FALSE` when the key is missing or expired.
- Treat cache as ephemeral (may be evicted at any time). Never cache fast-changing data like inventory without reliable invalidation.

```php
if (($catalog = $this->loadCache('catalog')) === FALSE) {
    $catalog = $this->fetchCatalog();
    $this->saveCache('catalog', $catalog, 3600);
}
```

---

## Job Queue (`addEvent`, `addEvents`, `callEvent`)

```php
final public function addEvent(string $method, array $data, int|DateTimeInterface|null $executeAt = NULL): void
final public function addEvents(array $events): void
final public function callEvent(string $method, array $data): void
```

Use the job queue for any slow, fan-out, or retryable work (such as importing individual orders discovered during a poll or webhook).

- `$method` must be a public method on your `Plugin` class accepting `Varien_Object $data`.
- `$executeAt` (optional) schedules execution on or after a Unix timestamp or `DateTimeInterface`.
- `callEvent()` runs `$this->$method(new Varien_Object($data))` immediately in the foreground while still recording retryable errors in WMS.
- In middleware, events queued via `addEvent()` execute in-process at the end of the current command/request.
- In WMS, failed jobs retry automatically over ~24 hours (15 intervals by default, capped at 10 attempts unless overridden by `Plugin_Exception::setMaxRetries()`), and merchants can retry failed jobs manually in the UI.

```php
// Queue work
$this->addEvent('importOrderEvent', [
    'order_id' => $order['id'],
    'order_name' => $order['name'],
]);

// Queue handler
public function importOrderEvent(Varien_Object $data): void
{
    $orderId = $data->getData('order_id');
    if ( ! $orderId) {
        throw (new Plugin_Exception('Missing order_id.'))->setSkipAutoRetry(TRUE);
    }
    // Import order...
}
```

---

## Error Handling & Reporting (`Plugin_Exception`, `reportError`, `resolveError`)

Always throw `Plugin_Exception` from plugin methods. Catch third-party/system exceptions and wrap them:

```php
try {
    $this->doWork();
} catch (Plugin_Exception $e) {
    throw $e;
} catch (Throwable $e) {
    $this->logException($e);
    throw new Plugin_Exception('Unable to communicate with Acme Store.', 0, $e);
}
```

### `Plugin_Exception` Controls

| Method | Purpose |
| --- | --- |
| `__construct($message = '', $code = 0, ?Throwable $previous = NULL, $subjectType = NULL, $subjectName = NULL)` | Create exception with optional subject metadata for WMS error grid. |
| `setSubject($type, $name = NULL)` | Set subject type and name (e.g., `setSubject('Order', '#1001')`). |
| `setSkipAutoRetry(bool $value)` | Disable automatic queue retries for permanent/validation errors (manual retry remains available). |
| `setMaxRetries(?int $value)` | Cap automatic retry count (including the first attempt). |
| `setSignatureData(string $value)` | Override the deduplication signature key used by `reportError()`. |
| `setEdiEntity(string $type, int $id)` | Link exception to an EDI transaction, document, or message. |

### Manual Error Reporting (Outside Job Queue)

Queue callbacks automatically report and resolve errors. For non-queued code (like callbacks or cron jobs), use:

```php
final public function reportError(Exception $exception, $rawData, $canNotify, $subjectType = NULL, $subjectName = NULL): void
final public function resolveError($rawData): void
```

Pass the exact same `$rawData` string to `resolveError()` to clear a previously reported error.

---

## Global Locking (`getLock`, `Plugin_Lock`)

Use sparingly and keep lock durations short.

```php
final public function getLock(string $key): Plugin_Lock
```

`Plugin_Lock` methods:
- `lock(): bool` — Non-blocking exclusive lock; returns `true` if acquired, `false` if held by another process.
- `lockAndBlock(): static` — Blocks until the exclusive lock is acquired.
- `unlock(): static` — Releases the lock.

```php
// Non-blocking
$lock = $this->getLock('inventory_sync');
if ( ! $lock->lock()) {
    $this->log('Inventory sync already in progress; skipping.');
    return;
}
try {
    $this->syncInventory();
} finally {
    $lock->unlock();
}

// Blocking
$lock = $this->getLock('order_' . $orderId);
$lock->lockAndBlock();
try {
    $this->processOrder($orderId);
} finally {
    $lock->unlock();
}
```

---

## Logging & Diagnostics

```php
final public function log($message, $level = NULL, $file = NULL): void
final public function logException(Exception $e, $log = NULL): void
final public function debugLog($param1, $headers = NULL, $prefix = ''): void
final public function isDebug($isDebug = NULL): bool
final public function isDeveloperMode(): bool
final public function getRequestId(): string
```

Log level constants on `Plugin_Abstract`: `EMERG`, `ALERT`, `CRIT`, `ERR`, `WARN`, `NOTICE`, `INFO`, `DEBUG`.

### Diagnostics

Implement both methods so merchants and support can verify connectivity:

```php
public function hasConnectionConfig(): bool;
public function connectionDiagnostics(bool $super): array; // Throws Plugin_Exception on error
```

Return an array of human-readable status lines (never expose secrets). Test with `bin/mwrun <Plugin_Code> --diagnostics`.

---

## ShipStream Events (`respond*`)

1. Subscribe to topics in `etc/config.xml` under `default/plugin/{Vendor}_{Module}/events/{resource}/{event}`:

   ```xml
   <events>
       <order>
           <created>1</created>
           <status_change>1</status_change>
       </order>
   </events>
   ```

2. Implement `respond{Resource}{Event}(Varien_Object $data)` using PascalCase across `:` and `_`:
   - `order:created` -> `respondOrderCreated(Varien_Object $data)`
   - `order:status_change` -> `respondOrderStatusChange(Varien_Object $data)`
   - `shipment:packed` -> `respondShipmentPacked(Varien_Object $data)`
   - `inventory:advertised_changed` -> `respondInventoryAdvertisedChanged(Varien_Object $data)`

`$data->getEventTimestamp()` contains the event timestamp. See [ShipStream Webhook Topics](https://docs.shipstream.io/ref/topics.html) for all available topics and payloads.

---

## Third-Party Webhooks & Callbacks

### Webhooks

Requires `<info><webhooks><enabled>1</enabled></webhooks></info>` in `etc/plugin.xml`.

- `$this->getWebhookUrl(?string $method = NULL): string` — Generates the public webhook endpoint URL.
- `verifyWebhook($query, $headers, $data): bool` — Authenticate the request (e.g., HMAC check using `hash_equals()`). Return `false` to reject with HTTP 403.
- `handleWebhook($query, $headers, $data): bool` — Process or enqueue (`addEvent()`) the payload. Return `true` for HTTP 200.
- `$this->yieldWebhook(): void` — Flush HTTP 200 early if needed (prefer `addEvent()` instead).

Note: HTTP header keys in `$headers` are uppercase with underscores and no `HTTP_` prefix (e.g., `X_SHOPIFY_HMAC_SHA256`).

### Remote Callbacks

Requires `<info><callbacks><enabled>1</enabled></callbacks></info>` and `<routes><routeName>pluginMethod</routeName></routes>` in `etc/plugin.xml`.

- `$this->getCallbackUrl(?string $method): string` — Generates the callback URL (pass `NULL` to get a URL containing a `{{method}}` placeholder).
- Your callback method receives `($query, $headers, $data)` and returns a response string (or array/object, which is JSON-encoded) or `false` to fail with HTTP 409.

---

## OAuth, Registration, & EULA

### OAuth

Enable with `<info><oauth><enabled>1</enabled><required_config>field1,field2</required_config></oauth></info>` in `etc/plugin.xml` and a `use_oauth` config field.

| Method | Purpose |
| --- | --- |
| `isOauthEnabled(): bool` | Default: `info/oauth/enabled && getConfig('use_oauth')`. |
| `oauthValidateConfig(): void` | Validate config before showing connect button; throw `Plugin_Exception` on invalid config. |
| `oauthGetConnectUrl($redirectUrl = NULL): string` | Return third-party authorization URL. |
| `oauthGetConnectButton($connectParams = []): string` | Return HTML for the Connect button. |
| `oauthHandleRedirect($request): void` | Exchange authorization code for tokens and persist via `oauthSetTokenData()`. |
| `oauthDisconnect($params = []): void` | Revoke/clear tokens (`oauthSetTokenData(NULL)`). |
| `oauthSupportsPostDisconnect(): bool` | Return `true` to use a CSRF-protected `POST` disconnect button in WMS (recommended for new plugins). |
| `oauthTest(): array` | Verify the token works and return status lines. |
| `oauthIsConnected(): bool` | Default: `(bool) $this->oauthGetTokenData()`. |
| `oauthReadyToConnect(): bool` | Return `false` to hide the connect button when not applicable. |
| `oauthGetRedirectUrl($area = NULL, $bypassGateway = FALSE): string` (`final`) | Redirect URI to pass to the OAuth provider. |
| `oauthGetStateData(array $stateData): string` (`final`) | Generate CSRF-protected Base64URL state parameter with stored nonce. |
| `oauthDecodeStateData(string $data): array` (`final`) | Verify nonce and decode state parameter. |
| `oauthSetTokenData($accessToken, ?string $ifEquals = NULL)` (`final`) | Persist token in state (supports CAS `$ifEquals`). |
| `oauthGetTokenData()` (`final`) | Read token (cached in memory; call `oauthForgetTokenData()` before re-reading if another process may have rotated it). |

Test locally in your browser at `<middleware/system/base_url>oauth.php?plugin=<Plugin_Code>`.

### Registration & EULA

- **Registration**: Enable `<info><registration><enabled>1</enabled><class>...</class></registration></info>` and implement `handleRegistrationRequest(array $payload): array`, using `register()`, `unregister()`, `isRegistrationEnabled()`, `isRegistrationComplete()`.
- **EULA**: Add `<info><eula_description_html>...</eula_description_html></info>`; checked by `isEulaAcceptanceRequired()`.

---

## Helper Methods & WMS Traits

### Built-in Helpers on `Plugin_Abstract`

- `getConfig(string $path): ?string` — Read subscription/global config.
- `getPluginInfo(string $path): null|string|array` — Read `etc/plugin.xml` nodes.
- `getTimeZone(): DateTimeZone` — Merchant's configured timezone.
- `getWarehouseName(int $id): ?string` — Warehouse name by ID (cached 1 hour).
- `getWarehouseTimeZone(int $warehouseId): DateTimeZone` — Warehouse timezone.
- `getWarehouseAddress(int $warehouseId): array` — Warehouse origin address (`street`, `city`, `region`, `country`, `postcode`). Configure under `default/warehouse/id-{id}/address` in `app/etc/local.xml` for middleware.
- `getBaseExternalUrl(bool $skipTest = FALSE): string` — Public base URL **without** trailing slash.
- `get3PLName(): string`, `getMerchantName(): string`, `getAppTitle(): string`.
- `getScacByManifestCode(string $manifestCode): ?string`.
- `applyScript($snippet, $arguments, $returnArg, $returnAsObjects = FALSE)` / `applyScriptForOrder($snippet, $newOrderData, $arguments, &$output = NULL)` — Sandboxed JS transforms in WMS (pass-through in middleware).
- `getEventDataPcdTypes(?string $method, array $data): array` — Declare personal customer data fields for GDPR/PCD redaction using `PCD_TYPE_*` constants.

### Production-Only WMS Helpers & Traits

These exist in ShipStream WMS (stubs in middleware):
- **EDI**: `getMessage()`, `getOrderMessages()`, `getDeliveryMessages()`, `createDocument()`, `queueIngestMessage()`, `ingestMessage()`, `ingestPurchaseOrderMessage()`, `ingestAsnMessage()`, `queueGenerateOrderAck()`, `generateOrderAck()`, `emitDocument()`, `getIntegrationSubscription()`, `Plugin_IngestResult`.
- **Shipping / SSCC**: `canGenerateSSCCLabel()`, `generateSSCCLabels()`, `mergeDocuments()`, `getCarrierServiceLevelCodes()`, `getCarrierRouting()`, `getShippingMethodsByScac()`, `hasShippingAccount()`, `getShippingAccount()`.
- **WMS Traits** (available in WMS `app/code/community/Plugin/Trait/`): `Plugin_Trait_HasCountries`, `Plugin_Trait_HasCurrencies`, `Plugin_Trait_HasRetailers`.
