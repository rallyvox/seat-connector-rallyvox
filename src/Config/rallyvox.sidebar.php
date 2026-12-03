<?php

// SPDX-License-Identifier: GPL-2.0-or-later

// SeAT 侧边栏的 RallyVox 子菜单;父菜单对持有任一权限的人可见,各项再按自己的权限过滤
return [
    'rallyvox' => [
        'name'          => 'RallyVox',
        'icon'          => 'fas fa-headset',
        'route_segment' => 'rallyvox',
        'permission'    => ['rallyvox.reports', 'rallyvox.audit', 'rallyvox.alerts', 'global.superuser'],
        'entries'       => [
            [
                'name'       => 'Voice Activity',
                'label'      => 'seat-connector-rallyvox::seat.activity',
                'icon'       => 'fas fa-chart-line',
                'route'      => 'rallyvox.activity',
                'permission' => 'rallyvox.reports',
            ],
            [
                'name'       => 'Roll Call',
                'label'      => 'seat-connector-rallyvox::seat.rollcall',
                'icon'       => 'fas fa-clipboard-check',
                'route'      => 'rallyvox.rollcall',
                'permission' => 'rallyvox.reports',
            ],
            [
                'name'       => 'Shared Devices',
                'label'      => 'seat-connector-rallyvox::seat.alts',
                'icon'       => 'fas fa-user-secret',
                'route'      => 'rallyvox.alts',
                'permission' => 'rallyvox.audit',
            ],
            [
                'name'       => 'Fleet Alert',
                'label'      => 'seat-connector-rallyvox::seat.alerts',
                'icon'       => 'fas fa-bullhorn',
                'route'      => 'rallyvox.alerts',
                'permission' => 'rallyvox.alerts',
            ],
            [
                'name'       => 'Settings',
                'label'      => 'seat-connector-rallyvox::seat.settings',
                'icon'       => 'fas fa-cogs',
                'route'      => 'rallyvox.settings',
                'permission' => 'global.superuser',
            ],
        ],
    ],
];
