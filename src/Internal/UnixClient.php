<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Internal;

use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\Package;
use Swoole\Coroutine\Socket;

/** @internal */
final class UnixClient
{
    public static function send(string $socketFile, Package $package, float $timeout): Package
    {
        $deadline = Deadline::after($timeout);
        $payload = JsonCodec::encodeRequest($package);

        $remaining = $deadline->remaining();
        if ($remaining === null) {
            return Package::error(BridgeStatus::CONNECT_ERROR, 'connect to server timeout');
        }

        $socket = new Socket(AF_UNIX, SOCK_STREAM);
        try {
            if (!$socket->connect($socketFile, 0, $remaining)) {
                return Package::error(BridgeStatus::CONNECT_ERROR, 'connect to server fail');
            }
            if (!Protocol::send($socket, $payload, $deadline)) {
                return Package::error(BridgeStatus::SEND_ERROR, 'send package to server error');
            }
            unset($payload);
            $response = Protocol::receive($socket, $deadline);
        } finally {
            $socket->close();
        }

        if ($response === null || $deadline->remaining() === null) {
            return Package::error(BridgeStatus::RECEIVE_ERROR, 'receive package from server error');
        }
        $result = JsonCodec::decodeResponse($response);
        if ($deadline->remaining() === null) {
            return Package::error(BridgeStatus::RECEIVE_ERROR, 'decode response JSON timeout');
        }
        if ($result === null) {
            return Package::error(BridgeStatus::INVALID_PACKAGE, 'invalid package from server');
        }
        return $result;
    }
}
