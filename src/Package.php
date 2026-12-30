<?php

declare(strict_types=1);

namespace EasySwoole\Bridge;

final class Package
{
    public BridgeStatus $status = BridgeStatus::UNINITIALIZED;
    public string $command = '';
    public mixed $args = null;
    public ?string $msg = null;

    public static function request(string $command, mixed $args = null): self
    {
        $package = new self();
        $package->command = $command;
        $package->args = $args;
        return $package;
    }

    public static function error(BridgeStatus $status, string $message): self
    {
        $package = new self();
        $package->status = $status;
        $package->msg = $message;
        return $package;
    }
}
