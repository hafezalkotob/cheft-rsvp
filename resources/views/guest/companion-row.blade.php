<div class="ui-form-grid rsvp-companion-row" data-guest-row>
    @foreach(['first_name','last_name','phone'] as $field)
        <x-ui.input :id="'rsvp-guest-'.$index.'-'.$field" :name="'guests['.$index.']['.$field.']'" :label="__('cheft-rsvp::ui.guest_'.$field)" :value="$row[$field] ?? ''" :old-input="false" :show-error="false" :maxlength="$field === 'phone' ? 40 : 100" autocomplete="off" :latin="$field === 'phone'" :type="$field === 'phone' ? 'tel' : 'text'" :required="$hasCompanions" :disabled="!$hasCompanions" />
    @endforeach
    <div class="ui-row-actions">
        <x-ui.row-action data-guest-add :aria-label="__('cheft-rsvp::ui.add_companion')">+</x-ui.row-action>
        <x-ui.row-action icon="trash" variant="danger" data-guest-remove :aria-label="__('cheft-rsvp::ui.remove_companion')" :hidden="(string)$index === '0'"></x-ui.row-action>
    </div>
</div>
