<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\User;
use App\Support\AccountNumbers;
use App\Support\MobileNumber;
use Closure;
use Hafezalkotob\CheftRsvp\Models\Challenge;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Hafezalkotob\CheftRsvp\Services\AdmissionExceptions;
use Hafezalkotob\CheftRsvp\Services\OperatorAccess;
use Hafezalkotob\CheftRsvp\Services\Otp;
use Hafezalkotob\CheftRsvp\Services\Reception;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class ReceptionController
{
    private function authorizeEvent(Event $event, Request $request): void
    {
        abort_unless(app(OperatorAccess::class)->allows($event, $request->user()), 403);
        abort_unless($event->status === 'published', 403);
    }

    private function challengeBelongsToEvent(string $id, Event $event): bool
    {
        return Challenge::whereKey($id)->whereIn('invitation_id',
            Invitation::where('event_id', $event->id)->select('id')
        )->exists();
    }

    private function validationRedirect(Request $request, Event $event, Closure $action): RedirectResponse
    {
        $request->merge(['_error_bag' => 'default']);
        try {
            return $action();
        } catch (ValidationException $exception) {
            $route = $request->routeIs('rsvp.reception.verify') ? 'rsvp.reception.code' : 'rsvp.reception.index';
            $exception->redirectTo(route($route, $event));

            throw $exception;
        }
    }

    public function index(Request $r, Event $event): View
    {
        $this->authorizeEvent($event, $r);

        return view('cheft-rsvp::reception.index', compact('event'));
    }

    public function lookup(Request $r, Event $event, Otp $otp): RedirectResponse
    {
        $this->authorizeEvent($event, $r);

        return $this->validationRedirect($r, $event, function () use ($r, $event, $otp): RedirectResponse {
            $d = $r->validate(['identifier' => 'required|string|max:200', 'event_id' => 'prohibited',
                'bypass' => 'prohibited', 'reason' => 'prohibited', 'staff_verification' => 'sometimes|boolean', 'manual_admission' => 'sometimes|boolean']);
            $q = $event->invitations();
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
                }
                $q->where('mobile', $mobile);
            }
            $i = $q->first();
            if ($i && ! $i->eligible()) {
                Reservations::fail('guest_unavailable');
            }
            $guest = $i?->guest ?? (isset($mobile) ? User::where('mobile', $mobile)->whereNull('restricted_at')->first() : null);
            if (! $guest) {
                Reservations::fail('guest_unavailable');
            }
            $blocked = null;
            if (! $i) {
                $blocked = __('cheft-rsvp::ui.not_in_event_list');
            } elseif ($r->boolean('manual_admission')) {
                $blocked = __('cheft-rsvp::ui.manual_admission');
            } elseif (ReceptionEntry::where('event_id', $event->id)->where('guest_id', $guest->id)->exists()) {
                $blocked = __('cheft-rsvp::ui.already_checked_in');
            } else {
                try {
                    app(Reception::class)->assertWindow($i, $r);
                } catch (ValidationException $exception) {
                    $blocked = collect($exception->errors())->flatten()->first();
                }
            }
            if ($blocked !== null) {
                app(AdmissionExceptions::class)->begin($event, $guest, $i, $r, $blocked);

                return redirect()->route('rsvp.reception.exception', $event);
            }
            $id = $otp->issue($i, 'reception', $r, sendSms: ! $r->boolean('staff_verification'));
            $r->session()->put('rsvp.reception_challenges.'.$event->id, $id);

            return redirect()->route('rsvp.reception.code', $event);
        });
    }

    public function code(Request $r, Event $event): View|RedirectResponse
    {
        $this->authorizeEvent($event, $r);
        $challenge = $r->session()->get('rsvp.reception_challenges.'.$event->id);
        if (! is_string($challenge) || ! $this->challengeBelongsToEvent($challenge, $event)) {
            return redirect()->route('rsvp.reception.index', $event);
        }

        $pending = Challenge::with('invitation')->whereKey($challenge)->where('actor_id', $r->user()->id)
            ->whereNull('used_at')->where('expires_at', '>', now())->first();
        if (! $pending) {
            return redirect()->route('rsvp.reception.index', $event);
        }

        return view('cheft-rsvp::reception.verify', ['event' => $event, 'challenge' => $challenge,
            'smsStatus' => $pending->sms_status, 'withoutRsvp' => $pending->invitation->response === 'pending']);
    }

    public function verify(Request $r, Event $event, Otp $otp): RedirectResponse
    {
        $this->authorizeEvent($event, $r);

        return $this->validationRedirect($r, $event, function () use ($r, $event, $otp): RedirectResponse {
            if (is_string($r->input('code'))) {
                $r->merge(['code' => AccountNumbers::digits($r->input('code'))]);
            }
            $r->validate(['challenge' => 'required|uuid', 'code' => 'required|digits:6']);
            abort_unless($this->challengeBelongsToEvent($r->input('challenge'), $event), 404);
            $i = $otp->verify($r->input('challenge'), $r->input('code'), 'reception', $r);
            $r->session()->forget('rsvp.reception_challenges.'.$event->id);

            return redirect()->route('rsvp.reception.guest', [$event, $i]);
        });
    }

    public function guest(Request $r, Event $event, Invitation $invitation, Otp $otp): View
    {
        $this->authorizeEvent($event, $r);
        abort_unless((int) $invitation->event_id === (int) $event->id, 404);
        abort_unless($otp->authorized($invitation, 'reception', $r), 403);

        return view('cheft-rsvp::reception.guest', ['event' => $event, 'invitation' => $invitation->load('event', 'slot', 'checkin'),
            'verification' => $otp->grant($invitation, $r)]);
    }

    public function checkin(Request $r, Event $event, Invitation $invitation, Otp $otp, Reception $service): RedirectResponse
    {
        $this->authorizeEvent($event, $r);
        abort_unless((int) $invitation->event_id === (int) $event->id, 404);
        abort_unless($otp->authorized($invitation, 'reception', $r), 403);

        return $this->validationRedirect($r, $event, function () use ($r, $event, $invitation, $service, $otp): RedirectResponse {
            $d = $r->validate(['companions' => 'required|integer|min:0|max:'.Reception::MAX_ACTUAL_COMPANIONS,
                'accept_without_rsvp' => $invitation->response === 'pending' ? 'required|accepted' : 'sometimes|boolean',
                'exception' => 'prohibited', 'reason' => 'prohibited']);
            $service->checkin($invitation, (int) $d['companions'], withoutRsvp: $r->boolean('accept_without_rsvp'),
                verification: $otp->grant($invitation, $r));
            $r->session()->forget('rsvp.reception.'.$invitation->id);

            return redirect()->route('rsvp.reception.index', $event)->with('status', __('cheft-rsvp::ui.checked_in'));
        });
    }
}
