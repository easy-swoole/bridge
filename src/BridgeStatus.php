<?php

declare(strict_types=1);

namespace EasySwoole\Bridge;

enum BridgeStatus: string
{
    case UNINITIALIZED = 'UNINITIALIZED';
    case SUCCESS = 'SUCCESS';
    case CONNECT_ERROR = 'CONNECT_ERROR';
    case SEND_ERROR = 'SEND_ERROR';
    case RECEIVE_ERROR = 'RECEIVE_ERROR';
    case INVALID_PACKAGE = 'INVALID_PACKAGE';
    case COMMAND_NOT_FOUND = 'COMMAND_NOT_FOUND';
    case COMMAND_EXEC_ERROR = 'COMMAND_EXEC_ERROR';

    public function isResponseStatus(): bool
    {
        return match ($this) {
            self::SUCCESS,
            self::INVALID_PACKAGE,
            self::COMMAND_NOT_FOUND,
            self::COMMAND_EXEC_ERROR => true,
            default => false,
        };
    }
}
