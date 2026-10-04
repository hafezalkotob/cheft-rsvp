@extends('cheft-rsvp::layouts.panel')

@section('title', __('cheft-rsvp::ui.event_details'))

@section('rsvp-content')
    <x-ui.page :title="__('cheft-rsvp::ui.event_details')">
        <form
            method="POST"
            action="{{ $event->exists
                ? route('rsvp.admin.update', $event)
                : route('rsvp.admin.store') }}"
        >
            @csrf

            @if ($event->exists)
                @method('PUT')
            @endif

            <div class="rsvp-grid">
                @foreach (['title', 'venue'] as $field)
                    <x-ui.input
                        :id="'event-'.$field"
                        :name="$field"
                        :label="__('cheft-rsvp::ui.'.(
                            $field === 'title' ? 'event_title' : $field
                        ))"
                        :value="$event->{$field}"
                        :maxlength="$field === 'title' ? 160 : 255"
                        required
                    />
                @endforeach

                <x-ui.select
                    id="event-status"
                    name="status"
                    :label="__('cheft-rsvp::ui.status')"
                >
                    @foreach (['draft', 'published', 'closed'] as $status)
                        <option
                            value="{{ $status }}"
                            @selected(old('status', $event->status) === $status)
                        >
                            {{ __('cheft-rsvp::ui.'.$status) }}
                        </option>
                    @endforeach
                </x-ui.select>

                @foreach ([
                    'max_companions' => 20,
                    'early_minutes' => 240,
                    'late_minutes' => 240,
                ] as $field => $max)
                    <x-ui.input
                        :id="'event-'.$field"
                        :name="$field"
                        type="number"
                        :label="__('cheft-rsvp::ui.'.$field)"
                        :value="$event->{$field}"
                        min="0"
                        :max="$max"
                        required
                    />
                @endforeach

                @foreach (['response_deadline', 'change_deadline'] as $field)
                    <x-ui.date-time
                        :id="'event-'.$field"
                        :name="$field"
                        :label="__('cheft-rsvp::ui.'.$field)"
                        :value="$event->{$field}"
                    />
                @endforeach
            </div>

            <div class="rsvp-event-description">
                <x-ui.textarea
                    id="event-description"
                    name="description"
                    :label="__('cheft-rsvp::ui.description')"
                    :value="$event->description"
                    rows="4"
                    maxlength="5000"
                />
            </div>

            <div class="ui-form-actions rsvp-event-form-actions">
                <x-ui.button type="submit">
                    {{ __('cheft-rsvp::ui.save') }}
                </x-ui.button>
            </div>
        </form>
    </x-ui.page>
@endsection