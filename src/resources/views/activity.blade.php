@extends('web::layouts.grids.12')

@section('title', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.activity'))
@section('page_header', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.activity'))

@section('full')
  @if($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
  @else
    <div class="card">
      <div class="card-header">
        <h3 class="card-title">
          {{ trans('seat-connector-rallyvox::seat.activity') }}
          <span class="badge badge-secondary ml-1">{{ count($rows) }}</span>
        </h3>
        <div class="card-tools">
          <div class="btn-group btn-group-sm">
            <a href="{{ route('rallyvox.activity') }}" class="btn btn-default @if(! $inactive) active @endif">
              {{ trans('seat-connector-rallyvox::seat.filter_all') }}
            </a>
            <a href="{{ route('rallyvox.activity', ['inactive' => 1]) }}" class="btn btn-default @if($inactive) active @endif">
              {{ trans('seat-connector-rallyvox::seat.filter_inactive') }}
            </a>
          </div>
        </div>
      </div>
      <div class="card-body p-0 table-responsive">
        <table class="table table-sm table-hover mb-0">
          <thead>
            <tr>
              <th>{{ trans('seat-connector-rallyvox::seat.character') }}</th>
              <th>{{ trans('seat-connector-rallyvox::seat.corporation') }}</th>
              <th>{{ trans('seat-connector-rallyvox::seat.seat_account') }}</th>
              <th class="text-right">{{ trans('seat-connector-rallyvox::seat.voice_total') }}</th>
              <th class="text-right">{{ trans('seat-connector-rallyvox::seat.voice_week') }}</th>
              <th>{{ trans('seat-connector-rallyvox::seat.active_week') }}</th>
              <th class="text-right">{{ trans('seat-connector-rallyvox::seat.level') }}</th>
              <th>{{ trans('seat-connector-rallyvox::seat.current_room') }}</th>
            </tr>
          </thead>
          <tbody>
            @forelse($rows as $row)
              <tr>
                <td>
                  {{ $row['character'] }}
                  @if($row['name'] !== $row['character'])
                    <small class="text-muted">{{ $row['name'] }}</small>
                  @endif
                </td>
                <td>@if($row['corpTicker'] !== '')<span title="{{ $row['corpName'] }}">[{{ $row['corpTicker'] }}]</span>@endif</td>
                <td>{{ $accounts->get($row['id'])?->user?->name ?? '—' }}</td>
                <td class="text-right">{{ \RallyVox\Seat\Connector\Support\Reports::duration($row['voiceSeconds']) }}</td>
                <td class="text-right">{{ \RallyVox\Seat\Connector\Support\Reports::duration($row['weekVoiceSeconds']) }}</td>
                <td>
                  @if($row['active'])
                    <span class="badge badge-success">{{ trans('seat-connector-rallyvox::seat.active_yes') }}</span>
                  @elseif($row['weekVoiceSeconds'] === 0)
                    <span class="badge badge-danger">{{ trans('seat-connector-rallyvox::seat.active_none') }}</span>
                  @else
                    <span class="badge badge-secondary">{{ trans('seat-connector-rallyvox::seat.active_no') }}</span>
                  @endif
                </td>
                <td class="text-right">{{ $row['level'] }}</td>
                <td>
                  @if($row['room'] !== '')
                    <i class="fas fa-volume-up text-success"></i> {{ $row['room'] }}
                  @elseif($row['online'])
                    {{ trans('seat-connector-rallyvox::seat.online') }}
                  @else
                    <span class="text-muted">{{ trans('seat-connector-rallyvox::seat.offline') }}</span>
                  @endif
                </td>
              </tr>
            @empty
              <tr><td colspan="8" class="text-center text-muted">{{ trans('seat-connector-rallyvox::seat.empty') }}</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="card-footer text-muted">{{ trans('seat-connector-rallyvox::seat.activity_help') }}</div>
    </div>
  @endif
@stop
