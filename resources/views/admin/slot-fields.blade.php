@php
    $slotSuffix = $slot?->id ?? 'new';

    $lockedAudience = $slot && ($slot->has_booking_history || $slot->reserved || $slot->invitations_count || $slot->checkins_count);
    $levelValue = $lockedAudience ? $slot->club_level_id : ($isOldSlotForm ? old('club_level_id', $slot?->club_level_id) : $slot?->club_level_id);
    $enabled = $isOldSlotForm
        ? (string) old('enabled', '0') === '1'
        : ($slot?->enabled ?? true);
@endphp

<div class="ui-form-grid">
    @foreach (['starts_at', 'ends_at'] as $field)
        <x-ui.date-time
            :id="$field.'-'.$slotSuffix"
            :name="$field"
            :label="__('cheft-rsvp::ui.'.$field)"
            :value="$slot?->{$field}"
            :old-input="$isOldSlotForm"
            :show-error="$isOldSlotForm"
            :readonly="$lockedAudience"
            required
        />
    @endforeach

    <x-ui.input
        :id="'capacity-'.$slotSuffix"
        name="capacity"
        type="number"
        :label="__('cheft-rsvp::ui.capacity')"
        :value="$slot?->capacity ?? 100"
        :min="max(1, $slot?->reserved ?? 0)"
        max="1000000"
        :old-input="$isOldSlotForm"
        :show-error="$isOldSlotForm"
        required
    />
    @if($lockedAudience)<input type="hidden" name="club_level_id" value="{{ $slot->club_level_id }}">@endif
    <x-ui.select :id="'club-level-'.$slotSuffix" name="club_level_id" :label="__('cheft-rsvp::ui.slot_level')" :disabled="$lockedAudience" :show-error="$isOldSlotForm">
        <option value="">{{ __('cheft-rsvp::ui.all_levels') }}</option>
        @if($slot?->clubLevel && ! $clubLevels->contains('id', $slot->club_level_id))
            <option value="{{ $slot->club_level_id }}" selected>{{ $slot->clubLevel->title() }}</option>
        @endif
        @foreach($clubLevels as $level)<option value="{{ $level->id }}" @selected((string) $levelValue === (string) $level->id)>{{ $level->title() }}</option>@endforeach
    </x-ui.select>
</div>
@if($lockedAudience)<p class="field-hint">{{ __('cheft-rsvp::ui.slot_history_hint') }}</p>@endif

<input type="hidden" name="enabled" value="0">

<x-ui.checkbox
    :id="'enabled-'.$slotSuffix"
    name="enabled"
    :label="__('cheft-rsvp::ui.enabled')"
    :checked="$enabled"
    :show-error="$isOldSlotForm"
/>