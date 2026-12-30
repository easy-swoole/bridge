<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\Config;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDefaultSocketPathFollowsServerName(): void
    {
        $config = new Config();
        self::assertSame('EasySwoole', $config->getServerName());
        self::assertSame(sys_get_temp_dir() . '/EasySwoole.bridge.sock', $config->getSocketFile());
        self::assertNull($config->getOnException());
        self::assertSame(3.0, $config->getIoTimeout());

        self::assertSame($config, $config->setServerName('  Worker  '));
        self::assertSame('  Worker  ', $config->getServerName());
        self::assertSame(sys_get_temp_dir() . '/  Worker  .bridge.sock', $config->getSocketFile());
    }

    public function testExplicitPathTakesPrecedence(): void
    {
        $callback = static function (): void {};
        $config = (new Config())->setSocketFile('/tmp/app.sock')->setServerName('Demo')->setOnException($callback);

        self::assertSame('/tmp/app.sock', $config->getSocketFile());
        self::assertSame($callback, $config->getOnException());
    }

    public function testIoTimeoutIsConfigurable(): void
    {
        $config = new Config();
        self::assertSame($config, $config->setIoTimeout(0.5));
        self::assertSame(0.5, $config->getIoTimeout());
    }

    public static function invalidIoTimeouts(): iterable
    {
        yield [0.0];
        yield [-1.0];
        yield [NAN];
        yield [INF];
    }

    #[DataProvider('invalidIoTimeouts')]
    public function testIoTimeoutMustBeFiniteAndPositive(float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Config())->setIoTimeout($timeout);
    }

    public static function invalidServerNames(): iterable
    {
        yield ['   '];
        yield ['group/worker'];
        yield ["group\0worker"];
        yield ["\0Worker"];
        yield ["Worker\0"];
    }

    #[DataProvider('invalidServerNames')]
    public function testInvalidServerNameIsRejected(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Config())->setServerName($name);
    }

    public static function invalidSocketFiles(): iterable
    {
        yield ['  '];
        yield ["/tmp/bridge\0.sock"];
        yield [str_repeat('a', 104)];
    }

    #[DataProvider('invalidSocketFiles')]
    public function testInvalidSocketFileIsRejected(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Config())->setSocketFile($path);
    }

    public function testGeneratedPathMustFitUnixSocketLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Config())->setServerName(str_repeat('x', 100))->getSocketFile();
    }
}
