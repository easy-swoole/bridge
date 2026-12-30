<?php

declare(strict_types=1);

namespace EasySwoole\Bridge;

use InvalidArgumentException;

class Config
{
    private const MAX_UNIX_SOCKET_PATH_LENGTH = 103;

    private string $serverName = 'EasySwoole';
    private ?string $socketFile = null;
    private float $ioTimeout = 3.0;

    /** @var (callable(\Throwable, ?Package, Package): void)|null */
    private $onException = null;

    public function getServerName(): string
    {
        return $this->serverName;
    }

    public function setServerName(string $serverName): self
    {
        if (
            trim($serverName) === ''
            || str_contains($serverName, "\0")
            || str_contains($serverName, DIRECTORY_SEPARATOR)
        ) {
            throw new InvalidArgumentException('serverName must be a non-empty file-name-safe string');
        }
        $this->serverName = $serverName;
        return $this;
    }

    public function getSocketFile(): string
    {
        if ($this->socketFile !== null) {
            return $this->socketFile;
        }

        $path = sys_get_temp_dir() . "/{$this->serverName}.bridge.sock";
        $this->validateSocketFile($path);
        return $path;
    }

    public function setSocketFile(string $socketFile): self
    {
        $this->validateSocketFile($socketFile);
        $this->socketFile = $socketFile;
        return $this;
    }

    public function getIoTimeout(): float
    {
        return $this->ioTimeout;
    }

    public function setIoTimeout(float $ioTimeout): self
    {
        if (!is_finite($ioTimeout) || $ioTimeout <= 0) {
            throw new InvalidArgumentException('ioTimeout must be finite and greater than 0');
        }
        $this->ioTimeout = $ioTimeout;
        return $this;
    }

    /** @return (callable(\Throwable, ?Package, Package): void)|null */
    public function getOnException(): ?callable
    {
        return $this->onException;
    }

    /** @param callable(\Throwable, ?Package, Package): void $callback */
    public function setOnException(callable $callback): self
    {
        $this->onException = $callback;
        return $this;
    }

    private function validateSocketFile(string $socketFile): void
    {
        if (trim($socketFile) === '' || str_contains($socketFile, "\0")) {
            throw new InvalidArgumentException('socketFile must be a non-empty path without null bytes');
        }
        if (strlen($socketFile) > self::MAX_UNIX_SOCKET_PATH_LENGTH) {
            throw new InvalidArgumentException(
                'socketFile must not exceed ' . self::MAX_UNIX_SOCKET_PATH_LENGTH . ' bytes'
            );
        }
    }
}
