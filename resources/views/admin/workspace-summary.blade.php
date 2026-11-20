<div class="rsvp-grid rsvp-workspace-summary">
    @foreach ($summary as $key => $value)
        <div class="rsvp-stat"><span>{{ __('cheft-rsvp::ui.'.$key) }}</span><strong>{{ $value }}</strong></div>
    @endforeach
</div>
@php($queueHealth = app(\Hafezalkotob\CheftRsvp\Services\GuestDirectory::class)->health($event))
@if(array_sum($queueHealth))
    <div class="ui-form-toolbar" role="status">
        @foreach($queueHealth as $key => $count)
            @if($count)<x-ui.badge variant="warning">{{ __('cheft-rsvp::ui.'.$key) }}: {{ $count }}</x-ui.badge>@endif
        @endforeach
    </div>
@endif
