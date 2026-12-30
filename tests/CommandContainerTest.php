<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\CommandContainer;
use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Package;
use PHPUnit\Framework\TestCase;

final class CommandContainerTest extends TestCase
{
    public function testLookupIgnoresCaseButPreservesWhitespace(): void
    {
        $command = $this->command('  PiNg  ');
        $container = new CommandContainer();
        $container->set($command);

        self::assertSame($command, $container->get('  ping  '));
        self::assertNull($container->get('PING'));
    }

    public function testEmptyCommandNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('command name must not be empty');

        (new CommandContainer())->set($this->command(''));
    }

    public function testLastRegistrationWinsRegardlessOfCase(): void
    {
        $first = $this->command('ping');
        $second = $this->command('PING');
        $container = new CommandContainer();

        $container->set($first);
        $container->set($second);

        self::assertSame(['ping' => $second], $container->all());
        self::assertSame($second, $container->get('ping'));
    }

    private function command(string $name): CommandInterface
    {
        return new class($name) implements CommandInterface {
            public function __construct(private readonly string $name)
            {
            }

            public function commandName(): string
            {
                return $this->name;
            }

            public function exec(Package $request, Package $responsePackage): void
            {
            }
        };
    }
}
