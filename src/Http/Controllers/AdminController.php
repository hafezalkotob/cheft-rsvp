<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Hafezalkotob\CheftRsvp\Services\Messages;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminController
{
    public function index(): View
    {
        return view('cheft-rsvp::admin.events', [
            'events' => Event::withCount('invitations')
                ->latest()
                ->paginate(20),
        ]);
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
                Rule::in(['draft', 'published', 'closed']),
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
                return Event::create($data);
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

            $e->update($data);

            return $e;
        });

        return redirect()
            ->route('rsvp.admin.show', $event)
            ->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function show(Event $event): View
    {
        return view('cheft-rsvp::admin.event', [
            'event' => $event->load('slots'),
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
            'enabled' => 'sometimes|boolean',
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

        DB::transaction(function () use ($event, $slot, $d) {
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
                    $s->reserved
                    && (
                        ! $s->starts_at->equalTo($d['starts_at'])
                        || ! $s->ends_at->equalTo($d['ends_at'])
                    )
                ) {
                    Reservations::fail('slot_has_reservations');
                }
            }

            $overlap = Slot::where('event_id', $event->id)
                ->where('starts_at', '<', $d['ends_at'])
                ->where('ends_at', '>', $d['starts_at'])
                ->when(
                    $slot,
                    fn ($q) => $q->where('id', '!=', $slot->id)
                )
                ->exists();

            if ($overlap) {
                Reservations::fail('slot_overlap');
            }

            if ($slot) {
                $s->update($d);
            } else {
                $event->slots()->create($d);
            }
        });

        return back()->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function users(Request $r): View
    {
        $r->validate([
            'q' => 'nullable|string|max:100',
            'role' => 'nullable|integer',
        ]);

        $users = User::whereNull('restricted_at')
            ->search((string) $r->input('q', ''))
            ->when(
                $r->filled('role'),
                fn ($q) => $q->where('role_id', $r->integer('role'))
            )
            ->orderBy('id')
            ->paginate(30)
            ->withQueryString();

        return view('cheft-rsvp::admin.users', [
            'users' => $users,
            'roles' => Role::all(),
            'events' => Event::where('status', 'published')
                ->latest()
                ->get(),
        ]);
    }

    public function invite(Request $r): RedirectResponse
    {
        $d = $r->validate([
            'event_id' => 'required|integer|exists:rsvp_events,id',
            'user_ids' => 'required|array|min:1|max:200',
            'user_ids.*' => 'required|integer|distinct|exists:users,id',
        ]);

        DB::transaction(function () use ($d) {
            $e = Event::query()
                ->lockForUpdate()
                ->findOrFail($d['event_id']);

            if (
                $e->status !== 'published'
                || (
                    $e->response_deadline
                    && $e->response_deadline->isPast()
                )
            ) {
                Reservations::fail('event_closed');
            }

            $users = User::whereIn('id', $d['user_ids'])
                ->whereNull('restricted_at')
                ->get();

            if ($users->count() !== count($d['user_ids'])) {
                Reservations::fail('guest_unavailable');
            }

            foreach ($users as $u) {
                if (! $u->mobile) {
                    Reservations::fail('guest_unavailable');
                }

                $i = Invitation::firstOrCreate(
                    [
                        'event_id' => $e->id,
                        'user_id' => $u->id,
                    ],
                    [
                        'mobile' => $u->mobile,
                        'guest_name' => $u->name
                            ?: trim($u->first_name.' '.$u->last_name)
                            ?: $u->mobile,
                        'token' => $this->newInvitationToken(),
                        'card_token' => Str::random(64),
                        'code' => 'R'.strtoupper(
                            bin2hex(random_bytes(6))
                        ),
                    ]
                );

                if ($i->wasRecentlyCreated) {
                    app(Reservations::class)->audit($i, 'invited');
                    app(Messages::class)->queue($i, 'invitation');
                }
            }
        });

        $redirect = Gate::allows('rsvp.report')
            ? redirect()->route('rsvp.admin.report', $d['event_id'])
            : redirect()->route('rsvp.admin.users');

        return $redirect->with(
            'status',
            __('cheft-rsvp::ui.invitations_queued')
        );
    }

    public function resend(Invitation $invitation): RedirectResponse
    {
        if (
            ! $invitation->eligible()
            || $invitation->event->status !== 'published'
        ) {
            Reservations::fail('guest_unavailable');
        }

        $key = 'rsvp:resend:'.$invitation->id;

        if (RateLimiter::tooManyAttempts($key, 1)) {
            Reservations::fail('otp_wait');
        }

        RateLimiter::hit($key, 60);

        app(Messages::class)->queue($invitation, 'invitation');

        return back()->with(
            'status',
            __('cheft-rsvp::ui.invitations_queued')
        );
    }

    public function report(
        Request $r,
        Event $event
    ): View|StreamedResponse {
        $r->validate([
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

        $query = $event->invitations()->with(
            'slot',
            'event',
            'checkin',
            'messages',
            'user'
        );

        if ($r->filled('q')) {
            $query->where(function ($q) use ($r) {
                $s = '%'.str_replace(
                    ['%', '_'],
                    ['\\%', '\\_'],
                    $r->input('q')
                ).'%';

                $q->where('guest_name', 'like', $s)
                    ->orWhere('mobile', 'like', $s)
                    ->orWhere('code', 'like', $s);
            });
        }

        if ($r->filled('response')) {
            $query->where('response', $r->input('response'));
        }

        if ($r->input('attendance') === 'present') {
            $query->whereHas('checkin');
        } elseif ($r->input('attendance') === 'absent') {
            $query->where('response', 'confirmed')
                ->whereDoesntHave('checkin')
                ->whereHas(
                    'slot',
                    fn ($q) => $q->where(
                        'ends_at',
                        '<',
                        now()->subMinutes($event->late_minutes)
                    )
                );
        } elseif ($r->filled('attendance')) {
            $query->whereHas(
                'checkin',
                fn ($q) => $q->where(
                    'timing',
                    $r->input('attendance')
                )
            );
        }

        $summary = [
            'invited' => $event->invitations()->count(),
            'confirmed' => $event->invitations()
                ->where('response', 'confirmed')
                ->count(),
            'present' => $event->invitations()
                ->whereHas('checkin')
                ->count(),
            'reserved_people' => $event->slots()->sum('reserved'),
        ];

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