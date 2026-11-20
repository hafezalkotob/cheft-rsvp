@if(app(\App\Services\Accounts\ActivityHistory::class)->canView(auth()->user()))
@php($eventAudits = $event->audits()->with('actor.identityProfile')->paginate(20, ['*'], 'history_page')->withQueryString())
<section class="ui-detail-card" data-activity-history>
    <h2 class="ui-detail-heading">{{ __('cheft-rsvp::ui.event_history') }}</h2>
    <x-ui.table :caption="__('cheft-rsvp::ui.event_history')">
        <x-slot:head><tr><th>{{ __('sms.date') }}</th><th>{{ __('cheft-rsvp::ui.action') }}</th><th>{{ __('cheft-rsvp::ui.sent_by') }}</th><th>{{ __('cheft-rsvp::ui.actions') }}</th></tr></x-slot:head>
        @forelse($eventAudits as $entry)
            <tr><td>{{ app(\App\Support\DatePresenter::class)->dateTime($entry->created_at) }}</td><td>{{ __('cheft-rsvp::ui.'.$entry->action) }}</td><td>{{ $entry->actor?->displayName() ?? __('cheft-rsvp::ui.system_actor') }}</td><td><x-ui.row-actions><x-ui.row-action icon="eye" data-ui-dialog-open="event-audit-{{ $entry->id }}">{{ __('sms.details') }}</x-ui.row-action></x-ui.row-actions></td></tr>
        @empty<tr><td colspan="4">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
    </x-ui.table>
    <x-ui.pagination :paginator="$eventAudits" />
</section>
@foreach($eventAudits as $entry)
    <x-ui.dialog :id="'event-audit-'.$entry->id" :title="__('cheft-rsvp::ui.'.$entry->action)">
        <x-ui.table :caption="__('sms.details')">
            <x-slot:head><tr><th>{{ __('cheft-rsvp::ui.changed_field') }}</th><th>{{ __('cheft-rsvp::ui.before_value') }}</th><th>{{ __('cheft-rsvp::ui.after_value') }}</th></tr></x-slot:head>
            @forelse(app(\Hafezalkotob\CheftRsvp\Services\EventTimeline::class)->changes($entry) as $change)
                <tr><td>{{ $change['label'] }}</td><td>{{ $change['before'] }}</td><td>{{ $change['after'] }}</td></tr>
            @empty<tr><td colspan="3">{{ __('cheft-rsvp::ui.empty') }}</td></tr>@endforelse
        </x-ui.table>
    </x-ui.dialog>
@endforeach
@endif
