<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use Hafezalkotob\CheftRsvp\Cheft\UpgradeOptions;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\GuestInvitations;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EventEntryController
{
    public function show(Request $request, Event $event)
    {
        abort_unless($event->status === 'published', 404);
        $user = $request->user();
        if ($user) {
            abort_if($user->isRestricted() || $user->trashed(), 403);
            if ($i = $event->invitations()->where('guest_id', $user->id)->first()) {
                return to_route('rsvp.guest.show', $i->token);
            }
        }

        return view('cheft-rsvp::guest.event-entry', [
            'event' => $event->load('clubLevels'),
            'upgradeParameters' => app(UpgradeOptions::class)->forEvent($event, $user),
            'levelAllowed' => $user && app(EventAudience::class)->allows($event, $user->id),
        ]);
    }

    public function login(Request $request, Event $event)
    {
        abort_unless($event->status === 'published', 404);
        $request->session()->put('url.intended', route('rsvp.event.show', $event));

        return to_route('login');
    }

    public function join(Request $request, Event $event)
    {
        $i = DB::transaction(function () use ($request, $event) {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            abort_unless($e->status === 'published' && $e->invitation_mode === 'automatic' && $e->restrict_club_levels, 403);
            if ($e->response_deadline?->lte(now())) {
                Reservations::fail('deadline_passed');
            }
            abort_unless($e->slots()->where('enabled', true)->where('starts_at', '>', now())->exists(), 422);

            return app(GuestInvitations::class)->add($e, $request->user(), 'automatic');
        }, 3);
        try {
            app(InvitationDispatch::class)->launch($event, [$i->id], automatic: true);
        } catch (ValidationException $error) {
            app(Reservations::class)->audit($i, 'automatic_invite_blocked', ['reason' => $error->validator->errors()->first()]);
        }

        return to_route('rsvp.guest.show', $i->token);
    }

    public function catalog(Request $request, Event $event)
    {
        abort_unless($event->status === 'published' && filled($event->catalog_url), 404);
        if ($event->catalog_private) {
            if (! $request->user()) {
                $request->session()->put('url.intended', route('rsvp.guest.catalog', $event));

                return to_route('login');
            }
            $i = $event->invitations()->where('guest_id', $request->user()->id)->first();
            abort_unless($i?->eligible() && app(EventAudience::class)->mayReserve($i, $event), 403);
        }

        return redirect()->away($event->catalog_url);
    }
}
