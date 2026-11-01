<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Models\Challenge;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class Otp
{
    private function validatePurpose(string $purpose): void
    {
        if ($purpose !== 'reception') {
            throw new InvalidArgumentException(
                'RSVP OTP is only available for reception verification.'
            );
        }
    }

    private function sessionHash(Request $request): string
    {
        if (! $request->session()->has('rsvp.binding')) {
            $request->session()->put('rsvp.binding', Str::random(64));
        }

        return hash(
            'sha256',
            $request->session()->get('rsvp.binding')
        );
    }

    public function issue(
        Invitation $invitation,
        string $purpose,
        Request $request
    ): string {
        $this->validatePurpose($purpose);

        abort_unless($request->user()?->can('rsvp.checkin'), 403);

        if (
            ! $invitation->eligible()
            || $invitation->event->status !== 'published'
        ) {
            Reservations::fail('guest_unavailable');
        }

        $key = 'rsvp:otp:'.hash('sha256', $invitation->mobile);

        if (RateLimiter::tooManyAttempts($key, 1)) {
            Reservations::fail('otp_wait');
        }

        RateLimiter::hit($key, 60);

        $code = (string) random_int(100000, 999999);
        $id = (string) Str::uuid();

        Challenge::create([
            'id' => $id,
            'invitation_id' => $invitation->id,
            'purpose' => 'reception',
            'session_hash' => $this->sessionHash($request),
            'actor_id' => $request->user()->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addSeconds(
                config('cheft-rsvp.otp_seconds')
            ),
        ]);

        try {
            app(Sms::class)->send(
                config('cheft-rsvp.otp_message'),
                $invitation->mobile,
                ['code' => $code]
            );
        } catch (Throwable $exception) {
            Challenge::whereKey($id)->update([
                'used_at' => now(),
            ]);

            Reservations::fail('sms_failed');
        }

        return $id;
    }

    public function verify(
        string $id,
        string $code,
        string $purpose,
        Request $request
    ): Invitation {
        $this->validatePurpose($purpose);

        abort_unless($request->user()?->can('rsvp.checkin'), 403);

        $invitationId = DB::transaction(
            function () use ($id, $code, $request) {
                $challenge = Challenge::query()
                    ->lockForUpdate()
                    ->find($id);

                if (
                    ! $challenge
                    || $challenge->purpose !== 'reception'
                    || ! hash_equals(
                        $challenge->session_hash,
                        $this->sessionHash($request)
                    )
                    || (int) $challenge->actor_id
                        !== (int) $request->user()->id
                ) {
                    return null;
                }

                if (
                    $challenge->used_at
                    || $challenge->expires_at->isPast()
                    || $challenge->attempts >= 5
                ) {
                    return null;
                }

                $challenge->increment('attempts');

                if (! Hash::check($code, $challenge->code_hash)) {
                    return null;
                }

                $challenge->update([
                    'used_at' => now(),
                ]);

                return $challenge->invitation_id;
            }
        );

        if (! $invitationId) {
            Reservations::fail('otp_invalid');
        }

        $invitation = Invitation::with('event', 'guest')
            ->findOrFail($invitationId);

        if (
            ! $invitation->eligible()
            || $invitation->event->status !== 'published'
        ) {
            Reservations::fail('guest_unavailable');
        }

        $request->session()->put(
            'rsvp.reception.'.$invitation->id,
            [
                'expires' => now()->addMinutes(
                    config('cheft-rsvp.reception_session_minutes')
                )->timestamp,
                'mobile' => $invitation->mobile,
                'actor' => $request->user()->id,
            ]
        );

        return $invitation;
    }

    public function authorized(
        Invitation $invitation,
        string $purpose,
        Request $request
    ): bool {
        $this->validatePurpose($purpose);

        $user = $request->user();
        $grant = $request->session()->get(
            'rsvp.reception.'.$invitation->id
        );

        return $user !== null
            && $user->can('rsvp.checkin')
            && $invitation->eligible()
            && is_array($grant)
            && is_numeric($grant['expires'] ?? null)
            && (int) $grant['expires'] > now()->timestamp
            && is_string($grant['mobile'] ?? null)
            && hash_equals($invitation->mobile, $grant['mobile'])
            && (int) ($grant['actor'] ?? 0) === (int) $user->id;
    }
}