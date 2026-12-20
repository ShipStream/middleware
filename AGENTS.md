# AGENTS.md

Guidance for AI coding agents and developers building ShipStream Merchant Plugins using this middleware repository.

## What This Repo Is

`shipstream/middleware` is a lightweight local runtime and SDK that mirrors ShipStream WMS's production plugin subsystem (`Plugin_Abstract`, `Plugin_Interface`, `Plugin_Exception`, `Plugin_Lock`, `Plugin_IngestResult`, `Plugin_Test_Case`). Plugins built here drop directly into ShipStream WMS (`app/code/community/{Vendor}/{Module}/`).

- **Target PHP version**: PHP 8.4 (matches ShipStream WMS).
- **Documentation index**:
  - [README.md](README.md) — Setup, Docker workflow, CLI reference, and middleware-vs-WMS parity table.
  - [docs/plugin-architecture.md](docs/plugin-architecture.md) — Plugin file layout, `config.xml`, `plugin.xml`, `system.xml`, and `modman`.
  - [docs/plugin-api-reference.md](docs/plugin-api-reference.md) — Exact method signatures and contracts for `Plugin_Abstract`, `Plugin_Exception`, `Plugin_Lock`, events, webhooks, OAuth, and queues.
  - [docs/testing.md](docs/testing.md) — Writing PHPUnit tests with `Plugin_Test_Case` and local integration testing.

## Directory Layout

- `app/bootstrap.php` — `Middleware` runtime class and WMS-only stub types.
- `app/etc/local.xml` — Local environment config (copied from `app/etc/local.sample.xml`, gitignored).
- `app/code/community/` — Installed plugins (typically symlinked from `.modman/` via `bin/modman`).
- `app/etc/modules/` — Module registration XML files (`{Vendor}_{Module}.xml`).
- `lib/Plugin/` — Plugin SDK classes (`Abstract.php`, `Interface.php`, `Exception.php`, `Lock.php`, `IngestResult.php`, `ResponseFormatter.php`, `Source/`, `Custom/`, `Test/`).
- `pub/` — HTTP entrypoints (`respond.php`, `webhook.php`, `callback.php`, `oauth.php`, `magento2.php`, `hello.php`).
- `bin/` — CLI wrappers (`mwrun`, `mwcron`, `update`, `modman`).
- `run.php` — CLI dispatcher invoked by `bin/mwrun`.
- `tests/` — PHPUnit bootstrap and middleware self-tests.

## Critical Invariants (Do Not Violate)

1. **Throw only `Plugin_Exception` from plugin methods.** Catch third-party/system exceptions internally and re-throw as `new Plugin_Exception($userSafeMessage, $code, $previous)`. Exception messages may be shown directly to merchants in the WMS UI—never include secrets or stack traces.
2. **Use `$this->getHttpClient(['base_uri' => ...])` for all outbound HTTP.** Do not instantiate `GuzzleHttp\Client` directly or use `curl_*`/`file_get_contents()` for remote APIs. `getHttpClient()` wires retry middleware, `User-Agent`, `X-ShipStream-RequestId`, debug logging, and (in production) exchange archiving.
3. **`Plugin_Abstract` helper methods are `final`.** Never try to override `call()`, `getConfig()`, `getState()`, `setState()`, `addEvent()`, `callEvent()`, `getHttpClient()`, `getLock()`, `loadCache()`, `saveCache()`, etc. In unit tests, use `Plugin_Test_Case` (which uses `dg/bypass-finals`).
4. **Queue callbacks receive `Varien_Object`, not `array`.** Both `$this->addEvent('myEvent', $array)` and `$this->callEvent('myEvent', $array)` invoke `$this->myEvent(new Varien_Object($array))`.
5. **Event topic-to-method naming uses PascalCase across `:` and `_`.** Example: `order:created` -> `respondOrderCreated(Varien_Object $data)`, `order:status_change` -> `respondOrderStatusChange(Varien_Object $data)`, `inventory:advertised_changed` -> `respondInventoryAdvertisedChanged(Varien_Object $data)`.
6. **`Plugin_Lock::lock()` returns `bool`; `isLocked()` does not exist.** Use `if ( ! $lock->lock()) { return; }` for non-blocking locks, or `$lock->lockAndBlock()` for blocking locks, and always release in a `finally` block (`$lock->unlock()`).
7. **`loadCache()` returns `FALSE` on cache miss and stores JSON.** Only cache JSON-serializable values. Check `$data === FALSE` (or `! $data` when falsy values are not cached). Never treat cache as durable storage.
8. **`setState($key, NULL)` deletes the key.** State is namespaced per subscription in WMS. Do not store unbounded per-order keys in state.
9. **Subscriptions are multi-tenant.** A single merchant can install multiple subscriptions of the same plugin (e.g., multiple storefronts). Never assume one subscription per merchant or share static mutable state across subscriptions.
10. **Sensitive config fields use `<type>obscure</type>` in `plugin.xml`.** In WMS, `obscure` fields are automatically encrypted at rest and redacted from archived HTTP exchanges.

## Common Commands

```bash
# Install / update Composer dependencies (Docker)
bin/update

# Run PHPUnit tests (local PHP or inside Docker)
vendor/bin/phpunit
docker compose run --rm cli vendor/bin/phpunit

# List detected plugins and actions
bin/mwrun --list-plugins
bin/mwrun <Plugin_Code> --list-actions

# Run a plugin method or cron schedule
bin/mwrun <Plugin_Code> <methodName> [--debug]
bin/mwrun <Plugin_Code> --crontab every_ten_minutes [--debug]

# Diagnostics & URLs
bin/mwrun <Plugin_Code> --diagnostics
bin/mwrun <Plugin_Code> --respond-url
bin/mwrun <Plugin_Code> --webhook-url
bin/mwrun <Plugin_Code> --callback-url <routeName>
```
