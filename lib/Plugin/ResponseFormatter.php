<?php

use Loguzz\Formatter\AbstractResponseFormatter;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Plugin_ResponseFormatter extends AbstractResponseFormatter
{
    public function format(RequestInterface $request, ResponseInterface $response, array $options = []): string
    {
        $data = $this->parseData($request, $response, $options);
        $body = $data['body'] ?? '';
        unset($data['headers']['Content-Security-Policy']);
        unset($data['headers']['X-XSS-Protection']);
        unset($data['headers']['Report-To']);
        unset($data['headers']['NEL']);
        unset($data['headers']['Strict-Transport-Security']);
        unset($data['headers']['Expect-CT']);
        unset($data['headers']['X-Frame-Options']);
        unset($data['body']);
        return json_encode($data, JSON_UNESCAPED_SLASHES) . "\n" . $body;
    }
}
