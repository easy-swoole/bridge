<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Internal;

use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\Package;
use InvalidArgumentException;

/** @internal */
final class JsonCodec
{
    private const MAX_DEPTH = 512;
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    public static function encodeRequest(Package $request): string
    {
        if ($request->command === '') {
            throw new InvalidArgumentException('Request command must not be empty');
        }
        return json_encode([
            'command' => $request->command,
            'args' => $request->args,
        ], self::FLAGS, self::MAX_DEPTH);
    }

    public static function decodeRequest(string $payload): ?Package
    {
        $data = self::decode($payload);
        $command = $data['command'] ?? null;
        if (!is_string($command) || $command === '') {
            return null;
        }
        return Package::request($command, $data['args'] ?? null);
    }

    public static function encodeResponse(Package $response): string
    {
        $status = $response->status;
        if (!$status->isResponseStatus()) {
            throw new InvalidArgumentException("{$status->value} is not a response status");
        }

        return json_encode([
            'status' => $status->value,
            'args' => $response->args,
            'msg' => $response->msg,
        ], self::FLAGS, self::MAX_DEPTH);
    }

    public static function decodeResponse(string $payload): ?Package
    {
        $data = self::decode($payload);
        $value = $data['status'] ?? null;
        $status = is_string($value) ? BridgeStatus::tryFrom($value) : null;
        $msg = $data['msg'] ?? null;
        if (!$status?->isResponseStatus() || ($msg !== null && !is_string($msg))) {
            return null;
        }

        $response = new Package();
        $response->status = $status;
        $response->args = $data['args'] ?? null;
        $response->msg = $msg;
        return $response;
    }

    private static function decode(string $payload): mixed
    {
        // json_decode 在达到深度参数时即失败，需允许编码端的最后一层。
        return json_decode($payload, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
