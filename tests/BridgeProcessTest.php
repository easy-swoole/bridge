<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\CommandContainer;
use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Config;
use EasySwoole\Bridge\Internal\BridgeProcess;
use EasySwoole\Bridge\Internal\Deadline;
use EasySwoole\Bridge\Internal\JsonCodec;
use EasySwoole\Bridge\Internal\Protocol;
use EasySwoole\Bridge\Package;
use JsonException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
use Throwable;

final class BridgeProcessTest extends TestCase
{
    public function testInvalidJsonGoesToConfiguredHandlerWithoutAResponse(): void
    {
        $received = [];
        $config = (new Config())->setOnException(static function (Throwable $error) use (&$received): void {
            $received[] = $error;
        });
        [$response, $failure] = $this->sendFrame(new BridgeProcess($config, new CommandContainer()), 'broken');

        self::assertNull($response);
        self::assertNull($failure);
        self::assertCount(1, $received);
        self::assertInstanceOf(JsonException::class, $received[0]);
        self::assertSame(JSON_ERROR_SYNTAX, $received[0]->getCode());
    }

    public function testInvalidJsonEscapesWithoutAHandler(): void
    {
        $process = new BridgeProcess(new Config(), new CommandContainer());
        [$response, $failure] = $this->sendFrame($process, 'broken');

        self::assertNull($response);
        self::assertInstanceOf(JsonException::class, $failure);
        self::assertSame(JSON_ERROR_SYNTAX, $failure->getCode());
    }

    public function testEmptyCommandIsRejected(): void
    {
        $process = new BridgeProcess(new Config(), new CommandContainer());
        $result = $this->exchange($process, '{"command":""}');
        self::assertSame(BridgeStatus::INVALID_PACKAGE, $result->status);
    }

    public function testMissingCommandIsReported(): void
    {
        $process = new BridgeProcess(new Config(), new CommandContainer());
        $result = $this->exchange($process, '{"command":"unknown"}');
        self::assertSame(BridgeStatus::COMMAND_NOT_FOUND, $result->status);
    }

    public function testResponseEncodingFailureGoesToHandlerWithoutSendingAPackage(): void
    {
        $received = [];
        $config = (new Config())->setOnException(static function (Throwable $error) use (&$received): void {
            $received[] = $error;
        });
        $command = $this->createStub(CommandInterface::class);
        $command->method('commandName')->willReturn('test');
        $command->method('exec')->willReturnCallback(static function (Package $request, Package $response): void {
            $response->args = "\xff";
        });
        $commands = new CommandContainer();
        $commands->set($command);
        [$response, $failure] = $this->sendFrame(new BridgeProcess($config, $commands), '{"command":"test"}');

        self::assertNull($response);
        self::assertNull($failure);
        self::assertCount(1, $received);
        self::assertInstanceOf(JsonException::class, $received[0]);
        self::assertSame(JSON_ERROR_UTF8, $received[0]->getCode());
    }

    public function testInvalidUtf8InCommandExceptionNeverEntersTheResponse(): void
    {
        $error = new RuntimeException("bad\xfftext");
        $process = $this->failingProcess(new Config(), $error);
        $response = $this->exchange($process, '{"command":"test"}', $error);

        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $response->status);
        self::assertSame('bridge server error', $response->msg);
        self::assertNull($response->args);
    }

    public function testCallableReceivesOriginalCommandException(): void
    {
        $handler = new class {
            public array $errors = [];

            public function handle(Throwable $error): void
            {
                $this->errors[] = $error;
            }
        };
        $callback = [$handler, 'handle'];
        $config = (new Config())->setOnException($callback);
        self::assertSame($callback, $config->getOnException());

        $error = new RuntimeException('command failed');
        $process = $this->failingProcess($config, $error);
        $response = $this->exchange($process, '{"command":"test"}');

        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $response->status);
        self::assertSame('bridge server error', $response->msg);
        self::assertSame([$error], $handler->errors);
    }

    public function testCommandErrorReachesCallbackAfterSocketCloses(): void
    {
        $error = new \TypeError('private details');
        $received = $closed = null;
        Coroutine\run(function () use ($error, &$received, &$closed): void {
            [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $server = Socket::import($local);
            $client = Socket::import($peer);
            $config = (new Config())->setOnException(
                static function (Throwable $exception) use ($server, &$received, &$closed): void {
                    $closed = $server->isClosed();
                    $received = $exception;
                }
            );

            Protocol::send($client, '{"command":"test"}', Deadline::after(1));
            $this->failingProcess($config, $error)->onAccept($server);
            $client->close();
        });

        self::assertTrue($closed);
        self::assertSame($error, $received);
    }

    public function testIncompleteRequestTimesOutAndClosesWithoutReply(): void
    {
        $process = new BridgeProcess((new Config())->setIoTimeout(0.05), new CommandContainer());
        $elapsed = $reply = null;
        Coroutine\run(static function () use ($process, &$elapsed, &$reply): void {
            [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $server = Socket::import($local);
            $client = Socket::import($peer);
            $client->sendAll(pack('N', 12) . 'x', 1);
            $start = hrtime(true);
            $process->onAccept($server);
            $elapsed = (hrtime(true) - $start) / 1e9;
            $reply = $client->recv(1, 1);
            $client->close();
        });

        self::assertGreaterThan(0.02, $elapsed);
        self::assertLessThan(0.5, $elapsed);
        self::assertSame('', $reply);
    }

    public function testCommandFailureEscapesAfterResponseWithoutCallback(): void
    {
        $error = new RuntimeException('command failure');
        $process = $this->failingProcess(new Config(), $error);
        $response = $this->exchange($process, '{"command":"test"}', $error);

        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $response->status);
        self::assertSame('bridge server error', $response->msg);
    }

    public function testCallbackReceivesOriginalExceptionAndItsOwnFailureEscapesOnce(): void
    {
        $error = new RuntimeException('command failure');
        $callbackFailure = new RuntimeException('callback failure');
        $received = [];
        $config = (new Config())->setOnException(
            static function (Throwable $exception) use (&$received, $callbackFailure): void {
                $received[] = $exception;
                throw $callbackFailure;
            }
        );
        $process = $this->failingProcess($config, $error);
        $response = $this->exchange($process, '{"command":"test"}', $callbackFailure);

        self::assertSame([$error], $received);
        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $response->status);
        self::assertSame('bridge server error', $response->msg);
    }

    private function failingProcess(Config $config, Throwable $error): BridgeProcess
    {
        $command = $this->createStub(CommandInterface::class);
        $command->method('commandName')->willReturn('test');
        $command->method('exec')->willThrowException($error);
        $commands = new CommandContainer();
        $commands->set($command);
        return new BridgeProcess($config, $commands);
    }

    private function exchange(BridgeProcess $process, string $body, ?Throwable $expected = null): Package
    {
        [$response, $failure] = $this->sendFrame($process, $body);
        self::assertSame($expected, $failure);
        self::assertIsString($response);
        $package = JsonCodec::decodeResponse($response);
        self::assertInstanceOf(Package::class, $package);
        return $package;
    }

    private function sendFrame(BridgeProcess $process, string $body): array
    {
        $response = $failure = $closed = $trailing = null;
        Coroutine\run(static function () use ($process, $body, &$response, &$failure, &$closed, &$trailing): void {
            [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $server = Socket::import($local);
            $client = Socket::import($peer);
            Protocol::send($client, $body, Deadline::after(1));
            try {
                $process->onAccept($server);
            } catch (Throwable $error) {
                $failure = $error;
            }
            $closed = $server->isClosed();
            $response = Protocol::receive($client, Deadline::after(1));
            $trailing = $client->recv(1, 1);
            $client->close();
        });

        self::assertTrue($closed);
        self::assertSame('', $trailing, 'Expected EOF after at most one response frame');
        return [$response, $failure];
    }
}
