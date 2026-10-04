@extends('cheft-rsvp::layouts.panel')

@section('title', $event->title)

@section('rsvp-content')
    <x-ui.page
        :title="$event->title"
        :description="$event->venue"
    >
        <x-slot:actions>
            <x-ui.button
                :href="route('rsvp.admin.edit', $event)"
                variant="secondary"
            >
                {{ __('cheft-rsvp::ui.edit') }}
            </x-ui.button>
        </x-slot:actions>

        <h2>{{ __('cheft-rsvp::ui.slots') }}</h2>
        <p>{{ __('cheft-rsvp::ui.slot_rules') }}</p>

        @foreach ($event->slots as $slot)
            @php
                $slotFormKey = 'edit-'.$slot->id;
                $isOldSlotForm = old('_slot_form') === $slotFormKey;
            @endphp

            <details class="rsvp-box" @if ($isOldSlotForm) open @endif>
                <summary>
                    <bdi dir="ltr">{{ $slot->label() }}</bdi>
                    · {{ $slot->reserved }} / {{ $slot->capacity }}

                    @unless ($slot->enabled)
                        · {{ __('cheft-rsvp::ui.disabled') }}
                    @endunless
                </summary>

                <form
                    method="POST"
                    action="{{ route('rsvp.admin.slots.update', [$event, $slot]) }}"
                    class="rsvp-slot-form"
                >
                    @csrf
                    @method('PUT')

                    <input
                        type="hidden"
                        name="_slot_form"
                        value="{{ $slotFormKey }}"
                    >

                    @include('cheft-rsvp::admin.slot-fields', [
                        'slot' => $slot,
                        'isOldSlotForm' => $isOldSlotForm,
                    ])

                    <div class="ui-form-actions">
                        <x-ui.button type="submit">
                            {{ __('cheft-rsvp::ui.save') }}
                        </x-ui.button>
                    </div>
                </form>
            </details>
        @endforeach

        <section class="rsvp-add-slot">
            <h2>{{ __('cheft-rsvp::ui.add_slot') }}</h2>

            <form
                method="POST"
                action="{{ route('rsvp.admin.slots.store', $event) }}"
                class="rsvp-slot-form"
            >
                @csrf

                <input type="hidden" name="_slot_form" value="new">

                @include('cheft-rsvp::admin.slot-fields', [
                    'slot' => null,
                    'isOldSlotForm' => old('_slot_form') === 'new',
                ])

                <div class="ui-form-actions">
                    <x-ui.button type="submit">
                        {{ __('cheft-rsvp::ui.add_slot') }}
                    </x-ui.button>
                </div>
            </form>
        </section>
    </x-ui.page>
@endsection