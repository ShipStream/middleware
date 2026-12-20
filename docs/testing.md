# Testing Plugins

ShipStream Middleware supports both fast, isolated **PHPUnit unit tests** (using the same `Plugin_Test_Case` base class as ShipStream WMS) and **live integration testing** against a ShipStream instance.

## Unit Testing with `Plugin_Test_Case`

`Plugin_Abstract`'s I/O methods (`getConfig`, `call`, `getState`, `setState`, `log`, `logException`, `getAppTitle`) are `final`. `Plugin_Test_Case` uses `dg/bypass-finals` (enabled in `tests/bootstrap.php`) so PHPUnit can mock them cleanly without a database or live ShipStream server.

### Running Tests

```bash
# Inside Docker
docker compose run --rm cli vendor/bin/phpunit

# Or with local PHP 8.4+
vendor/bin/phpunit
```

PHPUnit automatically discovers `*Test.php` files in `tests/` and `app/code/community/`.

### Writing a Plugin Test

Place tests under `app/code/community/{Vendor}/{Module}/Test/` (named `*Test.php`):

```php
<?php

class Acme_Store_Test_OrderSyncTest extends Plugin_Test_Case
{
    public function testSyncOrderImportsNewOrder(): void
    {
        $plugin = $this->createPluginMock(
            Acme_Store_Plugin::class,
            [
                'store_url' => 'https://store.example.com',
                'api_key' => 'test-key',
            ],
            ['getTimeZone'] // Optional extra methods to mock
        );
        $plugin->method('getTimeZone')->willReturn(new DateTimeZone('UTC'));

        // Seed in-memory state (mirrors plugin_state JSON + CAS + NULL-delete semantics)
        $this->seedState(['last_order_id' => 100]);

        // Queue expected $this->call() invocations in order
        $this->expectCall('order.create', NULL, '100000123');

        // Invoke your plugin method
        $plugin->importOrderEvent(new Varien_Object([
            'order_id' => 101,
            'sku' => 'WIDGET-1',
            'qty' => 2,
        ]));

        $this->assertSame(101, $plugin->getState('last_order_id'));
    }
}
```

### `Plugin_Test_Case` Helpers

| Helper | Description |
| --- | --- |
| `createPluginMock(string $class, array $config = [], array $extraMethods = [])` | Creates a partial mock with `getConfig`, `call`, `getState`, `setState`, `log`, `logException`, and `getAppTitle` pre-wired. |
| `expectCall(string $method, ?array $args, mixed $response)` | Queues an expected `$this->call()` invocation. Pass `NULL` for `$args` to skip argument matching, or a callable for `$response` to compute it dynamically. Any unconsumed calls fail the test in `tearDown()`. |
| `seedState(array $data)` | Pre-populates the in-memory state store (JSON-encoded, supports `$ifEquals` CAS and deletes on `NULL`). |
| `loadFixtureJson(string $path): object` | Loads and JSON-decodes a fixture file (`JSON_THROW_ON_ERROR`). |

---

## Local Integration Testing

### 1. Run Actions & Diagnostics

```bash
# List declared actions and invokable methods
bin/mwrun Acme_Store --list-actions

# Run connection diagnostics
bin/mwrun Acme_Store --diagnostics --debug

# Run any public zero-argument method
bin/mwrun Acme_Store syncOrders --debug
```

### 2. Test Cron Schedules

```bash
bin/mwrun Acme_Store --crontab every_ten_minutes --debug
```

### 3. Test ShipStream Event Handlers (`respond*`)

Start the web server and send a simulated event payload directly with `curl`:

```bash
docker compose up -d nginx php-fpm

curl -X POST \
  -H 'Content-Type: application/json' \
  --data '{"topic":"order:created","message":{"unique_id":"100000001"}}' \
  -D - "$(bin/mwrun Acme_Store --respond-url)"
```

Inspect `logs/webhooks.log` and `logs/main.log` to verify handling.

For live events from a remote ShipStream instance:

1. Start an HTTPS tunnel (`ngrok http 80` or `ssh -R 80:localhost:80 nokey@localhost.run`).
2. Update `default/middleware/system/base_url` in `app/etc/local.xml` to your tunnel URL.
3. Run `bin/mwrun Acme_Store --setup-webhook`.

### 4. Test Third-Party Webhooks & Callbacks

```bash
# Get the local/tunnel webhook URL
bin/mwrun Acme_Store --webhook-url

# Get a callback URL for a route defined in plugin.xml <routes>
bin/mwrun Acme_Store --callback-url inventoryCheck
```

### 5. Test OAuth Flows

Open `<middleware/system/base_url>oauth.php?plugin=Acme_Store` in a browser to exercise `oauthValidateConfig()`, `oauthGetConnectButton()`, `oauthHandleRedirect()`, `oauthTest()`, and `oauthDisconnect()`.

### 6. Inspect Logs

| Log File | Contents |
| --- | --- |
| `logs/main.log` | General plugin logs (`$this->log()`). |
| `logs/http_client.log` | Outbound Guzzle HTTP requests, responses, and durations (debug mode). |
| `logs/requests.log` | Outbound ShipStream JSON-RPC API requests and responses (debug mode). |
| `logs/webhooks.log` | Incoming ShipStream event webhook payloads. |
| `logs/errors.log` | Errors logged via `reportError()` and `resolveError()`. |
| `logs/php_errors.log` | PHP-FPM runtime errors. |
| `logs/cron.log` | Output from `bin/mwcron`. |
