<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\Bridge;
use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Config;
use EasySwoole\Bridge\Internal\BridgeProcess;
use EasySwoole\Bridge\Package;
use EasySwoole\Process\ProcessRegistry;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Process;

final class BridgeIntegrationTest extends TestCase
{
    private string $socketFile;
    private ?int $pid = null;

    protected function setUp(): void
    {
        $this->socketFile = sys_get_temp_dir() . '/bridge-integration-' . bin2hex(random_bytes(8)) . '.sock';
    }

    protected function tearDown(): void
    {
        if ($this->pid !== null && Process::kill($this->pid, 0)) {
            Process::kill($this->pid, SIGTERM);
            Process::wait(true);
        }
        @unlink($this->socketFile);
    }

    public function testMissingSocketReturnsConnectionError(): void
    {
        self::assertSame(BridgeStatus::CONNECT_ERROR, $this->call('missing')->status);
    }

    public function testTwoProcessesCanExchangeAPackage(): void
    {
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'echo';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                $responsePackage->args = $request->args;
                $responsePackage->msg = 'ok';
            }
        });

        $result = $this->call('echo', ['value' => 42]);

        self::assertSame(BridgeStatus::SUCCESS, $result->status);
        self::assertSame(['value' => 42], $result->args);
        self::assertSame('ok', $result->msg);
    }

    public function testOnlyAsciiCaseIsIgnoredWhenMatchingCommands(): void
    {
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'ping';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                $responsePackage->args = $request->command;
            }
        });

        self::assertSame('PiNg', $this->call('PiNg')->args);
        foreach ([' ping ', "\0ping\0", '   '] as $name) {
            self::assertSame(BridgeStatus::COMMAND_NOT_FOUND, $this->call($name)->status);
        }
    }

    public function testConcurrentCallsShareOneCommandWithSeparateRequestData(): void
    {
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'echo';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                $value = $request->args;
                Coroutine::sleep(0.01);
                $responsePackage->args = $value;
                $responsePackage->msg = (string) spl_object_id($this);
            }
        });

        $client = new Bridge((new Config())->setSocketFile($this->socketFile));
        $results = [];
        Coroutine\run(static function () use ($client, &$results): void {
            foreach (['A', 'B'] as $value) {
                Coroutine::create(static function () use ($client, $value, &$results): void {
                    $results[$value] = $client->call('echo', $value);
                });
            }
        });

        self::assertSame('A', $results['A']->args);
        self::assertSame('B', $results['B']->args);
        self::assertSame($results['A']->msg, $results['B']->msg);
    }

    public function testCommandFailureDiscardsPartialResponseAndHidesExceptionMessage(): void
    {
        $this->startServer(new class implements CommandInterface {
            private int $calls = 0;

            public function commandName(): string
            {
                return 'fail';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                ++$this->calls;
                if ($this->calls === 1) {
                    $responsePackage->args = INF;
                    $responsePackage->msg = 'partial response';
                    throw new \RuntimeException('expected command failure');
                }
                $responsePackage->msg = 'recovered';
            }
        }, static function (\Throwable $throwable): void {
        });

        $result = $this->call('fail');

        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $result->status);
        self::assertSame('bridge server error', $result->msg);
        self::assertNull($result->args);

        $recovered = $this->call('fail');
        self::assertSame(BridgeStatus::SUCCESS, $recovered->status);
        self::assertSame('recovered', $recovered->msg);
    }

    public function testResponseEncodingFailureReturnsDefaultErrorAndProcessKeepsServing(): void
    {
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'encode';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                $responsePackage->args = $request->args ? INF : 'ok';
            }
        }, static function (\JsonException $error): void {
            if ($error->getCode() !== JSON_ERROR_INF_OR_NAN) {
                throw $error;
            }
        });

        $error = $this->call('encode', true);
        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $error->status);
        self::assertSame('bridge server error', $error->msg);
        self::assertNull($error->args);
        $next = $this->call('encode', false);
        self::assertSame(BridgeStatus::SUCCESS, $next->status);
        self::assertSame('ok', $next->args);
    }

    public function testSerializerThrowablesReachHandlerAndProcessKeepsServing(): void
    {
        $command = new class implements CommandInterface, \JsonSerializable {
            public array $handled = [];
            private \Throwable $failure;

            public function commandName(): string
            {
                return 'serialize';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                if ($request->args === null) {
                    $responsePackage->args = $this->handled;
                    return;
                }
                $this->failure = $request->args === 'error' ? new \TypeError() : new \RuntimeException();
                $responsePackage->args = $this;
            }

            public function jsonSerialize(): mixed
            {
                throw $this->failure;
            }

            public function onException(\Throwable $error): void
            {
                $this->handled[] = $error === $this->failure ? $error::class : 'unexpected';
            }
        };
        $this->startServer($command, [$command, 'onException']);

        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $this->call('serialize', 'exception')->status);
        self::assertSame(BridgeStatus::COMMAND_EXEC_ERROR, $this->call('serialize', 'error')->status);
        $next = $this->call('serialize');
        self::assertSame(BridgeStatus::SUCCESS, $next->status);
        self::assertSame([\RuntimeException::class, \TypeError::class], $next->args);
    }

    public function testReceiveTimeoutReturnsPackageError(): void
    {
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'slow';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                Coroutine::sleep(0.2);
            }
        });

        $startedAt = microtime(true);
        $result = $this->call('slow', null, 0.05);
        $elapsed = microtime(true) - $startedAt;

        self::assertSame(BridgeStatus::RECEIVE_ERROR, $result->status);
        self::assertSame('receive package from server error', $result->msg);
        self::assertLessThan(0.15, $elapsed);
    }

    public function testLargeUtf8PayloadRoundTripsWithoutSizeConfiguration(): void
    {
        $body = str_repeat("你好🌍", 420_000) . "\0tail";
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'large-echo';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                $responsePackage->args = $request->args;
            }
        });

        $result = $this->call('large-echo', $body, 2.0);

        self::assertSame(BridgeStatus::SUCCESS, $result->status);
        self::assertSame($body, $result->args);
    }

    public function testNonPhpClientCanSendJsonWithoutPackageMetadata(): void
    {
        $this->startServer(new class implements CommandInterface {
            public function commandName(): string
            {
                return 'ping';
            }

            public function exec(Package $request, Package $responsePackage): void
            {
                $responsePackage->args = $request->args;
                $responsePackage->msg = '收到';
            }
        });

        $body = '{"command":"ping","args":{"text":"你好🌍","items":[true,null,42],"obj":{},"list":[]}}';
        $socket = stream_socket_client('unix://' . $this->socketFile, timeout: 1);
        self::assertIsResource($socket);
        try {
            stream_set_timeout($socket, 1);
            fwrite($socket, pack('N', strlen($body)) . $body);
            $frame = stream_get_contents($socket);
        } finally {
            fclose($socket);
        }

        $json = substr($frame, 4);
        self::assertSame(strlen($json), unpack('N', substr($frame, 0, 4))[1]);
        $response = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('SUCCESS', $response['status']);
        self::assertSame('收到', $response['msg']);
        self::assertSame(json_decode($body, true)['args'], $response['args']);
        self::assertStringContainsString('"obj":[]', $json);
    }

    private function startServer(
        CommandInterface $command,
        ?callable $onException = null
    ): void
    {
        $bridge = new Bridge();
        $bridge->getConfig()->setServerName('PhpUnit')->setSocketFile($this->socketFile);
        $bridge->getCommandContainer()->set($command);
        if ($onException !== null) {
            $bridge->getConfig()->setOnException($onException);
        }

        $registry = new ProcessRegistry(8);
        $bridge->attachRegistry($registry);
        $process = $registry->getProcess('PhpUnit.Bridge');
        self::assertInstanceOf(BridgeProcess::class, $process);
        $pid = $process->getSwooleProcess()->start();
        self::assertIsInt($pid);
        self::assertGreaterThan(0, $pid);
        $this->pid = $pid;

        $deadline = microtime(true) + 2.0;
        while (!file_exists($this->socketFile) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFileExists($this->socketFile, 'Bridge child process did not create its socket in time');
        self::assertSame($pid, $registry->getProcessInfo('PhpUnit.Bridge')['pid']);
    }

    private function call(string $command, mixed $args = null, float $timeout = 1.0): Package
    {
        $result = null;
        Coroutine\run(function () use ($command, $args, $timeout, &$result): void {
            $bridge = new Bridge((new Config())->setSocketFile($this->socketFile));
            $result = $bridge->call($command, $args, $timeout);
        });

        self::assertInstanceOf(Package::class, $result);
        return $result;
    }
}
