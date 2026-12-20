<?php

/**
 * @method $this setEntityType(string $value)
 * @method string getEntityType()
 * @method $this setEntityId(int $value)
 * @method int getEntityId()
 * @method $this setEntityChildType(string $value)
 * @method string getEntityChildType()
 * @method $this setEntityChildId(int $value)
 * @method int getEntityChildId()
 */
class Plugin_IngestResult extends Varien_Object
{
    private array $_errors = [];

    public function hasErrors(): bool
    {
        return (bool) $this->_errors;
    }

    public function getErrors(): array
    {
        return $this->_errors;
    }

    public function addError(string $error): void
    {
        $this->_errors[] = $error;
    }
}
