<?php

define('DS', DIRECTORY_SEPARATOR);
define('PS', PATH_SEPARATOR);
define('BP', dirname(dirname(__FILE__)));

ini_set('log_errors', '1');
ini_set('error_log', BP . DS . 'logs' . DS . 'error.log');

// Only approved libraries may be used in plugins
set_include_path(BP . DS . 'lib');

include_once 'Middleware' . DS . 'Autoload.php';
require_once 'Varien' . DS . 'Object.php';
require_once 'Plugin' . DS . 'Exception.php';
require BP . DS . 'vendor/autoload.php';

// Lightweight stubs for WMS-only classes referenced in Plugin_Abstract type hints
if ( ! class_exists('Mage_Core_Exception', FALSE)) {
    class Mage_Core_Exception extends Exception {}
}
if ( ! class_exists('Integration_Exception', FALSE)) {
    class Integration_Exception extends Plugin_Exception {}
}
if ( ! class_exists('MWE_Plugin_Model_Subscription', FALSE)) {
    class MWE_Plugin_Model_Subscription extends Varien_Object {}
}
if ( ! class_exists('MWE_Core_Model_Shipping_Account_Carrier_Config', FALSE)) {
    class MWE_Core_Model_Shipping_Account_Carrier_Config extends Varien_Object {}
}
if ( ! class_exists('MWE_EDI_Model_Message', FALSE)) {
    class MWE_EDI_Model_Message {}
}
if ( ! class_exists('MWE_EDI_Model_Document', FALSE)) {
    class MWE_EDI_Model_Document {}
}
if ( ! class_exists('MWE_Integration_Model_Subscription', FALSE)) {
    class MWE_Integration_Model_Subscription {}
}
if ( ! class_exists('MWE_EDI_Model_Resource_Message_Collection', FALSE)) {
    class MWE_EDI_Model_Resource_Message_Collection {}
}

final class Middleware
{
    /** @var null|Varien_Simplexml_Element */
    private $_config;

    /** @var null|Varien_Simplexml_Element */
    private $_info;

    private string $_plugin;

    /** @var Plugin_Abstract */
    private $_pluginInstance;

    /** @var resource[] */
    private $_fileHandles = [];

    private static $_instance;

    /** @var array */
    private $_eventQueue = [];

    private string $_requestId;

    public function __construct(string $plugin, bool $debug = FALSE)
    {
        // Ensure that user cannot instantiate Middleware
        if (self::$_instance) {
            throw new Exception('Middleware instance may not be instantiated by user.');
        }
        self::$_instance = $this;

        $this->_plugin = $plugin;
        $this->_requestId = bin2hex(random_bytes(4));

        // Load plugin instance
        Middleware_Autoload::register($plugin, [$this, 'loadPluginClass']);
        $class = $plugin . '_Plugin';
        $object = new $class($plugin);
        if ( ! $object instanceof Plugin_Abstract) {
            throw new Exception('The plugin object must be an instance of Plugin_Abstract.');
        }
        $object->_setMiddleware($this);
        $this->_pluginInstance = $object;
        $this->_pluginInstance->isDebug($debug);
        if (PHP_SAPI === 'cli' && $debug) {
            echo "Debug mode is ENABLED\n";
        }
    }

    public function getRequestId(): string
    {
        return $this->_requestId;
    }

    /**
     * An event array has 3 elements:
     * [string method, Varien_Object param, int|DateTimeInterface|null executeAt]
     */
    public function addEventQueue(array $event): void
    {
        $this->_eventQueue[] = $event;
        $this->log('Event added to queue: ' . json_encode($event));
    }

    /**
     * Queue simulation - run at the end of execution
     */
    public function runEventQueue(): void
    {
        while ($event = array_shift($this->_eventQueue)) {
            [$eventMethod, $param] = $event;
            try {
                if ( ! is_callable([$this->_pluginInstance, $eventMethod])) {
                    throw new Exception(sprintf('The queued plugin method "%s" is not callable.', $eventMethod));
                }
                $this->_pluginInstance->$eventMethod($param);
                $this->log('Event processed successfully: ' . $eventMethod);
            } catch (Throwable $e) {
                $this->log('Error processing event ' . $eventMethod . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Call the method of the plugin
     *
     * @throws Exception
     */
    public function run(string $method): void
    {
        if ( ! is_callable([$this->_pluginInstance, $method])) {
            throw new Exception(sprintf('The plugin method "%s" is not callable.', $method));
        }
        $this->_pluginInstance->$method();
        $this->runEventQueue();
    }

    /**
     * Run all cron methods configured under <crontab>/<schedule> in plugin.xml
     *
     * @return string[] Executed method names
     * @throws Exception
     */
    public function runCrontab(string $schedule): array
    {
        $jobs = $this->getPluginInfo("crontab/{$schedule}");
        if (empty($jobs) || ! is_array($jobs)) {
            return [];
        }
        $executed = [];
        foreach ($jobs as $jobIdentifier => $method) {
            $method = trim((string) $method);
            if ($method === '') {
                continue;
            }
            $this->log(sprintf('Running cron job "%s" (%s) for schedule "%s".', $jobIdentifier, $method, $schedule));
            $this->run($method);
            $executed[] = $method;
        }
        return $executed;
    }

    public function hasConnection(): bool
    {
        return (bool) $this->_pluginInstance->hasConnectionConfig();
    }

    /**
     * @return string[]
     * @throws Plugin_Exception
     */
    public function diagnostics(): array
    {
        return $this->_pluginInstance->connectionDiagnostics(TRUE);
    }

    /**
     * Subscribe for the Pub/Sub server events
     *
     * @throws Exception
     */
    public function subscribe(): void
    {
        $isActive = (bool) $this->getConfig('middleware/pubsub/active');
        if ( ! $isActive) {
            throw new Exception('The pub/sub feature is not active.');
        }

        $server = array_map('trim', explode(':', strval($this->getConfig('middleware/pubsub/server'))));
        $host = $server[0] ?? NULL;
        $port = isset($server[1]) ? (int) $server[1] : NULL;
        if (empty($host)) {
            throw new Exception('The pub/sub host is not configured.');
        }

        $command = trim(strval($this->getConfig('middleware/pubsub/command')));
        if (empty($command)) {
            throw new Exception('The pub/sub command is not configured.');
        }
        $timeout = intval($this->getConfig('middleware/pubsub/timeout'));
        $credis = new Credis_Client($host, $port, $timeout);
        $credis->pSubscribe($command . ':*', function ($credis, $pattern, $channel, $message) {
            [, $topic] = array_map('trim', explode(':', $channel, 2));
            $messageData = json_decode($message, TRUE);
            try {
                $this->respond($topic, new Varien_Object(is_array($messageData) ? $messageData : []));
            } catch (Throwable $e) {
                $this->logException($e);
            }
        });
    }

    /**
     * Have the plugin respond to an event
     *
     * @throws Exception
     */
    public function respond(string $topic, Varien_Object $message, ?string $eventTimestamp = NULL): void
    {
        $topicParts = explode(':', $topic, 2);
        if (count($topicParts) !== 2) {
            throw new Exception(sprintf('Invalid event topic "%s".', $topic), 400);
        }
        [$resource, $event] = $topicParts;
        if ( ! $this->getConfig("plugin/{$this->_plugin}/events/{$resource}/{$event}") && $topic !== 'test:ping') {
            throw new Exception(sprintf('The plugin is not configured to respond to the topic "%s".', $topic));
        }
        $methodName = self::topicToMethodName($topic);
        if ( ! is_callable([$this->_pluginInstance, $methodName])) {
            throw new Exception(sprintf('The plugin method "%s" is not callable.', $methodName));
        }
        if ( ! $message->hasData('event_timestamp')) {
            $message->setData('event_timestamp', $eventTimestamp ?? gmdate('Y-m-d H:i:s'));
        }
        $this->_pluginInstance->$methodName($message);
        $this->runEventQueue();
    }

    /**
     * Convert a ShipStream topic (e.g. "order:status_change") to its respond* method name ("respondOrderStatusChange").
     * Matches WMS MWE_Plugin_Model_Subscription::respond().
     */
    public static function topicToMethodName(string $topic): string
    {
        $words = explode('_', str_replace(':', '_', $topic));
        return 'respond' . implode('', array_map('ucfirst', $words));
    }

    /**
     * @param array $query
     * @param array $headers
     * @param string $data
     * @throws Exception
     */
    public function webhookController($query, $headers, $data): void
    {
        ini_set('zlib.output_compression', 'Off');
        header('Content-Encoding: none', TRUE);
        header('Connection: close', TRUE);
        ob_start();

        if ( ! $this->_pluginInstance->getPluginInfo('info/webhooks/enabled')) {
            throw new Exception('Webhooks are not enabled for this plugin.', 400);
        }
        if ( ! $this->_pluginInstance->verifyWebhook($query, $headers, $data)) {
            throw new Exception('Webhook request not authenticated.', 403);
        }
        ignore_user_abort(TRUE);

        // Process webhook after response is confirmed
        if ( ! $this->_pluginInstance->handleWebhook($query, $headers, $data)) {
            throw new Exception('Webhook request failed.', 409);
        }
        $this->yieldWebhook();
        $this->runEventQueue();
    }

    /**
     * Respond to webhook. Can be called by plugin to allow plugin to respond early and keep working
     */
    public function yieldWebhook(): void
    {
        static $hasYielded = FALSE;
        if ( ! $hasYielded) {
            $hasYielded = TRUE;
            $size = ob_get_length();
            header("Content-Length: $size", TRUE);
            http_response_code(200);
            ob_end_flush();
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        }
    }

    public function getPluginPath(string $plugin): string
    {
        return BP . DS . 'app' . DS . 'code' . DS . 'community' . DS . str_replace('_', DS, $plugin);
    }

    /**
     * Used by Middleware_Autoload to load plugin classes from plugin directory. Does not allow multiple
     * plugins to be auto-loaded in the same process.
     *
     * @throws Exception
     */
    public function loadPluginClass(string $suffix): bool
    {
        $file = $this->getPluginPath($this->_plugin) . DS . str_replace(['_', '\\'], DS, $suffix) . '.php';
        if ( ! file_exists($file)) {
            throw new Exception(sprintf('The plugin file "%s" does not exist.', $file), 404);
        }
        require $file;
        $class = $this->_plugin . $suffix;
        if ( ! class_exists($class, FALSE)) {
            throw new Exception('The plugin class does not exist.', 404);
        }
        return TRUE;
    }

    /**
     * Retrieve configuration value
     *
     * @param string $path
     * @param bool $asString
     * @return null|string|Varien_Simplexml_Element
     * @throws Exception
     */
    public function getConfig($path, $asString = TRUE)
    {
        if (empty($path)) {
            return NULL;
        }

        if ( ! $this->_config) {
            // Load plugin configuration as SimpleXMLElement object
            $file = $this->getPluginPath($this->_plugin) . DS . 'etc' . DS . 'config.xml';
            if ( ! file_exists($file)) {
                throw new Exception(sprintf('The configuration file "%s" does not exist.', $file));
            }
            if ( ! is_readable($file)) {
                throw new Exception(sprintf('The configuration file "%s" is not readable.', $file));
            }
            $pluginConfig = simplexml_load_file($file, 'Varien_Simplexml_Element'); /* @var $pluginConfig Varien_Simplexml_Element */
            if ( ! $pluginConfig) {
                throw new Exception('Error loading config.xml file.');
            }

            // Load local config and merge over plugin config
            $localConfig = simplexml_load_file(BP . DS . 'app' . DS . 'etc' . DS . 'local.xml', 'Varien_Simplexml_Element'); /* @var $localConfig Varien_Simplexml_Element */
            if ( ! $localConfig) {
                throw new Exception('Could not load app/etc/local.xml');
            }
            $pluginConfig->extend($localConfig, TRUE);
            $this->_config = $pluginConfig;
        }

        $result = $this->_config->descend('default/' . $path);
        if ($result === FALSE) {
            return NULL;
        }
        if ($asString) {
            return $result->__toString();
        }
        return $result;
    }

    /**
     * Retrieve static information value
     *
     * @param string $path
     * @return null|string|array
     * @throws Exception
     */
    public function getPluginInfo($path)
    {
        if (empty($path)) {
            return NULL;
        }

        // Load plugin static information as SimpleXMLElement object
        if ( ! $this->_info) {
            $file = $this->getPluginPath($this->_plugin) . DS . 'etc' . DS . 'plugin.xml';
            if ( ! file_exists($file)) {
                throw new Exception(sprintf('The plugin information file "%s" does not exist.', $file));
            }
            if ( ! is_readable($file)) {
                throw new Exception(sprintf('The plugin information file "%s" is not readable.', $file));
            }
            $pluginInfo = simplexml_load_file($file, 'Varien_Simplexml_Element'); /** @var $pluginInfo Varien_Simplexml_Element */
            if ( ! $pluginInfo) {
                throw new Exception('Error loading plugin.xml file.');
            }
            $this->_info = $pluginInfo;
        }

        $result = $this->_info->descend($path);
        if ($result === FALSE) {
            return NULL;
        }
        return $result->hasChildren() ? $result->asArray() : $result->__toString();
    }

    /**
     * Log messages
     *
     * @param string $message
     * @param null|string $destination
     */
    public function log($message, $destination = NULL): void
    {
        if ($destination === NULL && PHP_SAPI === 'cli') {
            echo $message . "\n";
        }
        if ($destination === NULL) {
            $destination = $this->getConfig('middleware/system/log');
            if ( ! $destination || $destination === 'stdout') {
                $destination = 'main.log';
            }
        }
        error_log(date('c') . ' ' . $message . "\n", 3, BP . DS . 'logs' . DS . $destination);
    }

    /**
     * Write exception to log
     */
    public function logException(Throwable $e, ?string $destination = NULL): void
    {
        $this->log("\n" . $e->__toString(), $destination);
    }

    /**
     * @return false|resource
     */
    public function getLogFileHandle(string $name)
    {
        if ( ! isset($this->_fileHandles[$name])) {
            $this->_fileHandles[$name] = fopen(BP . DS . 'logs' . DS . $name, 'a+');
        }
        return $this->_fileHandles[$name];
    }

    private function _getCacheFilePath(string $key): string
    {
        $safeKey = preg_replace('/[^a-zA-Z0-9._-]/', '_', $key);
        if ($safeKey !== $key || strlen($safeKey) > 100) {
            $safeKey = substr($safeKey, 0, 64) . '-' . md5($key);
        }
        return BP . DS . 'tmp' . DS . 'cache-' . $this->_plugin . '-' . $safeKey . '.json';
    }

    /**
     * Load data from cache. Returns FALSE on cache miss (matching production).
     *
     * @return mixed
     */
    public function loadCache(string $key)
    {
        $path = $this->_getCacheFilePath($key);
        if ( ! file_exists($path)) {
            return FALSE;
        }
        $raw = file_get_contents($path);
        if ($raw === FALSE) {
            return FALSE;
        }
        $entry = json_decode($raw, TRUE);
        if ( ! is_array($entry) || ! array_key_exists('data', $entry)) {
            @unlink($path);
            return FALSE;
        }
        if (empty($entry['expires']) || time() < $entry['expires']) {
            return $entry['data'];
        }
        @unlink($path);
        return FALSE;
    }

    public function cacheTimestamp(string $key): ?int
    {
        $path = $this->_getCacheFilePath($key);
        if ( ! file_exists($path)) {
            return NULL;
        }
        $raw = file_get_contents($path);
        if ($raw === FALSE) {
            return NULL;
        }
        $entry = json_decode($raw, TRUE);
        if ( ! is_array($entry) || ! isset($entry['created'])) {
            @unlink($path);
            return NULL;
        }
        if (empty($entry['expires']) || time() < $entry['expires']) {
            return (int) $entry['created'];
        }
        @unlink($path);
        return NULL;
    }

    /**
     * @param mixed $data
     * @param bool|int|null $lifetime
     * @throws Exception
     */
    public function saveCache(string $key, $data, $lifetime): bool
    {
        $path = $this->_getCacheFilePath($key);
        if ($lifetime === FALSE) {
            $lifetime = 7200;
        }
        $now = time();
        $expires = $lifetime ? $now + (int) $lifetime : NULL;
        if ( ! is_writable(dirname($path))) {
            throw new Exception('Cannot write to tmp directory.');
        }
        $payload = json_encode(['data' => $data, 'created' => $now, 'expires' => $expires], JSON_THROW_ON_ERROR);
        return file_put_contents($path, $payload, LOCK_EX) !== FALSE;
    }

    public function removeCache(string $key): void
    {
        $path = $this->_getCacheFilePath($key);
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    public function getLockFilePath(string $file): string
    {
        return BP . DS . 'tmp' . DS . 'lock---' . $file;
    }

    /**
     * Render page HTML
     *
     * @throws Exception
     */
    public function renderPage(string $template): string
    {
        $dir = BP . DS . 'views';
        $fileName = pathinfo($template, PATHINFO_FILENAME);
        $templatePath = $dir . DS . $template;
        if ( ! file_exists($templatePath)) {
            throw new Exception(sprintf('The template file "%s" does not exist.', $template));
        }
        if ( ! is_readable($templatePath)) {
            throw new Exception(sprintf('The template file "%s" is not readable.', $template));
        }

        $rendererPath = $dir . DS . $fileName . '.php';

        $plugin = $this->_pluginInstance; /** @var $plugin Plugin_Abstract */

        ob_start();
        if (file_exists($rendererPath) && is_readable($rendererPath)) {
            include $rendererPath;
        }
        include $templatePath;
        $html = ob_get_clean();
        $this->runEventQueue();
        return $html;
    }

    /**
     * @param string $method
     * @param array $query
     * @param array $headers
     * @param string $data
     * @throws Exception
     */
    public function callbackController($method, $query, $headers, $data): void
    {
        ini_set('zlib.output_compression', 'Off');
        header('Content-Encoding: none', TRUE);
        header('Connection: close', TRUE);
        ob_start();

        if ( ! $this->_pluginInstance->getPluginInfo('info/callbacks/enabled')) {
            throw new Exception('Callbacks are not enabled for this plugin.', 400);
        }
        if (empty($query['secret_key']) || ! is_string($query['secret_key'])) {
            throw new Exception('Unknown secret key.', 400);
        }
        $expectedKey = (string) $this->getConfig('middleware/api/secret_key');
        if ($expectedKey === '' || ! hash_equals($expectedKey, $query['secret_key'])) {
            throw new Exception('Invalid secret key.', 403);
        }
        $callMethod = $this->_pluginInstance->getPluginInfo('routes/' . $method);
        if ( ! $callMethod) {
            throw new Exception('Unknown plugin method.', 403);
        }
        if ( ! is_callable([$this->_pluginInstance, $callMethod])) {
            throw new Exception('Plugin method is not callable.', 409);
        }
        if (FALSE === ($response = $this->_pluginInstance->$callMethod($query, $headers, $data))) {
            throw new Exception('Callback request failed.', 409);
        }
        $this->runEventQueue();

        if ( ! is_string($response)) {
            $response = json_encode((object) $response);
        }
        echo $response;
    }

    /**
     * Get url for configuring a webhook in ShipStream to be able to respond to events
     *
     * @throws Exception
     */
    public function getRespondUrl(): string
    {
        $url = trim((string) $this->getConfig('middleware/system/base_url'));
        if ( ! $url) {
            throw new Exception('The base url is not configured (middleware/system/base_url).');
        }
        $params = [
            'plugin' => $this->_plugin,
        ];
        $url .= (substr($url, -1) != '/' ? '/' : '') . 'respond.php?' . http_build_query($params, '', '&');
        return $url;
    }

    public function getWebhookUrl(): string
    {
        return $this->_pluginInstance->getWebhookUrl();
    }

    public function getCallbackUrl(?string $method): string
    {
        return $this->_pluginInstance->getCallbackUrl($method);
    }

    public function oauthGetUrl(array $params = []): string
    {
        return $this->_pluginInstance->oauthGetUrl($params);
    }

    public function oauthHandleRedirect(array $request): void
    {
        $this->_pluginInstance->oauthHandleRedirect($request);
    }

    public function oauthDisconnect(array $params = []): void
    {
        $this->_pluginInstance->oauthDisconnect($params);
    }
}
