# EasySwoole Bridge

Bridge 让同一台主机上的进程通过 Unix Domain Socket 调用命令。服务端用 PHP 和 Swoole 注册命令，客户端可以使用 PHP、Python 或其他支持 Unix Socket 和 JSON 的语言。

每次调用建立一条连接，发送一个请求，读取一个响应后关闭。**新版使用 UTF-8 JSON，请同时升级通信两端。** 传输仍使用本地 Unix Socket，跨主机调用需要另外的网络传输层。

## 安装

PHP 端需要 PHP 8.2 及以上的 8.x 版本、Swoole 6.2.0 及以上版本，以及支持 Unix Domain Socket 的系统。Composer 会安装 `easyswoole/process`。

```bash
composer require easyswoole/bridge
```

## 快速开始

把下面的示例文件放在含有 `vendor/` 的同一目录中。先在一个终端启动服务端，再从另一个终端运行任一客户端。

### 1. 启动 PHP 服务端

保存为 `server.php`，执行 `php server.php`。示例注册一个 `ping` 命令，原样返回参数，并附上消息 `pong`。

```php
<?php

declare(strict_types=1);

use EasySwoole\Bridge\Bridge;
use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Config;
use EasySwoole\Bridge\Package;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;

require __DIR__ . '/vendor/autoload.php';

final class PingCommand implements CommandInterface
{
    public function commandName(): string
    {
        return 'ping';
    }

    public function exec(Package $request, Package $responsePackage): void
    {
        $responsePackage->args = $request->args;
        $responsePackage->msg = 'pong';
    }
}

$config = (new Config())
    ->setServerName('Demo')
    ->setIoTimeout(3.0)
    ->setSocketFile(__DIR__ . '/demo.bridge.sock')
    ->setOnException(static function (Throwable $error): void {
        error_log((string) $error);
    });

$bridge = new Bridge($config);
$bridge->getCommandContainer()->set(new PingCommand());

$registry = new ProcessRegistry();
$bridge->attachRegistry($registry);
(new ProcessSupervisor($registry))->run();
```

**命令实例由协程共享。** 同一 Bridge 子进程会并发调用已注册对象的 `exec()`，每次请求都有独立的 `$request` 和 `$responsePackage`。把用户 ID、请求参数等放在局部变量中。若写入 `$this->userId`，等待数据库或网络操作时，其他协程可能覆盖它。

### 2. 使用 PHP 调用

保存为 `client.php`，执行 `php client.php`。`call()` 和 `send()` 都需要在 Swoole 协程中调用。

```php
<?php

declare(strict_types=1);

use EasySwoole\Bridge\Bridge;
use EasySwoole\Bridge\BridgeStatus;
use Swoole\Coroutine;

require __DIR__ . '/vendor/autoload.php';

Coroutine\run(static function (): void {
    $bridge = new Bridge();
    $bridge->getConfig()->setSocketFile(__DIR__ . '/demo.bridge.sock');

    $result = $bridge->call('ping', ['text' => '你好'], timeout: 3.0);
    if ($result->status !== BridgeStatus::SUCCESS) {
        throw new RuntimeException($result->msg ?? $result->status->value);
    }
    echo $result->msg, ' ', $result->args['text'], PHP_EOL;
});
```

预期输出为 `pong 你好`。也可以用 `Package::request('ping', $args)` 构造请求后调用 `$bridge->send($package)`。

`Package` 通过四个公开属性读写数据。请求使用 `$command` 和 `$args`，响应使用 `$status`、`$args` 和 `$msg`。Bridge 在调用 `exec()` 前将响应状态设为 `BridgeStatus::SUCCESS`。`Package::error($status, $message)` 会设置状态和消息，`$args` 默认为 `null`。

### 3. 使用 Python 调用

保存为 `client.py`，执行 `python3 client.py`。示例只使用 Python 标准库。注意先编码成 UTF-8 字节再计算长度，并循环读取直到收齐。

```python
import json
import socket
import struct
from pathlib import Path


def read_exact(sock, size):
    data = bytearray()
    while len(data) < size:
        chunk = sock.recv(min(65536, size - len(data)))
        if not chunk:
            raise EOFError("Bridge closed the connection before the frame was complete")
        data.extend(chunk)
    return data


request = {"command": "ping", "args": {"text": "你好"}}
body = json.dumps(request, ensure_ascii=False, allow_nan=False).encode("utf-8")
with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as sock:
    sock.settimeout(3)
    sock.connect(str(Path(__file__).resolve().with_name("demo.bridge.sock")))
    sock.sendall(struct.pack("!I", len(body)) + body)
    size, = struct.unpack("!I", read_exact(sock, 4))
    result = json.loads(read_exact(sock, size))

if result["status"] != "SUCCESS":
    raise RuntimeError(result.get("msg") or result["status"])
print(result["msg"], result["args"]["text"])
```

## 通信协议

请求和响应使用相同的帧格式。每条连接只处理一次调用。

| 偏移 | 长度 | 内容 |
| --- | --- | --- |
| 0 | 4 字节 | 无符号 32 位大端整数 N，表示 JSON 正文的字节数，不含长度头 |
| 4 | N 字节 | 一个 UTF-8 JSON 对象，无换行符或 NUL 结束符要求 |

请求示例

```json
{"command":"ping","args":{"text":"你好"}}
```

响应示例

```json
{"status":"SUCCESS","args":{"text":"你好"},"msg":"pong"}
```

| 字段 | 方向 | 约定 |
| --- | --- | --- |
| `command` | 请求 | 必填的非空字符串。匹配时忽略 ASCII 字母大小写，保留首尾空白。命令通过 `$request->command` 读取原始名称 |
| `args` | 双向 | 任意 JSON 值，省略时为 `null` |
| `status` | 响应 | 必填字符串，只允许下方列出的服务端响应状态 |
| `msg` | 响应 | 字符串或 `null`，省略时为 `null` |

**数据类型**

- Bridge 直接使用 PHP 的 `json_encode()` 和 `json_decode()`。`args` 的字段、类型和取值范围由业务代码检查。
- JSON 对象和列表统一解码为 PHP 数组，包括所有嵌套层级。用 `$args['text']` 或 `$args[0]` 访问数据。
- 再次编码时，键从 0 起连续排列的 PHP 数组编码为 JSON 列表，其他数组编码为 JSON 对象。因此 `{}` 和 `[]` 都会返回 `[]`，`{"0":"a","1":"b"}` 会返回 `["a","b"]`。
- 大整数 ID 建议用字符串传递，避免不同语言的数字精度差异。PHP 客户端和服务端均使用 `JSON_BIGINT_AS_STRING` 解码整个包，超出 PHP 整数范围的整数会变为字符串。这条规则也作用于 `command` 和 `msg`，发送方应显式使用 JSON 字符串。例如 `1e400` 可能解码为 `INF`，对数值范围有要求时请在业务中检查。
- 图片等任意二进制数据请由双方约定 Base64 字段，例如 `{"data_base64":"AP8="}`。Bridge 不会自动转换。

长度头可表示的正文范围为 1 到 4,294,967,295 字节。Bridge 分块读取，JSON 编解码仍需完整正文，实际可处理的数据量取决于可用内存和超时。请将 Socket 放在仅可信进程可访问的目录中。

## 接入已有服务

如果应用已有 Swoole Server，请沿用启动阶段创建的 `ProcessRegistry`。将服务端示例末尾创建注册表和启动 `ProcessSupervisor` 的部分替换为以下代码。Task、Crontab 等组件可以共用该注册表。

```php
$bridge->attachRegistry($registry);
// 所有组件登记完毕后，由应用统一挂载一次。
$registry->attachToServer($server);
$server->start();
```

- `attachRegistry()` 只登记进程。每个 Bridge 实例只能成功登记一次。进程 ID 为 `<serverName>.Bridge`，最长 63 字节，在注册表内必须唯一。
- 请在 `attachRegistry()` 前完成配置。登记后仍可修改 `Config`，但已登记的进程名和监听路径不会随之改变。此时修改 Socket 路径可能导致客户端连接到其他地址。
- 默认服务名为 `EasySwoole`。未设置路径时使用 `{系统临时目录}/{serverName}.bridge.sock`。路径最长 103 字节。不同进程的临时目录可能不同，跨语言调用建议显式指定同一绝对路径。
- 在启动进程前完成命令注册。使用 `CommandContainer::set($command)` 注册同名命令时，后者覆盖前者。例如先注册 `ping` 再注册 `PING`，调用任一名称都会执行后者。启动后修改父进程中的容器不会同步到子进程。

## 状态与异常

PHP 客户端用 `$result->status` 取得 `BridgeStatus` 枚举。`isResponseStatus()` 表示该状态能否用于服务端响应。

### 服务端响应

| `status` | 含义 |
| --- | --- |
| `SUCCESS` | 命令执行成功 |
| `COMMAND_NOT_FOUND` | 命令未注册 |
| `COMMAND_EXEC_ERROR` | 命令执行时抛出异常，`msg` 固定为 `bridge server error`，`args` 为 `null` |
| `INVALID_PACKAGE` | 请求帧完整且 JSON 解码成功，但协议字段无效 |

### 客户端本地错误

| 状态 | 含义 |
| --- | --- |
| `CONNECT_ERROR` | 连接失败或连接前已超时 |
| `SEND_ERROR` | 请求发送失败或超时 |
| `RECEIVE_ERROR` | 响应接收失败、接收超时或解码超时 |

上述本地错误和新包的初始状态 `UNINITIALIZED` 不能写入响应。若对端返回这些状态，PHP 客户端会将整个响应判为 `INVALID_PACKAGE`。

### 调用约定

**参数**　注册或发送空字符串命令名，或为响应指定不可用的状态，都会抛出 `InvalidArgumentException`。重复登记同一 Bridge 实例会抛出 `LogicException`。

**超时**　PHP 的 `call()` 和 `send()` 默认超时 3 秒，参数必须为有限正数。请求编码、连接、发送、接收和响应解码共用一个截止时间。同步 JSON 编解码只能在完成后检查是否超时，因此实际耗时可能超过设定值。

服务端通过 `Config::setIoTimeout(float $ioTimeout)` 设置单次读写的超时秒数，默认 3 秒。读取请求和写入响应分别计时。若读取超时、连接提前断开或帧长度为零，服务端直接关闭连接，不发送错误包。客户端超时不会取消已经开始执行的命令。

**JSON 编解码失败**　Bridge 使用 `JSON_THROW_ON_ERROR`。PHP 原生 JSON 错误会抛出 `JsonException`，`JsonSerializable::jsonSerialize()` 也可能抛出其他 `Throwable`。客户端的 `call()` 和 `send()` 会直接抛出这些异常。请求编码失败时尚未连接服务端。

服务端解码请求或编码响应失败时，Bridge 关闭连接并将原始 `Throwable` 交给 `onException`，不发送替代响应。此时 PHP 客户端因未收到完整响应而返回 `RECEIVE_ERROR`，无法从连接中取得服务端异常。

**命令异常**　仅当 `exec()` 抛出 `Throwable` 时，Bridge 才会丢弃命令已写入的响应数据，并尝试发送以下固定响应。无论是否配置 `onException`，客户端都不会收到原始异常消息。

```json
{"status":"COMMAND_EXEC_ERROR","args":null,"msg":"bridge server error"}
```

**服务端异常回调**

- `Config::setOnException(callable $callback)` 原样保存回调。Bridge 统一捕获请求处理期间抛出的 `Throwable`，先关闭连接，再将原始异常交给回调。回调正常返回时子进程继续服务。
- 未设置回调时，原始异常继续抛出。回调抛出异常时，该异常直接向上传递。两种情况都会导致当前 Bridge 子进程退出。
- 监听失败等进程异常由 Process 组件处理，不进入命令异常回调。

**送达确认**　服务端不重试发送失败的响应，也不等待客户端确认。业务需要确认送达时，请自行实现 ACK 机制。

## 测试

```bash
composer install
vendor/bin/phpunit
```
