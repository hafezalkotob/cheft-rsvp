<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Support\MobileNumber;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\Otp;
use Hafezalkotob\CheftRsvp\Services\Reception;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class ReceptionController
{
    public function index(): View
    {
        return view('cheft-rsvp::reception.index', ['events' => Event::where('status', 'published')->latest()->get()]);
    }

    public function lookup(Request $r, Otp $otp): RedirectResponse
    {
        $d = $r->validate(['event_id' => 'required|integer|exists:rsvp_events,id', 'identifier' => 'required|string|max:200']);
        $q = Invitation::where('event_id', $d['event_id']);
        $value = trim($d['identifier']);
        if (str_starts_with($value, 'CHEFT-RSVP:')) {
            $q->where('card_token', substr($value, 11));
        } elseif (preg_match('/^R[A-F0-9]{12}$/i', $value)) {
            $q->where('code', strtoupper($value));
        } else {
            try {
                $mobile = MobileNumber::normalize($value);
            } catch (\InvalidArgumentException) {
                Reservations::fail('mobile_invalid');
            } $q->where('mobile', $mobile);
        }
        $i = $q->first();
        if (! $i || ! $i->eligible()) {
            Reservations::fail('guest_unavailable');
        }
        if ($r->boolean('bypass')) {
            Gate::authorize('rsvp.override');
            $r->validate(['reason' => 'required|string|min:5|max:1000']);
            abort_unless($i->event->status === 'published', 403);
            $r->session()->put('rsvp.reception.'.$i->id, ['expires' => now()->addMinutes(5)->timestamp, 'mobile' => $i->mobile, 'actor' => $r->user()->id]);
            app(Reservations::class)->audit($i, 'otp_bypassed', ['reason' => $r->input('reason')]);

            return redirect()->route('rsvp.reception.guest', $i);
        }
        $id = $otp->issue($i, 'reception', $r);
        $r->session()->put('rsvp.reception_challenge', $id);

        return redirect()->route('rsvp.reception.code');
    }

    public function code(Request $r): View|RedirectResponse
    {
        $challenge = $r->session()->get('rsvp.reception_challenge');
        if (! $challenge) {
            return redirect()->route('rsvp.reception.index');
        }

        return view('cheft-rsvp::reception.verify', compact('challenge'));
    }

    public function verify(Request $r, Otp $otp): RedirectResponse
    {
        $r->validate(['challenge' => 'required|uuid', 'code' => 'required|digits:6']);
        $i = $otp->verify($r->input('challenge'), $r->input('code'), 'reception', $r);

        return redirect()->route('rsvp.reception.guest', $i);
    }

    public function guest(Request $r, Invitation $invitation, Otp $otp): View
    {
        abort_unless($otp->authorized($invitation, 'reception', $r), 403);

        return view('cheft-rsvp::reception.guest', ['invitation' => $invitation->load('event', 'slot', 'checkin')]);
    }

    public function checkin(Request $r, Invitation $invitation, Otp $otp, Reception $service): RedirectResponse
    {
        abort_unless($otp->authorized($invitation, 'reception', $r), 403);
        $d = $r->validate(['companions' => 'required|integer|min:0|max:20', 'exception' => 'sometimes|boolean', 'reason' => 'nullable|string|max:1000']);
        $service->checkin($invitation, (int) $d['companions'], $r->boolean('exception'), $d['reason'] ?? null);
        $r->session()->forget('rsvp.reception.'.$invitation->id);

        return redirect()->route('rsvp.reception.index')->with('status', __('cheft-rsvp::ui.checked_in'));
    }
}
