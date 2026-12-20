<?php

/**
 * Helper class for filesystem locking.
 */
class Plugin_Lock
{
    protected ?bool $_isLocked = NULL;
    protected $_lockFile = NULL;
    protected ?string $_fileName = NULL;

    private string $_lockFilePathPrefix = '';

    /**
     * @param string $key The filename to lock
     */
    public function __construct(string $key)
    {
        $this->_fileName = preg_replace('/[^\w-]+/', '-', $key);
    }

    /**
     * Attempt to get the lock without blocking.
     */
    public function lock(): bool
    {
        $this->_lock(LOCK_EX | LOCK_NB);
        return (bool) $this->_isLocked;
    }

    /**
     * Block until the lock is taken.
     */
    public function lockAndBlock(): static
    {
        $this->_lock(LOCK_EX);
        return $this;
    }

    protected function _lock(int $operation, int $depth = 0): void
    {
        $fh = $this->_getLockFile();
        try {
            if ($operation & LOCK_NB) {
                $this->_isLocked = flock($fh, $operation, $wouldBlock) && ! $wouldBlock;
            } else {
                $this->_isLocked = flock($fh, $operation);
            }
        } catch (TypeError $e) {
            $this->_isLocked = NULL;
        }
        if ($this->_isLocked !== TRUE) {
            $stat = fstat($fh);
            if ( ! $stat || ! $stat['nlink']) { // retry if the file was deleted by another process
                fclose($fh);
                $this->_lockFile = NULL;
                $this->_isLocked = FALSE;
                if ($depth < 20) {
                    $this->_lock($operation, $depth + 1);
                }
            }
        }
        if ($this->_isLocked) {
            ftruncate($fh, 0);
            fwrite($fh, getmypid() . "\n");
            fflush($fh);
        }
    }

    /**
     * Release the lock.
     */
    public function unlock(): static
    {
        if ($this->_lockFile && $this->_isLocked && @fstat($this->_lockFile)) {
            flock($this->_getLockFile(), LOCK_UN);
        }
        $this->_isLocked = FALSE;
        return $this;
    }

    /**
     * Close file resource if it was opened (releasing the lock)
     */
    public function __destruct()
    {
        if ($this->_lockFile) {
            if ($this->_isLocked) {
                flock($this->_lockFile, LOCK_UN);
            }
            $stat = fstat($this->_lockFile);
            if ($stat && $stat['nlink']) {
                $this->lock();
                if ($this->_isLocked) {
                    @unlink($this->_getLockFilePath());
                    $this->unlock();
                }
            }
            fclose($this->_lockFile);
        }
    }

    /**
     * Get lock file resource
     *
     * @return resource
     */
    protected function _getLockFile()
    {
        if ($this->_lockFile === NULL) {
            $this->_lockFile = fopen($this->_getLockFilePath(), 'c');
        }
        return $this->_lockFile;
    }

    protected function _getLockFilePath(): string
    {
        return $this->_lockFilePathPrefix . $this->_fileName;
    }

    /**
     * @param string $path
     */
    public function _setLockFilePathPrefix(string $path): void
    {
        $this->_lockFilePathPrefix = $path;
    }
}
