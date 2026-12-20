<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

class MiddlewareTest_DummyPlugin extends Plugin_Abstract
{
    public ?Varien_Object $lastEventData = NULL;

    public function hasConnectionConfig(): bool
    {
        return (bool) $this->getConfig('api_key');
    }

    public function connectionDiagnostics(bool $super): array
    {
        $info = $this->call('info.get');
        return ['Connected: ' . ($info['name'] ?? 'unknown')];
    }

    public function handleSampleEvent(Varien_Object $data): void
    {
        $this->lastEventData = $data;
    }
}

class MiddlewareTest extends Plugin_Test_Case
{
    public function testTopicToMethodNameMatchesWms(): void
    {
        $this->assertSame('respondOrderCreated', Middleware::topicToMethodName('order:created'));
        $this->assertSame('respondOrderStatusChange', Middleware::topicToMethodName('order:status_change'));
        $this->assertSame('respondInventoryAdvertisedChanged', Middleware::topicToMethodName('inventory:advertised_changed'));
        $this->assertSame('respondShipmentLabelsVoided', Middleware::topicToMethodName('shipment:labels_voided'));
        $this->assertSame('respondTestPing', Middleware::topicToMethodName('test:ping'));
    }

    public function testPluginExceptionMetadataAndRetryControls(): void
    {
        $e = new Plugin_Exception('Order failed', 0, NULL, 'Order', '1001');
        $this->assertSame('Order', $e->getSubjectType());
        $this->assertSame('1001', $e->getSubjectName());

        $e->setSubject('Shipment', NULL);
        $this->assertSame('Shipment', $e->getSubjectType());
        $this->assertNull($e->getSubjectName());

        $this->assertFalse($e->getSkipAutoRetry());
        $e->setSkipAutoRetry(TRUE);
        $this->assertTrue($e->getSkipAutoRetry());

        $this->assertNull($e->getMaxRetries());
        $e->setMaxRetries(3);
        $this->assertSame(3, $e->getMaxRetries());

        $e->setSignatureData('order-1001');
        $this->assertSame('order-1001', $e->getSignatureData());
    }

    public function testPluginResponseFormatterWorksWithLoguzzV4(): void
    {
        $formatter = new Plugin_ResponseFormatter();
        $request = new Request('GET', 'https://example.com/orders');
        $response = new Response(200, [
            'Content-Type' => 'application/json',
            'Content-Security-Policy' => "default-src 'self'",
            'Strict-Transport-Security' => 'max-age=31536000',
        ], '{"ok":true}');

        $formatted = $formatter->format($request, $response);
        $this->assertStringContainsString('{"ok":true}', $formatted);
        $this->assertStringNotContainsString('Content-Security-Policy', $formatted);
        $this->assertStringNotContainsString('Strict-Transport-Security', $formatted);
    }

    public function testPluginLockReturnsBoolAndReleasesCleanly(): void
    {
        $prefix = sys_get_temp_dir() . '/mw-test-lock-' . getmypid() . '-';
        $lockA = new Plugin_Lock('sample');
        $lockA->_setLockFilePathPrefix($prefix);
        $lockB = new Plugin_Lock('sample');
        $lockB->_setLockFilePathPrefix($prefix);

        $this->assertTrue($lockA->lock());
        $this->assertFalse($lockB->lock());

        $lockA->unlock();
        $this->assertTrue($lockB->lock());
        $lockB->unlock();
    }

    public function testPluginIngestResultTracksErrorsAndEntity(): void
    {
        $result = new Plugin_IngestResult();
        $this->assertFalse($result->hasErrors());

        $result->setEntityType('order')->setEntityId(42);
        $this->assertSame('order', $result->getEntityType());
        $this->assertSame(42, $result->getEntityId());

        $result->addError('Invalid SKU');
        $this->assertTrue($result->hasErrors());
        $this->assertSame(['Invalid SKU'], $result->getErrors());
    }

    public function testPluginTestCaseMockingStateAndCallEvent(): void
    {
        $plugin = $this->createPluginMock(MiddlewareTest_DummyPlugin::class, ['api_key' => 'secret']);
        $this->assertTrue($plugin->hasConnectionConfig());

        $this->expectCall('info.get', [], ['name' => 'Demo Store']);
        $this->assertSame(['Connected: Demo Store'], $plugin->connectionDiagnostics(FALSE));

        $this->seedState(['cursor' => 'abc']);
        $this->assertSame('abc', $plugin->getState('cursor'));
        $this->assertFalse($plugin->setState('cursor', 'def', 'wrong'));
        $this->assertTrue($plugin->setState('cursor', 'def', 'abc'));
        $this->assertSame('def', $plugin->getState('cursor'));
        $this->assertTrue($plugin->setState('cursor', NULL));
        $this->assertNull($plugin->getState('cursor'));

        $plugin->callEvent('handleSampleEvent', ['order_id' => 99]);
        $this->assertInstanceOf(Varien_Object::class, $plugin->lastEventData);
        $this->assertSame(99, $plugin->lastEventData->getOrderId());
    }

    public function testVarienObjectToJsonWorksWithoutZend(): void
    {
        $obj = new Varien_Object(['sku' => 'ABC', 'qty' => 2]);
        $this->assertSame('{"sku":"ABC","qty":2}', $obj->toJson());
    }

    public function testJsonClientLoginCallAndSessionExpiryRetry(): void
    {
        $history = [];
        $mock = new MockHandler([
            // Initial login
            new Response(200, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","result":"sess-1","id":"1"}'),
            // First call fails with session expired (-32005)
            new Response(200, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","error":{"code":-32005,"message":"Session expired."},"id":"2"}'),
            // Re-login after expiry
            new Response(200, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","result":"sess-2","id":"3"}'),
            // Retried call succeeds
            new Response(200, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","result":[{"sku":"SKU-1"}],"id":"4"}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(GuzzleMiddleware::history($history));

        $logs = [];
        $cache = [];
        $framework = new class($logs, $cache) {
            public function __construct(public array &$logs, public array &$cache) {}
            public function log(string $message, ?string $destination = NULL): void { $this->logs[] = [$destination, $message]; }
            public function loadCache(string $key): mixed { return $this->cache[$key] ?? FALSE; }
            public function saveCache(string $key, mixed $value, mixed $lifetime = FALSE): void { $this->cache[$key] = $value; }
        };

        $client = new Middleware_JsonClient(
            [
                'base_url' => 'https://wms.example.com/api/jsonrpc/',
                'login' => 'api_user',
                'password' => 'api_pass',
                'debug' => TRUE,
            ],
            [
                'handler' => $stack,
                'useragent' => 'ShipStreamMiddleware/1.0 (Test)',
                'keepalive' => TRUE,
            ],
            $framework
        );

        $result = $client->call('inventory.list', ['SKU-1']);
        $this->assertSame([['sku' => 'SKU-1']], $result);
        $this->assertCount(4, $history);

        // Verify legacy headers & debug cookie mapped properly
        $firstReq = $history[0]['request'];
        $this->assertSame('ShipStreamMiddleware/1.0 (Test)', $firstReq->getHeaderLine('User-Agent'));
        $this->assertSame('keep-alive', $firstReq->getHeaderLine('Connection'));
        $this->assertStringContainsString('XDEBUG_SESSION=PHPSTORM', $firstReq->getHeaderLine('Cookie'));

        // Verify JSON-RPC retry used the fresh session ID
        $retryBody = json_decode((string) $history[3]['request']->getBody(), TRUE);
        $this->assertSame('call', $retryBody['method']);
        $this->assertSame('sess-2', $retryBody['params'][0]);
        $this->assertSame('inventory.list', $retryBody['params'][1]);
        $this->assertSame(['SKU-1'], $retryBody['params'][2]);

        // Verify cache holds updated session ID and debug logs were written
        $this->assertSame(['sess-2'], array_values($cache));
        $this->assertNotEmpty($logs);
        $this->assertSame('requests.log', $logs[0][0]);
    }

    public function testJsonClientThrowsPluginExceptionOnHttpErrorAndRpcError(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'Internal failure'),
            new Response(200, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","error":{"code":-32100,"message":"Order not found"},"id":"1"}'),
        ]);
        $client = new Middleware_JsonClient(
            [
                'base_url' => 'https://wms.example.com/api/jsonrpc/',
                'login' => 'api_user',
                'password' => 'api_pass',
            ],
            ['handler' => HandlerStack::create($mock)]
        );
        $client->setSessionId('sess-valid');

        try {
            $client->call('order.info', ['100']);
            $this->fail('Expected Plugin_Exception for HTTP 500.');
        } catch (Plugin_Exception $e) {
            $this->assertStringContainsString('500', $e->getMessage());
        }

        try {
            $client->call('order.info', ['100']);
            $this->fail('Expected Plugin_Exception for JSON-RPC error.');
        } catch (Plugin_Exception $e) {
            $this->assertSame(100, $e->getCode());
            $this->assertSame('(100) Order not found', $e->getMessage());
        }
    }
}
