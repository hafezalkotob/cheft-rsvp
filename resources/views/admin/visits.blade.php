@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.visit_history'))
@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.visit_history')" :description="$event->title">
        <x-slot:actions><x-ui.button variant="secondary" :href="route('rsvp.admin.visits', ['event' => $event, 'csv' => 1] + request()->only('q', 'kind', 'slot_id', 'from', 'to'))">CSV</x-ui.button></x-slot:actions>
        <x-slot:navigation>@include('cheft-rsvp::admin.invitation-navigation')</x-slot:navigation>
        <form method="GET" action="{{ route('rsvp.admin.visits', $event, false) }}" class="ui-form-toolbar ui-filter-bar" data-ui-ajax-filter data-ui-ajax-target="#rsvp-visit-results">
            <x-ui.input type="search" name="q" :label="__('cheft-rsvp::ui.search')" :value="request('q')" :old-input="false" maxlength="100" />
            <x-ui.select name="kind" :label="__('cheft-rsvp::ui.visit_type')">
                <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                @foreach(['regular','repeat','unlisted','exception'] as $kind)<option value="{{ $kind }}" @selected(request('kind') === $kind)>{{ __('cheft-rsvp::ui.visit_'.$kind) }}</option>@endforeach
            </x-ui.select>
            <x-ui.select name="slot_id" :label="__('cheft-rsvp::ui.arrival_slot')">
                <option value="">{{ __('cheft-rsvp::ui.all') }}</option>
                @foreach($event->slots as $slot)<option value="{{ $slot->id }}" @selected((string) request('slot_id') === (string) $slot->id)>{{ $slot->label() }}</option>@endforeach
            </x-ui.select>
            <x-ui.input type="date" name="from" :label="__('cheft-rsvp::ui.date_from')" :value="request('from')" :old-input="false" />
            <x-ui.input type="date" name="to" :label="__('cheft-rsvp::ui.date_to')" :value="request('to')" :old-input="false" />
            <x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.search') }}</x-ui.button>
        </form>
        <div id="rsvp-visit-results">
            <p class="field-hint">@foreach($stats as $key => $value) {{ __('cheft-rsvp::ui.'.$key) }}: {{ $value }}@if(! $loop->last) · @endif @endforeach</p>
            <x-ui.table :caption="__('cheft-rsvp::ui.visit_history')">
                <x-slot:head><tr><th>{{ __('cheft-rsvp::ui.guest') }}</th><th>{{ __('cheft-rsvp::ui.visit_type') }}</th><th>{{ __('cheft-rsvp::ui.arrival_slot') }}</th><th>{{ __('cheft-rsvp::ui.actual_companions') }}</th><th>{{ __('cheft-rsvp::ui.verification_method') }}</th><th>{{ __('cheft-rsvp::ui.admission_reason') }}</th></tr></x-slot:head>
                @forelse($rows as $row)
                    <tr>
                        <td>{{ $row['name'] }}<br><bdi dir="ltr">{{ \App\Support\MobileNumber::display($row['mobile']) }}</bdi><br><small>{{ __('cheft-rsvp::ui.reception_operator') }}: {{ $row['operator'] ?? '—' }}</small></td>
                        <td>{{ __('cheft-rsvp::ui.visit_'.$row['kind']) }}<br>{{ app(\App\Support\DatePresenter::class)->dateTime($row['arrived_at']) }}</td>
                        <td>{{ $row['slot'] ?? __('cheft-rsvp::ui.no_arrival_slot') }}</td>
                        <td>{{ $row['companions'] }}</td>
                        <td>{{ __('cheft-rsvp::ui.verification_'.($row['method'] ?? 'unrecorded')) }}<br>{{ $row['without_rsvp'] === null ? __('cheft-rsvp::ui.unrecorded') : __('cheft-rsvp::ui.'.($row['without_rsvp'] ? 'without_rsvp' : 'with_rsvp')) }}</td>
                        <td>{{ $row['reason'] ?? '—' }} @if($row['blocked_reason'])<br><small>{{ $row['blocked_reason'] }}</small>@endif</td>
                    </tr>
                @empty<tr><td colspan="6">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
            </x-ui.table>
            <x-ui.pagination :paginator="$visits" />
        </div>
    </x-ui.page>
@endsection
