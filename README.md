# ShipStream Merchant Plugin Middleware

A lightweight local runtime and SDK for developing and testing [ShipStream WMS](https://docs.shipstream.io) Merchant Plugins without running a full ShipStream WMS installation. It can also be used as a standalone integration runner between third-party systems and ShipStream.

Plugins built against `Plugin_Abstract` in this repository run identically when deployed into ShipStream WMS as native Merchant Plugin Subscriptions.

## Documentation

| Document | Purpose |
| --- | --- |
| [README.md](README.md) (this file) | Setup, Docker environment, CLI commands, and middleware-vs-WMS parity |
| [docs/plugin-architecture.md](docs/plugin-architecture.md) | Plugin skeleton, `modman`, `config.xml`, `plugin.xml`, and `system.xml` |
| [docs/plugin-api-reference.md](docs/plugin-api-reference.md) | Complete `Plugin_Abstract`, `Plugin_Exception`, `Plugin_Lock`, event, webhook, callback, and OAuth reference |
| [docs/testing.md](docs/testing.md) | Unit testing with `Plugin_Test_Case` and local integration testing |
| [AGENTS.md](AGENTS.md) | Concise invariants and quick reference for AI coding agents |
| [ShipStream Merchant API Docs](https://docs.shipstream.io) | External reference for JSON-RPC API methods and webhook topics |

## Middleware vs. ShipStream WMS Parity

| Capability | Middleware (Local Dev) | ShipStream WMS (Production) |
| --- | --- | --- |
| PHP runtime | PHP 8.4 (`php:8.4-fpm`) | PHP 8.4 (`php:8.4-apache`) |
| ShipStream API (`$this->call()`) | Synchronous JSON-RPC over HTTP(S) | Direct in-process API handler call |
| Config (`getConfig()`) | `etc/config.xml` overlaid by `app/etc/local.xml` | `etc/config.xml` + Admin/Subscription DB config (`obscure` encrypted) |
| State (`getState()` / `setState()`) | Persisted in ShipStream via `state.get` / `state.set` | Persisted in `plugin_state` table, namespaced per subscription |
| Cache (`loadCache()` / `saveCache()`) | JSON files in `tmp/` (`FALSE` on miss) | Redis/file cache (`FALSE` on miss) |
| Job Queue (`addEvent()` / `callEvent()`) | Runs in-process at end of request (`callEvent` runs immediately) | Persisted in `plugin_queue` with automatic backoff retries & UI retry |
| Error Reporting (`reportError()` / `resolveError()`) | Logs to `logs/errors.log` | Persisted in `plugin_error` grid with merchant email notifications |
| ShipStream Events (`respond*`) | Delivered via ShipStream Webhook to `pub/respond.php` | Dispatched directly from WMS event observers to `plugin_queue` |
| Third-party Webhooks & Callbacks | `pub/webhook.php` and `pub/callback.php` | `/webhook/{secret_key}` and `/callback/{method}/{secret_key}/` |
| Filter Scripts (`applyScript*`) | Pass-through stub (returns input unchanged) | Sandboxed V8 JavaScript execution (`ext-v8js`) |
| EDI & Carrier Shipping Accounts | Stubs (throw `Not implemented in middleware.`) | Full WMS EDI & Carrier integration |

## Requirements

- [Docker](https://docs.docker.com/get-docker/) and Docker Compose v2 (`docker compose`).
  - **Windows**: Use [WSL2](https://learn.microsoft.com/en-us/windows/wsl/install) with Docker Desktop.
  - **macOS**: Use Docker Desktop for Mac.
- A publicly accessible HTTPS URL (e.g., [ngrok](https://ngrok.com), [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/), or [localhost.run](https://localhost.run)) if your plugin receives ShipStream events, third-party webhooks, callbacks, or OAuth redirects.

## Installation

### 1. Clone and install dependencies

```bash
git clone https://github.com/shipstream/middleware.git
cd middleware
chmod go+rwX tmp logs
bin/update
```

### 2. Configure ShipStream API credentials

```bash
cp app/etc/local.sample.xml app/etc/local.xml
chmod 666 app/etc/local.xml
bin/mwrun --setup-api
```

`--setup-api` validates your ShipStream URL and Merchant API credentials and writes them to `app/etc/local.xml`:

```xml
<?xml version="1.0"?>
<config>
    <default>
        <middleware>
            <system>
                <base_url>http://localhost/</base_url>
                <app_title>ShipStream Middleware</app_title>
                <log>main.log</log>
                <timezone>America/New_York</timezone>
            </system>
            <api>
                <base_url>https://example.shipstream.app/api/jsonrpc/</base_url>
                <login>{your_api_username}</login>
                <password>{your_api_password}</password>
                <secret_key></secret_key>
            </api>
        </middleware>
    </default>
</config>
```

### 3. Install a plugin (example: `ShipStream_Test`)

Use `bin/modman` to symlink plugins from `.modman/` into `app/` so each plugin keeps its own git repository:

```bash
bin/modman init
bin/modman clone https://github.com/shipstream/plugin-test.git
bin/mwrun --list-plugins
```

Expected output:

```text
                             Plugin Code                             Plugin Name
                             -----------                             -----------
                         ShipStream_Test                             Test Plugin
```

### 4. Verify your connection

```bash
bin/mwrun ShipStream_Test update_ip
```

### Environment Variables (`.env`)

Create a `.env` file in the repository root to customize Docker Compose behavior:

| Variable | Default | Description |
| --- | --- | --- |
| `DEBUG` | `0` | Set to `1` to enable HTTP client logging (`logs/http_client.log`), JSON-RPC logging (`logs/requests.log`), and verbose stack traces. |
| `HOST_PORT` | `80` | Local host port mapped to Nginx inside Docker. |

### Starting the Web Server & HTTPS Tunnel

Start Nginx and PHP-FPM when testing ShipStream events, third-party webhooks, callbacks, or OAuth:

```bash
docker compose up -d nginx php-fpm
```

Expose your local server with an HTTPS tunnel (matching `HOST_PORT` if changed from `80`):

```bash
ngrok http 80
# or:
ssh -R 80:localhost:80 nokey@localhost.run
```

Set the resulting HTTPS URL in `app/etc/local.xml` at `default/middleware/system/base_url`, then register a ShipStream webhook for your plugin's subscribed events:

```bash
bin/mwrun ShipStream_Test --setup-webhook
```

Whenever your tunnel URL changes, update `middleware/system/base_url` in `app/etc/local.xml` and re-run `bin/mwrun <Plugin_Code> --setup-webhook`.

## CLI Reference

### `bin/mwrun`

```text
bin/mwrun --list-plugins
bin/mwrun --setup-api

bin/mwrun <Plugin_Code> <method> [--debug]
bin/mwrun <Plugin_Code> --list-actions
bin/mwrun <Plugin_Code> --crontab <schedule> [--debug]
bin/mwrun <Plugin_Code> --diagnostics [--debug]
bin/mwrun <Plugin_Code> --setup-webhook
bin/mwrun <Plugin_Code> --respond-url
bin/mwrun <Plugin_Code> --webhook-url
bin/mwrun <Plugin_Code> --callback-url <routeName>
bin/mwrun <Plugin_Code> --listen
```

Debug mode can be enabled via `--debug` (in any position), `DEBUG=1 bin/mwrun ...`, or `DEBUG=1` in `.env`.

### `bin/mwcron`

Run the container's cron daemon for a plugin (executes schedules defined in `etc/plugin.xml` `<crontab>`):

```bash
bin/mwcron <Plugin_Code>
```

### `bin/update`

Install or update Composer dependencies using the official Composer Docker image:

```bash
bin/update          # composer install
bin/update update   # composer update
```

### Running Unit Tests

```bash
docker compose run --rm cli vendor/bin/phpunit
# or with local PHP 8.4+:
vendor/bin/phpunit
```

See [docs/testing.md](docs/testing.md) for how to write unit tests using `Plugin_Test_Case`.

## HTTP Endpoints (`pub/`)

| Endpoint | Purpose |
| --- | --- |
| `pub/hello.php` | Healthcheck (`Hello, I'm middleware.`) used by `--setup-webhook`. |
| `pub/respond.php?plugin=<Code>` | Receives ShipStream event webhooks and dispatches to `respond*()` methods. |
| `pub/webhook.php?plugin=<Code>&secret_key=<Key>` | Receives third-party webhooks (`verifyWebhook` -> `handleWebhook`). |
| `pub/callback.php?plugin=<Code>&method=<Route>&secret_key=<Key>` | Receives third-party remote callbacks mapped in `plugin.xml` `<routes>`. |
| `pub/oauth.php?plugin=<Code>` | Minimal OAuth connect/redirect/disconnect UI for local testing. |
| `pub/magento2.php?plugin=<Code>&action=<activate\|authenticate>` | Magento 2 OAuth 1.0a activation & identity link endpoints. |
