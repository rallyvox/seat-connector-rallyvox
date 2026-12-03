<?php

// SPDX-License-Identifier: GPL-2.0-or-later

// 总监面板的访问权限(注册到 rallyvox 作用域,即 rallyvox.reports 等);默认谁都没有,由管理员在 SeAT 角色里勾选
return [
    'reports' => [
        'label'       => 'seat-connector-rallyvox::seat.permission_reports',
        'description' => 'seat-connector-rallyvox::seat.permission_reports_description',
    ],
    'audit' => [
        'label'       => 'seat-connector-rallyvox::seat.permission_audit',
        'description' => 'seat-connector-rallyvox::seat.permission_audit_description',
    ],
    'alerts' => [
        'label'       => 'seat-connector-rallyvox::seat.permission_alerts',
        'description' => 'seat-connector-rallyvox::seat.permission_alerts_description',
    ],
];
