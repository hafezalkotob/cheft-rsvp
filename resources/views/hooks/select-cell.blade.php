@if (auth()->user()?->can('rsvp.invite') && auth()->user()?->can('users.view'))
<td>
    @if(!$user->isRestricted() && $user->mobile)
        <input type="checkbox" name="guest_ids[]" form="rsvp-bulk" value="{{ $user->id }}" aria-label="{{ __('cheft-rsvp::ui.select') }} {{ $user->displayName() }}">
    @endif
</td>
@endif
