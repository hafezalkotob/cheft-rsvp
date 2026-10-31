@php($invitations = $sectionData['invitations'])
<x-ui.table :caption="__('cheft-rsvp::ui.my_invitations')">
    <x-slot:head>
        <tr>
            <th scope="col">{{ __('cheft-rsvp::ui.event_title') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.venue') }}</th>
            <th scope="col">{{ __('cheft-rsvp::ui.response_status') }}</th>
            <th scope="col">{{ __('users.actions') }}</th>
        </tr>
    </x-slot:head>
    @forelse($invitations as $invitation)
        <tr>
            <td>{{ $invitation->event->title }}</td>
            <td>{{ $invitation->event->venue }}</td>
            <td><x-ui.badge :variant="match ($invitation->response) { 'confirmed' => 'success', 'pending' => 'warning', default => 'secondary' }">{{ __('cheft-rsvp::ui.'.$invitation->response) }}</x-ui.badge></td>
            <td>
                <x-ui.row-actions>
                    <form method="POST" action="{{ route('rsvp.mine.open', $invitation) }}">
                        @csrf
                        <x-ui.row-action type="submit" icon="edit">{{ __('cheft-rsvp::ui.'.($invitation->response === 'confirmed' ? 'view_card' : 'respond_invitation')) }}</x-ui.row-action>
                    </form>
                </x-ui.row-actions>
            </td>
        </tr>
    @empty
        <tr><td colspan="4">{{ __('cheft-rsvp::ui.empty') }}</td></tr>
    @endforelse
</x-ui.table>
<x-ui.pagination :paginator="$invitations" />
