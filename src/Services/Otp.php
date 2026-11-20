<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Contracts\ReceptionSms;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Exceptions\SmsOutcomeUnknown;
use Hafezalkotob\CheftRsvp\Models\Challenge;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
            throw new InvalidArgumentException('RSVP OTP is only available for reception verification.');
        }
    }

    private function sessionHash(Request $request): string
    {
        if (! $request->session()->has('rsvp.binding')) {
            $request->session()->put('rsvp.binding', Str::random(64));
        }

        return hash('sha256', $request->session()->get('rsvp.binding'));
    }

    private function assertReception(Invitation $invitation, Request $request): void
    {
        abort_unless($request->user()?->can('rsvp.checkin'), 403);
        abort_unless(app(OperatorAccess::class)->allows($invitation->event, $request->user()), 403);
        if (! $invitation->eligible() || $invitation->event->status !== 'published') {
            Reservations::fail('guest_unavailable');
        }
        app(Reception::class)->assertWindow($invitation, $request);
    }

    /** Serialize only creation/quota reservation, never an external SMS request. */
    private function prepare(Invitation $invitation, Request $request, bool $sendSms): array
    {
        $key = 'rsvp:otp:'.hash('sha256', $invitation->mobile);
        try {
            return Cache::lock($key.':issue', 10)->block(2, function () use ($invitation, $request, $sendSms, $key): array {
                $session = $this->sessionHash($request);
                $existing = Challenge::where('invitation_id', $invitation->id)->where('purpose', 'reception')
                    ->where('actor_id', $request->user()->id)->where('session_hash', $session)
                    ->whereNull('used_at')->where('expires_at', '>', now())->latest('created_at')->first();
                if ($existing) {
                    return [$existing, null];
                }
                $throttled = $sendSms && RateLimiter::tooManyAttempts($key, 1);
                $code = (string) random_int(100000, 999999);
                $challenge = Challenge::create([
                    'id' => (string) Str::uuid(), 'invitation_id' => $invitation->id, 'purpose' => 'reception',
                    'session_hash' => $session, 'actor_id' => $request->user()->id,
                    'code_hash' => Hash::make($code), 'expires_at' => now()->addSeconds(config('cheft-rsvp.otp_seconds')),
                    'sms_status' => ! $sendSms ? 'not_requested' : ($throttled ? 'throttled' : 'pending'),
                ]);
                if (! $sendSms || $throttled) {
                    app(Reservations::class)->audit($invitation, $throttled ? 'otp_send_deferred' : 'reception_sms_skipped', ['challenge_id' => $challenge->id]);

                    return [$challenge, null];
                }
                RateLimiter::hit($key, 60);

                return [$challenge, $code];
            });
        } catch (LockTimeoutException) {
            Reservations::fail('reception_busy');
        }
    }

    public function issue(Invitation $invitation, string $purpose, Request $request, bool $sendSms = true): string
    {
        $this->validatePurpose($purpose);
        $this->assertReception($invitation, $request);
        if (! $sendSms && ! app(ReceptionPolicy::class)->staffCodeEnabled()) {
            Reservations::fail('staff_code_disabled');
        }
        [$challenge, $code] = $this->prepare($invitation, $request, $sendSms);
        $id = $challenge->id;
        if ($code === null) {
            return $id;
        }
        try {
            $sms = app(Sms::class);
            if ($sms instanceof ReceptionSms) {
                $sms->sendReception($invitation, $code, $id);
            } else {
                $sms->send(config('cheft-rsvp.otp_message'), $invitation->mobile, ['code' => $code]);
            }
            $status = 'accepted';
            $action = 'otp_issued';
        } catch (SmsOutcomeUnknown) {
            $status = 'uncertain';
            $action = 'otp_send_uncertain';
        } catch (Throwable) {
            // Keep the staff-only challenge usable even if no SMS could be submitted.
            $status = 'failed';
            $action = 'otp_send_failed';
        }
        // Persistence failures are not evidence that the provider rejected the SMS.
        $challenge->update(['sms_status' => $status]);
        app(Reservations::class)->audit($invitation, $action, ['challenge_id' => $id]);

        return $id;
    }

    public function verify(string $id, string $code, string $purpose, Request $request): Invitation
    {
        $this->validatePurpose($purpose);
        abort_unless($request->user()?->can('rsvp.checkin'), 403);
        $result = DB::transaction(function () use ($id, $code, $request): ?array {
            $challenge = Challenge::whereKey($id)->lockForUpdate()->first();
            if (! $challenge || $challenge->purpose !== 'reception'
                || ! hash_equals($challenge->session_hash, $this->sessionHash($request))
                || (int) $challenge->actor_id !== (int) $request->user()->id
                || $challenge->used_at || $challenge->expires_at->lte(now())) {
                return null;
            }
            $invitation = Invitation::with('event', 'guest')->findOrFail($challenge->invitation_id);
            $this->assertReception($invitation, $request);
            $staffCode = app(ReceptionPolicy::class)->matchesStaffCode($code);
            if (! $staffCode && $challenge->attempts >= 5) {
                return null;
            }
            if (! $staffCode) {
                $challenge->increment('attempts');
                if (in_array($challenge->sms_status, ['failed', 'throttled', 'pending', 'not_requested'], true)
                    || ! Hash::check($code, $challenge->code_hash)) {
                    app(Reservations::class)->audit($invitation, 'otp_rejected', ['attempt' => $challenge->attempts]);

                    return null;
                }
            }
            $method = $staffCode ? 'staff_code' : 'sms_otp';
            $challenge->update(['used_at' => now(), 'verification_method' => $method]);
            app(Reservations::class)->audit($invitation, $staffCode ? 'reception_staff_verified' : 'otp_verified',
                ['challenge_id' => $id, 'verification_method' => $method]);

            return ['invitation' => $invitation, 'method' => $method, 'code_version' => $staffCode ? app(ReceptionPolicy::class)->codeVersion() : null];
        });
        if (! $result) {
            Reservations::fail('otp_invalid');
        }
        $invitation = $result['invitation'];
        $request->session()->put('rsvp.reception.'.$invitation->id, [
            'expires' => now()->addMinutes(config('cheft-rsvp.reception_session_minutes'))->timestamp,
            'mobile' => $invitation->mobile, 'actor' => $request->user()->id,
            'method' => $result['method'], 'code_version' => $result['code_version'], 'verified_at' => now()->toIso8601String(), 'challenge_id' => $id,
        ]);

        return $invitation;
    }

    public function grant(Invitation $invitation, Request $request): array
    {
        abort_unless($this->authorized($invitation, 'reception', $request), 403);

        return $request->session()->get('rsvp.reception.'.$invitation->id);
    }

    public function authorized(Invitation $invitation, string $purpose, Request $request): bool
    {
        $this->validatePurpose($purpose);
        $user = $request->user();
        $grant = $request->session()->get('rsvp.reception.'.$invitation->id);

        return $user !== null && $user->can('rsvp.checkin')
            && app(OperatorAccess::class)->allows($invitation->event, $user)
            && $invitation->eligible() && is_array($grant)
            && (($grant['method'] ?? null) !== 'staff_code' || (app(ReceptionPolicy::class)->staffCodeEnabled()
                && is_string($grant['code_version'] ?? null) && hash_equals(app(ReceptionPolicy::class)->codeVersion(), $grant['code_version'])))
            && ($invitation->response !== 'pending' || app(ReceptionPolicy::class)->withoutRsvpEnabled())
            && is_numeric($grant['expires'] ?? null) && (int) $grant['expires'] > now()->timestamp
            && is_string($grant['mobile'] ?? null) && hash_equals($invitation->mobile, $grant['mobile'])
            && (int) ($grant['actor'] ?? 0) === (int) $user->id;
    }
}
