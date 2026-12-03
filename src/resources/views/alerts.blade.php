@extends('web::layouts.grids.12')

@section('title', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.alerts'))
@section('page_header', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.alerts'))

@section('full')
  @if($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
  @else
    <div class="row">
      <div class="col-md-6">
        <div class="card">
          <div class="card-header">
            <h3 class="card-title"><i class="fas fa-bullhorn"></i> {{ trans('seat-connector-rallyvox::seat.alerts') }}</h3>
          </div>
          <div class="card-body">
            <form method="post" id="rallyvox-alert" action="{{ route('rallyvox.alerts.send') }}">
              {{ csrf_field() }}

              <div class="form-group">
                <label for="rallyvox-alert-title">{{ trans('seat-connector-rallyvox::seat.alert_title') }}</label>
                <input type="text" id="rallyvox-alert-title" name="title" class="form-control" maxlength="40" required value="{{ old('title') }}" />
              </div>

              <div class="form-group">
                <label for="rallyvox-alert-note">{{ trans('seat-connector-rallyvox::seat.alert_note') }}</label>
                <textarea id="rallyvox-alert-note" name="note" class="form-control" maxlength="200" rows="2">{{ old('note') }}</textarea>
              </div>

              <div class="form-group">
                <label for="rallyvox-alert-room">{{ trans('seat-connector-rallyvox::seat.alert_room') }}</label>
                <select id="rallyvox-alert-room" name="room" class="form-control" required>
                  <option value="">{{ trans('seat-connector-rallyvox::seat.choose_room') }}</option>
                  @foreach($rooms as $option)
                    <option value="{{ $option['id'] }}" @if(old('room') === $option['id']) selected @endif>
                      {{ $option['child'] ? '— ' : '' }}{{ $option['name'] }}{{ $option['hidden'] ? ' ' . trans('seat-connector-rallyvox::seat.hidden_mark') : '' }}
                    </option>
                  @endforeach
                </select>
              </div>

              <div class="form-group">
                <label for="rallyvox-alert-start">{{ trans('seat-connector-rallyvox::seat.alert_start') }}</label>
                <input type="datetime-local" id="rallyvox-alert-start" name="start_at" class="form-control" value="{{ old('start_at') }}" />
                <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.alert_start_help') }}</small>
              </div>

              <div class="form-group">
                <label>{{ trans('seat-connector-rallyvox::seat.alert_level') }}</label>
                <div>
                  @foreach(['normal', 'urgent'] as $level)
                    <div class="form-check form-check-inline">
                      <input type="radio" id="rallyvox-alert-level-{{ $level }}" name="level" class="form-check-input" value="{{ $level }}"
                             @if(old('level', 'normal') === $level) checked @endif />
                      <label class="form-check-label" for="rallyvox-alert-level-{{ $level }}">{{ trans('seat-connector-rallyvox::seat.alert_level_' . $level) }}</label>
                    </div>
                  @endforeach
                </div>
              </div>

              <div class="form-group">
                <label>{{ trans('seat-connector-rallyvox::seat.alert_audience') }}</label>
                <div>
                  @foreach(['ca', 'ca2', 'vip', 'member', 'guest'] as $role)
                    <div class="form-check form-check-inline">
                      <input type="checkbox" id="rallyvox-alert-role-{{ $role }}" name="roles[]" class="form-check-input" value="{{ $role }}"
                             @if(in_array($role, old('roles', []), true)) checked @endif />
                      <label class="form-check-label" for="rallyvox-alert-role-{{ $role }}">{{ trans('seat-connector-rallyvox::seat.role_' . $role) }}</label>
                    </div>
                  @endforeach
                </div>
                <small class="form-text text-muted">{{ trans('seat-connector-rallyvox::seat.alert_audience_help') }}</small>
              </div>

              <div class="form-check">
                <input type="checkbox" id="rallyvox-alert-external" name="external" class="form-check-input" value="1" @if(old('external')) checked @endif />
                <label class="form-check-label" for="rallyvox-alert-external">{{ trans('seat-connector-rallyvox::seat.alert_external') }}</label>
              </div>
            </form>
          </div>
          <div class="card-footer clearfix">
            <button type="submit" form="rallyvox-alert" class="btn btn-success float-right">
              <i class="fas fa-paper-plane"></i> {{ trans('seat-connector-rallyvox::seat.alert_send') }}
            </button>
          </div>
        </div>
      </div>
    </div>
  @endif
@stop
