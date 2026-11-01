<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\ClubLevel;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class InvitationDispatchController
{
    public function plan(Event $event)
    {
        return view('cheft-rsvp::admin.invitation-plan', ['event' => $event->load('clubLevels'), 'levels' => ClubLevel::where('is_active', true)->orderBy('position')->orderBy('id')->get()]);
    }

    public function savePlan(Request $r, Event $event)
    {
        $d = $r->validate(['restrict_club_levels' => 'required|boolean', 'default_invitation_method' => ['required', Rule::in(InvitationDispatch::METHODS)], 'catalog_url' => 'nullable|url:http,https|max:2000', 'level_ids' => 'nullable|array|max:200', 'level_ids.*' => ['integer', 'distinct', Rule::exists('club_levels', 'id')->where('is_active', true)], 'methods' => 'nullable|array|max:200', 'methods.*' => [Rule::in(InvitationDispatch::METHODS)]]);
        $ids = $d['level_ids'] ?? [];
        if ($d['restrict_club_levels'] && ! $ids) {
            Reservations::fail('event_levels_required');
        }
        if (blank($d['catalog_url'] ?? null) && ($d['default_invitation_method'] === 'digital' || in_array('digital', array_intersect_key($d['methods'] ?? [], array_flip($ids)), true))) {
            Reservations::fail('catalog_required');
        }
        DB::transaction(function () use ($d, $ids, $event): void {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $e->update(collect($d)->only(['restrict_club_levels', 'default_invitation_method', 'catalog_url'])->all());
            $e->clubLevels()->sync(collect($ids)->mapWithKeys(fn ($id) => [$id => ['method' => $d['methods'][$id] ?? $d['default_invitation_method']]])->all());
        });

        return back()->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function preview(Event $event)
    {
        $invitations = $event->invitations()->with('user.identityProfile', 'user.postalAddresses', 'user.clubMembership.level', 'messages')->orderBy('id')->paginate(50);
        $shipments = class_exists(Shipment::class) && Schema::hasTable('dispatch_shipments')
            ? Shipment::where('source_type', 'rsvp_invitation')->whereIn('source_id', $invitations->pluck('id'))->get()->keyBy('source_id') : collect();

        return view('cheft-rsvp::admin.invitation-dispatch', compact('event', 'invitations', 'shipments'));
    }

    public function launch(Request $r, Event $event, InvitationDispatch $service)
    {
        $d = $r->validate(['confirmed' => 'accepted', 'invitation_ids' => 'required|array|min:1|max:100', 'invitation_ids.*' => 'required|integer|distinct', 'methods' => 'nullable|array|max:100', 'methods.*' => [Rule::in(InvitationDispatch::METHODS)], 'addresses' => 'nullable|array|max:100', 'addresses.*' => 'nullable|integer']);
        $service->launch($event, $d['invitation_ids'], $d['methods'] ?? [], $d['addresses'] ?? []);

        return back()->with('status', __('cheft-rsvp::ui.dispatch_launched'));
    }
}
