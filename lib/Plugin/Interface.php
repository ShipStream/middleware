<?php

/**
 * Interface for a plugin
 */
interface Plugin_Interface
{
    /*
     * Abstract methods which may be overridden by plugins
     */

    /**
     * @param array $query
     * @param array $headers
     * @param string $data
     * @return bool
     */
    public function verifyWebhook($query, $headers, $data);

    /**
     * @param array $query
     * @param array $headers
     * @param string $data
     * @return bool
     */
    public function handleWebhook($query, $headers, $data);

    public function isOauthEnabled(): bool;

    /**
     * @param array $request
     * @return void
     */
    public function oauthHandleRedirect($request);

    /**
     * @param null|string $area
     * @param bool $bypassGateway
     * @return string
     */
    public function oauthGetRedirectUrl($area = NULL, $bypassGateway = FALSE);

    /**
     * @param array $stateData
     * @return string
     */
    public function oauthGetStateData(array $stateData): string;

    /**
     * @param string $data
     * @return array
     */
    public function oauthDecodeStateData(string $data): array;

    /**
     * @param string $redirectUrl
     * @return string
     */
    public function oauthGetConnectUrl($redirectUrl);

    /**
     * @param array $connectParams
     * @return string
     */
    public function oauthGetConnectButton($connectParams = []);

    /**
     * @param array $params
     * @return void
     */
    public function oauthDisconnect($params = []);

    /**
     * @param string $accessToken
     * @return mixed
     */
    public function oauthSetTokenData($accessToken);

    /**
     * @return string|null
     */
    public function oauthGetTokenData();

    /**
     * @return void
     * @throws Exception
     */
    public function oauthValidateConfig();

    /**
     * Retrieve OAuth url
     *
     * @param array $params
     * @return string
     */
    public function oauthGetUrl($params = []);

    /**
     * @return mixed
     * @throws Exception
     */
    public function oauthTest();

    /**
     * @return bool
     */
    public function hasConnectionConfig();

    /**
     * @throws Plugin_Exception
     */
    public function connectionDiagnostics(bool $super): array;

    /**
     * True if the plugin needs to take specific actions upon activation (allows Reinstall button)
     */
    public function hasActivation(): bool;

    /**
     * Activate the plugin
     *
     * @return string[]
     * @throws Plugin_Exception
     */
    public function activate(): array;

    /**
     * Deactivate the plugin
     *
     * @return string[]
     * @throws Plugin_Exception
     */
    public function deactivate(): array;

    /**
     * Reinstall the plugin without doing anything destructive (e.g. can update callback urls).
     *
     * @throws Plugin_Exception
     */
    public function reinstall(): array;

    /*
     * Available helper methods which CANNOT be overridden by plugins
     */

    public function yieldWebhook();

    /**
     * Wrapper for "call" method
     *
     * @param string $method
     * @param array  $args
     * @return mixed
     */
    public function call($method, $args = []);

    /**
     * @param array|string $data
     * @param int|string|array|stdClass|null $value
     * @param int|string|null $ifEquals - if specified, the value is only updated if the value was previously equal to $ifEquals value
     * @return mixed
     */
    public function setState($data, $value = NULL, $ifEquals = NULL);

    /**
     * @param array|string $keys
     * @param bool $detailed
     * @return array|string|null
     */
    public function getState($keys, $detailed = FALSE);

    /**
     * Retrieve config value
     *
     * @param string $path
     * @return null|string
     */
    public function getConfig($path);

    /**
     * Retrieve plugin information value
     *
     * @param string $path
     * @return null|string|array
     */
    public function getPluginInfo($path);

    /**
     * @return \DateTimeZone
     */
    public function getTimeZone();

    /**
     * @param int $id
     * @return string|null
     */
    public function getWarehouseName($id);

    /**
     * Get an instance of GuzzleClient - reuse this instance as much as possible and request a new instance for
     * each unique base_uri.
     *
     * @param array $options
     * @return \GuzzleHttp\Client
     */
    public function getHttpClient(array $options);

    /**
     * Log messages
     *
     * @param string  $message
     * @param integer $level
     * @param string  $file
     * @return void
     */
    public function log($message, $level = NULL, $file = 'general.log');

    /**
     * Write exception to log
     *
     * @return void
     */
    public function logException(Exception $e);

    /**
     * Check whether to use debug mode
     *
     * @param null|bool $isDebug
     * @return bool
     */
    public function isDebug($isDebug = NULL);

    /**
     * Add event to the plugin queue if the queue is enabled
     *
     * @param string $method
     * @param array $data
     * @param null|int $executeAt - Unix Timestamp
     */
    public function addEvent($method, array $data, $executeAt = NULL);

    /**
     * Call an event immediately
     */
    public function callEvent(string $method, array $data): void;

    /**
     * Queue an EDI message for ingest
     */
    public function queueIngestMessage(MWE_EDI_Model_Message $message): void;

    /**
     * Ingest an EDI message
     *
     * @throws Plugin_Exception
     */
    public function ingestMessage(MWE_EDI_Model_Message $message): void;

    /**
     * Queue sending an OrderAck message
     */
    public function queueGenerateOrderAck(MWE_EDI_Model_Message $purchaseOrderMessage, string $orderId): void;

    /**
     * Send an OrderAck message
     *
     * @throws Plugin_Exception
     */
    public function generateOrderAck(MWE_EDI_Model_Message $purchaseOrderMessage, string $orderId): void;

    /**
     * Check if SSCC label generation is supported and required for an order
     */
    public function canGenerateSSCCLabel(string $orderSource, stdClass $otherShippingOptions): bool;

    /**
     * Generate an SSCC label for a shipment
     */
    public function generateSSCCLabels(string $shipmentId, string $orderSource, int $copies, ?string $packType = NULL, $packRelatedId = NULL, string $format = 'zpl', bool $isDownload = FALSE): string;

    /**
     * Merge an array of documents
     *
     * @param string[] $documents
     * @param string $format zpl or pdf
     */
    public function mergeDocuments(array $documents, string $format): string;

    /**
     * Get a locking object using a safely name-spaced key
     *
     * @param string $key
     * @return Plugin_Lock
     * @throws Plugin_Exception
     */
    public function getLock($key);

    /**
     * @param string $key
     * @return mixed
     */
    public function loadCache($key);

    /**
     * @param string $key
     * @param mixed $data
     * @param bool|int $lifeTime
     */
    public function saveCache($key, $data, $lifeTime = FALSE);

    /**
     * @param string $key
     */
    public function removeCache($key);

    /**
     * Get warehouse address
     */
    public function getWarehouseAddress(int $warehouseId): array;
}
