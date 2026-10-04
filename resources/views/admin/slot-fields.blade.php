@php
    $slotSuffix = $slot?->id ?? 'new';

    $enabled = $isOldSlotForm
        ? (string) old('enabled', '0') === '1'
        : ($slot?->enabled ?? true);
@endphp

<div class="rsvp-grid">
    @foreach (['starts_at', 'ends_at'] as $field)
        <x-ui.date-time
            :id="$field.'-'.$slotSuffix"
            :name="$field"
            :label="__('cheft-rsvp::ui.'.$field)"
            :value="$slot?->{$field}"
            :old-input="$isOldSlotForm"
            :show-error="$isOldSlotForm"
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
</div>

<input type="hidden" name="enabled" value="0">

<x-ui.checkbox
    :id="'enabled-'.$slotSuffix"
    name="enabled"
    :label="__('cheft-rsvp::ui.enabled')"
    :checked="$enabled"
    :show-error="$isOldSlotForm"
/>