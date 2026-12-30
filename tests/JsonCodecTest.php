<?php

declare(strict_types=1);

namespace EasySwoole\Bridge\Tests;

use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\Internal\JsonCodec;
use EasySwoole\Bridge\Package;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonCodecTest extends TestCase
{
    public function testRequestHasOnlyCommandAndArguments(): void
    {
        $request = Package::request(' ping ', ['text' => '你好', 'list' => [true, 1.0, null]]);
        self::assertSame(
            '{"command":" ping ","args":{"text":"你好","list":[true,1.0,null]}}',
            JsonCodec::encodeRequest($request)
        );
        self::assertNull(JsonCodec::decodeRequest('{"command":"ping"}')->args);
    }

    public function testResponseUsesStableStringStatus(): void
    {
        $response = Package::error(BridgeStatus::COMMAND_EXEC_ERROR, '失败');
        self::assertSame(
            '{"status":"COMMAND_EXEC_ERROR","args":null,"msg":"失败"}',
            JsonCodec::encodeResponse($response)
        );
        $parsed = JsonCodec::decodeResponse('{"status":"SUCCESS","args":false}');
        self::assertSame(BridgeStatus::SUCCESS, $parsed->status);
        self::assertFalse($parsed->args);
        self::assertNull($parsed->msg);
    }

    public function testObjectsAndListsDecodeToArraysInBothDirections(): void
    {
        $args = '[{},[],{"0":"a","1":"b"},{"nested":{"x":1}}]';
        $expected = [[], [], ['a', 'b'], ['nested' => ['x' => 1]]];

        $request = JsonCodec::decodeRequest('{"command":"echo","args":' . $args . '}');
        $response = JsonCodec::decodeResponse('{"status":"SUCCESS","args":' . $args . '}');
        self::assertSame($expected, $request->args);
        self::assertSame($expected, $response->args);
        self::assertSame(
            '{"command":"echo","args":[[],[],["a","b"],{"nested":{"x":1}}]}',
            JsonCodec::encodeRequest($request)
        );
    }

    public function testLargeIntegersAreDecodedWithoutRounding(): void
    {
        $request = JsonCodec::decodeRequest('{"command":"echo","args":9223372036854775808}');
        self::assertSame('9223372036854775808', $request->args);
    }

    public function testInvalidRequestJsonThrows(): void
    {
        $this->expectException(JsonException::class);
        JsonCodec::decodeRequest('{"command":"ping","args":NaN}');
    }

    public function testInvalidResponseJsonThrows(): void
    {
        $this->expectException(JsonException::class);
        JsonCodec::decodeResponse('{');
    }

    public function testDecodedArgumentsFollowNativeJsonSemantics(): void
    {
        $json = '{"command":"ping","args":{"values":[1e400]}}';
        self::assertSame(json_decode($json, true)['args'], JsonCodec::decodeRequest($json)->args);
    }

    public static function invalidRequests(): iterable
    {
        yield ['{}'];
        yield ['null'];
        yield ['[]'];
        yield ['{"command":42}'];
        yield ['{"command":""}'];
    }

    #[DataProvider('invalidRequests')]
    public function testRequestMustHaveAValidCommand(string $body): void
    {
        self::assertNull(JsonCodec::decodeRequest($body));
    }

    public static function invalidResponses(): iterable
    {
        yield ['[]'];
        yield ['{"status":1}'];
        yield ['{"status":"UNKNOWN"}'];
        yield ['{"status":"SUCCESS","msg":false}'];
    }

    #[DataProvider('invalidResponses')]
    public function testResponseMustHaveAValidStatusAndMessage(string $body): void
    {
        self::assertNull(JsonCodec::decodeResponse($body));
    }

    public function testDeepestEncodableRequestCanBeReadBack(): void
    {
        $args = 1;
        for ($depth = 1; $depth < 512; ++$depth) {
            $args = [$args];
        }
        $payload = JsonCodec::encodeRequest(Package::request('echo', $args));
        self::assertNotNull(JsonCodec::decodeRequest($payload));

        $this->expectException(JsonException::class);
        JsonCodec::encodeRequest(Package::request('echo', [$args]));
    }

    public static function localStatuses(): iterable
    {
        yield [BridgeStatus::UNINITIALIZED];
        yield [BridgeStatus::CONNECT_ERROR];
        yield [BridgeStatus::SEND_ERROR];
        yield [BridgeStatus::RECEIVE_ERROR];
    }

    #[DataProvider('localStatuses')]
    public function testLocalStatusCannotCrossTheWire(BridgeStatus $status): void
    {
        self::assertFalse($status->isResponseStatus());
        self::assertNull(JsonCodec::decodeResponse(json_encode(['status' => $status->value])));

        $this->expectException(InvalidArgumentException::class);
        JsonCodec::encodeResponse(Package::error($status, 'local'));
    }

    public function testAllResponseStatusesRoundTrip(): void
    {
        foreach ([
            BridgeStatus::SUCCESS,
            BridgeStatus::INVALID_PACKAGE,
            BridgeStatus::COMMAND_NOT_FOUND,
            BridgeStatus::COMMAND_EXEC_ERROR,
        ] as $status) {
            $response = new Package();
            $response->status = $status;
            self::assertTrue($status->isResponseStatus());
            self::assertSame($status, JsonCodec::decodeResponse(JsonCodec::encodeResponse($response))->status);
        }
    }

    public function testNonFiniteArgumentsCannotBeEncoded(): void
    {
        $this->expectException(JsonException::class);
        JsonCodec::encodeRequest(Package::request('echo', ['values' => [INF]]));
    }

    public function testInvalidUtf8InResponseDataIsRejected(): void
    {
        $response = new Package();
        $response->status = BridgeStatus::SUCCESS;
        $response->args = "\xff";
        $this->expectException(JsonException::class);
        JsonCodec::encodeResponse($response);
    }

    public function testInvalidUtf8IsRejected(): void
    {
        $this->expectException(JsonException::class);
        JsonCodec::encodeRequest(Package::request('binary', "\xff"));
    }
}
