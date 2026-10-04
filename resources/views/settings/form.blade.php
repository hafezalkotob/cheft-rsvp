@include('cheft-rsvp::partials.alerts')

@php
    $isOldRsvpSettings = old('_rsvp_settings') === '1';

    $selectedRoles = old('roles', []);
    $selectedRoles = is_array($selectedRoles)
        ? array_map(
            fn ($value) => is_scalar($value) ? (string) $value : '',
            $selectedRoles
        )
        : [];
@endphp

<section aria-labelledby="rsvp-settings-heading">
    <h2 id="rsvp-settings-heading">
        {{ __('cheft-rsvp::ui.settings') }}
    </h2>

    <p>{{ __('cheft-rsvp::ui.settings_intro') }}</p>

    <form
        method="POST"
        action="{{ route('rsvp.settings.update') }}"
        class="settings-form"
    >
        @csrf
        @method('PUT')

        <input type="hidden" name="_rsvp_settings" value="1">

        <fieldset class="settings-language-options">
            <legend>{{ __('cheft-rsvp::ui.reception') }}</legend>

            <div class="settings-language-list">
                @foreach ($rsvpRoles as $role)
                    @unless ($role->isSuperAdmin())
                        <x-ui.checkbox
                            :id="'rsvp-reception-role-'.$role->id"
                            name="roles[]"
                            :value="$role->id"
                            :label="$role->translatedTitle()"
                            :checked="$isOldRsvpSettings
                                ? in_array((string) $role->id, $selectedRoles, true)
                                : $role->permissions->contains('name', 'rsvp.checkin')"
                            :show-error="false"
                            :disabled="! auth()->user()->can('access.manage')"
                        />
                    @endunless
                @endforeach
            </div>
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

    @can('rsvp.manage')
        <x-ui.button
            :href="route('rsvp.admin.index')"
            variant="secondary"
        >
            {{ __('cheft-rsvp::ui.events') }}
        </x-ui.button>
    @endcan
</section>