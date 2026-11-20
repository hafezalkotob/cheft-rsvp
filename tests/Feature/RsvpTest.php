<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsChannel;
use App\Models\User;
use App\Support\MobileNumber;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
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
use Illuminate\Support\Facades\Storage;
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

    public function test_reception_otp_remains_verifiable_when_provider_submission_is_uncertain(): void
    {
        $this->app->instance(Sms::class, new CheftSms);
        config(['sms.providers.smsir.api_key' => 'reception-fixture']);
        SmsChannel::create(['name' => 'rsvp_reception_otp', 'enabled' => true, 'provider' => 'smsir',
            'patterns' => ['smsir' => ['id' => '123456', 'parameters' => ['code' => 'CODE']]]]);
        $code = null;
        Http::preventStrayRequests();
        Http::fake(['api.sms.ir/*' => function ($request) use (&$code) {
            $code = $request['parameters'][0]['value'];

            return Http::response([], 503);
        }]);
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $invitation->code])
            ->assertRedirect(route('rsvp.reception.code', $event));
        $challenge = Challenge::firstOrFail();
        $this->assertNull($challenge->used_at);
        $this->assertDatabaseHas('sms_logs', ['channel' => 'rsvp_reception_otp', 'status' => 'uncertain']);
        $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $invitation->code])->assertRedirect(route('rsvp.reception.code', $event));
        Http::assertSentCount(1);
        $this->post(route('rsvp.reception.verify', $event), ['challenge' => $challenge->id, 'code' => $code])
            ->assertRedirect(route('rsvp.reception.guest', [$event, $invitation]));
        $this->assertNotNull($challenge->fresh()->used_at);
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
            ->get(route('rsvp.reception.index', $event))
            ->assertOk()
            ->assertHeader(
                'Permissions-Policy',
                'camera=(self), microphone=(), geolocation=()'
            );

        $this->get(route('rsvp.reception.guest', [$invitation->event_id, $invitation]))
            ->assertForbidden();

        $this->post(route('rsvp.reception.lookup', $invitation->event_id), [
            'identifier' => 'CHEFT-RSVP:'.$invitation->card_token,
        ])->assertRedirect(route('rsvp.reception.code', $event));

        $challenge = Challenge::firstOrFail();

        $this->get(route('rsvp.reception.code', $event))
            ->assertOk()
            ->assertDontSee($invitation->guest_name)
            ->assertSee('rsvp-response-page rsvp-reception-page', false)
            ->assertDontSee('role="tablist"', false);

        $this->post(route('rsvp.reception.verify', $event), [
            'challenge' => $challenge->id,
            'code' => $this->sms[0]['values']['code'],
        ])->assertRedirect(route('rsvp.reception.guest', [$invitation->event_id, $invitation]));

        $this->assertAuthenticatedAs($staff);
        $this->assertDatabaseCount('rsvp_checkins', 0);

        $this->get(route('rsvp.reception.guest', [$invitation->event_id, $invitation]))
            ->assertOk()
            ->assertSee($invitation->guest_name);

        $this->post(route('rsvp.reception.checkin', [$invitation->event_id, $invitation]), [
            'companions' => 1,
        ])->assertRedirect(route('rsvp.reception.index', $event));

        $this->assertSame(
            'on_time',
            $invitation->fresh()->checkin->timing
        );

        $this->assertSame(1, $invitation->fresh()->checkin->companions);

        $this->post(route('rsvp.reception.checkin', [$invitation->event_id, $invitation]), [
            'companions' => 1,
        ])->assertForbidden();

        $this->assertDatabaseCount('rsvp_checkins', 1);

        $this->expectException(ValidationException::class);

        app(Reception::class)->checkin($invitation, 1);
    }

    public function test_reception_is_event_scoped_through_lookup_otp_and_admission(): void
    {
        $event = $this->eventFixture(['title' => 'Selected reception event']);
        $other = $this->eventFixture(['title' => 'Different reception event']);
        $slot = $this->slotFixture($event);
        $i = $this->inviteFixture($event);
        $foreign = $this->inviteFixture($other);
        app(Reservations::class)->reserve($i, $slot->id, 0);
        $this->travelTo($slot->starts_at);
        $this->actingAs($this->staff('rsvp.checkin'));
        $this->get(route('rsvp.reception.index', $event))->assertOk()->assertSee($event->title)
            ->assertDontSee($other->title)->assertDontSee('name="event_id"', false)
            ->assertSee('rsvp-response-page rsvp-reception-page', false)
            ->assertSee('rsvp-event-brand-card', false)
            ->assertDontSee('role="tablist"', false)
            ->assertSee(route('rsvp.admin.index'), false)
            ->assertDontSee(route('rsvp.mine'), false)
            ->assertSee(route('rsvp.reception.lookup', $event), false);
        $this->get('/reception/rsvp')->assertNotFound();
        $this->post('/reception/rsvp/lookup', ['event_id' => $event->id, 'identifier' => $i->code])->assertNotFound();
        $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $foreign->code])->assertSessionHasErrors('rsvp');
        $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $foreign->code, 'event_id' => $other->id])->assertSessionHasErrors('event_id');
        $this->assertDatabaseCount('rsvp_challenges', 0);
        $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $i->code])->assertRedirect(route('rsvp.reception.code', $event));
        $challenge = Challenge::firstOrFail();
        $code = $this->sms[0]['values']['code'];
        $this->get(route('rsvp.reception.code', $other))->assertRedirect(route('rsvp.reception.index', $other));
        $this->post(route('rsvp.reception.verify', $other), ['challenge' => $challenge->id, 'code' => $code])->assertNotFound();
        $this->assertNull($challenge->fresh()->used_at);
        $this->assertSame(0, (int) $challenge->fresh()->attempts);
        $this->post(route('rsvp.reception.verify', $event), ['challenge' => $challenge->id, 'code' => $code])->assertRedirect(route('rsvp.reception.guest', [$event, $i]));
        $this->get(route('rsvp.reception.guest', [$other, $i]))->assertNotFound();
        $this->post(route('rsvp.reception.checkin', [$other, $i]), ['companions' => 0])->assertNotFound();
        $this->assertDatabaseCount('rsvp_checkins', 0);
        $this->get(route('rsvp.reception.guest', [$event, $i]))->assertOk()->assertDontSee('name="exception"', false)
            ->assertSee('rsvp-response-page rsvp-reception-page', false)
            ->assertDontSee('role="tablist"', false)
            ->assertSee(route('rsvp.reception.index', $event), false);
        $this->post(route('rsvp.reception.checkin', [$event, $i]), ['companions' => 0])->assertRedirect(route('rsvp.reception.index', $event));
    }

    public function test_reception_only_staff_enter_from_their_published_events(): void
    {
        $staff = $this->staff('rsvp.checkin');
        $event = $this->eventFixture(['title' => 'Allowed desk']);
        $event->operators()->attach($staff->id);
        $other = $this->eventFixture(['title' => 'Private desk']);
        $other->operators()->attach($this->makeUser()->id);
        $draft = $this->eventFixture(['title' => 'Draft desk', 'status' => 'draft']);
        $this->actingAs($staff)->get(route('rsvp.admin.index'))->assertOk()
            ->assertSee($event->title)->assertDontSee($other->title)->assertDontSee($draft->title)
            ->assertSee(route('rsvp.reception.index', $event), false)->assertDontSee('/reception/rsvp', false);
        $this->get(route('rsvp.reception.index', $other))->assertForbidden();
        $this->post(route('rsvp.reception.lookup', $other), ['identifier' => '09121000001'])->assertForbidden();
        $this->get(route('rsvp.reception.index', $draft))->assertForbidden();
        $event->update(['status' => 'closed']);
        $this->get(route('rsvp.reception.index', $event))->assertForbidden();
        $this->assertCount(0, $this->sms);
        $this->assertDatabaseCount('rsvp_challenges', 0);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->get(route('rsvp.admin.event.guests', $other))->assertOk()->assertSee(route('rsvp.reception.index', $other), false);
    }

    public function test_reception_permission_alone_cannot_override_or_change_settings(): void
    {
        $staff = $this->staff(
            'rsvp.checkin',
            'settings.rsvp.update'
        );

        $invitation = $this->inviteFixture($this->eventFixture());

        $this->actingAs($staff)
            ->post(route('rsvp.reception.lookup', $invitation->event_id), [
                'identifier' => $invitation->mobile,
                'bypass' => 1,
                'reason' => 'Manual verification',
            ])
            ->assertSessionHasErrors(['bypass', 'reason']);

        $this->put(route('rsvp.settings.update'), [
            'roles' => [$staff->role_id],
        ])->assertForbidden();
    }

    public function test_reception_lookup_errors_return_to_the_event_form_and_use_its_error_bag(): void
    {
        $event = $this->eventFixture();
        $this->actingAs($this->staff('rsvp.checkin'));
        $this->from(route('rsvp.admin.index'))->post(route('rsvp.reception.lookup', $event), [
            'identifier' => '09129999999', '_error_bag' => 'hiddenErrors',
        ])->assertRedirect(route('rsvp.reception.index', $event))
            ->assertSessionHasErrors(['rsvp' => __('cheft-rsvp::ui.guest_unavailable')]);
        $this->withCookie(config('session.cookie'), session()->getId())
            ->get(route('rsvp.reception.index', $event))->assertOk()->assertSee(__('cheft-rsvp::ui.guest_unavailable'));
        $this->postJson(route('rsvp.reception.lookup', $event), ['identifier' => '09129999999'])
            ->assertUnprocessable()->assertJsonValidationErrors('rsvp');
        $this->assertDatabaseCount('rsvp_challenges', 0);
    }

    public function test_reception_window_switch_can_be_saved_and_rendered_in_settings(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $staff = $this->staff('rsvp.checkin', 'users.view');
        $this->assertFalse(app(Reception::class)->enforcesWindow());
        $this->actingAs($admin)->get(route('panel.settings.index', ['tab' => 'rsvp']))
            ->assertOk()->assertSee('id="enforce-reception-window"', false);
        foreach (['1', '0'] as $value) {
            $this->put(route('rsvp.settings.update'), ['roles' => [$staff->role_id], 'enforce_reception_window' => $value])
                ->assertSessionHasNoErrors();
            $this->assertSame($value === '1', app(Reception::class)->enforcesWindow());
            $this->assertDatabaseHas('settings', ['group' => 'rsvp', 'key' => 'enforce_reception_window', 'value' => $value]);
            $page = $this->get(route('panel.settings.index', ['tab' => 'rsvp']))->assertOk()->getContent();
            preg_match('/<input[^>]*id="enforce-reception-window"[^>]*>/s', $page, $matches);
            $this->assertNotEmpty($matches);
            $this->assertSame($value === '1', str_contains($matches[0], 'checked'));
        }
        $this->assertTrue($staff->fresh()->hasPermission('rsvp.checkin'));
        $this->assertTrue($staff->fresh()->hasPermission('users.view'));
        $this->put(route('rsvp.settings.update'), ['enforce_reception_window' => 'invalid'])
            ->assertSessionHasErrors('enforce_reception_window');
        $this->assertFalse(app(Reception::class)->enforcesWindow());
        $this->actingAs($staff)->put(route('rsvp.settings.update'), ['enforce_reception_window' => 1])->assertForbidden();
        $this->assertFalse(app(Reception::class)->enforcesWindow());
    }

    public function test_disabled_window_allows_early_and_late_bookings_through_otp_and_admission(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $first = $this->inviteFixture($event);
        $second = $this->inviteFixture($event);
        app(Reservations::class)->reserve($first, $slot->id, 0);
        app(Reservations::class)->reserve($second, $slot->id, 0);
        $this->assertFalse(app(Reception::class)->enforcesWindow());
        $this->actingAs($this->staff('rsvp.checkin'));
        foreach ([[$first, $slot->starts_at->subHours(2), 'early'], [$second, $slot->ends_at->addHours(2), 'late']] as [$invitation, $at, $timing]) {
            $this->travelTo($at);
            $this->get(route('rsvp.reception.guest', [$event, $invitation]))->assertForbidden();
            $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $invitation->code])
                ->assertRedirect(route('rsvp.reception.code', $event));
            $challenge = Challenge::where('invitation_id', $invitation->id)->firstOrFail();
            $this->post(route('rsvp.reception.verify', $event), [
                'challenge' => $challenge->id, 'code' => $this->sms[array_key_last($this->sms)]['values']['code'],
            ])->assertRedirect(route('rsvp.reception.guest', [$event, $invitation]));
            $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 0])
                ->assertRedirect(route('rsvp.reception.index', $event));
            $checkin = $invitation->fresh()->checkin;
            $this->assertSame($timing, $checkin->timing);
            $this->assertFalse($checkin->exception);
            $this->assertNull($checkin->reason);
            $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 0])->assertForbidden();
        }
        $this->assertDatabaseCount('rsvp_checkins', 2);
    }

    public function test_declined_and_slotless_guests_require_reasoned_review_and_cannot_use_normal_admission(): void
    {
        $event = $this->eventFixture();
        $invitation = $this->inviteFixture($event);
        $staff = $this->staff('rsvp.checkin', 'rsvp.override');
        $this->actingAs($staff);
        foreach (['declined', 'confirmed'] as $response) {
            $invitation->update(['response' => $response, 'slot_id' => null]);
            $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $invitation->code])
                ->assertRedirect(route('rsvp.reception.exception', $event));
            $this->withSession(['rsvp.reception.'.$invitation->id => [
                'expires' => now()->addMinutes(5)->timestamp, 'mobile' => $invitation->mobile, 'actor' => $staff->id,
            ]])->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 0])
                ->assertSessionHasErrors(['rsvp' => __('cheft-rsvp::ui.reception_reservation_required')]);
        }
        $this->assertDatabaseCount('rsvp_challenges', 0);
        $this->assertDatabaseCount('rsvp_checkins', 0);
        $this->assertCount(0, $this->sms);
    }

    public function test_outside_window_lookup_opens_reasoned_review_without_sending_an_otp(): void
    {
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_window'], ['value' => '1']);
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        foreach ([['rsvp.checkin'], ['rsvp.checkin', 'rsvp.override']] as $permissions) {
            $this->actingAs($this->staff(...$permissions));
            foreach ([$slot->starts_at->subMinutes($event->early_minutes + 1), $slot->ends_at->addMinutes($event->late_minutes + 1)] as $at) {
                $this->travelTo($at);
                $this->from(route('rsvp.admin.index'))->post(route('rsvp.reception.lookup', $event), [
                    'identifier' => $invitation->code,
                ])->assertRedirect(route('rsvp.reception.exception', $event));
            }
        }
        $this->assertDatabaseCount('rsvp_challenges', 0);
        $this->assertCount(0, $this->sms);
    }

    public function test_invalid_reception_otp_returns_to_the_code_form(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->travelTo($slot->starts_at);
        $this->actingAs($this->staff('rsvp.checkin', 'rsvp.override'));
        $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $invitation->mobile])
            ->assertRedirect(route('rsvp.reception.code', $event));
        $challenge = Challenge::firstOrFail();
        $wrong = $this->sms[0]['values']['code'] === '123456' ? '654321' : '123456';
        $this->from(route('rsvp.admin.index'))->post(route('rsvp.reception.verify', $event), [
            'challenge' => $challenge->id, 'code' => $wrong,
        ])->assertRedirect(route('rsvp.reception.code', $event))->assertSessionHasErrors('rsvp');
        $this->assertNull($challenge->fresh()->used_at);
    }

    public function test_normal_checkin_after_window_expiry_rejects_without_a_supervisor_prompt(): void
    {
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_window'], ['value' => '1']);
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->travelTo($slot->ends_at->addMinutes($event->late_minutes + 1));
        $staff = $this->staff('rsvp.checkin', 'rsvp.override');
        $this->actingAs($staff)->withSession(['rsvp.reception.'.$invitation->id => [
            'expires' => now()->addMinutes(5)->timestamp, 'mobile' => $invitation->mobile, 'actor' => $staff->id,
        ]])->from(route('rsvp.admin.index'))->post(route('rsvp.reception.checkin', [$event, $invitation]), [
            'companions' => 0,
        ])->assertRedirect(route('rsvp.reception.index', $event))
            ->assertSessionHasErrors(['rsvp' => __('cheft-rsvp::ui.reception_window')]);
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_companion_limit_switch_is_independent_and_can_be_saved_in_settings(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $staff = $this->staff('rsvp.checkin', 'users.view');
        $this->assertTrue(app(Reception::class)->enforcesCompanionLimit());
        $this->actingAs($admin);
        foreach (['0', '1'] as $value) {
            $this->put(route('rsvp.settings.update'), ['roles' => [$staff->role_id],
                'enforce_reception_companion_limit' => $value, 'enforce_reception_window' => '1',
            ])->assertSessionHasNoErrors();
            $this->assertSame($value === '1', app(Reception::class)->enforcesCompanionLimit());
            $this->assertTrue(app(Reception::class)->enforcesWindow());
            $page = $this->get(route('panel.settings.index', ['tab' => 'rsvp']))->assertOk()->getContent();
            preg_match('/<input[^>]*id="enforce-reception-companion-limit"[^>]*>/s', $page, $matches);
            $this->assertNotEmpty($matches);
            $this->assertSame($value === '1', str_contains($matches[0], 'checked'));
        }
        $this->put(route('rsvp.settings.update'), ['roles' => [$staff->role_id]])->assertSessionHasNoErrors();
        $this->assertTrue(app(Reception::class)->enforcesCompanionLimit());
        $this->put(route('rsvp.settings.update'), ['enforce_reception_companion_limit' => 'invalid', 'enforce_reception_window' => '0'])
            ->assertSessionHasErrors('enforce_reception_companion_limit');
        $this->assertTrue(app(Reception::class)->enforcesCompanionLimit());
        $this->assertTrue(app(Reception::class)->enforcesWindow());
        $this->actingAs($staff)->put(route('rsvp.settings.update'), ['enforce_reception_companion_limit' => '0'])->assertForbidden();
        $this->assertTrue($staff->fresh()->hasPermission('users.view'));
        $this->assertTrue(app(Reception::class)->enforcesCompanionLimit());
    }

    public function test_disabled_companion_limit_accepts_two_actual_companions_for_a_booking_of_one(): void
    {
        $event = $this->eventFixture(['max_companions' => 1]);
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 1);
        $this->travelTo($slot->starts_at);
        $staff = $this->staff('rsvp.checkin');
        $this->actingAs($staff)->get(route('rsvp.reception.guest', [$event, $invitation]))->assertForbidden();
        $this->withSession(['rsvp.reception.'.$invitation->id => [
            'expires' => now()->addMinutes(5)->timestamp, 'mobile' => $invitation->mobile, 'actor' => $staff->id,
        ]]);
        $page = $this->get(route('rsvp.reception.guest', [$event, $invitation]))->assertOk()->getContent();
        preg_match('/<input[^>]*id="companions"[^>]*>/s', $page, $matches);
        $this->assertStringContainsString('max="1"', $matches[0]);
        $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 2])
            ->assertSessionHasErrors(['rsvp' => __('cheft-rsvp::ui.companions_limit')]);
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_companion_limit'], ['value' => '0']);
        $page = $this->get(route('rsvp.reception.guest', [$event, $invitation]))->assertOk()->getContent();
        preg_match('/<input[^>]*id="companions"[^>]*>/s', $page, $matches);
        $this->assertStringContainsString('max="20"', $matches[0]);
        // An operator may have loaded the form before an administrator turns the limit back on.
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_companion_limit'], ['value' => '1']);
        $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 2])->assertSessionHasErrors('rsvp');
        $this->assertDatabaseCount('rsvp_checkins', 0);
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_companion_limit'], ['value' => '0']);
        $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 2])
            ->assertRedirect(route('rsvp.reception.index', $event));
        $checkin = $invitation->fresh()->checkin;
        $this->assertSame(2, $checkin->companions);
        $this->assertFalse($checkin->exception);
        $this->assertNull($checkin->reason);
        $this->assertSame(1, $invitation->fresh()->companions);
        $this->assertSame(2, $slot->fresh()->reserved);
        $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 2])->assertForbidden();
        $this->assertDatabaseCount('rsvp_checkins', 1);
    }

    public function test_disabled_companion_limit_keeps_nonnegative_integer_and_twenty_person_bound(): void
    {
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_companion_limit'], ['value' => '0']);
        $event = $this->eventFixture(['max_companions' => 1]);
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 1);
        $this->travelTo($slot->starts_at);
        $staff = $this->staff('rsvp.checkin');
        $this->actingAs($staff)->withSession(['rsvp.reception.'.$invitation->id => [
            'expires' => now()->addMinutes(5)->timestamp, 'mobile' => $invitation->mobile, 'actor' => $staff->id,
        ]]);
        foreach ([-1, 21, '2.5'] as $count) {
            $this->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => $count])
                ->assertSessionHasErrors('companions');
        }
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_extra_companions_do_not_request_a_supervisor_exception(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->travelTo($slot->starts_at);
        $staff = $this->staff('rsvp.checkin', 'rsvp.override');
        $this->actingAs($staff)->withSession(['rsvp.reception.'.$invitation->id => [
            'expires' => now()->addMinutes(5)->timestamp, 'mobile' => $invitation->mobile, 'actor' => $staff->id,
        ]])->post(route('rsvp.reception.checkin', [$event, $invitation]), ['companions' => 1])
            ->assertRedirect(route('rsvp.reception.index', $event))
            ->assertSessionHasErrors(['rsvp' => __('cheft-rsvp::ui.companions_limit')]);
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_supervisor_exception_endpoints_are_disabled(): void
    {
        $staff = $this->staff('rsvp.checkin', 'rsvp.override');
        $event = $this->eventFixture();
        $invitation = $this->inviteFixture($event);
        $this->actingAs($staff)->get(route('rsvp.reception.index', $event))->assertOk()
            ->assertDontSee('name="bypass"', false)->assertDontSee('name="reason"', false);
        $this->post(route('rsvp.reception.lookup', $event), [
            'identifier' => $invitation->mobile, 'bypass' => 1, 'reason' => 'Verified by supervisor',
        ])->assertSessionHasErrors(['bypass', 'reason']);
        $this->assertDatabaseCount('rsvp_challenges', 0);
        $this->withSession(['rsvp.reception.'.$invitation->id => [
            'expires' => now()->addMinutes(5)->timestamp, 'mobile' => $invitation->mobile, 'actor' => $staff->id,
        ]])->get(route('rsvp.reception.guest', [$event, $invitation]))->assertOk()->assertDontSee('name="exception"', false);
        $this->post(route('rsvp.reception.checkin', [$event, $invitation]), [
            'companions' => 0, 'exception' => 1, 'reason' => 'Manual admission',
        ])->assertSessionHasErrors(['exception', 'reason']);
        $this->assertDatabaseCount('rsvp_checkins', 0);
        $this->assertDatabaseMissing('rsvp_audits', ['action' => 'otp_bypassed']);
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
            'kind' => 'notice_invitation',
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
        $a = $this->staff('rsvp.checkin');
        $b = $this->staff('rsvp.checkin');
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->travelTo($slot->starts_at);
        $this->actingAs($a)->post(route('rsvp.reception.lookup', $event), ['identifier' => $invitation->code])->assertRedirect();
        $this->post(route('rsvp.reception.verify', $event), ['challenge' => Challenge::firstOrFail()->id, 'code' => $this->sms[0]['values']['code']])->assertRedirect();
        $this->actingAs($b)->get(route('rsvp.reception.guest', [$event, $invitation]))->assertForbidden();
    }

    public function test_failed_sms_job_is_recorded_without_losing_invitation(): void
    {
        $invitation = $this->inviteFixture($this->eventFixture());

        $message = Message::create([
            'invitation_id' => $invitation->id,
            'kind' => 'notice_invitation',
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
        $event = $this->eventFixture();
        $admin = $this->makeUser(Role::SUPER_ADMIN);

        $this->actingAs($admin)
            ->get(route('rsvp.admin.index'))
            ->assertHeader(
                'Permissions-Policy',
                'camera=(), microphone=(), geolocation=()'
            )
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->actingAs($this->makeUser())
            ->get(route('rsvp.reception.index', $event))
            ->assertForbidden()
            ->assertHeader(
                'Permissions-Policy',
                'camera=(), microphone=(), geolocation=()'
            );
    }

    public function test_phone_with_country_code_and_pass_code_resolve_to_same_guest(): void
    {
        $staff = $this->staff('rsvp.checkin');
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $invitation = $this->inviteFixture($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->travelTo($slot->starts_at);
        $this->actingAs($staff);
        foreach ([ltrim($invitation->mobile, '+'), $invitation->code] as $identifier) {
            $this->post(route('rsvp.reception.lookup', $event), ['identifier' => $identifier])
                ->assertRedirect(route('rsvp.reception.code', $event));
            $this->assertSame($invitation->id, (int) Challenge::latest('created_at')->firstOrFail()->invitation_id);
            $this->travel(61)->seconds();
        }
        $this->assertDatabaseCount('rsvp_challenges', 1);
        $this->assertCount(1, $this->sms);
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

    public function test_response_page_uses_brand_cover_without_extra_event_content(): void
    {
        Storage::fake('public');
        $event = $this->eventFixture(['response_deadline' => now()->addDay(), 'venue' => 'A very long venue address']);
        $invitation = $this->inviteFixture($event);
        $url = route('rsvp.guest.show', $invitation->token);

        $this->actingAs($invitation->guest)->get($url)->assertOk()
            ->assertDontSee('class="rsvp-event-cover"', false)
            ->assertSee('aria-current="step"', false)
            ->assertDontSee('class="rsvp-event-overview"', false)
            ->assertDontSee('class="ui-page-header"', false)
            ->assertDontSee('class="ui-page-title"', false)
            ->assertSee($event->venue)
            ->assertSeeInOrder([__('cheft-rsvp::ui.invitation_step'), __('cheft-rsvp::ui.companions_step'), __('cheft-rsvp::ui.slot_step')]);

        Storage::disk('public')->put('branding/abcdef123456.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        Setting::updateOrCreate(['group' => 'general', 'key' => 'brand_login_background_path'], ['value' => 'branding/abcdef123456.svg']);
        $this->get($url)->assertOk()->assertSee('class="rsvp-event-cover"', false)
            ->assertSee('/storage/branding/abcdef123456.svg', false);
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
            ->assertSee('<p class="rsvp-invitation-greeting"><strong>'.$text.'</strong></p>', false)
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
            ->assertSee(MobileNumber::display($invitation->mobile))->assertDontSee(__('cheft-rsvp::ui.confirmed'))
            ->assertSee('class="rsvp-ticket-scan"', false)
            ->assertSee(__('cheft-rsvp::ui.ticket_code_label'))
            ->assertSee(__('cheft-rsvp::ui.ticket_scan_hint'))
            ->getContent();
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
