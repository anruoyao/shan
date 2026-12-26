<?php
declare(strict_types=1);

namespace app\home\model;

use RuntimeException;

/** 可展示的红包业务错误；getCode() 为对应的 HTTP 状态码。 */
final class RedPacketException extends RuntimeException
{
    /** 可领取状态已结束时，前端可直接更新对应卡片，不依赖错误文案。 */
    public function __construct(string $message, int $status, ?\Throwable $previous = null, public readonly ?string $state = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
