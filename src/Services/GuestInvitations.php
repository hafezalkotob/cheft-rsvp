<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\User;
use App\Services\Community\CommunityFeatures;
use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GuestInvitations
{
    public function candidates(Event $event, array $filters = []): Builder
    {
        $query = User::whereNotIn('id', $event->invitations()->whereNotNull('guest_id')->select('guest_id'))
            ->whereNull('restricted_at')->whereNotNull('mobile')->where('mobile', '<>', '')
            ->search((string) ($filters['q'] ?? ''));
        if ($event->restrict_club_levels && ! app(CommunityFeatures::class)->club()) {
            $query->whereRaw('1 = 0');
        }
        if ($event->restrict_club_levels) {
            app(ClubAudience::class)->filter($query, $event->clubLevels()->where('is_active', true)->pluck('club_levels.id')->all());
        }
        if (! empty($filters['club_level_id'])) {
            app(ClubAudience::class)->filter($query, [(int) $filters['club_level_id']]);
        }

        return $query;
    }

    public function add(Event $event, User $user, string $source = 'manual'): Invitation
    {
        if (! $user->mobile || $user->isRestricted() || ! app(EventAudience::class)->allows($event, $user->id, true)) {
            Reservations::fail('event_level_mismatch');
        }
        do {
            $token = Str::random(12);
        } while (Invitation::where('token', $token)->exists());
        $i = Invitation::firstOrCreate(['event_id' => $event->id, 'guest_id' => $user->id], [
            'mobile' => $user->mobile, 'guest_name' => $user->displayName(), 'token' => $token,
            'card_token' => Str::random(64), 'code' => 'R'.strtoupper(bin2hex(random_bytes(6))),
        ]);
        if ($i->wasRecentlyCreated) {
            app(Reservations::class)->audit($i, 'invited', ['source' => $source]);
        }

        return $i;
    }

    public function synchronize(): int
    {
        $count = 0;
        Event::where('status', 'published')->where('invitation_mode', 'automatic')->where('restrict_club_levels', true)
            ->where(fn ($q) => $q->whereNull('response_deadline')->orWhere('response_deadline', '>', now()))
            ->whereHas('slots', fn ($q) => $q->where('enabled', true)->where('starts_at', '>', now()))
            ->chunkById(30, function ($events) use (&$count): void {
                foreach ($events as $event) {
                    $this->candidates($event)->chunkById(100, function ($users) use ($event, &$count): void {
                        foreach ($users as $user) {
                            DB::transaction(function () use ($event, $user, &$count): void {
                                $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
                                if ($e->status !== 'published' || $e->invitation_mode !== 'automatic' || ! $e->restrict_club_levels || ! app(EventAudience::class)->allows($e, $user->id, true)) {
                                    return;
                                }
                                if ($this->add($e, $user, 'automatic')->wasRecentlyCreated) {
                                    $count++;
                                }
                            }, 3);
                        }
                    });
                    // Retry unsent preparation (e.g. missing physical address) without re-inviting sent recipients.
                    $event->invitations()->whereNull('launched_at')->where('response', 'pending')->chunkById(100, function ($rows) use ($event): void {
                        foreach ($rows as $i) {
                            try {
                                app(InvitationDispatch::class)->launch($event, [$i->id], automatic: true);
                            } catch (ValidationException $error) {
                                $reason = $error->validator->errors()->first();
                                $last = $i->audits()->where('action', 'automatic_invite_blocked')->first();
                                if (($last?->data['reason'] ?? null) !== $reason) {
                                    app(Reservations::class)->audit($i, 'automatic_invite_blocked', ['reason' => $reason]);
                                }
                            }
                        }
                    });
                }
            });

        return $count;
    }
}
