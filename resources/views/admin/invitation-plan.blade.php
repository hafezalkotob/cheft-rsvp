@extends('cheft-rsvp::layouts.panel')
@section('title', __('cheft-rsvp::ui.invitation_settings'))
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.invitation_settings')" :description="$event->title">
<x-slot:actions>
    @if($event->status === 'published')
        <x-ui.button variant="secondary" :href="route('rsvp.event.show', $event)">{{ __('cheft-rsvp::ui.event_page') }}</x-ui.button>
    @endif
    @can('rsvp.invite')
        <x-ui.button variant="secondary" :href="route('rsvp.admin.event.guests', $event)">{{ __('cheft-rsvp::ui.guest_list') }}</x-ui.button>
    @endcan
</x-slot:actions>
<form method="POST" action="{{ route('rsvp.admin.invitation.plan.save',$event) }}" class="ui-form-stack">
@csrf @method('PUT')
<x-ui.edit-errors />
<div class="ui-form-grid">
    <x-ui.select name="invitation_mode" :label="__('cheft-rsvp::ui.invitation_mode')">
        @foreach(['manual', 'automatic'] as $mode)
            <option value="{{ $mode }}" @selected(old('invitation_mode', $event->invitation_mode) === $mode)>{{ __('cheft-rsvp::ui.mode_'.$mode) }}</option>
        @endforeach
    </x-ui.select>
    <div class="ui-form-actions">
        <x-ui.button :href="route('rsvp.admin.operators.index', $event)" variant="secondary">{{ __('cheft-rsvp::ui.reception_people') }}</x-ui.button>
    </div>
</div>
<p class="field-hint">{{ __('cheft-rsvp::ui.automatic_hint') }}</p>
<x-ui.switch :inline="true" name="catalog_private" :label="__('cheft-rsvp::ui.catalog_private')" :checked="old('catalog_private', $event->catalog_private)" />

<x-ui.switch :inline="true" name="restrict_club_levels" :label="__('cheft-rsvp::ui.restrict_club_levels')" :checked="old('restrict_club_levels',$event->restrict_club_levels)" />
<fieldset class="ui-form-section"><legend>{{ __('cheft-rsvp::ui.default_invitation_method') }}</legend>
<div class="ui-form-toolbar">
@foreach($methodDefinitions as $key=>$definition)
<x-ui.checkbox :id="'default-'.$key" name="default_invitation_methods[]" :value="$key" :label="__($definition['label'])" :checked="in_array($key,old('default_invitation_methods',$event->default_invitation_methods ?: [$event->default_invitation_method]))" />
@endforeach
</div></fieldset>
<div class="ui-form-grid">
<x-ui.input name="catalog_url" type="url" :label="__('cheft-rsvp::ui.catalog_url')" :value="$event->catalog_url" dir="ltr" maxlength="2000" />
<x-ui.input name="delivery_notification_minutes" type="number" :label="__('cheft-rsvp::ui.delivery_delay')" :value="$event->delivery_notification_minutes ?? 120" min="0" max="10080" required />
</div>
<p class="field-hint">{{ __('cheft-rsvp::ui.level_rule_hint') }}</p>
<x-ui.table class="ui-table--fit" :wrap="true" :caption="__('cheft-rsvp::ui.invitation_plan')">
<x-slot:head><tr><th>{{ __('cheft-rsvp::ui.allowed_level') }}</th><th>{{ __('cheft-rsvp::ui.invitation_methods') }}</th></tr></x-slot:head>
@foreach($levels as $level)
@php
$rule=$event->clubLevels->firstWhere('id',$level->id);
$chosen=$rule?->pivot->methods ? json_decode($rule->pivot->methods,true) : [$rule?->pivot->method ?? $event->default_invitation_method];
@endphp
<tr><td><x-ui.checkbox :id="'level-'.$level->id" name="level_ids[]" :value="$level->id" :label="$level->title()" :checked="in_array((string)$level->id,array_map('strval',old('level_ids',$event->clubLevels->pluck('id')->all())))" /></td>
<td><div class="ui-form-toolbar">
@foreach($methodDefinitions as $key=>$definition)
<x-ui.checkbox :id="'level-'.$level->id.'-'.$key" :name="'methods['.$level->id.'][]'" :value="$key" :label="__($definition['label'])" :checked="in_array($key,old('methods.'.$level->id,$chosen))" />
@endforeach
</div></td></tr>
@endforeach
</x-ui.table>
<div class="ui-form-actions"><x-ui.button type="submit">{{ __('cheft-rsvp::ui.save') }}</x-ui.button></div>
</form></x-ui.page>
@endsection
