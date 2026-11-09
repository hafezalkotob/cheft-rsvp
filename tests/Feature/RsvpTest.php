<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\MobileNumber;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Challenge;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Hafezalkotob\CheftRsvp\Services\Reception;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class RsvpTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private array $sms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAccess();

        config([
            'app.display_timezone' => 'Asia/Tehran',
        ]);

        Queue::fake();

        $capture = function ($message, $mobile, $values): void {
            $this->sms[] = compact('message', 'mobile', 'values');
        };

        $this->app->instance(
            Sms::class,
            new class($capture) implements Sms
            {
                public function __construct(
                    private \Closure $capture
                ) {}

                public function send(
                    string $message,
                    string $mobile,
                    array $values
                ): void {
                    ($this->capture)($message, $mobile, $values);
                }
            }
        );
    }

    private function eventFixture(array $overrides = []): Event
    {
        return Event::create($overrides + [
            'title' => 'Exhibition',
            'venue' => 'Hall A',
            'timezone' => config('app.display_timezone'),
            'status' => 'published',
            'max_companions' => 3,
            'early_minutes' => 30,
            'late_minutes' => 15,
        ]);
    }

    private function slotFixture(
        Event $event,
        int $capacity = 5,
        int $days = 2
    ): Slot {
        $start = now()->addDays($days)->startOfMinute();

        return $event->slots()->create([
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(),
            'capacity' => $capacity,
        ]);
    }

    private function inviteFixture(
        Event $event,
        ?User $user = null
    ): Invitation {
        $user ??= $this->makeUser();

        return Invitation::create([
            'event_id' => $event->id,
            'guest_id' => $user->id,
            'mobile' => $user->mobile,
            'guest_name' => $user->name,
            'token' => Str::random(12),
            'card_token' => Str::random(64),
            'code' => 'R'.strtoupper(bin2hex(random_bytes(6))),
        ]);
    }

    private function guestPayload(int $count): array
    {
        return ['has_companions' => $count > 0 ? '1' : '0', 'guests' => array_fill(0, $count, ['first_name' => 'Guest', 'last_name' => 'Sample', 'phone' => '09121000001'])];
    }

    private function staff(string ...$permissions): User
    {
        $role = new Role(['title' => 'Reception']);
        $role->name = 'rsvp_'.Str::random(8);
        $role->save();

        $role->permissions()->sync(
            Permission::whereIn('name', $permissions)->pluck('id')
        );

        return $this->makeUser(attributes: [
            'role_id' => $role->id,
        ]);
    }

    public function test_capacity_includes_companions_and_failed_move_preserves_old_reservation(): void
    {
        $event = $this->eventFixture();
        $a = $this->slotFixture($event, 3);
        $b = $this->slotFixture($event, 1, 3);
        $invitation = $this->inviteFixture($event);
        $service = app(Reservations::class);

        $service->reserve($invitation, $a->id, 2);

        $this->assertSame(3, $a->fresh()->reserved);

        try {
            $service->reserve($invitation, $b->id, 2);
            $this->fail('Overbooking allowed.');
        } catch (ValidationException) {
        }

        $this->assertSame($a->id, $invitation->fresh()->slot_id);
        $this->assertSame(3, $a->fresh()->reserved);
        $this->assertSame(0, $b->fresh()->reserved);

        $service->reserve($invitation, $a->id, 1);

        $this->assertSame(2, $a->fresh()->reserved);

        $service->cancel($invitation);

        $this->assertSame(0, $a->fresh()->reserved);
        $this->assertSame('cancelled', $invitation->fresh()->response);
    }

    public function test_last_capacity_cannot_be_booked_twice_and_cross_event_slot_is_rejected(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event, 1);
        $a = $this->inviteFixture($event);
        $b = $this->inviteFixture($event);

        app(Reservations::class)->reserve($a, $slot->id, 0);

        try {
            app(Reservations::class)->reserve($b, $slot->id, 0);
            $this->fail('Last capacity was booked twice.');
        } catch (ValidationException) {
        }

        $this->assertSame(1, $slot->fresh()->reserved);
        $this->assertSame('pending', $b->fresh()->response);

        $other = $this->slotFixture($this->eventFixture(), 20);

        $this->expectException(ModelNotFoundException::class);

        app(Reservations::class)->reserve($b, $other->id, 0);
    }

    public function test_bulk_invites_are_idempotent_and_permissions_are_enforced(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $user = $this->makeUser();
        $event = $this->eventFixture();

        $body = [
            'event_id' => $event->id,
            'guest_ids' => [$user->id],
        ];

        $this->actingAs($user)
            ->post(route('rsvp.admin.invite'), $body)
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('rsvp.admin.invite'), $body)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->post(route('rsvp.admin.invite'), $body)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseCount('rsvp_invitations', 1);
        $this->assertDatabaseCount('rsvp_messages', 0);

        $invitation = Invitation::firstOrFail();

        $this->assertMatchesRegularExpression(
            '/\A[a-zA-Z0-9]{12}\z/',
            $invitation->token
        );

        $this->assertSame(64, strlen($invitation->card_token));

        $this->assertSame(
            url('/i/'.$invitation->token),
            route('rsvp.guest.show', $invitation->token)
        );
    }

    public function test_guest_sees_invitation_intro_without_private_details(): void
    {
        $event = $this->eventFixture();
        $invitation = $this->inviteFixture($event);

        $invitation->update([
            'guest_name' => 'Private Guest Name',
        ]);

        $this->get(route('rsvp.guest.show', $invitation->token))
            ->assertOk()
            ->assertSee($event->title)
            ->assertSee($event->venue)
            ->assertSee(__('cheft-rsvp::ui.login_to_respond'))
            ->assertDontSee('Private Guest Name')
            ->assertDontSee($invitation->code)
            ->assertDontSee($invitation->card_token);

        $this->assertGuest();
        $this->assertDatabaseCount('rsvp_challenges', 0);
    }

    public function test_guest_login_uses_cheft_otp_and_returns_to_invitation(): void
    {
        $invitation = $this->inviteFixture($this->eventFixture());
        $destination = route('rsvp.guest.show', $invitation->token);

        config([
            'sms.providers.smsir.api_key' => 'test-key',
            'sms.messages.otp.provider' => 'smsir',
            'sms.messages.otp.patterns.smsir.id' => '123456',
            'sms.messages.otp.patterns.smsir.parameters.code' => 'CODE',
        ]);

        Http::fake([
            'api.sms.ir/*' => Http::response(['status' => 1], 200),
        ]);

        $this->post(route('rsvp.guest.login', $invitation->token))
            ->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', $destination);

        $this->post(route('login.request'), [
            'mobile' => $invitation->mobile,
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login.code'));

        $recorded = Http::recorded();

        $this->assertNotEmpty($recorded);

        [$smsRequest] = $recorded->last();
        $code = $smsRequest->data()['parameters'][0]['value'];

        $this->post(route('login.verify'), [
            'code' => $code,
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect($destination)
            ->assertSessionMissing('url.intended');

        $this->assertAuthenticatedAs($invitation->guest);

        $this->get($destination)
            ->assertOk()
            ->assertSee($invitation->guest_name);

        $this->assertDatabaseCount('rsvp_challenges', 0);
    }

    public function test_guest_can_open_and_print_a_confirmed_card_without_signing_in(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        $companion = $this->guestPayload(1)['guests'][0];
        $reservations = app(Reservations::class);
        $reservations->reserve($invitation, $slot->id, 1, [$companion]);

        $cardUrl = route('rsvp.guest.show', $invitation->token);
        $qrUrl = route('rsvp.guest.qr', $invitation->token);
        $card = $this->get($cardUrl.'?edit=1&step=2')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('id="rsvp-ticket"', false)
            ->assertSee($invitation->code)
            ->assertSee('src="'.$qrUrl.'"', false)
            ->assertSee('data-rsvp-print', false)
            ->assertDontSee(MobileNumber::display($invitation->mobile))
            ->assertDontSee($companion['first_name'].' '.$companion['last_name'])
            ->assertDontSee(__('cheft-rsvp::ui.edit_response'));
        $this->assertTrue($card->headers->hasCacheControlDirective('no-store'));

        $qr = $this->get($qrUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<svg', false);
        $this->assertTrue($qr->headers->hasCacheControlDirective('no-store'));
        $this->assertGuest();

        $this->post(route('rsvp.guest.cancel', $invitation->token))->assertForbidden();
        $this->assertSame('confirmed', $invitation->fresh()->response);

        $reservations->cancel($invitation);
        $this->get($cardUrl)->assertOk()->assertDontSee('id="rsvp-ticket"', false);
        $this->get($qrUrl)->assertForbidden();
    }

    public function test_only_authenticated_owner_can_reserve_or_cancel_and_qr_requires_confirmation(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        $reserveUrl = route('rsvp.guest.reserve', $invitation->token);
        $cancelUrl = route('rsvp.guest.cancel', $invitation->token);
        $qrUrl = route('rsvp.guest.qr', $invitation->token);

        $this->post($reserveUrl, [
            'slot_id' => $slot->id,
            'companions' => 1,
            ...$this->guestPayload(1),
        ])->assertForbidden();

        $this->post($cancelUrl)->assertForbidden();
        $this->get($qrUrl)->assertForbidden();

        $this->actingAs($invitation->guest);

        $this->get($qrUrl)->assertForbidden();

        $this->post($reserveUrl, [
            'slot_id' => $slot->id,
            'companions' => 1,
            ...$this->guestPayload(1),
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('rsvp.guest.show', $invitation->token));

        $this->assertSame('confirmed', $invitation->fresh()->response);
        $this->assertSame(2, $slot->fresh()->reserved);

        $this->get($qrUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml');

        $this->post($cancelUrl)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('rsvp.guest.show', $invitation->token));

        $this->assertSame('cancelled', $invitation->fresh()->response);
        $this->assertSame(0, $slot->fresh()->reserved);

        $this->get($qrUrl)->assertForbidden();
    }

    public function test_another_account_cannot_access_private_invitation_data(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        $invitation->update([
            'guest_name' => 'Private Invitation Owner',
        ]);

        app(Reservations::class)->reserve($invitation, $slot->id, 0);

        $this->actingAs($this->makeUser());

        $this->get(route('rsvp.guest.show', $invitation->token))
            ->assertOk()
            ->assertSee(__('cheft-rsvp::ui.invitation_account_mismatch'))
            ->assertDontSee('Private Invitation Owner')
            ->assertDontSee($invitation->code)
            ->assertDontSee($invitation->card_token);

        $this->post(route('rsvp.guest.reserve', $invitation->token), [
            'slot_id' => $slot->id,
            'companions' => 1,
        ])->assertForbidden();

        $this->post(route('rsvp.guest.cancel', $invitation->token))
            ->assertForbidden();

        $this->get(route('rsvp.guest.qr', $invitation->token))
            ->assertForbidden();

        $this->assertSame('confirmed', $invitation->fresh()->response);
        $this->assertSame(1, $slot->fresh()->reserved);
    }

    public function test_closed_event_rejects_owner_reservation(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        $event->update(['status' => 'closed']);

        $this->actingAs($invitation->guest)
            ->post(route('rsvp.guest.reserve', $invitation->token), [
                'slot_id' => $slot->id,
                'companions' => 0,
            ])
            ->assertSessionHasErrors('rsvp');

        $this->assertSame('pending', $invitation->fresh()->response);
        $this->assertSame(0, $slot->fresh()->reserved);
    }

    public function test_reception_flow_does_not_switch_user_and_duplicate_admission_is_blocked(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        app(Reservations::class)->reserve($invitation, $slot->id, 2);

        $this->travelTo($slot->starts_at->addMinutes(5));

        $staff = $this->staff('rsvp.checkin');

        $this->actingAs($staff)
            ->get(route('rsvp.reception.index'))
            ->assertOk()
            ->assertHeader(
                'Permissions-Policy',
                'camera=(self), microphone=(), geolocation=()'
            );

        $this->get(route('rsvp.reception.guest', $invitation))
            ->assertForbidden();

        $this->post(route('rsvp.reception.lookup'), [
            'event_id' => $event->id,
            'identifier' => 'CHEFT-RSVP:'.$invitation->card_token,
        ])->assertRedirect(route('rsvp.reception.code'));

        $challenge = Challenge::firstOrFail();

        $this->get(route('rsvp.reception.code'))
            ->assertOk()
            ->assertDontSee($invitation->guest_name);

        $this->post(route('rsvp.reception.verify'), [
            'challenge' => $challenge->id,
            'code' => $this->sms[0]['values']['code'],
        ])->assertRedirect(route('rsvp.reception.guest', $invitation));

        $this->assertAuthenticatedAs($staff);
        $this->assertDatabaseCount('rsvp_checkins', 0);

        $this->get(route('rsvp.reception.guest', $invitation))
            ->assertOk()
            ->assertSee($invitation->guest_name);

        $this->post(route('rsvp.reception.checkin', $invitation), [
            'companions' => 1,
        ])->assertRedirect(route('rsvp.reception.index'));

        $this->assertSame(
            'on_time',
            $invitation->fresh()->checkin->timing
        );

        $this->assertSame(1, $invitation->fresh()->checkin->companions);

        $this->post(route('rsvp.reception.checkin', $invitation), [
            'companions' => 1,
        ])->assertForbidden();

        $this->assertDatabaseCount('rsvp_checkins', 1);

        $this->expectException(ValidationException::class);

        app(Reception::class)->checkin($invitation, 1);
    }

    public function test_reception_permission_alone_cannot_override_or_change_settings(): void
    {
        $staff = $this->staff(
            'rsvp.checkin',
            'settings.rsvp.update'
        );

        $invitation = $this->inviteFixture($this->eventFixture());

        $this->actingAs($staff)
            ->post(route('rsvp.reception.lookup'), [
                'event_id' => $invitation->event_id,
                'identifier' => $invitation->mobile,
                'bypass' => 1,
                'reason' => 'Manual verification',
            ])
            ->assertForbidden();

        $this->put(route('rsvp.settings.update'), [
            'roles' => [$staff->role_id],
        ])->assertForbidden();
    }

    public function test_supervisor_bypass_and_outside_slot_admission_are_audited(): void
    {
        $staff = $this->staff('rsvp.checkin', 'rsvp.override');
        $invitation = $this->inviteFixture($this->eventFixture());

        $this->actingAs($staff)
            ->post(route('rsvp.reception.lookup'), [
                'event_id' => $invitation->event_id,
                'identifier' => $invitation->mobile,
                'bypass' => 1,
                'reason' => 'Verified by supervisor',
            ])
            ->assertRedirect();

        $this->post(route('rsvp.reception.checkin', $invitation), [
            'companions' => 0,
            'exception' => 1,
            'reason' => 'Invited guest without reservation',
        ])->assertRedirect();

        $this->assertSame(
            'unreserved',
            $invitation->fresh()->checkin->timing
        );

        $this->assertDatabaseHas('rsvp_audits', [
            'invitation_id' => $invitation->id,
            'action' => 'otp_bypassed',
        ]);
    }

    public function test_deleted_restricted_or_changed_mobile_guest_cannot_book(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        $invitation->guest->forceFill([
            'restricted_at' => now(),
        ])->save();

        $this->get(route('rsvp.guest.show', $invitation->token))
            ->assertNotFound();

        $this->expectException(ValidationException::class);

        app(Reservations::class)->reserve(
            $invitation->fresh(),
            $slot->id,
            0
        );
    }

    public function test_deadline_blocks_edit_without_releasing_capacity(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        app(Reservations::class)->reserve($invitation, $slot->id, 0);

        $event->update([
            'change_deadline' => now()->subMinute(),
        ]);

        try {
            app(Reservations::class)->cancel($invitation);
            $this->fail('Cancellation after deadline was allowed.');
        } catch (ValidationException) {
        }

        $this->assertSame(1, $slot->fresh()->reserved);
        $this->assertSame('confirmed', $invitation->fresh()->response);
    }

    public function test_redundant_reports_listing_route_is_removed(): void
    {
        $this->assertFalse(Route::has('rsvp.admin.reports'));
        $this->assertTrue(Route::has('rsvp.admin.report'));
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN))->get('/panel/rsvp/reports')->assertNotFound();
    }

    public function test_admin_pages_render_and_event_and_slot_validation_work(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));

        $data = [
            'title' => 'New expo',
            'venue' => 'Hall',
            'status' => 'published',
            'max_companions' => 2,
            'early_minutes' => 30,
            'late_minutes' => 15,
        ];

        $this->post(route('rsvp.admin.store'), $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $event = Event::firstOrFail();

        $this->assertSame(
            config('app.display_timezone'),
            $event->timezone
        );

        foreach ([
            'rsvp.admin.index',
            'rsvp.admin.create',
        ] as $name) {
            $this->get(route($name))->assertOk();
        }

        foreach ([
            'rsvp.admin.show',
            'rsvp.admin.edit',
            'rsvp.admin.report',
        ] as $name) {
            $this->get(route($name, $event))->assertOk();
        }

        $this->get(route('panel.settings.index', ['tab' => 'rsvp']))
            ->assertOk();

        $this->get(route('panel.users.index'))->assertOk();

        $startDate = now()->addDays(2)->startOfMinute();

        $start = $startDate->copy()
            ->setTimezone(config('app.display_timezone'))
            ->format('Y-m-d\TH:i');

        $end = $startDate->copy()
            ->addHour()
            ->setTimezone(config('app.display_timezone'))
            ->format('Y-m-d\TH:i');

        $this->post(route('rsvp.admin.slots.store', $event), [
            'starts_at' => $start,
            'ends_at' => $end,
            'capacity' => 2,
            'enabled' => 1,
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseCount('rsvp_slots', 1);

        $slot = Slot::firstOrFail();
        $invitation = $this->inviteFixture($event);

        $this->assertTrue($slot->starts_at->equalTo($startDate));

        app(Reservations::class)->reserve($invitation, $slot->id, 1);

        $this->put(route('rsvp.admin.slots.update', [$event, $slot]), [
            'starts_at' => $start,
            'ends_at' => $end,
            'capacity' => 1,
            'enabled' => 1,
        ])->assertSessionHasErrors('rsvp');

        $this->get(route('rsvp.admin.show', $event))->assertOk();
        $this->get(route('rsvp.admin.report', $event))->assertOk();

        $this->get(route('rsvp.admin.report', [$event, 'csv' => 1]))
            ->assertOk()
            ->assertDownload('rsvp-'.$event->id.'.csv');
    }

    public function test_account_links_and_settings_assignments_preserve_other_permissions(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $staff = $this->staff('users.view', 'profile.access');
        $invitation = $this->inviteFixture(
            $this->eventFixture(),
            $staff
        );

        $this->actingAs($admin)
            ->put(route('rsvp.settings.update'), [
                'roles' => [$staff->role_id],
            ])
            ->assertRedirect();

        $this->assertTrue($staff->fresh()->hasPermission('users.view'));
        $this->assertTrue($staff->fresh()->hasPermission('rsvp.checkin'));

        $this->actingAs($staff)
            ->get(route('panel.profile'))
            ->assertOk();

        $this->get(route('rsvp.mine'))->assertOk();
        $this->get(route('panel.profile', ['tab' => 'rsvp']))->assertOk();

        $this->post(route('rsvp.mine.open', $invitation))
            ->assertRedirect(
                route('rsvp.guest.show', $invitation->token)
            );

        $other = $this->inviteFixture($this->eventFixture());

        $this->post(route('rsvp.mine.open', $other))
            ->assertForbidden();
    }

    public function test_queue_job_marks_delivery_and_never_sends_same_message_twice(): void
    {
        $invitation = $this->inviteFixture($this->eventFixture());

        $message = Message::create([
            'invitation_id' => $invitation->id,
            'kind' => 'invitation',
        ]);

        $job = new SendMessage($message->id);

        $job->handle(app(Sms::class));
        $job->handle(app(Sms::class));

        $this->assertCount(1, $this->sms);
        $this->assertSame('sent', $message->fresh()->status);

        $this->assertSame(
            route('rsvp.mine'),
            $this->sms[0]['values']['link']
        );
    }

    public function test_no_show_is_only_after_the_slot_and_grace_period(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);

        app(Reservations::class)->reserve($invitation, $slot->id, 0);

        $this->assertSame(
            'not_arrived',
            $invitation->fresh()->attendance()
        );

        $this->travelTo($slot->ends_at->addMinutes(16));

        $this->assertSame('absent', $invitation->fresh()->attendance());
    }

    public function test_changed_mobile_and_soft_deleted_users_lose_existing_grants(): void
    {
        $invitation = $this->inviteFixture($this->eventFixture());
        $guest = $invitation->guest;

        $this->actingAs($guest)
            ->post(route('rsvp.mine.open', $invitation))
            ->assertRedirect();

        $guest->forceFill([
            'mobile' => '+989129999999',
        ])->save();

        $this->get(route('rsvp.guest.show', $invitation->token))
            ->assertNotFound();

        $this->post(route('rsvp.guest.cancel', $invitation->token))
            ->assertForbidden();

        $guest->forceFill([
            'mobile' => $invitation->mobile,
        ])->save();

        $guest->delete();

        $this->get(route('rsvp.guest.show', $invitation->token))
            ->assertNotFound();

        $this->get(route('rsvp.guest.qr', $invitation->token))
            ->assertForbidden();
    }

    public function test_reception_grants_do_not_transfer_between_staff(): void
    {
        $a = $this->staff('rsvp.checkin', 'rsvp.override');
        $b = $this->staff('rsvp.checkin');
        $invitation = $this->inviteFixture($this->eventFixture());

        $this->actingAs($a)
            ->post(route('rsvp.reception.lookup'), [
                'event_id' => $invitation->event_id,
                'identifier' => $invitation->mobile,
                'bypass' => 1,
                'reason' => 'Checked ID manually',
            ])
            ->assertRedirect();

        $this->actingAs($b)
            ->get(route('rsvp.reception.guest', $invitation))
            ->assertForbidden();
    }

    public function test_failed_sms_job_is_recorded_without_losing_invitation(): void
    {
        $invitation = $this->inviteFixture($this->eventFixture());

        $message = Message::create([
            'invitation_id' => $invitation->id,
            'kind' => 'invitation',
        ]);

        $sms = new class implements Sms
        {
            public function send(
                string $message,
                string $mobile,
                array $values
            ): void {
                throw new \RuntimeException('Provider timeout');
            }
        };

        (new SendMessage($message->id))->handle($sms);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertDatabaseCount('rsvp_invitations', 1);

        (new SendMessage($message->id))->handle(app(Sms::class));

        $this->assertCount(0, $this->sms);
    }

    public function test_capacity_reduction_and_overlapping_slots_are_rejected(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));

        $event = $this->eventFixture();
        $slot = $this->slotFixture($event, 4);

        $data = [
            'starts_at' => $slot->starts_at
                ->setTimezone(config('app.display_timezone'))
                ->format('Y-m-d\TH:i'),
            'ends_at' => $slot->ends_at
                ->setTimezone(config('app.display_timezone'))
                ->format('Y-m-d\TH:i'),
            'capacity' => 4,
            'enabled' => 1,
        ];

        $this->post(route('rsvp.admin.slots.store', $event), $data)
            ->assertSessionHasErrors('rsvp');

        app(Reservations::class)->reserve(
            $this->inviteFixture($event),
            $slot->id,
            2
        );

        $this->put(
            route('rsvp.admin.slots.update', [$event, $slot]),
            array_replace($data, ['capacity' => 2])
        )->assertSessionHasErrors('rsvp');

        $this->assertSame(4, $slot->fresh()->capacity);
    }

    public function test_non_scan_routes_never_enable_camera(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);

        $this->actingAs($admin)
            ->get(route('rsvp.admin.index'))
            ->assertHeader(
                'Permissions-Policy',
                'camera=(), microphone=(), geolocation=()'
            )
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->actingAs($this->makeUser())
            ->get(route('rsvp.reception.index'))
            ->assertForbidden()
            ->assertHeader(
                'Permissions-Policy',
                'camera=(), microphone=(), geolocation=()'
            );
    }

    public function test_phone_with_country_code_and_pass_code_resolve_to_same_guest(): void
    {
        $staff = $this->staff('rsvp.checkin', 'rsvp.override');
        $invitation = $this->inviteFixture($this->eventFixture());

        $this->actingAs($staff);

        foreach ([
            ltrim($invitation->mobile, '+'),
            $invitation->code,
        ] as $identifier) {
            $this->post(route('rsvp.reception.lookup'), [
                'event_id' => $invitation->event_id,
                'identifier' => $identifier,
                'bypass' => 1,
                'reason' => 'Verified identity at desk',
            ])->assertRedirect(
                route('rsvp.reception.guest', $invitation)
            );
        }
    }

    public function test_invitations_are_a_private_tab_in_the_current_profile(): void
    {
        $owner = $this->makeUser();
        $own = $this->inviteFixture($this->eventFixture(['title' => 'Own invitation']), $owner);
        $other = $this->inviteFixture($this->eventFixture(['title' => 'Private other invitation']));
        $this->actingAs($owner)->get(route('panel.profile'))->assertOk()->assertSee('tab=rsvp', false);
        $this->get(route('panel.profile', ['tab' => 'rsvp']))->assertOk()
            ->assertSee('Own invitation')->assertDontSee('Private other invitation')
            ->assertSee(route('rsvp.mine.open', $own), false);
        $this->post(route('rsvp.mine.open', $other))->assertForbidden();
    }

    public function test_portal_and_saved_invitation_links_resolve_to_the_invitation_list(): void
    {
        $owner = $this->makeUser();
        $this->actingAs($owner)->get(route('rsvp.mine'))->assertOk();
        $this->get('/my-account/rsvp')->assertRedirect(route('rsvp.mine'));
        $this->get('/panel/rsvp/invitations')->assertRedirect(route('rsvp.mine'));
        $this->assertSame(url('/rsvp'), route('rsvp.mine'));
        $invitation = $this->inviteFixture($this->eventFixture(), $owner);
        $this->post('/my-account/rsvp/'.$invitation->id)->assertRedirect(route('rsvp.guest.show', $invitation->token));
    }

    public function test_profile_permission_and_subject_ownership_also_protect_the_module_tab(): void
    {
        $staff = $this->staff('dashboard.view');
        $this->actingAs($staff)->get(route('rsvp.mine'))->assertForbidden();
        $this->get('/my-account/rsvp')->assertForbidden();
        $this->get(route('panel.profile', ['tab' => 'rsvp']))->assertForbidden();
        $owner = $this->makeUser();
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $this->actingAs($admin)->get(route('panel.users.edit', ['user' => $owner->id]))->assertOk()->assertDontSee('tab=rsvp', false);
        $this->get(route('panel.users.edit', ['user' => $owner->id, 'tab' => 'rsvp']))->assertNotFound();
    }

    public function test_guest_header_links_to_invitations_for_both_the_owner_and_a_different_account(): void
    {
        $owner = $this->makeUser();
        $invitation = $this->inviteFixture($this->eventFixture(), $owner);
        $this->actingAs($owner)->get(route('rsvp.guest.show', $invitation->token))->assertOk()
            ->assertSee('href="'.route('rsvp.mine').'"', false);
        $this->actingAs($this->makeUser())->get(route('rsvp.guest.show', $invitation->token))->assertOk()
            ->assertSee(__('cheft-rsvp::ui.invitation_account_mismatch'))
            ->assertSee('href="'.route('rsvp.mine').'"', false);
    }

    public function test_invitation_names_and_displayed_mobiles_follow_the_core_account_presenters(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $owner = $this->makeUser(attributes: ['name' => null, 'first_name' => 'پارسا', 'last_name' => 'آزمایشی']);
        $event = $this->eventFixture();
        $this->actingAs($admin)->post(route('rsvp.admin.invite'), ['event_id' => $event->id, 'guest_ids' => [$owner->id]])
            ->assertSessionHasNoErrors();
        $invitation = Invitation::where('guest_id', $owner->id)->firstOrFail();
        $this->assertSame('پارسا آزمایشی', $invitation->guest_name);
        $this->assertSame($owner->mobile, $invitation->mobile);
        $html = $this->get(route('rsvp.admin.event.guests', $event))->assertOk()
            ->assertSee('پارسا آزمایشی')->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $cells = (new \DOMXPath($document))->query('(//table)[1]/tbody/tr/td[2]/bdi[contains(concat(" ", normalize-space(@class), " "), " ui-mobile ")]');
        $this->assertSame(1, $cells->length);
        $this->assertSame(MobileNumber::display($owner->mobile), trim($cells->item(0)->textContent));
        $this->get(route('rsvp.admin.report', $event))->assertOk()
            ->assertSee(MobileNumber::display($owner->mobile))->assertDontSee($owner->mobile);
    }

    public function test_removed_invitation_user_directory_returns_not_found(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN))->get('/panel/rsvp/users')->assertNotFound();
        $this->assertFalse(Route::has('rsvp.admin.users'));
    }

    public function test_invitation_pagination_keeps_the_profile_tab_and_cannot_include_other_accounts(): void
    {
        $owner = $this->makeUser();
        for ($index = 0; $index < 21; $index++) {
            $this->inviteFixture($this->eventFixture(['title' => 'Own event '.$index]), $owner);
        }
        $this->inviteFixture($this->eventFixture(['title' => 'Unrelated event']));
        $this->actingAs($owner)->get(route('panel.profile', ['tab' => 'rsvp']))->assertOk()
            ->assertViewHas('sectionData', fn ($data) => $data['invitations']->total() === 21)
            ->assertSee('tab=rsvp&amp;page=2', false)->assertDontSee('Unrelated event');
        $this->get(route('panel.profile', ['tab' => 'rsvp', 'page' => 2]))->assertOk()
            ->assertViewHas('sectionData', fn ($data) => $data['invitations']->count() === 1)->assertDontSee('Unrelated event');
    }

    public function test_rsvp_entry_requires_login_then_returns_to_own_invitation_cards(): void
    {
        $owner = $this->makeUser(attributes: ['password_login_enabled' => true, 'mobile_verified_at' => now()]);
        $own = $this->inviteFixture($this->eventFixture(['title' => 'My private event', 'venue' => 'My venue']), $owner);
        $this->inviteFixture($this->eventFixture(['title' => 'Someone elses event']));
        $this->get(route('rsvp.mine'))->assertRedirect(route('login'))->assertSessionHas('url.intended', route('rsvp.mine'));
        $this->post(route('login.password.attempt'), ['identifier' => $owner->mobile, 'password' => 'password'])->assertSessionHasNoErrors()->assertRedirect(route('rsvp.mine'));
        $this->assertAuthenticatedAs($owner);
        $this->get(route('rsvp.mine'))->assertOk()
            ->assertSee('My private event')->assertSee('My venue')->assertDontSee('Someone elses event')
            ->assertSee('<article class="ui-record-card rsvp-invitation-card"', false)
            ->assertSee('method="POST" action="'.route('rsvp.mine.open', $own).'"', false)
            ->assertSee(__('cheft-rsvp::ui.respond_invitation'))
            ->assertDontSee('class="ui-table"', false);
        $this->get('/rsvp/')->assertOk();
    }

    public function test_rsvp_portal_cards_keep_pagination_and_the_profile_keeps_its_table(): void
    {
        $owner = $this->makeUser();
        for ($i = 0; $i < 21; $i++) {
            $this->inviteFixture($this->eventFixture(), $owner);
        }
        $this->actingAs($owner)->get(route('rsvp.mine'))->assertOk()->assertViewHas('sectionData', fn ($data) => $data['invitations']->total() === 21)->assertSee('/rsvp?page=2', false);
        $this->get(route('panel.profile', ['tab' => 'rsvp']))->assertOk()
            ->assertSee('class="ui-table"', false)->assertSee(__('cheft-rsvp::ui.response_status'))
            ->assertDontSee('rsvp-invitation-card', false);
    }

    public function test_dashboard_shows_the_same_cards_for_only_the_signed_in_guest(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $invitation = $this->inviteFixture($this->eventFixture(['title' => 'My dashboard invitation']), $owner);
        $this->inviteFixture($this->eventFixture(['title' => 'Another dashboard invitation']), $other);

        $this->actingAs($owner)->get(route('panel.dashboard'))->assertOk()
            ->assertSee('data-dashboard-slot="primary"', false)
            ->assertSee('ui-record-card rsvp-invitation-card', false)
            ->assertSee('vendor/cheft-rsvp/rsvp.css', false)
            ->assertSee('My dashboard invitation')
            ->assertSee('method="POST" action="'.route('rsvp.mine.open', $invitation).'"', false)
            ->assertSee('href="'.route('rsvp.mine').'"', false)
            ->assertDontSee('Another dashboard invitation')
            ->assertDontSee('data-dashboard-slot="secondary"', false);
        $this->actingAs($this->makeUser())->get(route('panel.dashboard'))->assertOk()
            ->assertDontSee('data-dashboard-slot="primary"', false);

        $denied = $this->staff('dashboard.view');
        $this->inviteFixture($this->eventFixture(['title' => 'Invitation without profile permission']), $denied);
        $this->actingAs($denied)->get(route('panel.dashboard'))->assertOk()
            ->assertDontSee('Invitation without profile permission')
            ->assertDontSee('data-dashboard-slot="primary"', false);
    }

    public function test_response_wizard_keeps_draft_steps_read_only_and_then_shows_summary(): void
    {
        $event = $this->eventFixture(['description' => 'A personal event invitation']);
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        $this->actingAs($invitation->guest);
        $url = route('rsvp.guest.show', $invitation->token);
        $this->get($url)->assertOk()->assertSee('data-rsvp-step="1"', false)->assertSee('A personal event invitation')->assertSee($event->title)->assertSee($event->venue)->assertDontSee('data-rsvp-reservation', false);
        $this->get($url.'?step=2')->assertOk()->assertSee('data-rsvp-step="2"', false)->assertSee('name="has_companions"', false);
        $this->post(route('rsvp.guest.companions', $invitation->token), $this->guestPayload(2))->assertSessionHasNoErrors();
        $this->get($url.'?step=3&companions=2')->assertOk()->assertSee('data-rsvp-step="3"', false)->assertSee('data-rsvp-reservation', false);
        $this->assertSame('pending', $invitation->fresh()->response);
        $this->assertSame(0, $slot->fresh()->reserved);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['_rsvp_wizard' => $invitation->token, 'companions' => 2, 'slot_id' => $slot->id, ...$this->guestPayload(2)])->assertSessionHasNoErrors()->assertRedirect($url);
        $this->assertSame('confirmed', $invitation->fresh()->response);
        $this->assertSame(3, $slot->fresh()->reserved);
        $this->get($url)->assertOk()->assertSee('data-rsvp-summary', false)->assertSee($slot->label())->assertSee(__('cheft-rsvp::ui.edit_response'))->assertDontSee('data-rsvp-reservation', false)->assertDontSee('data-rsvp-step=', false);
        $this->get($url.'?edit=1&step=2')->assertOk()->assertSee('data-rsvp-step="2"', false);
    }

    public function test_declined_response_stays_a_summary_and_can_be_edited_or_declined_after_reserving(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        $this->actingAs($invitation->guest);
        $url = route('rsvp.guest.show', $invitation->token);
        $this->post(route('rsvp.guest.cancel', $invitation->token), ['decline' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('declined', $invitation->fresh()->response);
        $this->get($url)->assertOk()->assertSee('data-rsvp-summary', false)->assertDontSee('data-rsvp-step=', false);
        $this->get($url.'?edit=1&step=3&companions=1')->assertOk()->assertSee('data-rsvp-step="3"', false);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['companions' => 1, 'slot_id' => $slot->id, ...$this->guestPayload(1)])->assertSessionHasNoErrors();
        $this->assertSame(2, $slot->fresh()->reserved);
        $this->post(route('rsvp.guest.cancel', $invitation->token), ['decline' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('declined', $invitation->fresh()->response);
        $this->assertSame(0, $slot->fresh()->reserved);
    }

    public function test_wizard_failure_preserves_step_and_companions_without_mutating_response(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event, 1);
        $invitation = $this->inviteFixture($event);
        $this->actingAs($invitation->guest);
        $this->post(route('rsvp.guest.companions', $invitation->token), $this->guestPayload(2))->assertSessionHasNoErrors();
        $url = route('rsvp.guest.show', $invitation->token);
        $this->from($url)->post(route('rsvp.guest.reserve', $invitation->token), ['_rsvp_wizard' => $invitation->token, 'slot_id' => $slot->id, 'companions' => 2, ...$this->guestPayload(2)])->assertSessionHasErrors('rsvp')->assertRedirect($url);
        $this->get($url)->assertOk()->assertViewHas('step', 3)->assertViewHas('companions', 2);
        $this->assertSame('pending', $invitation->fresh()->response);
        $this->assertSame(0, $slot->fresh()->reserved);
    }

    public function test_wizard_edit_link_does_not_bypass_closed_event_or_checkin(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $event->update(['status' => 'closed']);
        $this->actingAs($invitation->guest)->get(route('rsvp.guest.show', [$invitation->token, 'edit' => 1, 'step' => 3]))->assertOk()->assertDontSee('data-rsvp-reservation', false)->assertSee(__('cheft-rsvp::ui.event_closed'));
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['companions' => 0, 'slot_id' => $slot->id])->assertSessionHasErrors('rsvp');
    }

    public function test_companion_draft_is_private_validated_and_does_not_create_users_or_reservations(): void
    {
        $event = $this->eventFixture(['max_companions' => 2]);
        $invitation = $this->inviteFixture($event);
        $usersBefore = User::count();
        $this->actingAs($invitation->guest)->post(route('rsvp.guest.companions', $invitation->token), $this->guestPayload(2))->assertSessionHasNoErrors()->assertRedirect(route('rsvp.guest.show', [$invitation->token, 'step' => 3]));
        $this->assertDatabaseCount('rsvp_companions', 0);
        $this->assertSame($usersBefore, User::count());
        $this->assertSame('pending', $invitation->fresh()->response);
        $this->get(route('rsvp.guest.show', [$invitation->token, 'step' => 3]))->assertOk()->assertViewHas('companions', 2);
        $this->post(route('rsvp.guest.companions', $invitation->token), $this->guestPayload(3))->assertSessionHasErrors('guests');
        $this->post(route('rsvp.guest.companions', $invitation->token), ['has_companions' => '1', 'guests' => []])->assertSessionHasErrors('guests');
        $this->post(route('rsvp.guest.companions', $invitation->token), ['has_companions' => '1', 'guests' => [['first_name' => '', 'last_name' => '', 'phone' => 'bad']]])->assertSessionHasErrors(['guests.0.first_name', 'guests.0.last_name']);
        $this->post(route('rsvp.guest.companions', $invitation->token), ['has_companions' => '1', 'guests' => [['first_name' => 'A', 'last_name' => 'B', 'phone' => 'bad']]])->assertSessionHasErrors('guests.0.phone');
        $this->actingAs($this->makeUser())->post(route('rsvp.guest.companions', $invitation->token), $this->guestPayload(1))->assertForbidden();
    }

    public function test_final_response_saves_companion_details_atomically_and_cancellation_removes_them(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        $this->actingAs($invitation->guest);
        $usersBefore = User::count();
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $slot->id, 'companions' => 2, ...$this->guestPayload(2)])->assertSessionHasNoErrors();
        $this->assertSame(2, $invitation->guests()->count());
        $this->assertSame('+989121000001', $invitation->guests()->first()->phone);
        $this->assertSame(3, $slot->fresh()->reserved);
        $this->assertSame($usersBefore, User::count());
        $full = $this->slotFixture($event, 1);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $full->id, 'companions' => 2, ...$this->guestPayload(2)])->assertSessionHasErrors('rsvp');
        $this->assertSame(2, $invitation->guests()->count());
        $this->assertSame(3, $slot->fresh()->reserved);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $slot->id, 'companions' => 1, ...$this->guestPayload(1)])->assertSessionHasNoErrors();
        $this->assertSame(1, $invitation->guests()->count());
        $this->assertSame(2, $slot->fresh()->reserved);
        $this->post(route('rsvp.guest.cancel', $invitation->token), ['decline' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, $invitation->guests()->count());
        $this->assertSame(0, $slot->fresh()->reserved);
    }

    public function test_companion_switch_off_and_missing_details_cannot_bypass_server_count_validation(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        $this->actingAs($invitation->guest);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $slot->id, 'companions' => 1])->assertSessionHasErrors('guests');
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $slot->id, 'companions' => 2, ...$this->guestPayload(1)])->assertSessionHasErrors('guests');
        $this->post(route('rsvp.guest.companions', $invitation->token), ['has_companions' => '0'])->assertSessionHasNoErrors();
        $this->get(route('rsvp.guest.show', [$invitation->token, 'step' => 3]))->assertOk()->assertViewHas('companions', 0);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $slot->id, 'companions' => 0, 'has_companions' => '0'])->assertSessionHasNoErrors();
        $this->assertSame(1, $slot->fresh()->reserved);
        $this->assertDatabaseCount('rsvp_companions', 0);
    }

    public function test_invitation_uses_exact_shared_salutation_without_an_added_greeting(): void
    {
        $owner = $this->makeUser();
        $text = 'هنرمند گرامی جناب آقای نیما موسوی';
        $owner->correspondenceProfile()->create(['custom_salutation' => $text]);
        $invitation = $this->inviteFixture($this->eventFixture(), $owner);
        $url = route('rsvp.guest.show', $invitation->token);
        $this->get($url)->assertOk()->assertDontSee($text);
        $this->assertSame($text, $owner->fresh()->salutationName());
        $this->actingAs($owner)->get($url)->assertOk()
            ->assertSee('<p><strong>'.$text.'</strong></p>', false)
            ->assertSee('href="'.route('rsvp.mine').'"', false)
            ->assertSee('rsvp-invitations-back-label', false)
            ->assertSee(__('cheft-rsvp::ui.back_to_invitations'));
    }

    public function test_attendance_card_uses_salutation_and_has_ordered_primary_print_actions(): void
    {
        $owner = $this->makeUser();
        $owner->correspondenceProfile()->create(['custom_salutation' => 'جناب آقای نیما موسوی']);
        $invitation = $this->inviteFixture($this->eventFixture(['title' => 'Sample Auction']), $owner);
        $slot = $this->slotFixture($invitation->event);
        app(Reservations::class)->reserve($invitation, $slot->id, 1);
        $html = $this->actingAs($owner)->get(route('rsvp.guest.show', $invitation->token))->assertOk()
            ->assertSee('کارت حضور در Sample Auction')->assertSee('جناب آقای نیما موسوی و همراهان')
            ->assertSee(MobileNumber::display($invitation->mobile))->assertDontSee(__('cheft-rsvp::ui.confirmed'))->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $companionCount = $xpath->query('//*[@id="rsvp-ticket"]//p[contains(text(),"تعداد همراهان")]');
        $this->assertSame(1, $companionCount->length);
        $this->assertTrue($companionCount->item(0)->hasAttribute('hidden'));
        $this->assertSame(trans_choice('cheft-rsvp::ui.ticket_print_companions', 1), trim($companionCount->item(0)->textContent));
        $actions = $xpath->query('//div[contains(@class,"rsvp-card-actions")]/*');
        $this->assertSame(2, $actions->length);
        $this->assertTrue($actions->item(0)->hasAttribute('data-rsvp-print'));
        $this->assertStringNotContainsString('button-secondary', $actions->item(0)->getAttribute('class'));
        $this->assertSame('a', $actions->item(1)->nodeName);
        $this->assertSame(0, $xpath->query('//div[contains(@class,"rsvp-card-actions")]//input[@name="decline"]')->length);
    }

    public function test_withdrawal_is_available_during_slot_but_blocked_at_its_end(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $event->update(['change_deadline' => $slot->ends_at->addHour()]);
        $first = $this->inviteFixture($event);
        $second = $this->inviteFixture($event);
        app(Reservations::class)->reserve($first, $slot->id, 0);
        app(Reservations::class)->reserve($second, $slot->id, 0);
        $this->travelTo($slot->starts_at->addMinutes(5));
        $this->actingAs($first->guest)->get(route('rsvp.guest.show', $first->token))->assertOk()->assertViewHas('canCancel', true)->assertViewHas('editable', false);
        $this->post(route('rsvp.guest.cancel', $first->token))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $first->fresh()->response);
        $this->assertSame(1, $slot->fresh()->reserved);
        $this->travelTo($slot->ends_at);
        $this->actingAs($second->guest)->get(route('rsvp.guest.show', $second->token))->assertOk()->assertViewHas('canCancel', false);
        $this->post(route('rsvp.guest.cancel', $second->token))->assertSessionHasErrors('rsvp');
        $this->assertSame('confirmed', $second->fresh()->response);
        $this->assertSame(1, $slot->fresh()->reserved);
    }

    public function test_withdrawal_respects_change_deadline_even_before_slot_start(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $event->update(['change_deadline' => now()->subMinute()]);
        $this->actingAs($invitation->guest)->get(route('rsvp.guest.show', $invitation->token))->assertOk()->assertViewHas('canCancel', false)->assertDontSee('action="'.route('rsvp.guest.cancel', $invitation->token).'"', false)->assertSee('data-rsvp-print', false);
        $this->post(route('rsvp.guest.cancel', $invitation->token))->assertSessionHasErrors('rsvp');
        $this->assertSame(1, $slot->fresh()->reserved);
    }
}
