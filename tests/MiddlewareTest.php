<?php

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
}
