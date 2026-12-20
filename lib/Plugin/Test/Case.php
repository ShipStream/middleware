<?php

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Base test case for Plugin_Abstract subclasses.
 *
 * Plugin_Abstract's key I/O methods (getConfig, call, getState, setState) are final,
 * so tests depend on dg/bypass-finals (registered as a PHPUnit extension in
 * phpunit.xml.dist, with Plugin/Abstract.php in the `allowPaths` parameter) to
 * strip `final` at class load time. PHPUnit's native createPartialMock() then
 * mocks them.
 *
 * This base provides:
 *  - createPluginMock($class, $config)    Pre-mocked plugin with config seeded
 *  - expectCall($method, $args, $response) Queue an expected merchant API call
 *  - seedState($data)                     Pre-populate the in-memory state store
 *  - loadFixtureJson($path)               Load a JSON fixture as a decoded object
 *
 * Methods not pre-mocked (e.g., getTimeZone, getWarehouseName) can be added per-test
 * by passing them in $extraMethods to createPluginMock() and configuring them via
 * $mock->method(...)->willReturn(...).
 */
abstract class Plugin_Test_Case extends TestCase
{
    use Plugin_Test_Case_Trait_StateStore;
    use Plugin_Test_Case_Trait_FixtureLoader;

    /** @var array<int, array{method: string, args: ?array, response: mixed}> */
    private array $_callQueue = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if ( ! class_exists(\DG\BypassFinals::class, FALSE)) {
            throw new RuntimeException(
                'Plugin_Test_Case requires dg/bypass-finals to be registered as a PHPUnit extension.'
            );
        }
    }

    /** Plugin_Abstract::setState deletes the row on a NULL value. */
    protected function _deletesOnNullState(): bool
    {
        return TRUE;
    }

    protected function tearDown(): void
    {
        if ($this->_callQueue) {
            $remaining = array_map(fn($e) => $e['method'], $this->_callQueue);
            $this->_callQueue = [];
            $this->fail('Test ended with unconsumed queued call() responses: ' . implode(', ', $remaining));
        }
        $this->_resetStateStore();
        parent::tearDown();
    }

    /**
     * Create a partial mock of a Plugin_Abstract subclass with the common final I/O
     * methods pre-mocked. `$config` seeds getConfig() responses keyed by config path.
     * `$extraMethods` are additional method names to include in the mock list — they
     * are NOT pre-configured, so the caller should set them up via `$mock->method(...)`.
     *
     * @template T of Plugin_Abstract
     * @param class-string<T> $pluginClass
     * @param array<string, mixed> $config  Config values keyed by path (e.g., 'warehouse_location_map')
     * @param array<int, string> $extraMethods Additional methods to mock (e.g., ['getAppTitle', 'getTimeZone'])
     * @return T&MockObject
     */
    protected function createPluginMock(string $pluginClass, array $config = [], array $extraMethods = []): MockObject
    {
        $methods = array_merge(
            ['getConfig', 'call', 'getState', 'setState', 'log', 'logException', 'getAppTitle'],
            $extraMethods
        );
        $mock = $this->createPartialMock($pluginClass, $methods);
        $mock->method('getConfig')->willReturnCallback(fn($path) => $config[$path] ?? NULL);
        $mock->method('call')->willReturnCallback(fn($method, $args = []) => $this->_consumeCall($method, $args));
        $mock->method('getState')->willReturnCallback(fn($keys, $detailed = FALSE) => $this->_getState($keys, $detailed));
        $mock->method('setState')->willReturnCallback(fn($data, $value = NULL, $ifEquals = NULL) => $this->_setState($data, $value, $ifEquals));
        $mock->method('log')->willReturn(NULL);
        $mock->method('logException')->willReturn(NULL);
        $mock->method('getAppTitle')->willReturn('ShipStream');
        return $mock;
    }

    // --- call() queue helpers ---

    /**
     * Queue an expected call() invocation and its response. Calls must be made in the
     * order queued. `$args = NULL` skips argument matching for that call.
     *
     * @param string $method  Expected merchant API method (e.g., 'delivery.create')
     * @param array|null $args  Exact expected args, or NULL to skip arg checking
     * @param mixed $response  The value to return, or a callable that receives ($args)
     */
    protected function expectCall(string $method, ?array $args, mixed $response): void
    {
        $this->_callQueue[] = ['method' => $method, 'args' => $args, 'response' => $response];
    }

    private function _consumeCall(string $method, array $args): mixed
    {
        if ( ! $this->_callQueue) {
            $this->fail(sprintf('Unexpected call("%s", %s): no queued response.', $method, json_encode($args)));
        }
        $expected = array_shift($this->_callQueue);
        $this->assertSame($expected['method'], $method, sprintf(
            'Expected call("%s") but got call("%s") with args %s',
            $expected['method'], $method, json_encode($args)
        ));
        if ($expected['args'] !== NULL) {
            $this->assertSame($expected['args'], $args, sprintf('Args for call("%s") did not match.', $method));
        }
        $response = $expected['response'];
        return is_callable($response) ? $response($args) : $response;
    }
}
