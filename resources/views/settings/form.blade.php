@include('cheft-rsvp::partials.alerts')

@php($editableReception = $canUpdate && auth()->user()->can('access.manage'))

<section aria-labelledby="rsvp-settings-heading">
    <h2 id="rsvp-settings-heading">
        {{ __('cheft-rsvp::ui.settings') }}
    </h2>

    <p>{{ __('cheft-rsvp::ui.settings_intro') }}</p>
    <p class="field-hint">{{ __('cheft-rsvp::ui.reception_team_global_hint') }}</p>

    <form
        method="POST"
        action="{{ route('rsvp.settings.update') }}"
        class="settings-form"
    >
        @csrf
        @method('PUT')

        <input type="hidden" name="_rsvp_settings" value="1">

        <fieldset class="settings-section-fields">
            <legend>{{ __('cheft-rsvp::ui.reception_contingency') }}</legend>
            <input type="hidden" name="allow_staff_code" value="0" @disabled(! $editableReception)>
            <x-ui.checkbox id="rsvp-allow-staff-code" name="allow_staff_code" value="1" :label="__('cheft-rsvp::ui.allow_staff_code')" :checked="(bool) old('allow_staff_code', $allowStaffCode)" :disabled="! $editableReception" />
            <x-ui.input id="rsvp-reception-staff-code" name="reception_staff_code" type="password" :label="__('cheft-rsvp::ui.reception_new_staff_code')" :old-input="false" inputmode="numeric" maxlength="6" autocomplete="new-password" dir="ltr" :disabled="! $editableReception" :hint="__('cheft-rsvp::ui.reception_staff_code_setting_hint')" />
            @if(! $hasCustomReceptionCode)
                <p class="field-hint">{{ __('cheft-rsvp::ui.reception_default_code_hint') }}</p>
            @endif
            <input type="hidden" name="allow_without_rsvp" value="0" @disabled(! $editableReception)>
            <x-ui.checkbox id="rsvp-allow-without-rsvp" name="allow_without_rsvp" value="1" :label="__('cheft-rsvp::ui.allow_without_rsvp')" :checked="(bool) old('allow_without_rsvp', $allowWithoutRsvp)" :disabled="! $editableReception" />
            <p class="field-hint">{{ __('cheft-rsvp::ui.allow_without_rsvp_hint') }}</p>
        </fieldset>

        <fieldset class="settings-section-fields">
            <legend>{{ __('cheft-rsvp::ui.reception_timing') }}</legend>
            <input type="hidden" name="enforce_reception_window" value="0" @disabled(! $canUpdate || ! auth()->user()->can('access.manage'))>
            <x-ui.checkbox
                id="enforce-reception-window"
                name="enforce_reception_window"
                value="1"
                :label="__('cheft-rsvp::ui.enforce_reception_window')"
                :checked="(bool) old('enforce_reception_window', $enforceReceptionWindow)"
                :disabled="! $canUpdate || ! auth()->user()->can('access.manage')"
                aria-describedby="reception-window-hint"
            />
            <p id="reception-window-hint" class="field-hint">{{ __('cheft-rsvp::ui.reception_window_setting_hint') }}</p>
        </fieldset>

        <fieldset class="settings-section-fields">
            <legend>{{ __('cheft-rsvp::ui.reception_companions') }}</legend>
            <input type="hidden" name="enforce_reception_companion_limit" value="0" @disabled(! $canUpdate || ! auth()->user()->can('access.manage'))>
            <x-ui.checkbox
                id="enforce-reception-companion-limit"
                name="enforce_reception_companion_limit"
                value="1"
                :label="__('cheft-rsvp::ui.enforce_reception_companion_limit')"
                :checked="(bool) old('enforce_reception_companion_limit', $enforceReceptionCompanionLimit)"
                :disabled="! $canUpdate || ! auth()->user()->can('access.manage')"
                aria-describedby="reception-companion-limit-hint"
            />
            <p id="reception-companion-limit-hint" class="field-hint">{{ __('cheft-rsvp::ui.reception_companion_limit_hint') }}</p>
        </fieldset>

        @can('access.manage')
            @if ($canUpdate)
                <div class="settings-form-actions ui-form-actions">
                    <x-ui.button type="submit">
                        {{ __('cheft-rsvp::ui.save') }}
                    </x-ui.button>
                </div>
            @endif
        @else
            <p class="field-hint">
                {{ __('cheft-rsvp::ui.superadmin_only') }}
            </p>
        @endcan
    </form>

    <p class="field-hint">
        {{ __('cheft-rsvp::ui.sms_setup_hint') }}
    </p>

</section>
