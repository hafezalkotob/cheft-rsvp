@php($invitations = $sectionData['invitations'])
<div class="ui-detail-sections">
    @forelse ($invitations as $invitation)
        <article class="ui-detail-card">
            <div class="ui-detail-heading ui-detail-heading-actions">
                <h2 class="ui-detail-title">{{ $invitation->event->title }}</h2>
                <x-ui.badge :variant="match ($invitation->response) { 'confirmed' => 'success', 'pending' => 'warning', default => 'secondary' }">
                    {{ __('cheft-rsvp::ui.'.$invitation->response) }}
                </x-ui.badge>
            </div>
            @if($invitation->slot)<p>{{ $invitation->slot->label() }}</p>@endif
            <form method="POST" action="{{ route('rsvp.mine.open', $invitation) }}" target="_blank" rel="noopener">
                @csrf
                <div class="ui-form-actions"><x-ui.button type="submit" variant="secondary">{{ __('cheft-rsvp::ui.view_card') }}</x-ui.button></div>
            </form>
        </article>
    @empty
        <p class="field-hint">{{ __('cheft-rsvp::ui.empty') }}</p>
    @endforelse
</div>
<x-ui.pagination :paginator="$invitations" />
