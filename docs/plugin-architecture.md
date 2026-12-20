# Plugin Architecture & Configuration Reference

This document describes the file layout, XML configuration schemas, and conventions for ShipStream Merchant Plugins.

## Directory Skeleton

A plugin lives under `app/code/community/{Vendor}/{Module}/` and is registered via `app/etc/modules/{Vendor}_{Module}.xml`:

```text
app/
├── code/community/{Vendor}/{Module}/
│   ├── etc/
│   │   ├── config.xml      # Module version, default config values, subscribed ShipStream events
│   │   ├── plugin.xml      # Plugin metadata, subscription UI fields, actions, routes, crontab
│   │   └── system.xml      # (Optional) Global admin-only settings shared across all subscriptions
│   ├── Source/             # (Optional) Select/multiselect option providers (Plugin_Source_Interface)
│   ├── Test/               # (Optional) PHPUnit tests extending Plugin_Test_Case
│   └── Plugin.php          # Main class: {Vendor}_{Module}_Plugin extends Plugin_Abstract
└── etc/modules/
    └── {Vendor}_{Module}.xml
```

Additional classes inside `{Vendor}/{Module}/` are autoloaded using underscore-to-path mapping (e.g., `Acme_Store_Helper_Mapper` -> `app/code/community/Acme/Store/Helper/Mapper.php`).

### Using `modman`

Keep your plugin in its own git repository with a `modman` file in its root:

```text
code                   app/code/community/Acme/Store/
Acme_Store.xml         app/etc/modules/
```

Deploy or refresh symlinks after editing `modman`:

```bash
bin/modman deploy-all
```

### Module Registration (`app/etc/modules/{Vendor}_{Module}.xml`)

Required by ShipStream WMS (and used by `bin/mwrun --list-plugins`):

```xml
<?xml version="1.0"?>
<config>
    <modules>
        <Acme_Store>
            <codePool>community</codePool>
            <active>true</active>
        </Acme_Store>
    </modules>
</config>
```

### Plugin Class (`Plugin.php`)

```php
<?php

class Acme_Store_Plugin extends Plugin_Abstract
{
    public function hasConnectionConfig(): bool
    {
        return (bool) $this->getConfig('api_key');
    }

    public function connectionDiagnostics(bool $super): array
    {
        return ['Store URL: ' . $this->getConfig('store_url')];
    }
}
```

## Subscriptions & Multi-Tenancy

In ShipStream WMS, a plugin runs in the context of a **Subscription** belonging to a single merchant (`website_id`). A single merchant may install **multiple subscriptions** of the same plugin (for example, one per storefront or brand).

- Configuration (`getConfig()`) and state (`getState()`/`setState()`) are isolated per subscription.
- Cache (`loadCache()`/`saveCache()`) is isolated per subscription.
- Never store per-subscription mutable data in `static` class properties across calls.

---

## `etc/config.xml`

Defines the module version, default configuration values, and subscribed ShipStream event topics.

```xml
<?xml version="1.0"?>
<config>
    <modules>
        <Acme_Store>
            <version>1.0.0</version>
        </Acme_Store>
    </modules>
    <default>
        <plugin>
            <Acme_Store>
                <store_url/>
                <api_key backend_model="adminhtml/system_config_backend_encrypted"/>
                <sync_inventory>1</sync_inventory>
                <events>
                    <order>
                        <created>1</created>
                        <status_change>1</status_change>
                    </order>
                    <inventory>
                        <advertised_changed>1</advertised_changed>
                    </inventory>
                </events>
            </Acme_Store>
        </plugin>
    </default>
</config>
```

### Local Overrides (`app/etc/local.xml`)

In middleware, `app/etc/local.xml` merges over `etc/config.xml`. Override any plugin config value under `default/plugin/{Vendor}_{Module}/`:

```xml
<config>
    <default>
        <plugin>
            <Acme_Store>
                <store_url>https://sandbox.example.com</store_url>
                <api_key>test-secret-key</api_key>
            </Acme_Store>
        </plugin>
    </default>
</config>
```

---

## `etc/plugin.xml`

Defines plugin metadata, feature flags, subscription form fields, manual UI actions, callback routes, and cron schedules.

Root structure: `<plugin><{Vendor}_{Module}>...</{Vendor}_{Module}></plugin>`.

### `<info>`

```xml
<info>
    <name>Acme Store</name>
    <author>Acme Corp</author>
    <license>
        <name>OSL 3.0</name>
        <url>https://opensource.org/licenses/OSL-3.0</url>
    </license>
    <homepage>https://github.com/acme/shipstream-plugin-store</homepage>
    <description><![CDATA[
        Syncs orders, shipments, and advertised inventory with Acme Store.
    ]]></description>

    <!-- Feature flags -->
    <webhooks>
        <enabled>1</enabled>
    </webhooks>
    <callbacks>
        <enabled>1</enabled>
    </callbacks>
    <oauth>
        <enabled>1</enabled>
        <required_config>store_url</required_config>
    </oauth>
    <!-- Optional: custom registration workflow -->
    <registration>
        <enabled>1</enabled>
        <class>Acme_Store_Registration</class>
    </registration>
    <!-- Optional: require EULA acceptance before activation -->
    <eula_description_html><![CDATA[<p>Terms of service...</p>]]></eula_description_html>
    <!-- Optional: comma-separated config fields exposed to shipping accounts -->
    <carrier_config>account_number,meter_number</carrier_config>
</info>
```

Access any value under `{Vendor}_{Module}/` with `$this->getPluginInfo('info/name')`.

### `<config>` (Subscription Form Fields)

Each child node under `<config>` maps to a config key in `etc/config.xml` (read via `$this->getConfig('<field_name>')`).

```xml
<config>
    <store_url>
        <label>Store URL</label>
        <type>url</type>
        <required>1</required>
        <sort_order>10</sort_order>
        <comment>Base URL of the store (https://...).</comment>
    </store_url>
    <api_key>
        <label>API Key</label>
        <type>obscure</type>
        <sort_order>20</sort_order>
        <comment>Stored encrypted at rest in ShipStream WMS.</comment>
    </api_key>
    <sync_inventory>
        <label>Sync Inventory</label>
        <type>select</type>
        <source>Plugin_Source_Yesno</source>
        <sort_order>30</sort_order>
    </sync_inventory>
    <order_statuses>
        <label>Order Statuses to Import</label>
        <type>multiselect</type>
        <source><![CDATA[[{"value":"paid","label":"Paid"},{"value":"pending","label":"Pending"}]]]></source>
        <can_be_empty>1</can_be_empty>
        <sort_order>40</sort_order>
        <depends>
            <sync_inventory>1</sync_inventory>
        </depends>
    </order_statuses>
    <order_transform_script>
        <label>Order Transform Script</label>
        <type>script</type>
        <sort_order>50</sort_order>
    </order_transform_script>
</config>
```

#### Supported `<type>` values

| Type | Rendering / Behavior |
| --- | --- |
| `text`, `url`, `email`, `tel`, `date`, `time` | Standard HTML5 `<input>` elements (`url` enforces `https?://.*`). |
| `password` | Masked `<input type="password">` stored in plaintext. |
| `obscure` | Masked `<input type="password">` displaying `******` when set; **automatically encrypted at rest** in WMS subscription storage and redacted from archived HTTP exchanges. |
| `textarea` | Multi-line text input. |
| `select` | Single-select dropdown populated from `<source>` (either a class implementing `Plugin_Source_Interface` or a JSON array of `{"value": ..., "label": ...}`). |
| `multiselect` | Multi-select dropdown stored as a JSON array string. Supports `<can_be_empty>`, `<placeholder>`, `<required>`. |
| `script` / `ace` | Code editor (Ace) for JavaScript transform scripts passed to `applyScript()` / `applyScriptForOrder()`. |
| `custom` | Custom HTML rendered by `<class>` implementing `Plugin_Custom_Interface::render(Plugin_Abstract $plugin)`. |

#### Supported field attributes / child nodes

| Node | Purpose |
| --- | --- |
| `<label>` | Field label shown in UI. |
| `<sort_order>` | Ascending numeric display order. |
| `<required>` | Set to `1` to add `required-entry` validation. |
| `<cssClass>` | Extra CSS classes on the input element. |
| `<comment>` | Help text (supports HTML via CDATA) OR `<comment><model>Class_Name</model></comment>` where `Class_Name` implements `Plugin_Custom_Interface`. |
| `<depends>` | Client-side visibility dependency: `<depends><other_field>1</other_field></depends>` (supports `separator=","` attribute for multiple values). |
| `<ifconfig>` / `<unlessconfig>` | Server-side conditional visibility based on `$plugin->getConfig($path)`. |
| `<test>` | Server-side conditional visibility calling `$plugin->{$methodName}()` (returns bool). |
| `<require_super_admin>` | Set to `1` to restrict the field to ShipStream super admins. |

#### Source Models (`Plugin_Source_Interface`)

```php
<?php

class Acme_Store_Source_Status implements Plugin_Source_Interface
{
    public function getOptions(Plugin_Abstract $plugin): array
    {
        return [
            ['value' => 'paid', 'label' => 'Paid'],
            ['value' => 'authorized', 'label' => 'Authorized'],
        ];
    }
}
```

`Plugin_Source_Yesno` is built in and provides `0 => No`, `1 => Yes`.

### `<actions>` (Manual UI Actions)

Each child node name is a public zero-argument method on your `Plugin` class:

```xml
<actions>
    <syncOrders>
        <label>Sync Orders Now</label>
        <comment>Immediately poll for new orders.</comment>
        <if>hasConnectionConfig</if>
        <!-- Optional: <if2>, <unless>, <require_super_admin>1</require_super_admin> -->
    </syncOrders>
</actions>
```

Condition nodes (`<if>`, `<if2>`, `<unless>`) reference methods on your `Plugin` class. If a condition method does not exist, the action is hidden.

### `<routes>` (Third-Party Remote Callbacks)

Maps a public route name (passed to `$this->getCallbackUrl($route)`) to a method on your `Plugin` class. Requires `<info><callbacks><enabled>1</enabled></callbacks></info>`.

```xml
<routes>
    <inventoryCheck>handleInventoryCallback</inventoryCheck>
</routes>
```

### `<crontab>` (Scheduled Tasks)

Available schedules (fixed in ShipStream WMS):

| Schedule Node | Cron Expression |
| --- | --- |
| `every_five_minutes` | `*/5 * * * *` |
| `every_ten_minutes` | `*/10 * * * *` |
| `every_one_hour` | `0 * * * *` |
| `every_day_midnight` | `0 0 * * *` |
| `every_day_morning` | `30 6 * * *` |
| `every_day_evening` | `3 19 * * *` |

```xml
<crontab>
    <every_ten_minutes>
        <sync_orders>cronSyncOrders</sync_orders>
    </every_ten_minutes>
    <every_one_hour>
        <sync_inventory>cronSyncInventory</sync_inventory>
    </every_one_hour>
</crontab>
```

Test any schedule locally with:

```bash
bin/mwrun Acme_Store --crontab every_ten_minutes
```

---

## `etc/system.xml` (Global Admin Settings)

Optional. Defines system-wide settings shared by all subscriptions (e.g., OAuth 2.0 App Client ID & Secret). Values live under `default/plugin/{Vendor}_{Module}/` in `etc/config.xml` and are read with `$this->getConfig('<field_name>')` (subscription-level settings override global settings if both share a name).

```xml
<?xml version="1.0"?>
<config>
    <sections>
        <plugin>
            <groups>
                <Acme_Store translate="label" module="plugin">
                    <label>Acme Store</label>
                    <sort_order>900</sort_order>
                    <show_in_default>1</show_in_default>
                    <fields>
                        <oauth_client_id translate="label" module="plugin">
                            <label>OAuth Client ID</label>
                            <frontend_type>text</frontend_type>
                            <sort_order>10</sort_order>
                            <show_in_default>1</show_in_default>
                        </oauth_client_id>
                        <oauth_client_secret translate="label" module="plugin">
                            <label>OAuth Client Secret</label>
                            <frontend_type>obscure</frontend_type>
                            <backend_model>adminhtml/system_config_backend_encrypted</backend_model>
                            <sort_order>20</sort_order>
                            <show_in_default>1</show_in_default>
                        </oauth_client_secret>
                    </fields>
                </Acme_Store>
            </groups>
        </plugin>
    </sections>
</config>
```

For encrypted fields in `system.xml`, set `<backend_model>adminhtml/system_config_backend_encrypted</backend_model>` in `system.xml` AND `backend_model="adminhtml/system_config_backend_encrypted"` on the default node in `config.xml`.

Common `system.xml` source models:
- `adminhtml/system_config_source_yesno`
- `adminhtml/system_config_source_enabledisable`
- `adminhtml/system_config_source_notoptreq`
- `adminhtml/system_config_source_locale_country`

## Composer Dependencies

Plugins deployed to ShipStream WMS cannot bundle their own `vendor/` directory; they share ShipStream WMS's installed Composer packages (including `guzzlehttp/guzzle`, `caseyamcl/guzzle_retry_middleware`, `firebase/php-jwt`, `monolog/monolog`, `symfony/yaml`, etc.). Contact ShipStream if your plugin requires a new Composer package.
