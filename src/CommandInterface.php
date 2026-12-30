<?php

declare(strict_types=1);

namespace EasySwoole\Bridge;

interface CommandInterface
{
    public function commandName(): string;

    /**
     * 同一进程的多个协程会并发调用同一命令实例。请求级数据请保存在局部变量中。
     */
    public function exec(Package $request, Package $responsePackage): void;
}
