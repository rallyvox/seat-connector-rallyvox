<?php

// SPDX-License-Identifier: GPL-2.0-or-later

// 驱动定义,合并到 seat-connector.drivers.rallyvox(结构由 Warlof\Seat\Connector\Drivers\Driver 校验)。
// 连接器自带的设置卡片只会渲染复选框与文本框,完整的配置页(下拉、脱敏令牌、测试连接)在 RallyVox → Settings。
return [
    'name'     => 'rallyvox',
    'icon'     => 'fas fa-headset',
    'client'   => \RallyVox\Seat\Connector\Driver\RallyVoxClient::class,
    'settings' => [
        [
            'name'  => 'base_url',
            'label' => 'seat-connector-rallyvox::seat.base_url',
            'type'  => 'url',
        ],
        [
            'name'  => 'bot_token',
            'label' => 'seat-connector-rallyvox::seat.bot_token',
            'type'  => 'password',
        ],
        [
            'name'  => 'nickname_format',
            'label' => 'seat-connector-rallyvox::seat.nickname_format',
            'type'  => 'text',
        ],
        [
            'name'  => 'sync_alts',
            'label' => 'seat-connector-rallyvox::seat.sync_alts',
            'type'  => 'checkbox',
        ],
        [
            'name'  => 'kick_mode',
            'label' => 'seat-connector-rallyvox::seat.kick_mode_plain',
            'type'  => 'text',
        ],
        [
            'name'  => 'sync_blacklist',
            'label' => 'seat-connector-rallyvox::seat.sync_blacklist',
            'type'  => 'checkbox',
        ],
        [
            'name'  => 'removal_guard',
            'label' => 'seat-connector-rallyvox::seat.removal_guard_plain',
            'type'  => 'text',
        ],
    ],
];
