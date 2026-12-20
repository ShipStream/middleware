<?php

error_reporting(E_ALL);
ini_set('display_errors', '1');
require __DIR__ . '/../app/bootstrap.php';

$debug = ! empty($_GET['debug']);

try {
    $plugin = $_GET['plugin'] ?? NULL;
    if ( ! $plugin) {
        throw new Exception('Plugin not specified.', 400);
    }
    $middleware = new Middleware($plugin, $debug);

    $query = $_GET;
    unset($query['debug'], $query['plugin']);
    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (preg_match('/^HTTP_(.*)$/', $key, $matches)) {
            $headers[$matches[1]] = $value;
        }
    }
    unset($headers['HOST'], $headers['X_FORWARDED_FOR']);
    $json = file_get_contents('php://input');
    $data = json_decode($json, TRUE);
    if (JSON_ERROR_NONE !== json_last_error() || ! is_array($data)) {
        throw new Exception(sprintf('JSON decode error code: %d. Content: %s.', json_last_error(), $json), 400);
    }

    $topic = isset($data['topic']) ? strval($data['topic']) : NULL;
    if ( ! $topic) {
        throw new Exception('Topic not specified.', 400);
    }
    $message = isset($data['message']) && is_array($data['message']) ? $data['message'] : NULL;
    if ($message === NULL) {
        throw new Exception('Message not specified.', 400);
    }
    $eventTimestamp = isset($data['timestamp']) ? (string) $data['timestamp'] : NULL;
    $message = new Varien_Object($message);

    $middleware->log(sprintf('Received webhook for %s topic with message: %s', $topic, $json), 'webhooks.log');
    $middleware->respond($topic, $message, $eventTimestamp);
} catch (Throwable $e) {
    if (empty($middleware)) {
        error_log($e->getMessage());
    } else {
        $middleware->logException($e);
    }
    $code = (int) $e->getCode();
    http_response_code(($code >= 400 && $code < 600) ? $code : 500);
    echo "ERROR: {$e->getMessage()}";
}

