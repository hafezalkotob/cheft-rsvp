@if(auth()->user()->can('rsvp.invite') && auth()->user()->can('users.view'))
    @php($followupCounts = app(\Hafezalkotob\CheftRsvp\Services\Notifications::class)->preview($event))
    <div @if(old('_followup') === '1') data-rsvp-followup-reopen @endif>
    <x-ui.dialog id="rsvp-followup" :title="__('cheft-rsvp::ui.followup')">
        <form method="POST" action="{{ route('rsvp.admin.notifications.store', $event) }}" class="settings-form">
            @csrf
            <input type="hidden" name="_followup" value="1">
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            @include('cheft-rsvp::admin.guest-errors')
            <x-ui.select error-bag="rsvpGuests" name="kind" :label="__('cheft-rsvp::ui.followup_audience')" required>
                <option value="response_reminder">{{ __('cheft-rsvp::ui.sms_response_reminder') }}</option>
                <option value="no_show">{{ __('cheft-rsvp::ui.sms_no_show') }}</option>
            </x-ui.select>
            @foreach($followupCounts as $kind => $count)
                <p class="field-hint">{{ __('cheft-rsvp::ui.sms_'.$kind) }}: {{ __('cheft-rsvp::ui.followup_preview', ['count' => $count]) }}</p>
            @endforeach
            <p class="field-hint">{{ __('cheft-rsvp::ui.followup_hint') }}</p>
            <x-ui.checkbox error-bag="rsvpGuests" id="followup-confirm" name="confirmed" :label="__('cheft-rsvp::ui.followup_confirm')" required />
            <div class="ui-form-actions">
                <x-ui.button type="submit">{{ __('cheft-rsvp::ui.queue_followup') }}</x-ui.button>
                <x-ui.button variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button>
            </div>
        </form>
    </x-ui.dialog>
    </div>
    @pushOnce('scripts', 'rsvp-followup-dialog')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-rsvp/followup.js') }}" defer></script>@endPushOnce
@endif
