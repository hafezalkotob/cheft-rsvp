@extends('cheft-rsvp::layouts.guest')
@section('guest-page-class', 'rsvp-response-page rsvp-reception-page')
@section('title', __('cheft-rsvp::ui.reception'))
@section('rsvp-content')
    <section class="ui-page rsvp-response-card" aria-labelledby="rsvp-event-heading">
        <div class="ui-page-content">
            <x-ui.alert type="warning">{{ $arrivals->isNotEmpty() ? __('cheft-rsvp::ui.previously_attended') : $context['blocked'] }}</x-ui.alert>
            <p>{{ $guest->displayName() }} · <bdi dir="ltr">{{ \App\Support\MobileNumber::display($guest->mobile) }}</bdi></p>
            @if($arrivals->isNotEmpty())
                <x-ui.table :caption="__('cheft-rsvp::ui.previous_visits')" :wrap="true">
                    <x-slot:head>
                        <tr>
                            <th scope="col">{{ __('cheft-rsvp::ui.sms_variables.arrived_at') }}</th>
                            <th scope="col">{{ __('cheft-rsvp::ui.arrival_slot') }}</th>
                            <th scope="col">{{ __('cheft-rsvp::ui.actual_companions') }}</th>
                            <th scope="col">{{ __('cheft-rsvp::ui.reception_operator') }}</th>
                            <th scope="col">{{ __('cheft-rsvp::ui.admission_reason') }}</th>
                        </tr>
                    </x-slot:head>
                    @foreach($arrivals as $arrival)
                        @php($isEntry = $arrival instanceof \Hafezalkotob\CheftRsvp\Models\ReceptionEntry)
                        <tr>
                            <td>{{ app(\App\Support\DatePresenter::class)->dateTime($arrival->arrived_at) }}</td>
                            <td>{{ ($isEntry ? $arrival->slot_label : $arrival->slot?->label()) ?? __('cheft-rsvp::ui.no_arrival_slot') }}</td>
                            <td>{{ $arrival->companions }}</td>
                            <td>{{ $arrival->operator?->displayName() ?? '—' }}</td>
                            <td>{{ $isEntry ? $arrival->reason : '—' }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
            <form method="POST" action="{{ route('rsvp.reception.exception.store', $event) }}" class="rsvp-reception-form">
                @csrf
                <input type="hidden" name="request_key" value="{{ $context['request_key'] }}">
                <x-ui.select id="exception-slot" name="slot_id" :label="__('cheft-rsvp::ui.arrival_slot')">
                    <option value="">{{ __('cheft-rsvp::ui.no_arrival_slot') }}</option>
                    @foreach($slots as $slot)
                        <option value="{{ $slot->id }}" @selected((string) old('slot_id') === (string) $slot->id)>{{ $slot->label() }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input id="exception-companions" name="companions" type="number" :label="__('cheft-rsvp::ui.actual_companions')" value="0" min="0" :max="app(\Hafezalkotob\CheftRsvp\Services\Reception::class)->enforcesCompanionLimit() ? $event->max_companions : 20" required />
                <x-ui.textarea id="exception-reason" name="reason" :label="__('cheft-rsvp::ui.admission_reason')" minlength="10" maxlength="2000" required />
                <x-ui.checkbox id="exception-identity" name="identity_confirmed" value="1" :label="__('cheft-rsvp::ui.identity_checked_in_person')" required />
                <div class="ui-form-actions">
                    <x-ui.button type="submit">{{ __('cheft-rsvp::ui.admit_with_reason') }}</x-ui.button>
                    <x-ui.button :href="route('rsvp.reception.index', $event)" variant="secondary">{{ __('cheft-rsvp::ui.back') }}</x-ui.button>
                </div>
            </form>
        </div>
    </section>
@endsection
