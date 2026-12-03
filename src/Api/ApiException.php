<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Api;

use RuntimeException;

/**
 * RallyVox 接口返回的错误。status 为 HTTP 状态码(连不上时为 0),errorCode 为 `err.xxx`。
 */
class ApiException extends RuntimeException
{
    public const NETWORK = 'err.network';

    public function __construct(public readonly int $status, public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode, $status);
    }

    public function is(string ...$codes): bool
    {
        return in_array($this->errorCode, $codes, true);
    }
}
