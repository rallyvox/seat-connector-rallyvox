@extends('web::layouts.grids.12')

@section('title', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.settings'))
@section('page_header', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.settings'))

@section('full')
  <div class="row">
    <div class="col-md-6">
      <div class="card">
        <div class="card-header">
          <h3 class="card-title"><i class="fas fa-headset"></i> {{ trans('seat-connector-rallyvox::seat.settings') }}</h3>
        </div>
        <div class="card-body">
          <form method="post" id="rallyvox-settings" action="{{ route('seat-connector.drivers.rallyvox.settings') }}">
            {{ csrf_field() }}

            <div class="form-group">
              <label for="rallyvox-base-url">{{ trans('seat-connector-rallyvox::seat.base_url') }}</label>
              <input type="url" id="rallyvox-base-url" name="base_url" class="form-control" required
                     placeholder="https://voice.example.com" value="{{ old('base_url', $settings->base_url ?? '') }}" />
            </div>

            <div class="form-group">
              <label for="rallyvox-bot-token">{{ trans('seat-connector-rallyvox::seat.bot_token') }}</label>
              {{-- 只回显脱敏值;留空或不改就沿用库里已加密保存的令牌 --}}
              <input type="password" id="rallyvox-bot-token" name="bot_token" class="form-control" autocomplete="new-password"
                     placeholder="{{ $settings->bot_token ?? 'rvx_bot_...' }}" />
              <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.bot_token_help') }}</small>
            </div>

            <div class="form-group">
              <label for="rallyvox-nickname-format">{{ trans('seat-connector-rallyvox::seat.nickname_format') }}</label>
              <input type="text" id="rallyvox-nickname-format" name="nickname_format" class="form-control" maxlength="120"
                     value="{{ old('nickname_format', $settings->nickname_format ?? \RallyVox\Seat\Connector\Support\Settings::DEFAULT_FORMAT) }}" />
              <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.nickname_format_help') }}</small>
            </div>

            <div class="form-group">
              <label for="rallyvox-kick-mode">{{ trans('seat-connector-rallyvox::seat.kick_mode') }}</label>
              <select id="rallyvox-kick-mode" name="kick_mode" class="form-control">
                @foreach(\RallyVox\Seat\Connector\Support\Settings::KICK_MODES as $mode)
                  <option value="{{ $mode }}" @if(old('kick_mode', $settings->kick_mode ?? 'kick') === $mode) selected @endif>
                    {{ trans('seat-connector-rallyvox::seat.kick_mode_' . $mode) }}
                  </option>
                @endforeach
              </select>
              <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.kick_mode_help') }}</small>
            </div>

            <div class="form-group">
              <label for="rallyvox-removal-guard">{{ trans('seat-connector-rallyvox::seat.removal_guard') }}</label>
              <input type="number" id="rallyvox-removal-guard" name="removal_guard" class="form-control" min="0" max="100" step="1"
                     value="{{ old('removal_guard', $settings->removal_guard ?? \RallyVox\Seat\Connector\Support\Settings::REMOVAL_GUARD) }}" />
              <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.removal_guard_help') }}</small>
            </div>

            <div class="form-check">
              {{-- 还没保存过配置时默认勾上 --}}
              <input type="checkbox" id="rallyvox-sync-alts" name="sync_alts" class="form-check-input" value="1"
                     @if($settings->sync_alts ?? true) checked @endif />
              <label class="form-check-label" for="rallyvox-sync-alts">{{ trans('seat-connector-rallyvox::seat.sync_alts') }}</label>
              <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.sync_alts_help') }}</small>
            </div>

            <div class="form-check mt-2">
              <input type="checkbox" id="rallyvox-sync-blacklist" name="sync_blacklist" class="form-check-input" value="1"
                     @if($settings->sync_blacklist ?? false) checked @endif />
              <label class="form-check-label" for="rallyvox-sync-blacklist">{{ trans('seat-connector-rallyvox::seat.sync_blacklist') }}</label>
              <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.sync_blacklist_help') }}</small>
            </div>
          </form>
        </div>
        <div class="card-footer clearfix">
          <form method="post" action="{{ route('rallyvox.settings.test') }}" class="d-inline">
            {{ csrf_field() }}
            <button type="submit" class="btn btn-default" @if(! $settings) disabled @endif>
              <i class="fas fa-plug"></i> {{ trans('seat-connector-rallyvox::seat.test_connection') }}
            </button>
          </form>
          <button type="submit" form="rallyvox-settings" class="btn btn-success float-right">
            {{ trans('seat-connector-rallyvox::seat.save_and_test') }}
          </button>
        </div>
      </div>
    </div>

    <div class="col-md-6">
      <div class="card">
        <div class="card-header">
          <h3 class="card-title">{{ trans('seat-connector-rallyvox::seat.next_steps') }}</h3>
        </div>
        <div class="card-body">
          <ol class="pl-3 mb-0">
            <li>{{ trans('seat-connector-rallyvox::seat.step_token') }}</li>
            <li>{{ trans('seat-connector-rallyvox::seat.step_sets') }}</li>
            <li>{{ trans('seat-connector-rallyvox::seat.step_access') }}</li>
            <li>{{ trans('seat-connector-rallyvox::seat.step_join') }}</li>
          </ol>
        </div>
      </div>
    </div>
  </div>
@stop
