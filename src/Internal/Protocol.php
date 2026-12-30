<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Internal;

use Swoole\Coroutine\Socket;

/** @internal */
final class Protocol
{
    private const HEADER_BYTES = 4;
    private const READ_CHUNK_BYTES = 65536;

    public static function send(Socket $socket, string $payload, Deadline $deadline): bool
    {
        $length = strlen($payload);
        $remaining = $deadline->remaining();
        if ($remaining === null || $length === 0 || $length > 0xFFFFFFFF) {
            return false;
        }

        // 长度头只记录正文长度，分散写入避免复制整包。
        $sent = $socket->writeVectorAll([pack('N', $length), $payload], $remaining);
        return $sent === self::HEADER_BYTES + $length;
    }

    public static function receive(Socket $socket, Deadline $deadline): ?string
    {
        $remaining = $deadline->remaining();
        if ($remaining === null) {
            return null;
        }
        $header = $socket->recvAll(self::HEADER_BYTES, $remaining);
        if ($header === false || strlen($header) !== self::HEADER_BYTES) {
            return null;
        }

        $length = unpack('N', $header)[1];
        if ($length === 0) {
            return null;
        }

        // 按实际收到的数据增长，避免仅凭长度头分配整包内存。
        $payload = '';
        while ($length > 0) {
            $remaining = $deadline->remaining();
            if ($remaining === null) {
                return null;
            }
            $size = min($length, self::READ_CHUNK_BYTES);
            $chunk = $socket->recvAll($size, $remaining);
            if ($chunk === false || strlen($chunk) !== $size) {
                return null;
            }
            $payload .= $chunk;
            $length -= $size;
        }
        // 最后一次读取完成时，协程可能已超过截止时间。
        return $deadline->remaining() === null ? null : $payload;
    }
}
