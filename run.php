<?php
if (PHP_SAPI !== 'cli' || ! isset($argv) || ! is_array($argv) || ! isset($argv[0])) {
    die("The file is designed to be used exclusively in the command line.\n");
}

$usage = "
Usage:

bin/mwrun {command}
  --list-plugins         List all plugins that are detected
  --setup-api            Setup API credentials

bin/mwrun <plugin> <method>|{command} [--debug]
  --list-actions         List all actions and invokable methods for the plugin
  --crontab <schedule>   Run all cron tasks for the given schedule (e.g. every_ten_minutes)
  --listen               Connect to Redis server for receiving ShipStream events
  --respond-url          Show url for receiving ShipStream events
  --webhook-url          Show url for receiving third-party webhooks
  --callback-url <name>  Show url for receiving callback requests
  --diagnostics          Show connection diagnostics
  --setup-webhook        Setup webhook for plugin
";

error_reporting(E_ALL);
ini_set('display_errors', '1');
require __DIR__ . '/app/bootstrap.php';

$debug = (bool) getenv('DEBUG');
$filteredArgv = [];
foreach ($argv as $arg) {
    if ($arg === '--debug') {
        $debug = TRUE;
        continue;
    }
    $filteredArgv[] = $arg;
}
$argv = $filteredArgv;
$argc = count($argv);

if ($argc <= 1) {
    die($usage);
}

try {
    if ($argv[1] === '--list-plugins') {
        require_once 'Varien/Simplexml/Element.php';
        printf("%40s%40s\n", 'Plugin Code', 'Plugin Name');
        printf("%40s%40s\n", '-----------', '-----------');
        foreach (glob(__DIR__ . '/app/etc/modules/*.xml') ?: [] as $file) {
            $moduleConfig = simplexml_load_file($file, 'Varien_Simplexml_Element'); /* @var $moduleConfig Varien_Simplexml_Element */
            if ( ! $moduleConfig || ! $moduleConfig->modules) {
                continue;
            }
            foreach ($moduleConfig->modules->children() as $module) {
                $pluginCode = $module->getName();
                if ((string) $module->active !== 'true') {
                    continue;
                }
                $pluginFile = __DIR__ . '/app/code/community/' . str_replace('_', '/', $pluginCode) . '/etc/plugin.xml';
                if (file_exists($pluginFile)) {
                    $pluginConfig = simplexml_load_file($pluginFile, 'Varien_Simplexml_Element'); /* @var $pluginConfig Varien_Simplexml_Element */
                    $pluginName = $pluginConfig ? (string) $pluginConfig->{$pluginCode}->info->name : $pluginCode;
                    printf("%40s%40s\n", $pluginCode, $pluginName);
                } else {
                    echo "$pluginFile not found for $pluginCode\n";
                }
            }
        }
        exit(0);
    } elseif ($argv[1] === '--setup-api') {
        $configFile = __DIR__ . '/app/etc/local.xml';
        if ( ! file_exists($configFile)) {
            echo "Config file $configFile not found. Copy app/etc/local.sample.xml to app/etc/local.xml first.\n";
            exit(1);
        }
        if ( ! is_writable($configFile)) {
            echo "Config file $configFile is not writable. Example: `chmod 666 app/etc/local.xml`\n";
            exit(1);
        }
        echo "What is your ShipStream instance base url?\n";
        $baseUrl = rtrim(trim((string) fgets(STDIN)), '/');
        $baseUrl = preg_replace('#/api/jsonrpc/?$#', '', $baseUrl);
        // Expected response: '{"error":{"code":-32600,"message":"Invalid Request","data":"No method specified."},"id":null}'
        try {
            $client = new \GuzzleHttp\Client(['base_uri' => $baseUrl . '/']);
            $response = $client->post('api/jsonrpc/');
            $data = json_decode($response->getBody()->getContents(), FALSE, 512, JSON_THROW_ON_ERROR);
            if ( ! isset($data->error->code) || $data->error->code !== -32600) {
                throw new Exception('Invalid response from ShipStream. Check that your base url is correct.');
            }
        } catch (Throwable $e) {
            echo "Failed to validate ShipStream base url: {$e->getMessage()}\n";
            exit(1);
        }
        echo "Please go to $baseUrl/admin/api_user/new/ to create a new Merchant API User if needed.\n";
        echo "What is your ShipStream API username?\n";
        $username = trim((string) fgets(STDIN));
        echo "What is your ShipStream API password?\n";
        $password = trim((string) fgets(STDIN));
        try {
            $response = $client->post('api/jsonrpc/', [
                'json' => [
                    'jsonrpc' => '2.0',
                    'method' => 'login',
                    'params' => [$username, $password],
                    'id' => 1,
                ],
            ]);
            $data = json_decode($response->getBody()->getContents(), TRUE, 512, JSON_THROW_ON_ERROR);
            if ( ! empty($data['error']['message'])) {
                throw new Exception('Failed to login to ShipStream: ' . $data['error']['message']);
            }
            if ( ! isset($data['result']) || ! $data['result']) {
                throw new Exception('Invalid response from ShipStream. Check that your username and password are correct.');
            }
        } catch (Throwable $e) {
            echo "Failed to login to ShipStream: {$e->getMessage()}\n";
            exit(1);
        }
        $xml = simplexml_load_file($configFile);
        $xml->default->middleware->api = $xml->default->middleware->api ?: new SimpleXMLElement('<api/>');
        $xml->default->middleware->api->base_url = "$baseUrl/api/jsonrpc/";
        $xml->default->middleware->api->login = $username;
        $xml->default->middleware->api->password = $password;
        if ( ! $xml->saveXML($configFile)) {
            echo "Could not write config file. Please check permissions.\n";
            echo "Intended contents of $configFile:\n";
            echo $xml->asXML();
            exit(1);
        }
        echo "API credentials saved to $configFile\n";
        exit(0);
    }

    if ($argc <= 2) {
        die($usage);
    }
    $plugin = trim(strval($argv[1]));
    $middleware = new Middleware($plugin, $debug);
    if (empty($argv[2])) {
        die($usage);
    }
    $method = trim(strval($argv[2]));

    if ($method === '--respond-url') {
        echo $middleware->getRespondUrl() . "\n";
        exit(0);
    } elseif ($method === '--webhook-url') {
        echo $middleware->getWebhookUrl() . "\n";
        exit(0);
    } elseif ($method === '--callback-url') {
        if (empty($argv[3])) {
            throw new Exception('Please specify the route name after "--callback-url"');
        }
        echo $middleware->getCallbackUrl($argv[3]) . "\n";
        exit(0);
    } elseif ($method === '--diagnostics') {
        printf("\nDiagnostic information for %s reported at %s\n", $plugin, date('c'));
        echo "---------------------------------------------------------------------------------\n";
        if ($middleware->hasConnection()) {
            echo "Connection is configured.\n";
        } else {
            echo "Connection is not configured.\n";
        }
        try {
            $result = $middleware->diagnostics();
            foreach ($result as $line) {
                echo "$line\n";
            }
        } catch (Plugin_Exception $e) {
            echo "Plugin Exception: {$e->getMessage()}\n";
        } catch (Throwable $e) {
            echo "Internal error!! This should not happen; all exceptions thrown by plugins must be instances of Plugin_Exception.\n";
            echo "$e\n";
        }
        echo "---------------------------------------------------------------------------------\n";
    } elseif ($method === '--listen') {
        while (TRUE) {
            $middleware->subscribe();
            echo "Reconnecting...\n";
            sleep(3);
        }
    } elseif ($method === '--list-actions') {
        $declaredActions = $middleware->getPluginInfo('actions');
        if (is_array($declaredActions) && ! empty($declaredActions)) {
            echo "Declared UI actions (plugin.xml):\n";
            foreach ($declaredActions as $actionMethod => $actionConfig) {
                $label = is_array($actionConfig) ? ($actionConfig['label'] ?? $actionMethod) : $actionMethod;
                $comment = is_array($actionConfig) ? ($actionConfig['comment'] ?? '') : '';
                echo "  $actionMethod ($label)\n";
                if ($comment) {
                    echo "    $comment\n";
                }
            }
            echo "\n";
        }
        echo "Invokable plugin methods:\n";
        $reflection = new ReflectionClass($plugin . '_Plugin');
        $baseMethods = array_map(
            fn(ReflectionMethod $m) => $m->name,
            (new ReflectionClass(Plugin_Abstract::class))->getMethods(ReflectionMethod::IS_PUBLIC)
        );
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $refMethod) {
            if (in_array($refMethod->name, $baseMethods, TRUE)) {
                continue;
            }
            if ($refMethod->getNumberOfRequiredParameters() > 0) {
                continue;
            }
            $doc = (string) $refMethod->getDocComment();
            $lines = array_filter(explode("\n", $doc), function ($line) {
                return ! preg_match('#^\s*(/\*\*|\*/|\* @.*|\*)\s*$#', $line);
            });
            echo "  {$refMethod->name}\n";
            if ($lines) {
                echo implode("\n", $lines) . "\n";
            }
        }
    } elseif ($method === '--crontab') {
        if (empty($argv[3])) {
            throw new Exception('Please specify a cron schedule after "--crontab" (e.g. every_five_minutes, every_ten_minutes, every_one_hour, every_day_midnight, every_day_morning, every_day_evening).');
        }
        $schedule = trim((string) $argv[3]);
        $executed = $middleware->runCrontab($schedule);
        if (empty($executed)) {
            echo "No cron tasks configured for schedule \"$schedule\".\n";
        }
    } elseif ($method === '--setup-webhook') {
        $configFile = __DIR__ . '/app/etc/local.xml';
        if ( ! file_exists($configFile)) {
            echo "Config file $configFile not found.\n";
            exit(1);
        }
        if ( ! is_writable($configFile)) {
            echo "Config file $configFile is not writable. Example: `chmod 666 app/etc/local.xml`\n";
            exit(1);
        }
        // Generate a secret key and create a webhook for the methods required by the plugin
        $topics = [];
        $eventsNode = $middleware->getConfig('plugin/' . $plugin . '/events', FALSE);
        if ($eventsNode) {
            foreach ($eventsNode->children() as $entityType => $event) {
                foreach ($event->children() as $eventName => $enabled) {
                    if ((string) $enabled) {
                        $topics[] = "$entityType:$eventName";
                    }
                }
            }
        }
        if (empty($topics)) {
            echo "No events are enabled for this plugin.\n";
            exit(1);
        }
        if ( ! $middleware->getConfig('middleware/api/base_url')) {
            echo "Connection is not configured. Please run bin/mwrun --setup-api\n";
            exit(1);
        }
        $secretKey = $middleware->getConfig('middleware/api/secret_key');
        if ( ! $secretKey) {
            $secretKey = bin2hex(random_bytes(16));
            $xml = simplexml_load_file($configFile);
            $xml->default->middleware->api->secret_key = $secretKey;
            if (file_put_contents($configFile, $xml->asXML())) {
                echo "Secret key saved to $configFile\n";
            } else {
                echo "Could not write config file. Please check permissions.\n";
                echo "Intended contents of $configFile:\n";
                echo $xml->asXML();
                exit(1);
            }
        }
        $localUrl = trim((string) $middleware->getConfig('middleware/system/base_url'));
        try {
            $client = new \GuzzleHttp\Client(['base_uri' => rtrim($localUrl, '/') . '/']);
            $client->get('hello.php');
        } catch (Throwable $e) {
            echo "Failed to connect to middleware environment using public url $localUrl\nError: {$e->getMessage()}\n";
            echo "Make sure your HTTPS tunnel is running and the public url is correct in app/etc/local.xml at default/middleware/system/base_url.\n";
            exit(1);
        }

        $webhookUrl = $middleware->getRespondUrl();

        $client = new \GuzzleHttp\Client([
            'base_uri' => $middleware->getConfig('middleware/api/base_url'),
            'auth' => [$middleware->getConfig('middleware/api/login'), $middleware->getConfig('middleware/api/password')],
        ]);

        $response = $client->post('', [
            'json' => [
                'jsonrpc' => '2.0',
                'method' => 'call',
                'params' => [
                    NULL,
                    'webhook.list',
                    [],
                ],
                'id' => 1,
            ],
        ]);
        $data = json_decode($response->getBody()->getContents(), TRUE, 512, JSON_THROW_ON_ERROR);
        if ( ! empty($data['error']['message'])) {
            throw new Exception('Failed to list webhooks: ' . $data['error']['message']);
        }
        foreach ($data['result'] as $webhook) {
            if ($webhook['url'] === $webhookUrl || ($webhook['extra_headers'] ?? '') === "X-Middleware-Id: $secretKey") {
                $client->post('', [
                    'json' => [
                        'jsonrpc' => '2.0',
                        'method' => 'call',
                        'params' => [
                            NULL,
                            'webhook.delete',
                            [
                                $webhook['webhook_id'],
                            ],
                        ],
                        'id' => 2,
                    ],
                ]);
                echo "Deleted existing webhook for {$webhook['url']}\n";
            }
        }
        $response = $client->post('', [
            'json' => [
                'jsonrpc' => '2.0',
                'method' => 'call',
                'params' => [
                    NULL,
                    'webhook.create',
                    [
                        [
                            'is_active' => TRUE,
                            'url' => $webhookUrl,
                            'topics' => $topics,
                            'secret_key' => $secretKey,
                            'extra_headers' => "X-Middleware-Id: $secretKey",
                        ],
                    ],
                ],
                'id' => 2,
            ],
        ]);
        $data = json_decode($response->getBody()->getContents(), TRUE, 512, JSON_THROW_ON_ERROR);
        if ( ! empty($data['error']['message'])) {
            throw new Exception('Failed to create webhook: ' . $data['error']['message']);
        }

        echo "Webhook created for $webhookUrl\n";
    } else {
        $middleware->run($method);
    }
} catch (Throwable $e) {
    if ($debug) {
        echo "$e\n";
    } else {
        echo get_class($e) . ": {$e->getMessage()}\n";
    }
    exit(1);
}
