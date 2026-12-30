<?php

declare(strict_types=1);

namespace EasySwoole\Bridge;

use InvalidArgumentException;

class CommandContainer
{
    /** @var array<array-key, CommandInterface> */
    private array $commands = [];

    public function set(CommandInterface $command): void
    {
        $name = strtolower($command->commandName());
        if ($name === '') {
            throw new InvalidArgumentException('command name must not be empty');
        }
        $this->commands[$name] = $command;
    }

    public function get(string $name): ?CommandInterface
    {
        return $this->commands[strtolower($name)] ?? null;
    }

    /** @return array<array-key, CommandInterface> */
    public function all(): array
    {
        return $this->commands;
    }
}
