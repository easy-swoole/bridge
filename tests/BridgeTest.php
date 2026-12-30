<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\Bridge;
use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\Config;
use EasySwoole\Bridge\Internal\BridgeProcess;
use EasySwoole\Bridge\Package;
use EasySwoole\Process\ProcessRegistry;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BridgeTest extends TestCase
{
    public function testConstructorUsesProvidedConfig(): void
    {
        $config = new Config();
        self::assertSame($config, (new Bridge($config))->getConfig());
    }

    public function testAttachRegistryRegistersBridgeWithoutStartingIt(): void
    {
        $registry = new ProcessRegistry(8);
        $bridge = new Bridge();
        $bridge->getConfig()->setServerName('Demo');
        $bridge->attachRegistry($registry);

        $process = $registry->getProcess('Demo.Bridge');
        self::assertInstanceOf(BridgeProcess::class, $process);
        self::assertSame('Demo.Bridge', $process->getConfig()->getProcessName());
        self::assertSame('Demo.Bridge', $process->getConfig()->getProcessGroup());
        self::assertSame(sys_get_temp_dir() . '/Demo.bridge.sock', $process->getConfig()->getSocketFile());
        self::assertSame([], $registry->getProcessInfoList());
    }

    public function testBridgeCannotBeRegisteredTwice(): void
    {
        $bridge = new Bridge();
        $bridge->attachRegistry(new ProcessRegistry(8));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already been attached');
        $bridge->attachRegistry(new ProcessRegistry(8));
    }

    public function testDuplicateProcessIdAllowsRetryWithAnotherServerName(): void
    {
        $registry = new ProcessRegistry(8);
        (new Bridge())->attachRegistry($registry);
        $bridge = new Bridge();
        try {
            $bridge->attachRegistry($registry);
            self::fail('Expected a duplicate process ID to be rejected');
        } catch (\LogicException $error) {
            self::assertStringContainsString('EasySwoole.Bridge', $error->getMessage());
        }

        $bridge->getConfig()->setServerName('Other');
        $bridge->attachRegistry($registry);
        self::assertCount(2, $registry->getProcessList());
        self::assertInstanceOf(BridgeProcess::class, $registry->getProcess('Other.Bridge'));
    }

    public function testConfigRemainsMutableButRegisteredSocketPathIsFixed(): void
    {
        $registry = new ProcessRegistry(8);
        $config = (new Config())->setServerName('Demo')->setSocketFile('/tmp/demo.sock');
        $bridge = new Bridge($config);
        $bridge->attachRegistry($registry);

        $config->setServerName('Other')->setSocketFile('/tmp/other.sock');

        self::assertSame('/tmp/other.sock', $bridge->getConfig()->getSocketFile());
        self::assertSame('/tmp/demo.sock', $registry->getProcess('Demo.Bridge')->getConfig()->getSocketFile());
    }

    public static function invalidTimeouts(): iterable
    {
        yield [0.0];
        yield [-1.0];
        yield [NAN];
        yield [INF];
    }

    #[DataProvider('invalidTimeouts')]
    public function testTimeoutMustBeFiniteAndPositive(float $timeout): void
    {
        $bridge = new Bridge();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('timeout must be finite and greater than 0');

        $bridge->send(new Package(), $timeout);
    }

    public function testEmptyRequestIsACallerError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Bridge())->send(new Package());
    }

    public function testRequestEncodingCanExhaustTimeoutBeforeConnecting(): void
    {
        $args = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                usleep(10_000);
                return [];
            }
        };

        $response = (new Bridge())->call('ping', $args, 0.001);
        self::assertSame(BridgeStatus::CONNECT_ERROR, $response->status);
        self::assertSame('request timeout before connecting', $response->msg);
    }

    public function testRequestEncodingFailureEscapesBeforeConnecting(): void
    {
        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_UTF8);
        (new Bridge())->call('ping', ['text' => "\xff"]);
    }
}
