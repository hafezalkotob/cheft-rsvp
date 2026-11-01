<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\ClubLevel;
use App\Sms\SmsManager;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\InvitationMethods;
use Hafezalkotob\CheftRsvp\Services\Messages;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class InvitationDispatchController
{
    public function plan(Event $event)
    {
        return view('cheft-rsvp::admin.invitation-plan', ['event' => $event->load('clubLevels'), 'levels' => ClubLevel::where('is_active', true)->orderBy('position')->orderBy('id')->get(), 'methodDefinitions' => app(InvitationMethods::class)->all()]);
    }

    public function savePlan(Request $r, Event $event)
    {
        $keys = app(InvitationMethods::class)->keys();
        // Scalar fields remain accepted for existing forms; new forms use arrays.
        $d = $r->validate([
            'restrict_club_levels' => 'required|boolean', 'default_invitation_method' => ['nullable', Rule::in($keys)],
            'default_invitation_methods' => 'nullable|array|min:1|max:20', 'default_invitation_methods.*' => ['string', 'distinct', Rule::in($keys)],
            'delivery_notification_minutes' => 'nullable|integer|min:0|max:10080', 'catalog_url' => 'nullable|url:http,https|max:2000',
            'level_ids' => 'nullable|array|max:200', 'level_ids.*' => ['integer', 'distinct', Rule::exists('club_levels', 'id')->where('is_active', true)],
            'methods' => 'nullable|array|max:200', 'methods.*' => ['nullable', function ($a, $v, $fail) use ($keys) {
                $v = is_array($v) ? $v : [$v];
                if (! $v || count($v) > 20 || array_filter($v, fn ($x) => ! is_string($x)) || array_diff($v, $keys)) {
                    $fail(__('cheft-rsvp::ui.invalid_dispatch_method'));
                }
            }],
        ]);
        $ids = $d['level_ids'] ?? [];
        if ($d['restrict_club_levels'] && ! $ids) {
            Reservations::fail('event_levels_required');
        }
        $defaults = $d['default_invitation_methods'] ?? (isset($d['default_invitation_method']) ? [$d['default_invitation_method']] : []);
        if (! $defaults) {
            Reservations::fail('invalid_dispatch_method');
        }
        $rules = [];
        foreach ($ids as $id) {
            $list = $d['methods'][$id] ?? $defaults;
            $rules[$id] = is_array($list) ? array_values(array_unique($list)) : [$list];
        }
        if (blank($d['catalog_url'] ?? null) && in_array('digital', array_merge($defaults, ...array_values($rules)), true)) {
            Reservations::fail('catalog_required');
        }
        DB::transaction(function () use ($d, $defaults, $rules, $event): void {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $e->update(['restrict_club_levels' => $d['restrict_club_levels'], 'default_invitation_method' => $defaults[0], 'default_invitation_methods' => $defaults, 'catalog_url' => $d['catalog_url'] ?? null, 'delivery_notification_minutes' => $d['delivery_notification_minutes'] ?? $e->delivery_notification_minutes ?? 120]);
            $e->clubLevels()->sync(collect($rules)->mapWithKeys(fn ($methods, $id) => [$id => ['method' => $methods[0], 'methods' => json_encode($methods)]])->all());
        });

        return back()->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function preview(Request $r, Event $event)
    {
        $d = $r->validate(['q' => 'nullable|string|max:100', 'state' => ['nullable', Rule::in(['pending', 'launched', 'answered', 'missing_address', 'attention'])], 'club_level_id' => 'nullable|integer|exists:club_levels,id']);
        $query = $event->invitations()->with('guest.identityProfile', 'guest.postalAddresses', 'guest.clubMembership.level', 'messages.smsLog');
        if (filled($d['q'] ?? null)) {
            $query->where(fn ($q) => $q->where('guest_name', 'like', '%'.$d['q'].'%')->orWhere('mobile', 'like', '%'.$d['q'].'%')->orWhereHas('guest', fn ($g) => $g->search($d['q'])));
        }
        if (($d['state'] ?? null) === 'pending') {
            $query->whereNull('launched_at')->where('response', 'pending');
        }
        if (($d['state'] ?? null) === 'launched') {
            $query->whereNotNull('launched_at');
        }
        if (($d['state'] ?? null) === 'answered') {
            $query->where('response', '!=', 'pending');
        }
        if (($d['state'] ?? null) === 'missing_address') {
            $query->whereDoesntHave('guest.postalAddresses');
        }
        if (($d['state'] ?? null) === 'attention') {
            $query->whereHas('messages', fn ($q) => $q->whereIn('status', ['failed', 'uncertain'])->orWhereHas('smsLog', fn ($q) => $q->whereIn('status', ['failed', 'uncertain', 'unknown', 'undelivered'])));
        }
        if (! empty($d['club_level_id'])) {
            $query->whereHas('guest.clubMembership', fn ($q) => $q->where('club_level_id', $d['club_level_id']));
        }
        $invitations = $query->orderBy('id')->paginate(50)->withQueryString();
        $shipments = class_exists(Shipment::class) && Schema::hasTable('dispatch_shipments') ? Shipment::where('source_type', 'rsvp_invitation')->whereIn('source_id', $invitations->pluck('id'))->get()->keyBy('source_id') : collect();
        $counts = ['total' => $event->invitations()->count(), 'pending' => $event->invitations()->whereNull('launched_at')->where('response', 'pending')->count(), 'launched' => $event->invitations()->whereNotNull('launched_at')->count(), 'answered' => $event->invitations()->where('response', '!=', 'pending')->count()];

        return view('cheft-rsvp::admin.invitation-dispatch', compact('event', 'invitations', 'shipments', 'counts') + ['methodDefinitions' => app(InvitationMethods::class)->all(), 'levels' => ClubLevel::where('is_active', true)->orderBy('position')->get()]);
    }

    public function launch(Request $r, Event $event, InvitationDispatch $service)
    {
        $d = $r->validate(['confirmed' => 'accepted', 'all_pending' => 'nullable|boolean', 'invitation_ids' => 'required_without:all_pending|array|min:1|max:1000', 'invitation_ids.*' => 'required|integer|distinct', 'methods_present' => 'nullable|array|max:1000', 'methods_present.*' => 'boolean', 'methods' => 'nullable|array|max:1000', 'methods.*' => ['nullable', function ($a, $v, $fail) {
            $v = is_array($v) ? $v : [$v];
            if (! $v || count($v) > 20 || array_filter($v, fn ($x) => ! is_string($x)) || array_diff($v, app(InvitationMethods::class)->keys())) {
                $fail(__('cheft-rsvp::ui.invalid_dispatch_method'));
            }
        }], 'addresses' => 'nullable|array|max:1000', 'addresses.*' => 'nullable|integer']);
        $ids = $d['invitation_ids'] ?? [];
        if ($r->boolean('all_pending')) {
            $ids = $event->invitations()->whereNull('launched_at')->where('response', 'pending')->orderBy('id')->limit(1001)->pluck('id')->all();
            if (count($ids) > 1000) {
                Reservations::fail('batch_limit');
            }
        }
        if (! $ids) {
            Reservations::fail('select_recipients');
        }
        if (! $r->boolean('all_pending')) {
            foreach ($ids as $id) {
                if (! empty($d['methods_present'][$id]) && empty($d['methods'][$id])) {
                    Reservations::fail('invalid_dispatch_method');
                }
            }
        }
        $service->launch($event, $ids, $r->boolean('all_pending') ? [] : ($d['methods'] ?? []), $r->boolean('all_pending') ? [] : ($d['addresses'] ?? []));

        return back()->with('status', __('cheft-rsvp::ui.dispatch_launched'));
    }

    private function scoped(Event $event, Invitation $invitation): void
    {
        abort_unless($invitation->event_id === $event->id, 404);
    }

    public function history(Event $event, Invitation $invitation)
    {
        $this->scoped($event, $invitation);
        $messages = $invitation->messages()->with('actor.identityProfile', 'smsLog.deliveries')->paginate(25);
        $shipment = class_exists(Shipment::class) ? Shipment::where('source_type', 'rsvp_invitation')->where('source_id', $invitation->id)->with('zone', 'courier.identityProfile', 'history.actor')->first() : null;

        return view('cheft-rsvp::admin.invitation-history', compact('event', 'invitation', 'messages', 'shipment'));
    }

    public function resend(Request $r, Event $event, Invitation $invitation, Message $message, Messages $service)
    {
        $this->scoped($event, $invitation);
        abort_unless($message->invitation_id === $invitation->id, 404);
        $d = $r->validate(['request_key' => 'required|uuid', 'confirmed' => 'accepted']);
        $service->resend($message, $d['request_key'], $r->boolean('confirmed'));

        return back()->with('status', __('cheft-rsvp::ui.queued'));
    }

    public function sync(Event $event, Invitation $invitation, Message $message)
    {
        $this->scoped($event, $invitation);
        abort_unless($message->invitation_id === $invitation->id, 404);
        if ($attempt = $message->smsLog?->deliveries()->first()) {
            app(SmsManager::class)->sync($attempt);
        }

        return back()->with('status',__('cheft-rsvp::ui.delivery_refreshed'));
    }
}
