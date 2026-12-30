<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\Internal\Deadline;
use EasySwoole\Bridge\Internal\Protocol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

final class ProtocolTest extends TestCase
{
    public function testSendUsesBigEndianBodyLength(): void
    {
        $frame = null;
        Coroutine\run(static function () use (&$frame): void {
            [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($local);
            $sent = Protocol::send($socket, "a\0b", Deadline::after(1));
            $socket->close();
            if ($sent) {
                $frame = fread($peer, 7);
            }
        });

        self::assertSame("\x00\x00\x00\x03a\0b", $frame);
    }

    public function testExpiredDeadlinePreventsSendingOrReadingBufferedData(): void
    {
        $deadline = Deadline::after(0.001);
        usleep(5_000);
        $sent = $result = null;
        Coroutine\run(static function () use ($deadline, &$sent, &$result): void {
            [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($local);
            fwrite($peer, pack('N', 1) . 'a');
            $sent = Protocol::send($socket, 'b', $deadline);
            $result = Protocol::receive($socket, $deadline);
            $socket->close();
        });

        self::assertFalse($sent);
        self::assertNull($result);
    }

    public function testReceiveDiscardsAFrameCompletedAfterTheDeadline(): void
    {
        $socket = $this->createMock(Socket::class);
        $socket->expects(self::exactly(2))->method('recvAll')->willReturnCallback(
            static function (int $size): string {
                if ($size === 4) {
                    return pack('N', 1);
                }
                usleep(30_000);
                return 'a';
            }
        );

        self::assertNull(Protocol::receive($socket, Deadline::after(0.01)));
    }

    public static function frames(): iterable
    {
        yield 'binary body' => ["\x00\x00\x00\x03a\0b", "a\0b"];
        yield 'only first frame' => [pack('N', 1) . 'a' . pack('N', 1) . 'b', 'a'];
        yield 'incomplete header' => ["\x00\x00", null];
        yield 'empty body' => [pack('N', 0), null];
        yield 'incomplete body' => [pack('N', 4) . 'abc', null];
        yield 'large declared length without body' => ["\xff\xff\xff\xff", null];
    }

    #[DataProvider('frames')]
    public function testReceiveReadsExactlyOneCompleteFrame(string $frame, ?string $expected): void
    {
        $result = false;
        Coroutine\run(static function () use ($frame, &$result): void {
            [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($local);
            fwrite($peer, $frame);
            fclose($peer);
            $result = Protocol::receive($socket, Deadline::after(1));
            $socket->close();
        });

        self::assertSame($expected, $result);
    }
}
