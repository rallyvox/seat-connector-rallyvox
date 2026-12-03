@extends('web::layouts.grids.12')

@section('title', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.alts'))
@section('page_header', 'RallyVox — ' . trans('seat-connector-rallyvox::seat.alts'))

@section('full')
  @if($error)
    <div class="alert alert-danger" role="alert">{{ $error }}</div>
  @elseif($missingScope)
    {{-- 令牌没勾 audit:read:说明怎么补,不当成故障 --}}
    <div class="card">
      <div class="card-body">
        <h5><i class="fas fa-user-lock"></i> {{ trans('seat-connector-rallyvox::seat.alts_scope_title') }}</h5>
        <p class="mb-0">{{ trans('seat-connector-rallyvox::seat.alts_scope_help') }}</p>
      </div>
    </div>
  @else
    <div class="callout callout-info">
      <p class="mb-0">{{ trans('seat-connector-rallyvox::seat.alts_help') }}</p>
    </div>

    @forelse($groups as $index => $group)
      <div class="card">
        <div class="card-header">
          <h3 class="card-title">
            {{ trans('seat-connector-rallyvox::seat.alts_group', ['number' => $index + 1]) }}
            <span class="badge badge-warning ml-1">{{ count($group) }}</span>
          </h3>
        </div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr>
                <th>{{ trans('seat-connector-rallyvox::seat.nickname') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.character') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.corporation') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.role') }}</th>
                <th>{{ trans('seat-connector-rallyvox::seat.joined_at') }}</th>
              </tr>
            </thead>
            <tbody>
              @foreach($group as $row)
                <tr>
                  <td>{{ $row['name'] }}</td>
                  <td>{{ $row['character'] === $row['name'] ? '—' : $row['character'] }}</td>
                  <td>@if($row['corpTicker'] !== '')<span title="{{ $row['corpName'] }}">[{{ $row['corpTicker'] }}]</span>@endif</td>
                  <td>{{ $row['role'] }}</td>
                  <td>{{ gmdate('Y-m-d H:i', $row['joinedAt']) }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    @empty
      <div class="card">
        <div class="card-body text-center text-muted">{{ trans('seat-connector-rallyvox::seat.alts_empty') }}</div>
      </div>
    @endforelse
  @endif
@stop
