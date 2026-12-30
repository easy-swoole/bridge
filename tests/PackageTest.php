<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\Package;
use PHPUnit\Framework\TestCase;

final class PackageTest extends TestCase
{
    public function testDefaultsAreSafeToRead(): void
    {
        $package = new Package();

        self::assertSame('', $package->command);
        self::assertSame(BridgeStatus::UNINITIALIZED, $package->status);
        self::assertNull($package->args);
        self::assertNull($package->msg);
    }

    public function testRequestFactorySetsCommandAndArgs(): void
    {
        $package = Package::request(' ping ', ['id' => 42]);

        self::assertSame(' ping ', $package->command);
        self::assertSame(['id' => 42], $package->args);
        self::assertSame(BridgeStatus::UNINITIALIZED, $package->status);
    }

    public function testErrorContainsOnlyStatusAndMessage(): void
    {
        $package = Package::error(BridgeStatus::COMMAND_EXEC_ERROR, 'failed');

        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $package->status);
        self::assertSame('failed', $package->msg);
        self::assertNull($package->args);
    }
}
