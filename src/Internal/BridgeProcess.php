<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Internal;

use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\CommandContainer;
use EasySwoole\Bridge\Config;
use EasySwoole\Bridge\Package;
use EasySwoole\Process\Socket\AbstractUnixProcess;
use EasySwoole\Process\Socket\UnixProcessConfig;
use Swoole\Coroutine\Socket;
use Throwable;

/** @internal */
final class BridgeProcess extends AbstractUnixProcess
{
    public function __construct(
        private readonly Config $bridgeConfig,
        private readonly CommandContainer $commands
    ) {
        $name = $bridgeConfig->getServerName() . '.Bridge';
        $process = new UnixProcessConfig($bridgeConfig->getSocketFile(), $name);
        $process->setProcessName($name)->setProcessGroup($name);
        parent::__construct($process);
    }

    public function onAccept(Socket $socket): void
    {
        $request = null;
        $response = new Package();
        try {
            $payload = Protocol::receive($socket, Deadline::after($this->bridgeConfig->getIoTimeout()));
            if ($payload === null) {
                return;
            }

            $request = JsonCodec::decodeRequest($payload);
            unset($payload);
            if ($request === null) {
                $response->status =BridgeStatus::INVALID_PACKAGE;
                $response->msg = 'invalid request package';
                $this->respond($socket, $response);
                return;
            }

            $command = $this->commands->get($request->command);
            if ($command === null) {
                $response->status =BridgeStatus::COMMAND_NOT_FOUND;
                $response->msg = "command {$request->command} not found";
                $this->respond($socket, $response);
                return;
            }

            $response->status = BridgeStatus::SUCCESS;
            $command->exec($request, $response);
            $this->respond($socket, $response);
            return;
        } catch (Throwable $exception) {
            $response->status = BridgeStatus::COMMAND_EXEC_ERROR;
            $response->msg = 'bridge server error';
            $response->args = null;
            $onException = $this->bridgeConfig->getOnException();
            if ($onException === null) {
                $this->respond($socket, $response);
                throw $exception;
            }else{
                call_user_func($onException, $exception,$request,$response);
                $this->respond($socket, $response);
            }
        } finally {
            $socket->close();
        }
    }

    private function respond(Socket $socket, Package $response): void
    {
        $payload = JsonCodec::encodeResponse($response);
        Protocol::send($socket, $payload, Deadline::after($this->bridgeConfig->getIoTimeout()));
    }
}
