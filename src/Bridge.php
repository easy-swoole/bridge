<?php

declare(strict_types=1);

namespace EasySwoole\Bridge;

use EasySwoole\Bridge\Internal\BridgeProcess;
use EasySwoole\Bridge\Internal\UnixClient;
use EasySwoole\Process\ProcessRegistry;
use LogicException;

class Bridge
{
    private readonly Config $config;
    private readonly CommandContainer $container;
    private bool $registered = false;

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
        $this->container = new CommandContainer();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function getCommandContainer(): CommandContainer
    {
        return $this->container;
    }

    public function attachRegistry(ProcessRegistry $registry): void
    {
        if ($this->registered) {
            throw new LogicException('Bridge instance has already been attached to a registry');
        }

        $registry->addProcess(new BridgeProcess($this->config, $this->container));
        $this->registered = true;
    }

    /** @throws \Throwable 透传 JSON 编解码及自定义序列化抛出的异常。 */
    public function send(Package $package, float $timeout = 3.0): Package
    {
        return UnixClient::send($this->config->getSocketFile(), $package, $timeout);
    }

    /** @throws \Throwable 透传 JSON 编解码及自定义序列化抛出的异常。 */
    public function call(string $command, mixed $args = null, float $timeout = 3.0): Package
    {
        return $this->send(Package::request($command, $args), $timeout);
    }
}
