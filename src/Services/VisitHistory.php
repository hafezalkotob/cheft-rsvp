<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class VisitHistory
{
    public function query(Event $event, array $filters = []): Builder
    {
        $normal = DB::table('rsvp_checkins as c')->join('rsvp_invitations as i', 'i.id', '=', 'c.invitation_id')
            ->where('i.event_id', $event->id)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('rsvp_reception_entries as linked')->whereColumn('linked.checkin_id', 'c.id'))
            ->selectRaw("c.id, 'checkin' as source, i.guest_id, c.slot_id, c.arrived_at, CASE WHEN c.exception = 1 THEN 'exception' ELSE 'regular' END as kind, c.companions");
        $extra = DB::table('rsvp_reception_entries')->where('event_id', $event->id)
            ->selectRaw("id, 'entry' as source, guest_id, slot_id, arrived_at, kind, companions");
        $query = DB::query()->fromSub($normal->unionAll($extra), 'visits');
        if (filled($filters['kind'] ?? null)) {
            $query->where('kind', $filters['kind']);
        }
        if (filled($filters['slot_id'] ?? null)) {
            $query->where('slot_id', $filters['slot_id']);
        }
        if (filled($filters['q'] ?? null)) {
            $query->whereIn('guest_id', User::withTrashed()->search($filters['q'])->select('id'));
        }
        if (filled($filters['from'] ?? null)) {
            $query->where('arrived_at', '>=', CarbonImmutable::parse($filters['from'], $event->timezone)->startOfDay()->utc());
        }
        if (filled($filters['to'] ?? null)) {
            $query->where('arrived_at', '<=', CarbonImmutable::parse($filters['to'], $event->timezone)->endOfDay()->utc());
        }

        return $query->orderByDesc('arrived_at')->orderByDesc('source')->orderByDesc('id');
    }

    public function rows(iterable $keys): array
    {
        $keys = collect($keys);
        $checkins = Checkin::with('invitation', 'slot', 'operator.identityProfile')->whereIn('id', $keys->where('source', 'checkin')->pluck('id'))->get()->keyBy('id');
        $entries = ReceptionEntry::with('slot', 'operator.identityProfile')->whereIn('id', $keys->where('source', 'entry')->pluck('id'))->get()->keyBy('id');

        return $keys->map(function ($key) use ($checkins, $entries): array {
            $manual = $key->source === 'entry';
            $record = $manual ? $entries->get($key->id) : $checkins->get($key->id);

            return ['name' => $manual ? $record->guest_name : $record->invitation->guest_name,
                'mobile' => $manual ? $record->mobile : $record->invitation->mobile,
                'kind' => $key->kind, 'arrived_at' => $record->arrived_at, 'slot' => $manual ? $record->slot_label : $record->slot?->label(),
                'companions' => $record->companions, 'operator' => $record->operator?->displayName(),
                'method' => $manual ? 'operator_exception' : $record->verification_method,
                'reason' => $record->reason, 'response' => $record->response_at_arrival,
                'without_rsvp' => $record->without_rsvp, 'blocked_reason' => $manual ? $record->blocked_reason : null];
        })->all();
    }
}
