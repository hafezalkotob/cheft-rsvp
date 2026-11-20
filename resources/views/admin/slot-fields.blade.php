@php
    $slotSuffix = $slot?->id ?? 'new';

    $lockedAudience = $slot && ($slot->has_booking_history || $slot->reserved || $slot->invitations_count || $slot->checkins_count);
    $savedIds = $slot ? $slot->clubLevels->modelKeys() : [];
    $selectedIds = $lockedAudience ? $savedIds : ($isOldSlotForm ? old('club_level_ids', []) : $savedIds);
    $selectedIds = is_array($selectedIds) ? array_map('intval', $selectedIds) : [];
    $audienceOptions = $clubLevels->merge($slot?->clubLevels ?? collect())->unique('id');
    $enabled = $isOldSlotForm
        ? (string) old('enabled', '0') === '1'
        : ($slot?->enabled ?? true);
    $isVip = $isOldSlotForm
        ? in_array(old('is_vip'), ['1', 1, true], true)
        : ($slot?->is_vip ?? false);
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

    <x-ui.multi-select :id="'slot-levels-'.$slotSuffix" name="club_level_ids[]" :label="__('cheft-rsvp::ui.slot_level')" :options="$audienceOptions->map(fn ($level) => ['value' => $level->id, 'label' => $level->title()])->all()" :selected="$selectedIds" :empty-label="__('cheft-rsvp::ui.all_levels')" :disabled="$lockedAudience" />
</div>
@if($lockedAudience)
    <p class="field-hint">{{ __('cheft-rsvp::ui.slot_history_hint') }}</p>
    <x-ui.checkbox :id="'notify-affected-'.$slotSuffix" name="notify_affected" :label="__('cheft-rsvp::ui.notify_affected')" :checked="$isOldSlotForm && old('notify_affected') === '1'" />
@endif

<div class="rsvp-slot-flags">
    <input type="hidden" name="enabled" value="0">
    <x-ui.checkbox
        :id="'enabled-'.$slotSuffix"
        name="enabled"
        :label="__('cheft-rsvp::ui.enabled')"
        :checked="$enabled"
        :show-error="$isOldSlotForm"
    />
    <input type="hidden" name="is_vip" value="0">
    <x-ui.checkbox
        :id="'vip-'.$slotSuffix"
        name="is_vip"
        label="VIP"
        :checked="$isVip"
        :show-error="$isOldSlotForm"
    />
</div>
