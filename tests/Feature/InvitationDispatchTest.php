<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserClubMembership;
use App\Support\DatePresenter;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftDispatch\Services\Shipments;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class InvitationDispatchTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        config(['app.display_timezone' => 'Asia/Tehran']);
        Queue::fake();
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
        $capture = function ($kind, $mobile, $values) {
            $this->sent[] = compact('kind', 'mobile', 'values');
        };
        $this->app->instance(Sms::class, new class($capture) implements Sms
        {
            public function __construct(private \Closure $capture) {}

            public function send(string $message, string $mobile, array $values): void
            {
                ($this->capture)($message, $mobile, $values);
            }
        });
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
    }

    private function event(array $attrs = []): Event
    {
        return Event::create($attrs + ['title' => 'Auction', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC', 'max_companions' => 2, 'early_minutes' => 30, 'late_minutes' => 15])->fresh();
    }

    private function invitation(Event $e, ?User $u = null): Invitation
    {
        $u ??= $this->makeUser();

        return $e->invitations()->create(['guest_id' => $u->id, 'mobile' => $u->mobile, 'guest_name' => $u->displayName(), 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'R'.Str::upper(Str::random(12))]);
    }

    private function address(Invitation $i)
    {
        return $i->guest->postalAddresses()->create(['title' => 'Home', 'address' => 'Private street', 'building_number' => '1', 'unit' => '2', 'postal_code' => '1234567890', 'is_default' => true]);
    }

    private function deliver(Shipment $s, string $status = 'delivered', string $note = ''): void
    {
        app(Shipments::class)->record($s, ['status' => $status, 'occurred_at' => app(DatePresenter::class)->inputValue(now()), 'note' => $note, 'request_key' => (string) Str::uuid()]);
        app(InvitationDispatch::class)->syncShipment($s->id);
    }

    private function printed(): array
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $this->address($i);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => 'printed']);

        return [$e, $i->fresh(), Shipment::firstOrFail()];
    }

    public function test_launch_is_explicit_atomic_and_repeated_confirmation_creates_no_duplicates(): void
    {
        $e = $this->event(['catalog_url' => 'https://example.test/catalog.pdf']);
        $a = $this->invitation($e);
        $b = $this->invitation($e);
        $c = $this->invitation($e);
        $this->address($a);
        $this->assertDatabaseCount('rsvp_messages', 0);
        $this->assertDatabaseCount('dispatch_shipments', 0);
        $data = ['confirmed' => '1', 'invitation_ids' => [$a->id, $b->id, $c->id], 'methods' => [$a->id => 'printed', $b->id => 'digital', $c->id => 'sms']];
        $this->post(route('rsvp.admin.invitation.launch', $e), $data)->assertSessionHasNoErrors();
        $this->post(route('rsvp.admin.invitation.launch', $e), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('dispatch_shipments', 1);
        $this->assertDatabaseCount('rsvp_messages', 3);
        $this->assertSame(2, Message::where('channel', 'sms')->count());
        $this->assertSame('printed', $a->fresh()->invitation_method);
        $this->get(route('rsvp.admin.invitation.preview', $e))->assertOk();
        $this->get(route('rsvp.admin.invitation.history', [$e, $a]))->assertOk()->assertSee('Private street');
    }

    public function test_failed_physical_destination_rolls_back_every_selected_launch(): void
    {
        $e = $this->event();
        $a = $this->invitation($e);
        $b = $this->invitation($e);
        $this->post(route('rsvp.admin.invitation.launch', $e), ['confirmed' => '1', 'invitation_ids' => [$a->id, $b->id], 'methods' => [$a->id => 'sms', $b->id => 'printed']])->assertSessionHasErrors('rsvp');
        $this->assertDatabaseCount('rsvp_messages', 0);
        $this->assertNull($a->fresh()->launched_at);
    }

    public function test_cannot_dispatch_an_invitation_from_another_event_or_without_confirmation(): void
    {
        $e = $this->event();
        $i = $this->invitation($this->event());
        $this->post(route('rsvp.admin.invitation.launch', $e), ['invitation_ids' => [$i->id]])->assertSessionHasErrors('confirmed');
        $this->post(route('rsvp.admin.invitation.launch', $e), ['confirmed' => '1', 'invitation_ids' => [$i->id]])->assertNotFound();
        $this->assertDatabaseCount('rsvp_messages', 0);
    }

    public function test_printed_message_waits_two_hours_and_a_duplicate_worker_sends_once(): void
    {
        [$e,$i,$s] = $this->printed();
        $this->deliver($s);
        $m = Message::firstOrFail();
        $this->assertSame($s->fresh()->delivered_at->addHours(2)->timestamp, $m->available_at->timestamp);
        $job = new SendMessage($m->id);
        $sms = app(Sms::class);
        $job->handle($sms);
        $this->assertCount(0, $this->sent);
        $this->travelTo($m->available_at);
        $job->handle($sms);
        $job->handle($sms);
        $this->assertCount(1, $this->sent);
        $this->assertSame('rsvp_printed_delivery', $this->sent[0]['kind']);
        $this->assertSame('sent', $m->fresh()->status);
        app(InvitationDispatch::class)->recoverDeliveries();
        $this->assertDatabaseCount('rsvp_messages', 1);
    }

    public function test_corrected_delivery_invalidates_old_message_and_reschedules_new_delivery(): void
    {
        [$e,$i,$s] = $this->printed();
        $this->deliver($s);
        $old = Message::firstOrFail();
        $this->deliver($s, 'retry', 'Incorrectly marked delivered');
        $this->assertSame('skipped', $old->fresh()->status);
        $this->travel(1)->hours();
        $this->deliver($s);
        $new = Message::latest('id')->first();
        $this->assertNotSame($old->id, $new->id);
        $this->travelTo($new->available_at);
        (new SendMessage($old->id))->handle(app(Sms::class));
        (new SendMessage($new->id))->handle(app(Sms::class));
        $this->assertCount(1, $this->sent);
    }

    public function test_answered_user_and_expired_event_do_not_receive_pending_invitation(): void
    {
        [$e,$i,$s] = $this->printed();
        $this->deliver($s);
        $m = Message::firstOrFail();
        $i->update(['response' => 'declined']);
        $this->travelTo($m->available_at);
        (new SendMessage($m->id))->handle(app(Sms::class));
        $this->assertSame('skipped', $m->fresh()->status);
        $this->assertCount(0, $this->sent);
        $e = $this->event(['response_deadline' => now()->addMinute()]);
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $m = Message::latest('id')->first();
        $this->travel(2)->minutes();
        (new SendMessage($m->id))->handle(app(Sms::class));
        $this->assertSame('skipped', $m->fresh()->status);
    }

    public function test_scheduler_recovers_delivery_when_after_commit_listener_was_interrupted(): void
    {
        [$e,$i,$s] = $this->printed();
        $s->update(['status' => 'delivered', 'revision' => 1, 'delivered_at' => now()]);
        $this->assertDatabaseCount('rsvp_messages', 0);
        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        $this->assertDatabaseCount('rsvp_messages', 1);
        $this->travel(3)->hours();
        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        Queue::assertPushed(SendMessage::class);
    }

    public function test_digital_catalog_link_and_message_use_the_event_catalog(): void
    {
        $e = $this->event(['catalog_url' => 'https://example.test/catalog.pdf']);
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => 'digital']);
        $m = Message::firstOrFail();
        (new SendMessage($m->id))->handle(app(Sms::class));
        $this->assertSame(route('rsvp.guest.catalog', $e), $this->sent[0]['values']['catalog']);
        $this->get(route('rsvp.guest.catalog', $e))->assertRedirect($e->catalog_url);
        $e->update(['status' => 'closed']);
        $this->get(route('rsvp.guest.catalog', $e))->assertNotFound();
    }

    public function test_event_levels_guard_guest_page_and_forged_reservation_but_keep_issued_card(): void
    {
        $gold = ClubLevel::create(['slug' => 'gold', 'title_translations' => ['en_US' => 'Gold', 'fa_IR' => 'طلایی'], 'is_active' => true, 'position' => 1]);
        $e = $this->event(['restrict_club_levels' => true]);
        $e->clubLevels()->attach($gold, ['method' => 'digital']);
        $i = $this->invitation($e);
        $slot = $e->slots()->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'capacity' => 10, 'enabled' => true]);
        $this->actingAs($i->guest)->get(route('rsvp.guest.show', $i->token))->assertOk()->assertSee(__('cheft-rsvp::ui.event_level_mismatch'))->assertDontSee('data-rsvp-step', false);
        $this->post(route('rsvp.guest.reserve', $i->token), ['slot_id' => $slot->id, 'companions' => 0, 'has_companions' => '0'])->assertSessionHasErrors('rsvp');
        UserClubMembership::create(['user_id' => $i->guest_id, 'club_level_id' => $gold->id]);
        $this->assertTrue(app(EventAudience::class)->allows($e, $i->guest_id));
        $this->assertSame('digital', app(EventAudience::class)->method($e, $i->guest_id));
        app(Reservations::class)->reserve($i, $slot->id, 0);
        UserClubMembership::where('user_id', $i->guest_id)->delete();
        $this->get(route('rsvp.guest.show', $i->token))->assertOk()->assertSee('rsvp-ticket', false);
    }

    public function test_plan_validates_levels_and_catalog_and_renders_shared_controls(): void
    {
        $e = $this->event();
        $level = ClubLevel::create(['slug' => 'gold', 'title_translations' => ['en_US' => 'Gold', 'fa_IR' => 'طلایی'], 'is_active' => true, 'position' => 1]);
        $this->get(route('rsvp.admin.invitation.plan', $e))->assertOk();
        $url = route('rsvp.admin.invitation.plan.save', $e);
        $d = ['restrict_club_levels' => '1', 'default_invitation_method' => 'sms', 'level_ids' => [$level->id], 'methods' => [$level->id => 'printed']];
        $this->put($url, $d)->assertSessionHasNoErrors();
        $this->assertTrue($e->fresh()->restrict_club_levels);
        $d['methods'][$level->id] = 'digital';
        $this->put($url, $d)->assertSessionHasErrors('rsvp');
        $d['catalog_url'] = 'https://example.test/catalog.pdf';
        $this->put($url, $d)->assertSessionHasNoErrors();
        $level->update(['is_active' => false]);
        $this->put($url, $d)->assertSessionHasErrors('level_ids.0');
    }

    public function test_correction_does_not_resend_already_sent_physical_notification(): void
    {
        [$event, $i, $s] = $this->printed();
        $this->deliver($s);
        $message = Message::firstOrFail();
        $this->travelTo($message->available_at);
        (new SendMessage($message->id))->handle(app(Sms::class));
        $this->deliver($s, 'retry', 'Incorrect handoff');
        $this->deliver($s);
        app(InvitationDispatch::class)->recoverDeliveries();
        $this->assertDatabaseCount('rsvp_messages', 1);
        $this->assertCount(1, $this->sent);
    }

    public function test_preview_handles_a_deleted_recipient_without_exposing_a_send_action(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $i->guest->delete();
        $this->get(route('rsvp.admin.invitation.preview', $e))->assertOk()->assertSee(__('cheft-rsvp::ui.not_eligible'));
    }

    public function test_manual_resend_after_delivery_correction_uses_current_revision(): void
    {
        [$event, $invitation, $shipment] = $this->printed();
        $this->deliver($shipment);
        $original = Message::firstOrFail();
        $this->travelTo($original->available_at);
        (new SendMessage($original->id))->handle(app(Sms::class));
        $this->deliver($shipment, 'retry', 'Correct mistaken delivery');
        $this->deliver($shipment);
        $this->assertDatabaseCount('rsvp_messages', 1);
        $resend = app(\Hafezalkotob\CheftRsvp\Services\Messages::class)->resend($original, (string) Str::uuid(), true);
        $this->assertSame($shipment->fresh()->revision, $resend->shipment_revision);
        (new SendMessage($resend->id))->handle(app(Sms::class));
        $this->assertSame('sent', $resend->fresh()->status);
        $this->assertCount(2, $this->sent);
    }

    public function test_queued_email_does_not_block_sms_resend_but_same_operation_still_does(): void
    {
        $invitation = $this->invitation($this->event());
        $sms = $invitation->messages()->create(['kind' => 'digital_invitation', 'channel' => 'sms', 'status' => 'failed']);
        $email = $invitation->messages()->create(['kind' => 'digital_invitation', 'channel' => 'email', 'status' => 'queued']);
        $service = app(\Hafezalkotob\CheftRsvp\Services\Messages::class);
        $key = (string) Str::uuid();
        $resend = $service->resend($sms, $key, true);
        $this->assertSame('queued', $resend->fresh()->status);
        $this->assertSame('queued', $email->fresh()->status);
        $this->assertSame($resend->id, $service->resend($sms, $key, true)->id);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->resend($sms, (string) Str::uuid(), true);
    }

    public function test_manual_delivery_resend_rejects_a_delivery_that_was_revoked(): void
    {
        [$event, $invitation, $shipment] = $this->printed();
        $this->deliver($shipment);
        $original = Message::firstOrFail();
        $original->update(['status' => 'failed']);
        $this->deliver($shipment, 'retry', 'Not actually delivered');
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\Hafezalkotob\CheftRsvp\Services\Messages::class)->resend($original, (string) Str::uuid(), true);
    }

}
