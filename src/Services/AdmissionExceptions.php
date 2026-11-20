<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\User;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdmissionExceptions
{
    public function authorize(Event $event, Request $request): void
    {
        abort_unless($request->user() && app(OperatorAccess::class)->allows($event, $request->user()) && $event->status === 'published', 403);
    }

    public function latestKey(Event $event, User $guest): string
    {
        $checkin = Checkin::whereHas('invitation', fn ($q) => $q->where('event_id', $event->id)->where('guest_id', $guest->id))->max('id');
        $entry = ReceptionEntry::where('event_id', $event->id)->where('guest_id', $guest->id)->max('id');

        return ($checkin ?? '0').':'.($entry ?? '0');
    }

    public function begin(Event $event, User $guest, ?Invitation $invitation, Request $request, string $blocked): void
    {
        $this->authorize($event, $request);
        abort_if($guest->trashed() || $guest->isRestricted(), 403);
        $request->session()->put('rsvp.admission_review.'.$event->id, [
            'guest_id' => $guest->id, 'mobile' => $guest->mobile, 'invitation_id' => $invitation?->id,
            'actor' => $request->user()->id, 'expires' => now()->addMinutes(15)->timestamp,
            'request_key' => (string) Str::uuid(), 'previous_key' => $this->latestKey($event, $guest), 'blocked' => $blocked,
        ]);
    }

    public function context(Event $event, Request $request): array
    {
        $this->authorize($event, $request);
        $context = $request->session()->get('rsvp.admission_review.'.$event->id);
        abort_unless(is_array($context) && ($context['actor'] ?? null) === $request->user()->id && ($context['expires'] ?? 0) > now()->timestamp, 403);
        $guest = User::with('identityProfile')->find($context['guest_id']);
        abort_unless($guest && ! $guest->isRestricted() && hash_equals($context['mobile'], $guest->mobile), 403);

        return [$context, $guest];
    }

    public function admit(Event $event, Request $request, array $data): ReceptionEntry
    {
        [$context, $guest] = $this->context($event, $request);
        abort_unless(hash_equals($context['request_key'], $data['request_key']), 403);

        return DB::transaction(function () use ($event, $request, $context, $guest, $data): ReceptionEntry {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $this->authorize($event, $request);
            $guest = User::whereKey($guest->id)->lockForUpdate()->firstOrFail();
            abort_if($guest->isRestricted() || ! hash_equals($context['mobile'], $guest->mobile), 403);
            if ($this->latestKey($event, $guest) !== $context['previous_key']) {
                Reservations::fail('admission_review_stale');
            }
            $i = $event->invitations()->where('guest_id', $guest->id)->where('mobile', $guest->mobile)->lockForUpdate()->first();
            $repeat = $context['previous_key'] !== '0:0';
            $slot = empty($data['slot_id']) ? null : $event->slots()->whereKey($data['slot_id'])->where('enabled', true)->first();
            if (! empty($data['slot_id']) && ! $slot) {
                Reservations::fail('slot_unavailable');
            }
            if (app(Reception::class)->enforcesCompanionLimit() && $data['companions'] > $event->max_companions) {
                Reservations::fail('companions_limit');
            }
            $checkin = null;
            if ($i && ! $i->checkin()->exists()) {
                $checkin = Checkin::create(['invitation_id' => $i->id, 'operator_id' => $request->user()->id,
                    'slot_id' => $slot?->id, 'companions' => $data['companions'], 'arrived_at' => now(),
                    'timing' => 'unreserved', 'exception' => true, 'reason' => __('cheft-rsvp::ui.see_visit_reason'),
                    'verification_method' => 'operator_exception', 'verified_at' => now(),
                    'without_rsvp' => $i->response !== 'confirmed', 'response_at_arrival' => $i->response]);
            }
            $entry = ReceptionEntry::create(['event_id' => $event->id, 'guest_id' => $guest->id,
                'invitation_id' => $i?->id, 'checkin_id' => $checkin?->id, 'slot_id' => $slot?->id,
                'operator_id' => $request->user()->id, 'request_key' => $context['request_key'], 'slot_label' => $slot?->label(),
                'kind' => $repeat ? 'repeat' : ($i ? 'exception' : 'unlisted'),
                'guest_name' => $guest->displayName(), 'mobile' => $guest->mobile, 'reason' => $data['reason'],
                'blocked_reason' => $context['blocked'], 'response_at_arrival' => $i?->response,
                'without_rsvp' => ! $i || $i->response !== 'confirmed', 'companions' => $data['companions'], 'arrived_at' => now()]);
            $audit = ['entry_id' => $entry->id, 'guest_id' => $guest->id, 'kind' => $entry->kind,
                'slot_id' => $slot?->id, 'previous_key' => $context['previous_key'], 'verification_method' => 'operator_exception'];
            app(EventChanges::class)->audit($event, 'reception_exception_admitted', $audit);
            if ($i) {
                app(Reservations::class)->audit($i, 'reception_exception_admitted', $audit);
                if ($checkin) {
                    app(Notifications::class)->arrived($i, $checkin, deferDispatch: true);
                }
            }

            return $entry;
        }, 3);
    }
}
