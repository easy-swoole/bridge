<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Internal;

use InvalidArgumentException;

/** @internal */
final readonly class Deadline
{
    private function __construct(private float $end)
    {
    }

    public static function after(float $timeout): self
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException('timeout must be finite and greater than 0');
        }
        return new self(hrtime(true) / 1e9 + $timeout);
    }

    // Swoole 将 0 解释为使用默认超时，预算耗尽时不可再发起 I/O。
    public function remaining(): ?float
    {
        $seconds = $this->end - hrtime(true) / 1e9;
        return $seconds > 0 ? $seconds : null;
    }
}
