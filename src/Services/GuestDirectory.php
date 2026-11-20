<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class GuestDirectory
{
    public function filterRules(): array
    {
        return [
            'q' => 'nullable|string|max:100',
            'state' => 'nullable|in:pending,launched,answered,missing_address,attention',
            'club_level_id' => 'nullable|integer|exists:club_levels,id',
            'club_level_ids' => 'nullable|array|max:100',
            'club_level_ids.*' => 'integer|distinct|exists:club_levels,id',
            'response' => 'nullable|in:pending,confirmed,declined,cancelled,not_confirmed',
        ];
    }

    public function query(Event $event, array $filters): Builder
    {
        $q = $event->invitations()->getQuery()->with('event', 'slot', 'checkin', 'guest.identityProfile', 'guest.clubMembership.level', 'guest.activePaidClubMemberships.level', 'messages.smsLog')
            ->with('checkin.operator.identityProfile')->with(['messages' => fn ($messages) => $messages->limit(3)]);
        if (filled($filters['q'] ?? null)) {
            $text = '%'.$filters['q'].'%';
            $q->where(fn ($q) => $q->where('guest_name', 'like', $text)->orWhere('mobile', 'like', $text)->orWhere('code', 'like', $text)->orWhereHas('guest', fn ($user) => $user->search($filters['q'])));
        }
        match ($filters['state'] ?? '') {
            'pending' => $q->whereNull('launched_at')->where('response', 'pending'),
            'launched' => $q->whereNotNull('launched_at'),
            'answered' => $q->where('response', '!=', 'pending'),
            'missing_address' => $q->whereDoesntHave('guest.postalAddresses'),
            'attention' => $q->whereHas('messages', fn ($m) => $m->whereIn('status', ['failed', 'uncertain'])->orWhereHas('smsLog', fn ($log) => $log->whereIn('status', ['failed', 'undelivered', 'uncertain', 'unknown']))),
            default => null,
        };
        $levelIds = $filters['club_level_ids'] ?? (! empty($filters['club_level_id']) ? [(int) $filters['club_level_id']] : []);
        if ($levelIds) {
            $q->whereHas('guest', fn ($users) => app(ClubAudience::class)->filter($users, $levelIds));
        }
        if (($filters['response'] ?? null) === 'not_confirmed') {
            $q->where('response', '!=', 'confirmed');
        } elseif (filled($filters['response'] ?? null)) {
            $q->where('response', $filters['response']);
        }
        if (filled($filters['slot_id'] ?? null)) {
            $q->where('slot_id', $filters['slot_id']);
        }
        if (filled($filters['verification_method'] ?? null)) {
            $q->whereHas('checkin', fn ($c) => $filters['verification_method'] === 'unrecorded'
                ? $c->whereNull('verification_method') : $c->where('verification_method', $filters['verification_method']));
        }
        if (filled($filters['rsvp_completion'] ?? null)) {
            $q->whereHas('checkin', fn ($c) => $filters['rsvp_completion'] === 'unrecorded'
                ? $c->whereNull('without_rsvp') : $c->where('without_rsvp', $filters['rsvp_completion'] === 'without_rsvp'));
        }
        $attendance = $filters['attendance'] ?? null;
        if ($attendance === 'present') {
            $q->whereHas('checkin');
        } elseif ($attendance === 'absent') {
            $q->where('response', 'confirmed')->whereDoesntHave('checkin')->whereHas('slot', fn ($slot) => $slot->where('ends_at', '<', now()->subMinutes($event->late_minutes)));
        } elseif (filled($attendance)) {
            $q->whereHas('checkin', fn ($c) => $c->where('timing', $attendance));
        }

        return $q;
    }

    public function health(Event $event): array
    {
        $overdue = Message::whereHas('invitation', fn ($q) => $q->where('event_id', $event->id))->where('status', 'queued')->where(fn ($due) => $due->where('available_at', '<', now()->subMinutes(5))->orWhere(fn ($legacy) => $legacy->whereNull('available_at')->where('created_at', '<', now()->subMinutes(5))))->count();
        $uncertain = Message::whereHas('invitation', fn ($q) => $q->where('event_id', $event->id))->where(fn ($m) => $m->whereIn('status', ['uncertain', 'unknown'])
            ->orWhere(fn ($stale) => $stale->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(5)))
            ->orWhereHas('smsLog', fn ($log) => $log->whereIn('status', ['uncertain', 'unknown'])))->count();

        return ['pending_work' => $overdue, 'uncertain_work' => $uncertain];
    }

    public function summary(Event $event): array
    {
        $extra = ReceptionEntry::where('event_id', $event->id)->whereNull('checkin_id');
        $recordedGuests = DB::table('rsvp_checkins as c')->join('rsvp_invitations as i', 'i.id', '=', 'c.invitation_id')->where('i.event_id', $event->id)->whereNotNull('i.guest_id')->select('i.guest_id');
        $unlistedGuests = ReceptionEntry::where('event_id', $event->id)->whereNotNull('guest_id')->whereNotIn('guest_id', $recordedGuests)->distinct()->count('guest_id');

        return [
            'selected' => $event->invitations()->count(),
            'invited' => $event->invitations()->whereNotNull('launched_at')->count(),
            'submitted' => $event->invitations()->whereHas('messages', fn ($m) => $m->whereIn('kind', ['notice_invitation', 'digital_invitation', 'printed_delivery'])->where(fn ($state) => $state->where(fn ($legacy) => $legacy->whereDoesntHave('smsLog')->whereIn('status', ['sent', 'accepted', 'delivered', 'unknown', 'undelivered']))->orWhereHas('smsLog', fn ($log) => $log->whereIn('status', ['accepted', 'delivered', 'unknown', 'undelivered']))))->count(),
            'delivered' => $event->invitations()->whereHas('messages', fn ($m) => $m->whereIn('kind', ['notice_invitation', 'digital_invitation', 'printed_delivery'])->whereHas('smsLog', fn ($log) => $log->where('status', 'delivered')))->count(),
            'confirmed' => $event->invitations()->where('response', 'confirmed')->count(),
            'present' => $event->invitations()->whereHas('checkin')->count() + $unlistedGuests,
            'visit_count' => Checkin::whereHas('invitation', fn ($q) => $q->where('event_id', $event->id))->count() + (clone $extra)->count(),
            'repeat_visits' => ReceptionEntry::where('event_id', $event->id)->where('kind', 'repeat')->count(),
            'unlisted_visits' => ReceptionEntry::where('event_id', $event->id)->whereNull('invitation_id')->count(),
            'without_rsvp' => $event->invitations()->whereHas('checkin', fn ($q) => $q->where('without_rsvp', true))->count(),
            'staff_verified' => $event->invitations()->whereHas('checkin', fn ($q) => $q->where('verification_method', 'staff_code'))->count(),
            'reserved_people' => $event->slots()->sum('reserved'),
            'actual_people' => (int) Checkin::whereHas('invitation', fn ($q) => $q->where('event_id', $event->id))->selectRaw('COALESCE(SUM(1 + companions), 0) as people')->value('people') + (int) (clone $extra)->selectRaw('COALESCE(SUM(1 + companions), 0) as people')->value('people'),
        ];
    }
}
