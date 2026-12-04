@extends('web::layouts.grids.12')

@section('title', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.join_voice'))
@section('page_header', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.join_voice'))

@section('full')
  <div class="row justify-content-center">
    <div class="col-md-6">
      <div class="card">
        <div class="card-header">
          <h3 class="card-title"><i class="fas fa-headset"></i> {{ trans('seat-connector-rallyvox::seat.join_voice') }}</h3>
        </div>
        <div class="card-body text-center">
          @if($error)
            <div class="alert alert-danger mb-3" role="alert">{{ $error }}</div>
            <a href="{{ route('seat-connector.identities') }}" class="btn btn-default">{{ trans('seat-connector-rallyvox::seat.back_to_identities') }}</a>
          @else
            <p class="lead mb-1">{{ $member['name'] }}</p>
            <p class="text-muted">{{ trans('seat-connector-rallyvox::seat.activate_ready') }}</p>
            {{-- 一次性链接:打开后是 RallyVox 的确认页,玩家点「确认登录」才消费令牌 --}}
            <a href="{{ $url }}" class="btn btn-success btn-lg" rel="noopener noreferrer">
              <i class="fas fa-sign-in-alt"></i> {{ trans('seat-connector-rallyvox::seat.enter_voice') }}
            </a>
            <p class="text-muted mt-3 mb-0">
              {{ trans('seat-connector-rallyvox::seat.activate_expires', ['time' => gmdate('H:i', $expiresAt)]) }}<br>
              {{ trans('seat-connector-rallyvox::seat.activate_private') }}
            </p>
            @if($aliasEnabled)
              <hr>
              {{-- 选填:不填也能直接进语音;保存后回到本页,昵称与登录链接一起刷新 --}}
              <form method="post" action="{{ route('seat-connector.drivers.rallyvox.alias') }}" class="text-left">
                @csrf
                <div class="form-group mb-0">
                  <label for="rallyvox-alias">{{ trans('seat-connector-rallyvox::seat.alias_label') }}</label>
                  <div class="input-group">
                    <input type="text" class="form-control" id="rallyvox-alias" name="alias" value="{{ $alias }}" maxlength="32" autocomplete="off">
                    <div class="input-group-append">
                      <button type="submit" class="btn btn-primary">{{ trans('seat-connector-rallyvox::seat.alias_save') }}</button>
                    </div>
                  </div>
                  <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.alias_help') }}</small>
                </div>
              </form>
            @endif
          @endif
        </div>
      </div>
    </div>
  </div>
@stop
