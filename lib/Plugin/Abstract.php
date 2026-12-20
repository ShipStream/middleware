<?php

use Monolog\Formatter\LineFormatter;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleRetry\GuzzleRetryMiddleware;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Loguzz\Middleware\LogMiddleware;
use MWE_EDI_Model_Message as Message;
use MWE_EDI_Model_Document as Document;

/**
 * Abstract class for a plugin
 */
abstract class Plugin_Abstract implements Plugin_Interface
{
    public const EMERG   = 0;  // Emergency: system is unusable
    public const ALERT   = 1;  // Alert: action must be taken immediately
    public const CRIT    = 2;  // Critical: critical conditions
    public const ERR     = 3;  // Error: error conditions
    public const WARN    = 4;  // Warning: warning conditions
    public const NOTICE  = 5;  // Notice: normal but significant condition
    public const INFO    = 6;  // Informational: informational messages
    public const DEBUG   = 7;  // Debug: debug messages

    public const PCD_TYPE_NAME = 'name';
    public const PCD_TYPE_COMPANY = 'company';
    public const PCD_TYPE_STREET = 'street';
    public const PCD_TYPE_TELEPHONE = 'telephone';
    public const PCD_TYPE_EMAIL = 'email';

    public const DOCUMENT_FORMAT_ZPL = 'zpl';
    public const DOCUMENT_FORMAT_PDF = 'pdf';

    public const CACHE_TAG = 'plugin_data';

    public const STATE_KEY_OAUTH_NONCE = 'oauth_nonce';
    final public const STATE_KEY_IS_REGISTERED = 'is_registered';
    final public const STATE_KEY_REGISTERED_BY = 'registered_by';
    final public const STATE_KEY_REGISTERED_AT = 'registered_at';

    protected string $code;

    /** @var \Middleware */
    private $middleware;

    /** @var null|\Middleware_JsonClient */
    private $_client;

    /** @var bool */
    private $_isDebug = FALSE;

    /** @var mixed */
    private $_oauthTokenData = NULL;

    final public function __construct(string $code)
    {
        $this->code = $code;
    }

    final protected function getAppTitle(): string
    {
        return $this->middleware->getConfig('middleware/system/app_title') ?: 'ShipStream';
    }

    /*
     * Abstract methods which may be overridden by plugins
     */

    public function hasActivation(): bool
    {
        return FALSE;
    }

    /**
     * Whether the plugin handles order status "packed". While a merchant has "Report Packed Orders as Complete
     * (Legacy, Temporary)" enabled, the Merchant API reports packed orders to plugins that do not the way it did
     * before that status existed.
     */
    public function isPackedOrderStatusSupported(): bool
    {
        return FALSE;
    }

    /**
     * Activate the plugin
     *
     * @return string[]
     * @throws Plugin_Exception
     */
    public function activate(): array
    {
        return [];
    }

    /**
     * Deactivate the plugin
     *
     * @return string[]
     * @throws Plugin_Exception
     */
    public function deactivate(): array
    {
        return [];
    }

    /**
     * Release anything held outside ShipStream for this subscription before a user deletes it.
     * Throw a Mage_Core_Exception only for a failure the user can retry; it cancels the deletion.
     *
     * @return string[] Warnings
     * @throws Mage_Core_Exception
     */
    public function beforeSubscriptionDelete(): array
    {
        return [];
    }

    /**
     * Check or adjust the subscription's settings before every save of it.
     * Throw a Mage_Core_Exception for a value the user must correct; it cancels the save.
     *
     * @throws Mage_Core_Exception
     */
    public function beforeSubscriptionSave(MWE_Plugin_Model_Subscription $subscription): void {}

    /**
     * Reinstall the plugin without doing anything destructive (e.g. can update callback urls).
     *
     * @return string[]
     * @throws Plugin_Exception
     */
    public function reinstall(): array
    {
        return [];
    }

    /**
     * @param array $query
     * @param array $headers
     * @param string $data
     * @return bool
     */
    public function verifyWebhook($query, $headers, $data)
    {
        return FALSE;
    }

    /**
     * @param array $query
     * @param array $headers
     * @param string $data
     * @return bool
     */
    public function handleWebhook($query, $headers, $data)
    {
        return FALSE;
    }

    public function isOauthEnabled(): bool
    {
        return $this->getPluginInfo('info/oauth/enabled') && $this->getConfig('use_oauth');
    }

    public function oauthSupportsPostDisconnect(): bool
    {
        return FALSE;
    }

    /**
     * @param array $request
     * @return void
     */
    public function oauthHandleRedirect($request) {}

    /**
     * Get the url which starts the OAuth connection
     *
     * @param null|string $redirectUrl
     * @return string
     */
    public function oauthGetConnectUrl($redirectUrl = NULL) {}

    /**
     * Get the button to setup the OAuth connection
     *
     * @param array $connectParams
     * @return string
     */
    public function oauthGetConnectButton($connectParams = []) {}

    /**
     * Disconnect from OAuth
     *
     * @param array $params
     * @return void
     */
    public function oauthDisconnect($params = []) {}

    /**
     * @return void
     * @throws Exception
     */
    public function oauthValidateConfig() {}

    /**
     * @return string[]
     * @throws Plugin_Exception
     */
    public function oauthTest() {}

    public function oauthIsConnected(): bool
    {
        return (bool) $this->oauthGetTokenData();
    }

    /**
     * Return true if the user should see the OAuth connect button while not connected.
     * Return false if OAuth button should not be displayed (e.g. if using custom API key while in OAuth mode)
     */
    public function oauthReadyToConnect(): bool
    {
        return TRUE;
    }

    /**
     * Determine if the plugin advertises a custom registration workflow.
     */
    public function isRegistrationEnabled(): bool
    {
        return ! empty($this->getPluginInfo('info/registration/enabled'));
    }

    /**
     * Determine if the registration workflow has already been completed.
     */
    public function isRegistrationComplete(): bool
    {
        return (bool) $this->getState(self::STATE_KEY_IS_REGISTERED);
    }

    /**
     * Handle registration requests posted from the admin UI.
     *
     * @throws Plugin_Exception
     */
    public function handleRegistrationRequest(array $payload): array
    {
        throw new Plugin_Exception('Registration is not implemented.');
    }

    public function register(array $state = []): array
    {
        if ( ! $this->isRegistrationEnabled()) {
            throw new Integration_Exception('Registration is not supported.');
        }
        $state[self::STATE_KEY_IS_REGISTERED] = TRUE;
        $state[self::STATE_KEY_REGISTERED_AT] = gmdate('Y-m-d H:i:s');
        $state[self::STATE_KEY_REGISTERED_BY] = 'middleware';
        $this->setState($state);
        return $state;
    }

    public function unregister(array $state = []): void
    {
        if ( ! $this->isRegistrationEnabled()) {
            throw new Integration_Exception('Registration is not supported.');
        }
        $state[self::STATE_KEY_IS_REGISTERED] = NULL;
        $state[self::STATE_KEY_REGISTERED_AT] = NULL;
        $state[self::STATE_KEY_REGISTERED_BY] = NULL;
        $this->setState($state);
    }

    /**
     * Determine whether activating the plugin requires accepting an EULA.
     */
    public function isEulaAcceptanceRequired(): bool
    {
        return ! empty($this->getPluginInfo('info/eula_description_html'));
    }

    /**
     * @throws Plugin_Exception
     */
    public function ingestPurchaseOrderMessage(Message $message): Plugin_IngestResult
    {
        throw new Plugin_Exception('Unsupported message type.', 0, NULL, 'Ingest message');
    }

    /**
     * @throws Plugin_Exception
     */
    public function ingestAsnMessage(Message $message): Plugin_IngestResult
    {
        throw new Plugin_Exception('Unsupported message type.', 0, NULL, 'Ingest message');
    }

    /**
     * Check if SSCC label generation is supported and required for an order
     */
    public function canGenerateSSCCLabel(string $orderSource, stdClass $otherShippingOptions): bool
    {
        return FALSE;
    }

    /**
     * Generate an SSCC label for a shipment
     */
    public function generateSSCCLabels(string $shipmentId, string $orderSource, int $copies, ?string $packType = NULL, $packRelatedId = NULL, string $format = 'zpl', bool $isDownload = FALSE): string
    {
        throw new Exception('Not implemented.');
    }

    /**
     * Merge an array of documents
     *
     * @param string[] $documents
     * @param string $format zpl or pdf
     * @throws Plugin_Exception
     */
    public function mergeDocuments(array $documents, string $format): string
    {
        if (count($documents) === 0) {
            return '';
        }
        switch ($format) {
            case self::DOCUMENT_FORMAT_ZPL:
                return implode("\n", $documents);
            case self::DOCUMENT_FORMAT_PDF:
                throw new Plugin_Exception('PDF document merging is only supported in production.');
            default:
                throw new Plugin_Exception('Only ZPL and PDF formats are supported.');
        }
    }

    public function hasShippingAccount(): bool
    {
        return $this->getPluginInfo('info/carrier_config') !== NULL;
    }

    protected function getShippingAccountHttpClientCallback(): ?callable
    {
        return NULL;
    }

    protected function configureShippingAccountCarrierConfig(MWE_Core_Model_Shipping_Account_Carrier_Config $config): void {}

    /**
     * Get PCD types of given event data
     */
    public function getEventDataPcdTypes(?string $method, array $data): array
    {
        return [];
    }

    /*
     * Available helper methods which CANNOT be overridden by plugins
     */

    /**
     * Allow a plugin to deactivate itself
     */
    final public function deactivateSelf(): void
    {
        $this->log('Plugin requested self-deactivation (no-op in middleware).', self::WARN);
    }

    /**
     * Retrieve OAuth url
     *
     * @param array $params
     * @return string
     */
    final public function oauthGetUrl($params = [])
    {
        $params = array_merge(
            $params,
            ['plugin' => $this->code]
        );
        return $this->_getBaseUrl() . 'oauth.php?' . http_build_query($params, '', '&');
    }

    /**
     * @param null|string $area
     * @param bool $bypassGateway
     * @return string
     */
    final public function oauthGetRedirectUrl($area = NULL, $bypassGateway = FALSE)
    {
        $params = [
            'plugin' => $this->code,
            'action' => 'redirect',
        ];
        $query = [];
        foreach ($params as $key => $value) {
            $query[] = $key . '/' . $value;
        }
        return $this->_getBaseUrl() . 'oauth.php/' . implode('/', $query) . '/';
    }

    /**
     * @param array $stateData
     * @return string
     */
    final public function oauthGetStateData(array $stateData): string
    {
        $nonce = bin2hex(random_bytes(256));
        $this->setState(self::STATE_KEY_OAUTH_NONCE, $nonce);
        $stateData['nonce'] = $nonce;
        return \Firebase\JWT\JWT::urlsafeB64Encode(json_encode($stateData));
    }

    /**
     * @param string $data
     * @return array
     * @throws Plugin_Exception
     */
    final public function oauthDecodeStateData(string $data): array
    {
        if ( ! $data) {
            throw new Plugin_Exception('Missing state data.');
        }
        try {
            $data = json_decode(\Firebase\JWT\JWT::urlsafeB64Decode($data), TRUE, 16, JSON_THROW_ON_ERROR);
        } catch (Exception $e) {
            throw new Plugin_Exception('Invalid state data.');
        }
        if (empty($data['nonce']) || $data['nonce'] !== $this->getState(self::STATE_KEY_OAUTH_NONCE)) {
            throw new Plugin_Exception('Invalid nonce.');
        }
        return $data;
    }

    /**
     * @param string|array|null $accessToken
     * @param string|null $ifEquals Store it only in place of this stored token
     * @return mixed
     * @throws Plugin_Exception
     */
    final public function oauthSetTokenData($accessToken, ?string $ifEquals = NULL)
    {
        $this->_oauthTokenData = NULL;
        $this->log('OAuth access token data updated.');
        return $this->setState('oauth_access_token', $accessToken, $ifEquals);
    }

    /**
     * @return string|array|null
     * @throws Plugin_Exception
     */
    final public function oauthGetTokenData()
    {
        if ( ! $this->_oauthTokenData) {
            $this->_oauthTokenData = $this->getState('oauth_access_token');
        }
        return $this->_oauthTokenData;
    }

    /**
     * Forget the token read earlier, so that oauthGetTokenData() reads the stored one,
     * which another process may have replaced.
     */
    final protected function oauthForgetTokenData(): void
    {
        $this->_oauthTokenData = '';
    }

    /**
     * Retrieve the class identifier for the registration workflow.
     */
    final public function getRegistrationClass(): ?string
    {
        $class = $this->getPluginInfo('info/registration/class');
        return is_string($class) ? $class : NULL;
    }

    /**
     * Resolve the adminhtml url used for registration requests.
     */
    final public function getRegistrationUrl(): string
    {
        return $this->_getBaseUrl() . 'oauth.php?' . http_build_query(['plugin' => $this->code], '', '&');
    }

    /**
     * Get the name of the user who completed registration
     */
    final public function getRegisteredByName(): ?string
    {
        if ( ! $this->isRegistrationComplete()) {
            return NULL;
        }
        return $this->getState(self::STATE_KEY_REGISTERED_BY) ?: 'Middleware User';
    }

    /**
     * Respond to webhook early to avoid timeouts
     */
    final public function yieldWebhook()
    {
        $this->middleware->yieldWebhook();
    }

    /**
     * Wrapper for "call" method
     *
     * @param string $method
     * @param array $args
     * @return mixed
     * @throws Plugin_Exception
     */
    final public function call($method, $args = [])
    {
        try {
            return $this->_getClient()->call($method, $args, TRUE);
        } catch (Plugin_Exception $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new Plugin_Exception('Unexpected error: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @param array|string $data
     * @param int|string|array|stdClass|null $value
     * @param int|string|null $ifEquals - if specified, the value is only updated if the value was previously equal to $ifEquals value
     * @return mixed
     * @throws Plugin_Exception
     */
    final public function setState($data, $value = NULL, $ifEquals = NULL)
    {
        if (is_string($data)) {
            $data = $this->code . '_' . $data;
        } elseif (is_array($data)) {
            foreach ($data as $k => $v) {
                $data[$this->code . '_' . $k] = $v;
                unset($data[$k]);
            }
        }
        return $this->call('state.set', [$data, $value, $ifEquals]);
    }

    /**
     * @param array|string $keys
     * @param bool $detailed
     * @return array|string|null
     * @throws Plugin_Exception
     */
    final public function getState($keys, $detailed = FALSE)
    {
        if (is_string($keys)) {
            $keys = $this->code . '_' . $keys;
        } elseif (is_array($keys)) {
            $keys = array_map(fn($key) => $this->code . '_' . $key, $keys);
        }
        $data = $this->call('state.get', [$keys, $detailed]);
        if (is_array($keys)) {
            if ( ! empty($data)) {
                foreach ($data as $k => $v) {
                    $_k = preg_replace('/^' . preg_quote($this->code . '_', '/') . '/', '', $k);
                    $data[$_k] = $v;
                    unset($data[$k]);
                }
            }
            return $data;
        }
        return is_array($data) && empty($data) ? NULL : $data;
    }

    /**
     * Retrieve config value
     *
     * @param string $path
     * @return null|string
     * @throws Exception
     */
    final public function getConfig($path)
    {
        return $this->middleware->getConfig("plugin/{$this->code}/$path");
    }

    /**
     * Retrieve plugin information
     *
     * @param string $path
     * @return null|string|array
     * @throws Exception
     */
    final public function getPluginInfo($path)
    {
        return $this->middleware->getPluginInfo("{$this->code}/$path");
    }

    /**
     * Get the merchant's configured default timezone
     *
     * @return \DateTimeZone
     */
    final public function getTimeZone()
    {
        return new DateTimeZone($this->middleware->getConfig('middleware/system/timezone') ?: 'America/New_York');
    }

    /**
     * Get the name of the given warehouse by id (uses cache with 1 hour TTL)
     *
     * @param int $id
     * @return string|null
     */
    final public function getWarehouseName($id)
    {
        if ( ! ($warehouseNames = $this->loadCache('$warehouseNames'))) {
            $warehouses = $this->call('warehouse.list');
            $warehouseNames = [];
            foreach ($warehouses as $warehouse) {
                $warehouseNames[$warehouse['warehouse_id']] = preg_replace('/, */', '-', $warehouse['name']);
            }
            $this->saveCache('$warehouseNames', $warehouseNames, 3600);
        }

        return $warehouseNames[$id] ?? NULL;
    }

    /**
     * Get an instance of GuzzleClient - reuse this instance as much as possible and request a new instance for
     * each unique base_uri.
     *
     * @param array $options
     * @return Client
     */
    final public function getHttpClient(array $options)
    {
        if (empty($options['base_uri'])) {
            throw new RuntimeException('The "base_uri" option is required.');
        }
        if (empty($options['handler'])) {
            $handlerStack = HandlerStack::create();
            $handlerStack->push(GuzzleRetryMiddleware::factory());
            $options['handler'] = $handlerStack;
        }
        $options['handler']->push(Middleware::httpErrors(), 'http_errors');

        $this->_initPassiveGuzzleMiddleware($options['handler']);

        $defaultOptions = [
            'allow_redirects' => FALSE,
            'connect_timeout' => 2.0,
            'timeout' => 30,
            'max_retry_attempts' => 1,
        ];
        $options = array_merge($defaultOptions, $options);

        return new Client($options);
    }

    final protected function _initPassiveGuzzleMiddleware(HandlerStack $handlerStack): void
    {
        $handlerStack->push(Middleware::mapRequest(function (RequestInterface $request) {
            return $request->withHeader('User-Agent', 'ShipStream-Middleware/1.0 (Plugin;' . $this->code . ')');
        }), 'user-agent');
        $handlerStack->push(Middleware::mapRequest(function (RequestInterface $request) {
            return $request->withHeader('X-ShipStream-RequestId', $this->getRequestId());
        }), 'request-id');

        if ($this->_isDebug) {
            $startTime = new stdClass();
            $startTime->timestamp = NULL;
            $handlerStack->push(Middleware::mapRequest(function (RequestInterface $request) use ($startTime) {
                $startTime->timestamp = NULL;
                return $request;
            }), 'logger-start');
            $debugFileHandle = $this->middleware->getLogFileHandle('http_client.log');
            $logger = new Logger('http-requests');
            $requestId = $this->getRequestId();
            $logger->pushProcessor(function ($record) use ($startTime, $requestId) {
                $record['extra']['request_id'] = $requestId;
                if ( ! $startTime->timestamp) {
                    $startTime->timestamp = new DateTime();
                } else {
                    $stopTime = new DateTime();
                    $record['extra']['duration'] = round(
                        ($stopTime->getTimestamp() + $stopTime->format('u') / 1e6)
                        - ($startTime->timestamp->getTimestamp() + $startTime->timestamp->format('u') / 1e6),
                        3
                    );
                }
                return $record;
            });
            $formatter = new LineFormatter("[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n", NULL, TRUE, TRUE);
            $streamHandler = new StreamHandler($debugFileHandle);
            $streamHandler->setFormatter($formatter);
            $logger->pushHandler($streamHandler);
            $loggerOptions = [
                'response_formatter' => new Plugin_ResponseFormatter(),
            ];
            $handlerStack->push(new LogMiddleware($logger, $loggerOptions), 'logger');
            $handlerStack->push(Middleware::mapResponse(static function (ResponseInterface $response): ResponseInterface {
                return $response->getBody()->isSeekable()
                    ? $response
                    : $response->withBody(new CachingStream($response->getBody()));
            }), 'rewindable-response');
        }
    }

    /**
     * Log messages
     *
     * @param string  $message
     * @param integer $level
     * @param string  $file
     * @return void
     */
    final public function log($message, $level = NULL, $file = NULL)
    {
        $this->middleware->log($message, $file);
    }

    /**
     * Write exception to log
     *
     * @param Exception $e
     * @param string|null $log
     * @return void
     */
    final public function logException(Exception $e, $log = NULL)
    {
        $this->middleware->logException($e, $log);
    }

    /**
     * @param Exception|string $param1
     * @param array|null $headers
     * @param string|null $prefix
     */
    final public function debugLog($param1, $headers = NULL, $prefix = '')
    {
        if ($param1 instanceof Exception) {
            $this->log($prefix . $param1->getMessage(), self::DEBUG);
        } elseif (is_array($headers)) {
            $_headers = [];
            foreach ($headers as $key => $value) {
                $_headers[] = "$key: $value";
            }
            $this->log(sprintf("%s%s\n\n%s\n", $prefix, implode("\n", $_headers), $param1), self::DEBUG);
        } else {
            $this->log($prefix . $param1 . "\n", self::DEBUG);
        }
    }

    final public function get3PLName(): string
    {
        return (string) ($this->middleware->getConfig('middleware/system/3pl_name') ?: '');
    }

    final public function getMerchantName(): string
    {
        return $this->middleware->getConfig('middleware/system/merchant_name') ?: 'Undefined Merchant';
    }

    final public function getRequestId(): string
    {
        return $this->middleware->getRequestId();
    }

    /**
     * Returns the base url for all external requests WITHOUT a trailing /
     *
     * @throws Plugin_Exception
     */
    final public function getBaseExternalUrl(bool $skipTest = FALSE): string
    {
        return rtrim($this->_getBaseUrl(), '/');
    }

    /**
     * Retrieve webhook url
     *
     * @param string|null $method
     * @return string
     */
    final public function getWebhookUrl($method = NULL)
    {
        $secretKey = $this->middleware->getConfig('middleware/api/secret_key');
        $params = [
            'plugin' => $this->code,
            'secret_key' => $secretKey,
        ];
        if ($method) {
            $params['method'] = $method;
        }
        return $this->_getBaseUrl() . 'webhook.php?' . http_build_query($params, '', '&');
    }

    /**
     * Retrieve callback url, pass NULL to get a url containing a {{method}} placeholder.
     *
     * @throws RuntimeException
     */
    final public function getCallbackUrl(?string $method): string
    {
        if ($method && ! $this->getPluginInfo('routes/' . $method)) {
            throw new RuntimeException(sprintf('There is no route defined for %s in %s', $method, $this->code));
        }
        $params = [
            'plugin' => $this->code,
            'method' => $method ?? '{{method}}',
            'secret_key' => $this->middleware->getConfig('middleware/api/secret_key'),
        ];
        return $this->_getBaseUrl() . 'callback.php?' . http_build_query($params, '', '&');
    }

    /**
     * @param Exception $exception
     * @param string    $rawData
     * @param bool      $canNotify
     * @param string|null $subjectType
     * @param string|null $subjectName
     */
    final public function reportError(Exception $exception, $rawData, $canNotify, $subjectType = NULL, $subjectName = NULL)
    {
        if ( ! $exception instanceof Plugin_Exception) {
            $exception = new Plugin_Exception('Unexpected plugin error.', 0, $exception);
        }

        $notifyMsg = $canNotify ? 'Notified' : 'Not Notified';
        $subject = trim(($subjectType ?: '') . ($subjectName ? " ($subjectName)" : '')) ?: '-';
        $this->log("$subject: {$exception->getMessage()} - $notifyMsg - Data:\n$rawData", self::ERR, 'errors.log');
    }

    /**
     * @param string $rawData
     */
    final public function resolveError($rawData)
    {
        $this->log("Resolved errors for data: $rawData", self::ERR, 'errors.log');
    }

    /**
     * Add event to the plugin queue if the queue is enabled
     *
     * @param string $method
     * @param array $data
     * @param null|int|DateTimeInterface $executeAt - Unix Timestamp or DateTimeInterface
     * @return void
     * @throws Plugin_Exception
     */
    final public function addEvent($method, array $data, $executeAt = NULL)
    {
        if (empty($method) || ! is_string($method)) {
            throw new Plugin_Exception('Invalid "method" event argument.');
        }
        if ($executeAt !== NULL && ! $executeAt instanceof DateTimeInterface && ! is_int($executeAt)) {
            throw new Plugin_Exception('Invalid "execute_at" event argument.');
        }
        $this->middleware->addEventQueue([$method, new Varien_Object($data), $executeAt]);
    }

    /**
     * Add multiple events to the plugin queue
     *
     * @param array<int, array{method: string, data: array, execute_at?: null|int|DateTimeInterface}> $events
     * @return void
     * @throws Plugin_Exception
     */
    final public function addEvents(array $events): void
    {
        foreach ($events as $event) {
            if ( ! isset($event['method'])) {
                throw new Plugin_Exception('Invalid "method" event argument.');
            }
            if ( ! isset($event['data']) || ! is_array($event['data'])) {
                throw new Plugin_Exception('Invalid "data" event argument.');
            }
            $this->addEvent($event['method'], $event['data'], $event['execute_at'] ?? NULL);
        }
    }

    /**
     * Call an event immediately
     */
    final public function callEvent(string $method, array $data): void
    {
        $this->$method(new Varien_Object($data));
    }

    /**
     * Get a locking object using a safely name-spaced key
     *
     * @param string $key
     * @return Plugin_Lock
     */
    final public function getLock($key)
    {
        static $locks = [];
        if (strlen($key) > 100 || preg_match('/[^a-zA-Z0-9_-]/', $key)) {
            $key = md5($key);
        }
        if ( ! isset($locks[$key])) {
            $lock = new Plugin_Lock("{$this->code}-$key");
            $lock->_setLockFilePathPrefix($this->middleware->getLockFilePath(''));
            $locks[$key] = $lock;
        }
        return $locks[$key];
    }

    /**
     * Apply filter scripts
     *
     * @param string $snippet - A snippet of Javascript code.
     * @param array $arguments - A PHP hash with the keys being names of arguments and values being JSON-serializable values which will be converted to Javascript objects.
     * @param string $returnArg - The named argument which should be returned
     * @param bool $returnAsObjects
     * @return mixed
     * @throws Plugin_Exception|Exception
     */
    final public function applyScript($snippet, $arguments, $returnArg, $returnAsObjects = FALSE)
    {
        // Do nothing, only supported in production (requires ext-v8js)
        return $arguments[$returnArg];
    }

    /**
     * Apply filter scripts specifically for orders (adds product data to order object)
     *
     * @param string $snippet - A snippet of Javascript code.
     * @param array $newOrderData
     * @param array $arguments - A PHP hash with the keys being names of additional arguments and values being JSON-serializable values which will be converted to Javascript objects.
     * @param null $output
     * @return array
     * @throws Plugin_Exception|Exception
     */
    final public function applyScriptForOrder($snippet, $newOrderData, $arguments, &$output = NULL)
    {
        // Do nothing, only supported in production (requires ext-v8js)
        return $newOrderData;
    }

    /**
     * @param string $key
     * @return mixed Returns FALSE on cache miss (matching production)
     */
    final public function loadCache($key)
    {
        return $this->middleware->loadCache($key);
    }

    /**
     * @param string $key
     * @return int|null
     */
    final public function cacheTimestamp($key)
    {
        return $this->middleware->cacheTimestamp($key);
    }

    /**
     * @param string $key
     * @param mixed $data
     * @param bool|int $lifeTime
     * @throws Exception
     */
    final public function saveCache($key, $data, $lifeTime = FALSE)
    {
        $this->middleware->saveCache($key, $data, $lifeTime);
    }

    /**
     * Remove cache matching key
     *
     * @param string $key
     */
    final public function removeCache($key)
    {
        $this->middleware->removeCache($key);
    }

    /*
     * Production-only / EDI / Shipping helper stubs
     */

    /**
     * Respond to test:ping event from user clicking "Send Test Event"
     */
    final public function respondTestPing()
    {
        echo "Pong.\n";
    }

    final public function getMessage(int $messageId): ?Message
    {
        throw new Exception('Not implemented in middleware.');
    }

    /**
     * @return MWE_EDI_Model_Resource_Message_Collection|MWE_EDI_Model_Message[]|null
     */
    final public function getOrderMessages(int $orderEntityId): ?MWE_EDI_Model_Resource_Message_Collection
    {
        throw new Exception('Not implemented in middleware.');
    }

    /**
     * @return MWE_EDI_Model_Resource_Message_Collection|MWE_EDI_Model_Message[]|null
     */
    final public function getDeliveryMessages(int $deliveryId): ?MWE_EDI_Model_Resource_Message_Collection
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function createDocument(): Document
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function queueIngestMessage(Message $message): void
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function ingestMessage(Message $message): void
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function queueGenerateOrderAck(Message $purchaseOrderMessage, string $orderId): void
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function generateOrderAck(Message $purchaseOrderMessage, string $orderId): void
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function ingestMessageEvent(Varien_Object $data): void
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function emitDocument(Document $document): void
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function getIntegrationSubscription(): ?MWE_Integration_Model_Subscription
    {
        throw new Exception('Not implemented in middleware.');
    }

    final public function getWarehouseTimeZone(int $warehouseId): DateTimeZone
    {
        $tz = $this->middleware->getConfig("warehouse/id-$warehouseId/timezone");
        return new DateTimeZone($tz ?: ($this->middleware->getConfig('middleware/system/timezone') ?: 'America/New_York'));
    }

    /**
     * Get warehouse address
     */
    final public function getWarehouseAddress(int $warehouseId): array
    {
        $address = $this->middleware->getConfig("warehouse/id-$warehouseId/address", FALSE);
        if ( ! $address) {
            throw new Exception("Add warehouse/id-$warehouseId/address details to app/etc/local.xml");
        }
        $address = array_map('strval', $address->asArray());
        foreach (['street', 'city', 'region', 'country', 'postcode'] as $field) {
            if (empty($address[$field])) {
                throw new Exception('Address details missing field: ' . $field);
            }
        }
        return $address;
    }

    /**
     * Get SCAC by manifest courier code
     */
    final public function getScacByManifestCode(string $manifestCode): ?string
    {
        switch ($manifestCode) {
            case 'ups':
                return 'UPS';
            case 'fedex':
                return 'FDXE';
            case 'usps':
                return 'USPS';
            default:
                return NULL;
        }
    }

    /**
     * Get integration service level codes by shipping method
     */
    final public function getCarrierServiceLevelCodes(string $shippingMethod): array
    {
        return [];
    }

    /**
     * Get integration service carrier routing by shipping method
     */
    final public function getCarrierRouting(string $shippingMethod, string $signatureRequired): ?string
    {
        return NULL;
    }

    /**
     * Get shipping methods by SCAC + service level codes
     *
     * @param string|null $scac
     * @param array $serviceLevelCodes
     * @return string[]
     */
    final public function getShippingMethodsByScac(?string $scac, array $serviceLevelCodes): array
    {
        return [];
    }

    /**
     * @throws Exception
     */
    final public function getShippingAccount()
    {
        throw new Exception('Not implemented in middleware.');
    }

    /**
     * @param \Middleware $middleware
     */
    final public function _setMiddleware(\Middleware $middleware)
    {
        $this->middleware = $middleware;
    }

    /**
     * @param null|bool $isDebug
     * @return bool
     */
    final public function isDebug($isDebug = NULL)
    {
        $result = $this->_isDebug;
        if ( ! is_null($isDebug)) {
            $this->_isDebug = (bool) $isDebug;
        }
        return $result;
    }

    final public function isDeveloperMode(): bool
    {
        return TRUE;
    }

    /**
     * Retrieve instance of the JSON client
     *
     * @return Middleware_JsonClient
     * @throws Exception
     */
    private function _getClient()
    {
        if ( ! $this->_client) {
            $this->_client = new Middleware_JsonClient(
                [
                    'base_url'  => $this->middleware->getConfig('middleware/api/base_url'),
                    'login'     => $this->middleware->getConfig('middleware/api/login'),
                    'password'  => $this->middleware->getConfig('middleware/api/password'),
                    'debug'     => $this->isDebug(),
                ], [
                    'timeout'   => 20,
                    'useragent' => 'ShipStreamMiddleware/1.0 (' . $this->code . ')',
                    'keepalive' => TRUE,
                ],
                $this->middleware
            );
        }
        return $this->_client;
    }

    /**
     * Retrieve base url
     *
     * @return string Example: "http://example.com/"
     * @throws Exception
     */
    private function _getBaseUrl()
    {
        $baseUrl = trim((string) $this->middleware->getConfig('middleware/system/base_url'));
        if ( ! $baseUrl) {
            throw new Exception('The base url is not configured (middleware/system/base_url).');
        }
        $baseUrl .= substr($baseUrl, -1) != '/' ? '/' : '';
        return $baseUrl;
    }
}
