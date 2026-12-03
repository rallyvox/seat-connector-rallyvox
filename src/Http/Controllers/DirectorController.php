<?php

// SPDX-License-Identifier: GPL-2.0-or-later

namespace RallyVox\Seat\Connector\Http\Controllers;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RallyVox\Seat\Connector\Api\ApiClient;
use RallyVox\Seat\Connector\Api\ApiException;
use RallyVox\Seat\Connector\Driver\SeatDirectory;
use RallyVox\Seat\Connector\Support\Reports;
use RallyVox\Seat\Connector\Support\Settings;
use Seat\Web\Http\Controllers\Controller;
use Warlof\Seat\Connector\Exceptions\DriverSettingsException;
use Warlof\Seat\Connector\Models\User;

/**
 * 军团总监面板:语音活跃度、作战频道点名(PAP)、同设备多号、作战集结通知。
 * 与驱动共用同一份配置和 HTTP 客户端,只读接口不落库。
 */
class DirectorController extends Controller
{
    public function activity(Request $request)
    {
        $inactive = $request->boolean('inactive');

        return $this->page('activity', fn (ApiClient $api) => [
            'rows'     => Reports::activity($api->members(), array_column($api->meta()['rooms'], 'name', 'id'), $inactive),
            'inactive' => $inactive,
            // 语音成员 id => 关联的 SeAT 账号,用来在表里对上是谁的号
            'accounts' => User::with('user')->where('connector_type', Settings::DRIVER)->get()->keyBy('connector_id'),
        ]);
    }

    public function rollcall(Request $request)
    {
        $room = (string) $request->query('room', '');

        return $this->page('rollcall', fn (ApiClient $api) => [
            'rooms'    => Reports::rooms($api->meta()),
            'room'     => $room,
            'rows'     => $room === '' ? null : Reports::rollcall($api->members(['room' => $room])),
            'taken_at' => now('UTC')->format('Y-m-d H:i:s'),
        ]);
    }

    public function export(Request $request)
    {
        $request->validate(['room' => 'required|string|max:64']);

        try {
            $rows = Reports::rollcall(SeatDirectory::api()->members(['room' => $request->query('room')]));
        } catch (DriverSettingsException|ApiException $e) {
            return redirect()->route('rallyvox.rollcall')->with('error', $this->reason($e));
        }

        $csv = Reports::csv($rows, [
            'character'      => trans('seat-connector-rallyvox::seat.character'),
            'corpTicker'     => trans('seat-connector-rallyvox::seat.corporation'),
            'allianceTicker' => trans('seat-connector-rallyvox::seat.alliance'),
            'name'           => trans('seat-connector-rallyvox::seat.nickname'),
            'muted'          => trans('seat-connector-rallyvox::seat.muted'),
        ]);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="rallyvox-rollcall-%s.csv"', now('UTC')->format('Ymd-His')),
        ]);
    }

    public function alts()
    {
        try {
            $groups = Reports::alts(SeatDirectory::api()->alts());
        } catch (ApiException $e) {
            // 令牌没有 audit:read:给出怎么补权限的说明,不当成错误
            if ($e->is('err.botScope')) {
                return view('seat-connector-rallyvox::alts', ['groups' => [], 'missingScope' => true, 'error' => null]);
            }

            return view('seat-connector-rallyvox::alts', ['groups' => [], 'missingScope' => false, 'error' => $this->reason($e)]);
        } catch (DriverSettingsException $e) {
            return view('seat-connector-rallyvox::alts', ['groups' => [], 'missingScope' => false, 'error' => $this->reason($e)]);
        }

        return view('seat-connector-rallyvox::alts', ['groups' => $groups, 'missingScope' => false, 'error' => null]);
    }

    public function alertForm()
    {
        return $this->page('alerts', fn (ApiClient $api) => ['rooms' => Reports::rooms($api->meta())]);
    }

    public function sendAlert(Request $request)
    {
        $request->validate([
            'title'    => 'required|string|max:40',
            'note'     => 'nullable|string|max:200',
            'room'     => 'required|string|max:64',
            'start_at' => 'nullable|date',
            'level'    => 'required|in:normal,urgent',
            'roles'    => 'nullable|array',
            'roles.*'  => 'in:member,vip,ca,ca2,guest',
        ]);

        $body = [
            'title'    => $request->input('title'),
            'note'     => (string) $request->input('note'),
            'room'     => $request->input('room'),
            'level'    => $request->input('level'),
            'external' => $request->boolean('external'),
        ];

        // 开始时间按 EVE 时间(UTC)填写;留空为立即
        if ($request->filled('start_at')) {
            $body['startAt'] = Carbon::parse($request->input('start_at'), 'UTC')->getTimestampMs();
        }

        // 不勾马甲 = 全员
        if ($request->filled('roles')) {
            $body['scope'] = ['type' => 'roles', 'roles' => array_values($request->input('roles'))];
        }

        try {
            SeatDirectory::api()->alert($body);
        } catch (DriverSettingsException|ApiException $e) {
            return redirect()->back()->withInput()->with('error', $this->reason($e));
        }

        return redirect()->back()->with('success', trans('seat-connector-rallyvox::seat.alert_sent'));
    }

    /** 拉数据并渲染页面;没配置好或接口报错时仍渲染页面,只显示错误说明 */
    private function page(string $view, Closure $data)
    {
        try {
            return view('seat-connector-rallyvox::' . $view, $data(SeatDirectory::api()) + ['error' => null]);
        } catch (DriverSettingsException|ApiException $e) {
            return view('seat-connector-rallyvox::' . $view, ['error' => $this->reason($e)]);
        }
    }

    private function reason(DriverSettingsException|ApiException $e): string
    {
        return $e instanceof ApiException ? ErrorText::of($e) : trans('seat-connector-rallyvox::seat.not_configured');
    }
}
