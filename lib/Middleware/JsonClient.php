<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Middleware JSON-RPC Client backed by Guzzle.
 */
class Middleware_JsonClient
{
    public const DEBUG_LOG = 'requests.log';

    public const ERROR_SESSION_EXPIRED = 5;

    /** @var null|false|string */
    protected $_sessionId = NULL;

    /** @var array */
    protected $_config = [];

    /** @var callable */
    protected $_log;

    /** @var callable */
    protected $_saveCache;

    /** @var callable */
    protected $_loadCache;

    /** @var Client */
    protected Client $_httpClient;

    /**
     * @param array $config Required: base_url, login, password. Optional: debug.
     * @param array|null $clientConfig Guzzle options (also maps legacy useragent/keepalive keys).
     * @param object|null $framework Object exposing optional public log, saveCache, loadCache methods.
     * @throws Exception
     */
    public function __construct(array $config, ?array $clientConfig = NULL, ?object $framework = NULL)
    {
        foreach (['base_url', 'login', 'password'] as $key) {
            if (empty($config[$key])) {
                throw new Exception(sprintf("Configuration parameter '%s' is required.", $key));
            }
        }

        $this->_config = array_merge([
            'debug' => FALSE,
        ], $config);

        $this->_log = static function (string $message, ?string $destination = NULL): void {};
        $this->_saveCache = static function (string $key, mixed $value, mixed $lifetime = FALSE): void {};
        $this->_loadCache = static function (string $key): mixed { return FALSE; };

        if (is_object($framework)) {
            if (is_callable([$framework, 'log'])) {
                $this->_log = [$framework, 'log'];
            }
            if (is_callable([$framework, 'saveCache']) && is_callable([$framework, 'loadCache'])) {
                $this->_saveCache = [$framework, 'saveCache'];
                $this->_loadCache = [$framework, 'loadCache'];
            }
        }

        $clientConfig = $clientConfig ?? [];
        $headers = $clientConfig['headers'] ?? [];
        if (isset($clientConfig['useragent'])) {
            $headers['User-Agent'] = $clientConfig['useragent'];
            unset($clientConfig['useragent']);
        }
        if ( ! empty($clientConfig['keepalive'])) {
            $headers['Connection'] = 'keep-alive';
        }
        unset($clientConfig['keepalive']);

        if ($this->_config['debug']) {
            $headers['Cookie'] = isset($headers['Cookie'])
                ? $headers['Cookie'] . '; XDEBUG_SESSION=PHPSTORM'
                : 'XDEBUG_SESSION=PHPSTORM';
        }

        $guzzleOptions = array_merge([
            'base_uri' => $this->_config['base_url'],
            'timeout' => 20,
            'http_errors' => FALSE,
        ], $clientConfig);
        $guzzleOptions['headers'] = $headers;

        $this->_httpClient = new Client($guzzleOptions);
    }

    /**
     * @param string|false|null $sessionId
     */
    public function setSessionId($sessionId): void
    {
        $this->_sessionId = $sessionId;
    }

    /**
     * Invoke a ShipStream JSON-RPC method.
     *
     * @param string $method
     * @param array  $args
     * @param bool   $canRetry
     * @throws Plugin_Exception
     * @return mixed
     */
    public function call(string $method, array $args = [], bool $canRetry = TRUE): mixed
    {
        if ($method !== 'login' && ! $this->_sessionId) {
            $this->_login(TRUE);
        }

        $requestData = [
            'jsonrpc' => '2.0',
            'id' => uniqid('', TRUE),
        ];
        if ($method === 'login') {
            $requestData['method'] = 'login';
            $requestData['params'] = $args;
        } else {
            $requestData['method'] = 'call';
            $requestData['params'] = [$this->_sessionId, $method, $args];
        }

        $payload = json_encode($requestData, JSON_THROW_ON_ERROR);
        $requestHeaders = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        try {
            $response = $this->_httpClient->request('POST', '', [
                'headers' => $requestHeaders,
                'body' => $payload,
            ]);
        } catch (GuzzleException $e) {
            throw new Plugin_Exception('HTTP request failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }

        $statusCode = $response->getStatusCode();
        $body = $response->getBody()->getContents();

        if ($this->_config['debug']) {
            $reqLog = "POST {$this->_config['base_url']}\n";
            foreach ($requestHeaders as $name => $value) {
                $reqLog .= "$name: $value\n";
            }
            $reqLog .= "\n$payload";
            ($this->_log)("\n>>>>>>>>> $method >>>>>>>>>\n$reqLog\n", self::DEBUG_LOG);

            $resLog = "HTTP/{$response->getProtocolVersion()} $statusCode {$response->getReasonPhrase()}\n";
            foreach ($response->getHeaders() as $name => $values) {
                $resLog .= "$name: " . implode(', ', $values) . "\n";
            }
            ($this->_log)("\n<<<<<<<<< $method <<<<<<<<<\n$resLog\n$body\n", self::DEBUG_LOG);
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            $return = json_decode($body, TRUE);
            if ( ! is_array($return)) {
                throw new Plugin_Exception("Invalid response ($statusCode): $body");
            }
            if (isset($return['error'])) {
                $errorCode = (int) ($return['error']['code'] ?? 0);
                $code = ($errorCode * -1) - 32000;

                // Login and retry once if the session has expired
                if ($code === self::ERROR_SESSION_EXPIRED) {
                    $this->_sessionId = FALSE;
                    if ($canRetry) {
                        $this->_login(FALSE);
                        return $this->call($method, $args, FALSE);
                    }
                }

                $message = (string) ($return['error']['message'] ?? 'Unknown JSON-RPC error');
                throw new Plugin_Exception("($code) $message", $code);
            }
            return $return['result'] ?? NULL;
        }

        throw new Plugin_Exception("Response ($statusCode {$response->getReasonPhrase()}):\n$body");
    }

    /**
     * @param bool $canRetry
     * @return $this
     * @throws Plugin_Exception
     */
    protected function _login(bool $canRetry): static
    {
        if ( ! $this->_sessionId) {
            $cacheKey = md5("sessionId-{$this->_config['base_url']}-{$this->_config['login']}");
            if ($this->_sessionId === NULL) {
                $cached = ($this->_loadCache)($cacheKey);
                if ($cached) {
                    $this->_sessionId = $cached;
                }
            }
            if ( ! $this->_sessionId) {
                $this->_sessionId = $this->call('login', [$this->_config['login'], $this->_config['password']], $canRetry);
                ($this->_saveCache)($cacheKey, $this->_sessionId, 3600);
            }
        }
        return $this;
    }
}
