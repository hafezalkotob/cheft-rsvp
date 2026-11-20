<section class="ui-detail-card" data-activity-history>
    <h2 class="ui-detail-heading">{{ __('cheft-rsvp::ui.lifecycle_timeline') }}</h2>
    <x-ui.table :caption="__('cheft-rsvp::ui.lifecycle_timeline')">
        <x-slot:head><tr><th>{{ __('sms.date') }}</th><th>{{ __('cheft-rsvp::ui.action') }}</th><th>{{ __('cheft-rsvp::ui.sent_by') }}</th><th>{{ __('sms.details') }}</th></tr></x-slot:head>
        @forelse($timeline as $entry)
            <tr><td><bdi>{{ $dates->dateTime($entry['at']) }}</bdi></td><td>{{ $entry['action'] }}</td><td>{{ $entry['actor'] }}</td><td>{{ $entry['detail'] ?: '—' }}</td></tr>
        @empty
            <tr><td colspan="4">{{ __('cheft-rsvp::ui.empty') }}</td></tr>
        @endforelse
    </x-ui.table>
</section>
