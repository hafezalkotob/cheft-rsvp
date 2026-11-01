
@extends('cheft-rsvp::layouts.panel')
@section('rsvp-content')
<x-ui.page :title="__('cheft-rsvp::ui.invitation_plan')" :description="$event->title">
<x-slot:actions><x-ui.button variant="secondary" :href="route('rsvp.admin.event.users',$event)">{{ __('cheft-rsvp::ui.manage_users') }}</x-ui.button><x-ui.button variant="secondary" :href="route('rsvp.admin.invitation.preview',$event)">{{ __('cheft-rsvp::ui.dispatch_preview') }}</x-ui.button></x-slot:actions>
<p class="field-hint">{{ __('cheft-rsvp::ui.plan_hint') }}</p>
<form method="POST" action="{{ route('rsvp.admin.invitation.plan.save',$event) }}" class="ui-form-stack">
@csrf
@method('PUT')
<x-ui.switch :inline="true" name="restrict_club_levels" :label="__('cheft-rsvp::ui.restrict_club_levels')" :checked="old('restrict_club_levels',$event->restrict_club_levels)" />
<div class="ui-form-grid">
<x-ui.select name="default_invitation_method" :label="__('cheft-rsvp::ui.default_invitation_method')">
@foreach(['printed','digital','sms'] as $method)<option value="{{ $method }}"
@selected(old('default_invitation_method',$event->default_invitation_method)===$method)>{{ __('cheft-rsvp::ui.'.$method) }}</option>
@endforeach</x-ui.select>
<x-ui.input name="catalog_url" type="url" :label="__('cheft-rsvp::ui.catalog_url')" :value="$event->catalog_url" dir="ltr" maxlength="2000" />
</div>
<p class="field-hint">{{ __('cheft-rsvp::ui.level_rule_hint') }}</p>
<x-ui.table :caption="__('cheft-rsvp::ui.title')"><x-slot:head><tr><th>{{ __('cheft-rsvp::ui.allowed_level') }}</th><th>{{ __('cheft-rsvp::ui.club_level_filter') }}</th><th>{{ __('cheft-rsvp::ui.invitation_method') }}</th></tr></x-slot:head>
@foreach($levels as $level)
@php($rule=$event->clubLevels->firstWhere('id',$level->id))
<tr><td><input type="checkbox" name="level_ids[]" value="{{ $level->id }}" aria-label="{{ $level->title() }}"
@checked(in_array((string)$level->id,array_map('strval',old('level_ids',$event->clubLevels->pluck('id')->all()))))></td><td>{{ $level->title() }}</td><td><x-ui.select :id="'method-'.$level->id" :name="'methods['.$level->id.']'" :label="__('cheft-rsvp::ui.invitation_method')">
@foreach(['printed','digital','sms'] as $method)<option value="{{ $method }}"
@selected(old('methods.'.$level->id,$rule?->pivot->method ?? $event->default_invitation_method)===$method)>{{ __('cheft-rsvp::ui.'.$method) }}</option>
@endforeach</x-ui.select></td></tr>
@endforeach
</x-ui.table>
<div class="ui-form-actions"><x-ui.button type="submit">{{ __('cheft-rsvp::ui.save') }}</x-ui.button></div>
</form>
</x-ui.page>
@endsection
