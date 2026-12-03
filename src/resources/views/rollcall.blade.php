@extends('web::layouts.grids.12')

@section('title', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.rollcall'))
@section('page_header', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.rollcall'))

@section('full')
  @if($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
  @else
    <div class="card">
      <div class="card-body">
        <form method="get" action="{{ route('rallyvox.rollcall') }}" class="form-inline">
          <label for="rallyvox-room" class="mr-2">{{ trans('seat-connector-rallyvox::seat.room') }}</label>
          <select id="rallyvox-room" name="room" class="form-control mr-2" required>
            <option value="">{{ trans('seat-connector-rallyvox::seat.choose_room') }}</option>
            @foreach($rooms as $option)
              <option value="{{ $option['id'] }}" @if($room === $option['id']) selected @endif>
                {{ $option['child'] ? '— ' : '' }}{{ $option['name'] }}{{ $option['hidden'] ? ' ' . trans('seat-connector-rallyvox::seat.hidden_mark') : '' }}
              </option>
            @endforeach
          </select>
          <button type="submit" class="btn btn-success">
            <i class="fas fa-clipboard-check"></i> {{ trans('seat-connector-rallyvox::seat.take_rollcall') }}
          </button>
        </form>
      </div>
    </div>

    @if($rows !== null)
      <div class="card">
        <div class="card-header">
          <h3 class="card-title">
            {{ trans('seat-connector-rallyvox::seat.rollcall_result', ['count' => count($rows), 'time' => $taken_at]) }}
          </h3>
          <div class="card-tools">
            <button type="button" class="btn btn-default btn-sm" id="rallyvox-copy" @if(count($rows) === 0) disabled @endif>
              <i class="fas fa-copy"></i> {{ trans('seat-connector-rallyvox::seat.copy_names') }}
            </button>
            <a href="{{ route('rallyvox.rollcall.export', ['room' => $room]) }}" class="btn btn-default btn-sm @if(count($rows) === 0) disabled @endif">
              <i class="fas fa-file-csv"></i> {{ trans('seat-connector-rallyvox::seat.export_csv') }}
            </a>
          </div>
        </div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-sm table-hover mb-0">
            <thead>
              <tr>
                <th>{{ trans('seat-connector-rallyvox::seat.character') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.corporation') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.alliance') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.nickname') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.status') }}</th>
              </tr>
            </thead>
            <tbody>
              @forelse($rows as $row)
                <tr>
                  <td class="rallyvox-character">{{ $row['character'] }}</td>
                  <td>@if($row['corpTicker'] !== '')<span title="{{ $row['corpName'] }}">[{{ $row['corpTicker'] }}]</span>@endif</td>
                  <td>{{ $row['allianceTicker'] }}</td>
                  <td>{{ $row['name'] }}</td>
                  <td>
                    @if($row['muted'])
                      <span class="badge badge-warning">{{ trans('seat-connector-rallyvox::seat.muted') }}</span>
                    @else
                      <span class="badge badge-success">{{ trans('seat-connector-rallyvox::seat.in_room') }}</span>
                    @endif
                  </td>
                </tr>
              @empty
                <tr><td colspan="5" class="text-center text-muted">{{ trans('seat-connector-rallyvox::seat.rollcall_empty') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div class="card-footer text-muted">{{ trans('seat-connector-rallyvox::seat.rollcall_help') }}</div>
      </div>
    @endif
  @endif
@stop

@push('javascript')
  <script>
    // 一键复制名单:每行一个 EVE 主角色名
    $('#rallyvox-copy').on('click', function () {
      var names = $('.rallyvox-character').map(function () { return $(this).text().trim(); }).get().join('\n');
      var button = $(this);
      navigator.clipboard.writeText(names).then(function () {
        button.removeClass('btn-default').addClass('btn-success');
      });
    });
  </script>
@endpush
