<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\User;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Services\EventChanges;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class EventOperatorController
{
    public function index(Request $request, Event $event): View
    {
        $data = $request->validate(['q' => 'nullable|string|max:100']);
        $q = trim($data['q'] ?? '');
        $operators = $event->operators()->withTrashed()->with('identityProfile')->orderBy('users.id')->get();
        $candidates = $q === '' ? collect() : User::with('identityProfile')->whereNull('restricted_at')
            ->whereNotIn('id', $operators->modelKeys())->search($q)->orderBy('id')->limit(30)->get();

        return view('cheft-rsvp::admin.operators', compact('event', 'operators', 'candidates', 'q'));
    }

    public function store(Request $request, Event $event): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('restricted_at')->whereNull('deleted_at')], 'q' => 'nullable|string|max:100']);
        DB::transaction(function () use ($event, $data): void {
            $locked = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $user = User::whereKey($data['user_id'])->lockForUpdate()->first();
            if (! $user || $user->isRestricted()) {
                Reservations::fail('invalid_operator');
            }
            $exists = $locked->operators()->whereKey($user->id)->exists();
            if (! $exists && DB::table('rsvp_event_operators')->where('event_id', $locked->id)->count() >= 200) {
                Reservations::fail('reception_team_limit');
            }
            $locked->update(['reception_team_managed' => true]);
            if (! $exists) {
                $locked->operators()->attach($user->id);
                app(EventChanges::class)->audit($locked, 'reception_operator_added', ['user_id' => $user->id]);
            }
        });

        return to_route('rsvp.admin.operators.index', ['event' => $event, 'q' => $data['q'] ?? ''])->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function destroy(Request $request, Event $event, int $operator): RedirectResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:100']);
        DB::transaction(function () use ($event, $operator): void {
            $locked = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('rsvp_event_operators')->where('event_id', $locked->id)->where('user_id', $operator)->exists(), 404);
            $locked->update(['reception_team_managed' => true]);
            $locked->operators()->detach($operator);
            app(EventChanges::class)->audit($locked, 'reception_operator_removed', ['user_id' => $operator]);
        });

        return to_route('rsvp.admin.operators.index', ['event' => $event, 'q' => $data['q'] ?? ''])->with('status', __('cheft-rsvp::ui.reception_operator_removed'));
    }
}
