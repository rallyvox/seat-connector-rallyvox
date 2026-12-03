<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Http\Controllers;

use RallyVox\Seat\Connector\Api\ApiException;

/**
 * 把 RallyVox 的错误码换成当前界面语言的说明;语言包里没有的错误码退回服务端给的原文。
 */
final class ErrorText
{
    public static function of(ApiException $e): string
    {
        // err.botProtectedRole => seat-connector-rallyvox::seat.errors.botProtectedRole
        $key = 'seat-connector-rallyvox::seat.errors.' . substr($e->errorCode, 4);
        $text = trans($key);

        return $text === $key ? sprintf('%s (%s)', $e->getMessage(), $e->errorCode) : $text;
    }
}
