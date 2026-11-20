<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\ClubLevel;
use App\Models\User as GuestAccount;
use App\Services\Community\CommunityFeatures;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\EventChanges;
use Hafezalkotob\CheftRsvp\Services\GuestDirectory;
use Hafezalkotob\CheftRsvp\Services\GuestExcelExport;
use Hafezalkotob\CheftRsvp\Services\GuestInvitations;
use Hafezalkotob\CheftRsvp\Services\InvitationMethods;
use Hafezalkotob\CheftRsvp\Services\OperatorAccess;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminController
{
    private const EVENT_GUEST_SELECTION_LIMIT = 1000;

    public function index(): View
    {
        $events = Event::withCount('invitations');
        if (! auth()->user()->can('rsvp.manage') && ! auth()->user()->can('rsvp.workspace')) {
            $events->where('status', 'published');
            app(OperatorAccess::class)->filter($events, auth()->user());
        }

        return view('cheft-rsvp::admin.events', ['events' => $events->latest()->paginate(20)]);
    }

    public function create(): View
    {
        return view('cheft-rsvp::admin.event-form', [
            'event' => new Event([
                'timezone' => config('app.display_timezone', 'UTC'),
                'max_companions' => 0,
                'early_minutes' => 30,
                'late_minutes' => 15,
                'status' => 'draft',
            ]),
        ]);
    }

    public function edit(Event $event): View
    {
        return view('cheft-rsvp::admin.event-form', compact('event'));
    }

    public function save(Request $r, ?Event $event = null): RedirectResponse
    {
        $r->merge([
            'timezone' => config('app.display_timezone', 'UTC'),
        ]);

        $data = $r->validate([
            'title' => 'required|string|max:160',
            'venue' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'timezone' => 'required|timezone',
            'status' => [
                'required',
                Rule::in(['draft', 'published', 'closed', 'cancelled']),
            ],
            'max_companions' => 'required|integer|min:0|max:20',
            'early_minutes' => 'required|integer|min:0|max:240',
            'late_minutes' => 'required|integer|min:0|max:240',
            'response_deadline' => 'nullable|date_format:Y-m-d\TH:i',
            'change_deadline' => 'nullable|date_format:Y-m-d\TH:i',
        ]);

        foreach (['response_deadline', 'change_deadline'] as $key) {
            $data[$key] = empty($data[$key])
                ? null
                : CarbonImmutable::parse(
                    $data[$key],
                    $data['timezone']
                )->utc();
        }

        $event = DB::transaction(function () use ($event, $data) {
            if (! $event) {
                $created = Event::create($data + ['reception_team_managed' => true]);
                app(EventChanges::class)->audit($created, 'event_created', $data);

                return $created;
            }

            $e = Event::query()
                ->lockForUpdate()
                ->findOrFail($event->id);

            if (
                $e->invitations()
                    ->where('response', 'confirmed')
                    ->where('companions', '>', $data['max_companions'])
                    ->exists()
            ) {
                Reservations::fail('limit_below_reserved');
            }

            $previous = $e->only(array_keys($data));
            $e->update($data);
            if ($e->wasChanged()) {
                app(EventChanges::class)->changed($e, $previous);
            }

            return $e;
        });

        if ($r->input('_event_form') === ($r->route('event') ? 'edit-'.$event->id : 'new')) {
            return redirect()->route('rsvp.admin.index')->with('status', __('cheft-rsvp::ui.saved'));
        }

        return redirect()
            ->route('rsvp.admin.show', $event)
            ->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function show(Event $event): View
    {
        return view('cheft-rsvp::admin.event', [
            'event' => $event->load(['slots' => fn ($query) => $query->with('clubLevels')->withCount(['invitations', 'checkins'])]),
            'clubLevels' => app(CommunityFeatures::class)->club() ? ClubLevel::where('is_active', true)->orderBy('position')->orderBy('id')->get() : collect(),
        ]);
    }

    public function slot(
        Request $r,
        Event $event,
        ?Slot $slot = null
    ): RedirectResponse {
        if ($slot) {
            abort_unless($slot->event_id === $event->id, 404);
        }

        $d = $r->validate([
            'starts_at' => 'required|date_format:Y-m-d\TH:i',
            'ends_at' => 'required|date_format:Y-m-d\TH:i|after:starts_at',
            'capacity' => 'required|integer|min:1|max:1000000',
            'notify_affected' => 'sometimes|accepted',
            'enabled' => 'sometimes|boolean',
            'is_vip' => 'sometimes|boolean',
            'club_level_id' => 'prohibited',
            'club_level_ids' => 'sometimes|array|max:200',
            'club_level_ids.*' => 'required|integer|distinct|exists:club_levels,id',
        ]);

        $d['starts_at'] = CarbonImmutable::parse(
            $d['starts_at'],
            config('app.display_timezone', 'UTC')
        )->utc();

        $d['ends_at'] = CarbonImmutable::parse(
            $d['ends_at'],
            config('app.display_timezone', 'UTC')
        )->utc();

        $d['enabled'] = $r->boolean('enabled');
        $ids = array_map('intval', $d['club_level_ids'] ?? []);
        sort($ids);
        $notify = $r->boolean('notify_affected');
        unset($d['club_level_ids'], $d['notify_affected']);

        DB::transaction(function () use ($event, $slot, $d, $ids, $notify) {
            Event::query()
                ->lockForUpdate()
                ->findOrFail($event->id);

            if ($slot) {
                $s = Slot::query()
                    ->lockForUpdate()
                    ->findOrFail($slot->id);

                if ($d['capacity'] < $s->reserved) {
                    Reservations::fail('capacity_below_reserved');
                }

                if (
                    ($s->has_booking_history || $s->reserved || $s->invitations()->exists() || $s->checkins()->exists() || ReceptionEntry::where('slot_id', $s->id)->exists())
                    && (
                        $s->audienceIds() !== $ids
                        || (! $notify && (! $s->starts_at->equalTo($d['starts_at']) || ! $s->ends_at->equalTo($d['ends_at'])))
                    )
                ) {
                    Reservations::fail('slot_has_reservations');
                }
            }

            $previousIds = $slot ? $s->audienceIds() : [];
            $levels = ClubLevel::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($levels->count() !== count($ids)) {
                Reservations::fail('slot_level_unavailable');
            }
            foreach ($levels as $level) {
                if (! in_array((int) $level->id, $previousIds, true)
                    && (! $level->is_active || ! app(CommunityFeatures::class)->club())) {
                    Reservations::fail('slot_level_unavailable');
                }
            }

            $overlap = Slot::where('event_id', $event->id)
                ->where('starts_at', '<', $d['ends_at'])
                ->where('ends_at', '>', $d['starts_at'])
                ->when($ids !== [], fn ($query) => $query->where(fn ($query) => $query->whereDoesntHave('clubLevels')->orWhereHas('clubLevels', fn ($levels) => $levels->whereIn('club_levels.id', $ids))))
                ->when(
                    $slot,
                    fn ($q) => $q->where('id', '!=', $slot->id)
                )
                ->exists();

            if ($overlap) {
                Reservations::fail('slot_overlap');
            }

            $oldSlot = $slot ? $s->only(['id', 'starts_at', 'ends_at', 'enabled', 'capacity', 'is_vip']) + ['levels' => $previousIds] : [];
            if ($slot) {
                $s->update($d);
            } else {
                $s = $event->slots()->create($d);
            }
            $s->clubLevels()->sync($ids);
            $currentEvent = $event->fresh();
            if ($slot && $s->wasChanged(['starts_at', 'ends_at', 'enabled'])) {
                app(EventChanges::class)->changed($currentEvent, $oldSlot, $s);
            } else {
                app(EventChanges::class)->audit($currentEvent, $slot ? 'slot_updated' : 'slot_created', ['slot_id' => $s->id, 'previous' => $oldSlot, 'current' => $d + ['levels' => $ids]]);
            }
        });

        return back()->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function deleteSlot(Event $event, Slot $slot): RedirectResponse
    {
        abort_unless((int) $slot->event_id === (int) $event->id, 404);
        DB::transaction(function () use ($event, $slot): void {
            Event::query()->lockForUpdate()->findOrFail($event->id);
            $record = Slot::query()->where('event_id', $event->id)->lockForUpdate()->findOrFail($slot->id);
            if ($record->has_booking_history || $record->reserved || $record->invitations()->exists() || $record->checkins()->exists() || ReceptionEntry::where('slot_id', $record->id)->exists()) {
                Reservations::fail('slot_delete_reserved');
            }
            app(EventChanges::class)->audit($event, 'slot_deleted', $record->only(['id', 'starts_at', 'ends_at', 'capacity']));
            $record->delete();
        }, 3);

        return redirect()->route('rsvp.admin.show', $event)->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function guests(Request $request, Event $event): View|StreamedResponse|JsonResponse
    {
        $request->validate(['view' => ['nullable', Rule::in(['invitations', 'attendance'])]]);
        if ($request->query('view') === 'attendance' || ! ($request->user()->can('rsvp.invite') && $request->user()->can('users.view'))) {
            Gate::authorize('rsvp.report');

            return $this->report($request, $event);
        }
        abort_unless($request->user()->can('rsvp.invite') && $request->user()->can('users.view'), 403);
        $data = $request->validate([
            ...app(GuestDirectory::class)->filterRules(),
            'picker' => 'nullable|in:1',
            'guest_q' => 'nullable|string|max:100',
            'guest_club_level_id' => 'nullable|integer|exists:club_levels,id',
        ]);
        $filters = array_intersect_key($data, array_flip(['q', 'state', 'club_level_id', 'club_level_ids', 'response']));
        $pickerFilters = ['q' => $data['guest_q'] ?? null, 'club_level_id' => $data['guest_club_level_id'] ?? null];
        if (isset($data['picker']) && ! array_key_exists('guest_q', $data) && ! array_key_exists('guest_club_level_id', $data)) {
            // Older picker URLs used the main filter names.
            $pickerFilters = array_intersect_key($filters, array_flip(['q', 'club_level_id']));
            unset($filters['q'], $filters['club_level_id']);
        }

        $query = app(GuestDirectory::class)->query($event, $filters);
        $invitations = $query->with('guest.postalAddresses')->orderBy('id')->paginate(50)
            ->withPath(route('rsvp.admin.event.guests', $event, false))->appends($filters);
        $shipments = class_exists(Shipment::class) && Schema::hasTable('dispatch_shipments') ? Shipment::where('source_type', 'rsvp_invitation')->whereIn('source_id', $invitations->pluck('id'))->get()->keyBy('source_id') : collect();
        $rowAudience = app(EventAudience::class)->forGuests($event, $invitations->pluck('guest_id')->filter()->all());
        if ($request->boolean('guests_fragment')) {
            return response()->json([
                'rows' => view('cheft-rsvp::admin.invitation-rows', compact('event', 'invitations', 'shipments', 'rowAudience') + [
                    'methodDefinitions' => app(InvitationMethods::class)->all(),
                ])->render(),
                'next' => $invitations->nextPageUrl(),
                'total' => $invitations->total(),
            ]);
        }
        $counts = ['total' => $event->invitations()->count(), 'pending' => $event->invitations()->whereNull('launched_at')->where('response', 'pending')->count(), 'launched' => $event->invitations()->whereNotNull('launched_at')->count(), 'answered' => $event->invitations()->where('response', '!=', 'pending')->count()];

        $summary = app(GuestDirectory::class)->summary($event);
        $candidates = $this->eligibleGuests($event, $pickerFilters)
            ->with(['identityProfile', 'clubMembership.level', 'activePaidClubMemberships.level'])->orderBy('id')->paginate(50, ['*'], 'candidates_page')
            ->withPath(route('rsvp.admin.event.guests', $event, false))->appends($filters + [
                'page' => $invitations->currentPage(),
                'picker' => 1,
                'guest_q' => $pickerFilters['q'] ?? '',
                'guest_club_level_id' => $pickerFilters['club_level_id'] ?? null,
            ]);
        $clubLevels = app(CommunityFeatures::class)->club() ? ClubLevel::orderBy('position')->orderBy('id')->get() : collect();

        return view('cheft-rsvp::admin.event-guests', compact('event', 'invitations', 'shipments', 'rowAudience', 'counts', 'candidates', 'clubLevels', 'filters', 'pickerFilters', 'summary') + [
            'guestSelectionLimit' => self::EVENT_GUEST_SELECTION_LIMIT,
            'methodDefinitions' => app(InvitationMethods::class)->all(),
            'levels' => ClubLevel::where('is_active', true)->orderBy('position')->get(),
        ]);
    }

    public function exportGuests(Request $request, Event $event, GuestDirectory $directory, GuestExcelExport $export): StreamedResponse
    {
        return $export->download($request->user(), $event, $request->validate($directory->filterRules()));
    }

    private function eligibleGuests(Event $event, array $filters): Builder
    {
        return app(GuestInvitations::class)->candidates($event, $filters);
    }

    public function inviteMatching(Request $request, Event $event): JsonResponse
    {
        $input = $request->validate([
            'q' => 'nullable|string|max:100',
            'club_level_id' => 'nullable|integer|exists:club_levels,id',
            'run' => 'nullable|string|max:4096',
        ]);
        $token = $input['run'] ?? null;
        $scope = null;
        if ($token !== null) {
            try {
                $scope = json_decode(Crypt::decryptString($token), true);
            } catch (DecryptException) {
                Reservations::fail('matching_guest_run_invalid');
            }
            if (! is_array($scope) || ($scope['event'] ?? null) !== $event->getKey()
                || ($scope['actor'] ?? null) !== $request->user()->getAuthIdentifier()
                || ($scope['expires'] ?? 0) < now()->timestamp) {
                Reservations::fail('matching_guest_run_invalid');
            }
        }

        $result = DB::transaction(function () use ($request, $event, $input, $token, $scope) {
            $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->ensureCanAddGuests($locked, true);

            if ($scope === null) {
                $scope = [
                    'event' => $locked->getKey(),
                    'actor' => $request->user()->getAuthIdentifier(),
                    'expires' => now()->addMinutes(30)->timestamp,
                    'filters' => ['q' => $input['q'] ?? null, 'club_level_id' => $input['club_level_id'] ?? null],
                    'max_id' => (int) GuestAccount::max('id'),
                ];
            }

            $limit = self::EVENT_GUEST_SELECTION_LIMIT;
            $guests = $this->eligibleGuests($locked, $scope['filters'])->where('id', '<=', $scope['max_id'])
                ->orderBy('id')->limit($limit + 1)->get();
            $more = $guests->count() > $limit;
            $added = 0;
            foreach ($guests->take($limit)->chunk(200) as $chunk) {
                $chunk->load('identityProfile');
                $added += $this->addGuestInvitations($locked, $chunk);
            }

            return [
                'added' => $added,
                'more' => $more,
                'run' => $more ? ($token ?? Crypt::encryptString(json_encode($scope, JSON_THROW_ON_ERROR))) : null,
            ];
        }, 3);

        return response()->json($result);
    }

    public function invite(Request $r, ?Event $event = null): RedirectResponse
    {
        if ($event) {
            $r->merge(['event_id' => $event->id]);
        }
        $eventId = $r->validate(['event_id' => 'required|integer|exists:rsvp_events,id'])['event_id'];
        $guestIds = $this->selectedGuestIds($r, $event !== null);

        DB::transaction(function () use ($eventId, $guestIds, $event) {
            $e = Event::query()
                ->lockForUpdate()
                ->findOrFail($eventId);

            $this->ensureCanAddGuests($e, $event !== null);

            foreach (array_chunk($guestIds, 200) as $ids) {
                $guests = GuestAccount::whereIn('id', $ids)
                    ->whereNull('restricted_at')
                    ->whereNotNull('mobile')
                    ->with('identityProfile')
                    ->get();

                if ($guests->count() !== count($ids)) {
                    Reservations::fail('guest_unavailable');
                }

                $this->addGuestInvitations($e, $guests);
            }
        });

        if ($event) {
            return redirect()->route('rsvp.admin.event.guests', $event)->with('status', __('cheft-rsvp::ui.guests_added'));
        }

        $redirect = Gate::allows('rsvp.report')
            ? redirect()->route('rsvp.admin.report', $eventId)
            : redirect()->route('rsvp.admin.event.guests', $eventId);

        return $redirect->with(
            'status',
            __('cheft-rsvp::ui.guests_added')
        );
    }

    private function ensureCanAddGuests(Event $event, bool $fromEventPicker): void
    {
        if (($fromEventPicker ? in_array($event->status, ['closed', 'cancelled'], true) : $event->status !== 'published')
            || $event->response_deadline?->isPast()) {
            Reservations::fail('event_closed');
        }
    }

    private function addGuestInvitations(Event $event, iterable $guests): int
    {
        $added = 0;
        foreach ($guests as $guest) {
            if (app(GuestInvitations::class)->add($event, $guest)->wasRecentlyCreated) {
                $added++;
            }
        }

        return $added;
    }

    private function selectedGuestIds(Request $request, bool $fromEventPicker): array
    {
        if (! $fromEventPicker || ! $request->has('guest_selection')) {
            return $request->validate([
                'guest_ids' => 'required|array|min:1|max:200',
                'guest_ids.*' => 'required|integer|distinct|exists:users,id',
            ])['guest_ids'];
        }

        // Submit the selection in one field so PHP does not truncate a large set of checkboxes.
        $limit = self::EVENT_GUEST_SELECTION_LIMIT;
        $selection = $request->validate([
            'guest_selection' => ['required', 'string', 'max:'.($limit * 20)],
            'guest_ids' => 'prohibited',
        ])['guest_selection'];
        $ids = explode(',', $selection);
        if (count($ids) > $limit) {
            throw ValidationException::withMessages([
                'guest_selection' => __('cheft-rsvp::ui.guest_selection_limit', ['limit' => $limit]),
            ]);
        }
        foreach ($ids as $id) {
            if (! ctype_digit($id) || (int) $id < 1 || (string) (int) $id !== $id) {
                throw ValidationException::withMessages(['guest_selection' => __('cheft-rsvp::ui.guest_selection_invalid')]);
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['guest_selection' => __('cheft-rsvp::ui.guest_selection_invalid')]);
        }

        return $ids;
    }

    public function resend(Invitation $invitation): RedirectResponse
    {
        abort_unless(auth()->user()->can('users.view'), 403);

        return redirect()->route('rsvp.admin.invitation.history', [$invitation->event_id, $invitation]);
    }

    public function report(
        Request $r,
        Event $event
    ): View|StreamedResponse {
        Gate::authorize('rsvp.report');
        $r->validate([
            'slot_id' => 'nullable|integer',
            'q' => 'nullable|string|max:100',
            'response' => [
                'nullable',
                Rule::in([
                    'pending',
                    'confirmed',
                    'declined',
                    'cancelled',
                ]),
            ],
            'attendance' => [
                'nullable',
                Rule::in([
                    'present',
                    'absent',
                    'early',
                    'late',
                    'on_time',
                    'unreserved',
                ]),
            ],
        ]);

        $r->validate([
            'verification_method' => ['nullable', Rule::in(['sms_otp', 'staff_code', 'unrecorded'])],
            'rsvp_completion' => ['nullable', Rule::in(['with_rsvp', 'without_rsvp', 'unrecorded'])],
        ]);
        $query = app(GuestDirectory::class)->query($event, $r->only('q', 'response', 'attendance', 'slot_id', 'verification_method', 'rsvp_completion'));
        $summary = app(GuestDirectory::class)->summary($event);

        if ($r->boolean('csv')) {
            return response()->streamDownload(
                function () use ($query) {
                    $f = fopen('php://output', 'w');

                    fwrite($f, "\xEF\xBB\xBF");

                    fputcsv(
                        $f,
                        [
                            'Name',
                            'Mobile',
                            'Code',
                            'Response',
                            'Slot',
                            'Reserved companions',
                            'Attendance',
                            'Arrival UTC',
                            'Actual companions',
                            'RSVP response at arrival',
                            'Without RSVP',
                            'Verification method',
                            'Verified UTC',
                            'Reception operator',
                        ],
                        ',',
                        '"',
                        ''
                    );

                    foreach ($query->lazyById(200) as $i) {
                        $row = [
                            $i->guest_name,
                            $i->mobile,
                            $i->code,
                            $i->response,
                            $i->slot?->label(),
                            $i->companions,
                            $i->attendance(),
                            $i->checkin?->arrived_at
                                ?->toIso8601String(),
                            $i->checkin?->companions,
                            $i->checkin?->response_at_arrival,
                            $i->checkin?->without_rsvp === null ? null : ($i->checkin->without_rsvp ? 'yes' : 'no'),
                            $i->checkin?->verification_method,
                            $i->checkin?->verified_at?->toIso8601String(),
                            $i->checkin?->operator?->displayName(),
                        ];

                        $row = array_map(
                            fn ($v) => is_string($v)
                                && preg_match('/^[=+@\-\t\r\n]/', $v)
                                    ? "'".$v
                                    : $v,
                            $row
                        );

                        fputcsv($f, $row, ',', '"', '');
                    }

                    fclose($f);
                },
                'rsvp-'.$event->id.'.csv',
                ['Content-Type' => 'text/csv; charset=UTF-8']
            );
        }

        return view('cheft-rsvp::admin.report', [
            'event' => $event,
            'invitations' => $query->latest()
                ->paginate(30)
                ->withQueryString(),
            'summary' => $summary,
        ]);
    }

    private function newInvitationToken(): string
    {
        do {
            $token = Str::random(12);
        } while (
            Invitation::where('token', $token)->exists()
        );

        return $token;
    }
}
