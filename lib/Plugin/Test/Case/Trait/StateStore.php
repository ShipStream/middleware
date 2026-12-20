<?php

/**
 * In-memory state-store helpers for Plugin_Abstract / Integration_Abstract test cases.
 *
 * Provides:
 *  - seedState($data)           Pre-populate the store (values JSON-encoded like the real DB column)
 *  - _getState($keys, $detailed) Mirrors {Plugin,Integration}_Abstract::getState()
 *  - _setState($data, $value, $ifEquals) Mirrors the real setState() upsert/CAS semantics
 *  - _resetStateStore()         Clear the store (call from tearDown)
 */
trait Plugin_Test_Case_Trait_StateStore
{
    /** @var array<string, array{value: string, updated_at: ?string, update_count: int}> */
    protected array $_stateStore = [];

    protected function _deletesOnNullState(): bool
    {
        return FALSE;
    }

    protected function _resetStateStore(): void
    {
        $this->_stateStore = [];
    }

    /**
     * Pre-populate the in-memory state store. Values are JSON-encoded to match the
     * real DB column format.
     *
     * @param array<string, mixed> $data
     */
    protected function seedState(array $data): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($data as $key => $value) {
            $this->_stateStore[$key] = [
                'value' => json_encode($value),
                'updated_at' => $now,
                'update_count' => 0,
            ];
        }
    }

    /**
     * Pass a string key for a single value, or an array of keys for a map. `$detailed`
     * returns ['value' => ..., 'updated_at' => ..., 'update_count' => ...].
     */
    private function _getState(array|string $keys, bool $detailed = FALSE): mixed
    {
        $single = is_string($keys);
        $keys = (array) $keys;
        $result = [];
        foreach ($keys as $key) {
            if ( ! isset($this->_stateStore[$key])) {
                continue;
            }
            $row = $this->_stateStore[$key];
            try {
                $value = json_decode($row['value'], TRUE, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $value = $row['value'];
            }
            $result[$key] = $detailed
                ? ['value' => $value, 'updated_at' => $row['updated_at'], 'update_count' => $row['update_count']]
                : $value;
        }
        return $single ? ($result[$keys[0]] ?? NULL) : $result;
    }

    /**
     * Accepts either a key+value pair or an array of key=>value. `$ifEquals` conditionally
     * updates only when the current value matches. Returns FALSE on a CAS miss where no row was changed.
     */
    private function _setState(array|string $data, mixed $value = NULL, mixed $ifEquals = NULL): bool
    {
        if ( ! is_array($data)) {
            $data = [(string) $data => $value];
        }
        $changed = FALSE;
        $now = date('Y-m-d H:i:s');
        $deletesOnNull = $this->_deletesOnNullState();
        foreach ($data as $key => $v) {
            if ($v === NULL && $deletesOnNull) {
                if (isset($this->_stateStore[$key])) {
                    unset($this->_stateStore[$key]);
                    $changed = TRUE;
                }
                continue;
            }
            $encoded = json_encode($v);
            $existing = $this->_stateStore[$key] ?? NULL;
            if ($ifEquals !== NULL && $existing !== NULL) {
                $current = json_decode($existing['value'], TRUE, 16, JSON_THROW_ON_ERROR);
                if ($current !== $ifEquals) {
                    continue; // CAS miss
                }
            }
            if ($existing !== NULL && $existing['value'] === $encoded) {
                continue;
            }
            $this->_stateStore[$key] = [
                'value' => $encoded,
                'updated_at' => $now,
                'update_count' => $existing === NULL ? 0 : $existing['update_count'] + 1,
            ];
            $changed = TRUE;
        }
        return $changed;
    }
}
