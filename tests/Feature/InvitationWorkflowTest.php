<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsChannel;
use App\Models\User;
use App\Models\UserClubMembership;
use App\Sms\SmsApiLimiter;
use App\Sms\SmsManager;
use App\Sms\SmsRegistry;
use App\Support\DatePresenter;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftDispatch\Services\Shipments;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Mail\CatalogInvitation;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\InvitationMethods;
use Hafezalkotob\CheftRsvp\Services\Methods\Notice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class InvitationWorkflowTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
        config(['mail.default' => 'smtp', 'app.display_timezone' => 'Asia/Tehran']);
    }

    private function event(array $data = []): Event
    {
        return Event::create($data + ['title' => 'Auction', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC', 'catalog_url' => 'https://example.test/catalog.pdf'])->fresh();
    }

    private function invitation(Event $e, ?User $guest = null): Invitation
    {
        $guest ??= $this->makeUser();

        return $e->invitations()->create(['guest_id' => $guest->id, 'mobile' => $guest->mobile, 'guest_name' => 'Guest', 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'R'.Str::upper(Str::random(10))]);
    }

    private function address(Invitation $i)
    {
        return $i->guest->postalAddresses()->create(['title' => 'Home', 'address' => 'Private street', 'building_number' => '1', 'unit' => '1', 'postal_code' => '1234567890']);
    }

    public function test_multiple_level_methods_create_independent_channels_once(): void
    {
        $e = $this->event();
        $level = ClubLevel::create(['slug' => 'gold', 'title_translations' => ['en_US' => 'Gold'], 'is_active' => true, 'position' => 1]);
        $this->put(route('rsvp.admin.invitation.plan.save', $e), ['restrict_club_levels' => '1', 'default_invitation_methods' => ['sms'], 'level_ids' => [$level->id], 'methods' => [$level->id => ['printed', 'digital']], 'catalog_url' => $e->catalog_url, 'delivery_notification_minutes' => 35])->assertSessionHasNoErrors();
        $i = $this->invitation($e);
        UserClubMembership::create(['user_id' => $i->guest_id, 'club_level_id' => $level->id]);
        $this->address($i);
        $this->assertSame(['printed', 'digital'], app(EventAudience::class)->methods($e->fresh(), $i->guest_id));
        $service = app(InvitationDispatch::class);
        $service->launch($e, [$i->id]);
        $service->launch($e, [$i->id]);
        $this->assertDatabaseCount('dispatch_shipments', 1);
        $this->assertDatabaseCount('rsvp_messages', 2);
        $this->assertSame(['printed', 'digital'], $i->fresh()->invitation_methods);
        $this->assertSame(35, $e->fresh()->delivery_notification_minutes);
        $this->get(route('rsvp.admin.event.guests', $e))->assertOk();
        $this->get(route('rsvp.admin.invitation.history', [$e, $i]))->assertOk()
            ->assertSee(__('cheft-rsvp::ui.guest_list'))
            ->assertDontSee('ui-page-navigation', false);
        $this->get(route('rsvp.admin.invitation.plan', $e))->assertOk()
            ->assertSee(__('cheft-rsvp::ui.guest_list'))
            ->assertSee(__('cheft-rsvp::ui.catalog_url'))
            ->assertDontSee(__('cheft-rsvp::ui.plan_hint'))
            ->assertDontSee(__('cheft-rsvp::ui.sms_settings_hint'))
            ->assertDontSee('ui-page-navigation', false);
        if ($directory = getenv('INVITATION_REVIEW_DIR')) {
            if (! is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
            foreach (['plan' => route('rsvp.admin.invitation.plan', $e), 'dispatch' => route('rsvp.admin.event.guests', $e), 'history' => route('rsvp.admin.invitation.history', [$e, $i]), 'address-zones' => route('dispatch.address-zones')] as $name => $url) {
                file_put_contents($directory.'/'.$name.'.html', str_replace('http://localhost', 'http://127.0.0.1:8765', $this->get($url)->assertOk()->getContent()));
            }
        }
    }

    public function test_email_requires_current_verified_address_and_destination_is_encrypted(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => ['digital']]);
        $email = $i->messages()->where('channel', 'email')->firstOrFail();
        $this->assertNotSame($i->guest->email, DB::table('rsvp_messages')->where('id', $email->id)->value('destination'));
        (new SendMessage($email->id))->handle(app(CheftSms::class));
        Mail::assertSent(CatalogInvitation::class, fn ($m) => $m->hasTo($i->guest->email));
        $other = $this->invitation($e, $this->makeUser(attributes: ['email_verified_at' => null]));
        app(InvitationDispatch::class)->launch($e, [$other->id], [$other->id => ['digital']]);
        $this->assertSame(0, $other->messages()->where('channel', 'email')->count());
        $this->assertSame(1, $other->messages()->where('channel', 'sms')->count());
    }

    public function test_email_changed_after_launch_is_not_sent_to_unverified_or_stale_address(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => 'digital']);
        $m = $i->messages()->where('channel', 'email')->firstOrFail();
        $i->guest->update(['email' => 'changed@example.test', 'email_verified_at' => null]);
        (new SendMessage($m->id))->handle(app(CheftSms::class));
        Mail::assertNothingSent();
        $this->assertSame('skipped', $m->fresh()->status);
    }

    public function test_real_sms_adapter_links_delivery_and_uses_global_pattern_and_portal_url(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        SmsChannel::create(['name' => 'rsvp_notice_invitation', 'enabled' => true, 'provider' => 'iranpayamak', 'patterns' => ['iranpayamak' => ['id' => 'event-pattern', 'parameters' => ['event' => 'event', 'link' => 'link']]]]);
        config(['sms.providers.iranpayamak' => ['api_key' => 'secret', 'line_number' => '3000']]);
        Http::fake(['api.iranpayamak.com/*' => fn ($request) => $request->method() === 'POST' ? Http::response(['status' => 'success', 'data' => ['id' => 123]], 200) : Http::response(['status' => 'success', 'data' => ['data' => [['request_id' => '123', 'destination' => $i->mobile, 'id' => 456, 'status' => 'delivered']]]], 200)]);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $m = Message::firstOrFail();
        (new SendMessage($m->id))->handle(app(CheftSms::class));
        (new SendMessage($m->id))->handle(app(CheftSms::class));
        $this->assertSame('accepted', $m->fresh()->deliveryStatus());
        $this->assertNotNull($m->fresh()->sms_log_id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['code'] === 'event-pattern' && $r['attributes']->link === route('rsvp.mine'));
        Http::fake(['api.iranpayamak.com/*' => Http::response(['status' => 'success', 'data' => ['data' => [['request_id' => '123', 'destination' => $i->mobile, 'id' => 456, 'status' => 'delivered']]]], 200)]);
        $this->post(route('rsvp.admin.invitation.sync', [$e, $i, $m]))->assertSessionHasNoErrors();
        $this->assertSame('delivered', $m->fresh()->deliveryStatus());
        $this->get(route('rsvp.admin.invitation.history', [$e, $i]))->assertOk()->assertSee('456');
        $this->assertDatabaseCount('sms_logs', 1);
    }

    public function test_api_capacity_defers_a_guest_message_without_losing_it_or_sending_twice(): void
    {
        $this->freezeTime();
        $e = $this->event();
        $i = $this->invitation($e);
        SmsChannel::create(['name' => 'rsvp_notice_invitation', 'enabled' => true, 'provider' => 'iranpayamak', 'patterns' => ['iranpayamak' => ['id' => 'event-pattern', 'parameters' => ['event' => 'event', 'link' => 'link']]]]);
        config(['sms.providers.iranpayamak' => ['api_key' => 'rate-fixture', 'line_number' => '3000']]);
        Http::fake(['api.iranpayamak.com/*' => Http::response(['status' => 'success', 'data' => ['id' => 123]])]);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $m = Message::firstOrFail();
        for ($n = 0; $n < 45; $n++) {
            app(SmsApiLimiter::class)->acquire('iranpayamak', 'rate-fixture');
        }
        $job = (new SendMessage($m->id))->withFakeQueueInteractions();
        $job->handle(app(CheftSms::class));
        $job->assertReleased(61);
        $this->assertSame('queued', $m->fresh()->status);
        $this->assertSame('queued', $m->fresh()->smsLog->status);
        $this->assertSame(now()->addSeconds(61)->timestamp, $m->fresh()->available_at->timestamp);
        $this->assertSame('ApiRateLimited', $m->fresh()->error);
        $this->assertDatabaseCount('sms_attempts', 0);
        Http::assertNothingSent();
        $this->travel(61)->seconds();
        (new SendMessage($m->id))->handle(app(CheftSms::class));
        (new SendMessage($m->id))->handle(app(CheftSms::class));
        Http::assertSentCount(1);
        $this->assertSame('accepted', $m->fresh()->status);
    }

    public function test_all_rsvp_patterns_are_registered_in_global_sms_settings(): void
    {
        $channels = app(SmsRegistry::class)->channels();
        $this->assertArrayNotHasKey('rsvp_invitation', $channels);
        foreach (['confirmation', 'notice_invitation', 'digital_invitation', 'printed_delivery'] as $kind) {
            $this->assertArrayHasKey('rsvp_'.$kind, $channels);
        }
        $this->get('/panel/settings?tab=sms')->assertOk()->assertSee('rsvp_digital_invitation')->assertSee('rsvp_printed_delivery');
    }

    public function test_resend_records_actor_lineage_and_request_idempotency_without_overwriting(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $original = $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'failed']);
        $key = (string) Str::uuid();
        $url = route('rsvp.admin.invitation.message.resend', [$e, $i, $original]);
        $this->post($url, ['request_key' => $key, 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->post($url, ['request_key' => $key, 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2, $i->messages()->count());
        $new = $i->messages()->first();
        $this->assertSame($original->id, $new->resend_of);
        $this->assertSame(auth()->id(), $new->actor_id);
        $this->assertSame('failed', $original->fresh()->status);
        $this->post($url, ['request_key' => (string) Str::uuid(), 'confirmed' => '1'])->assertSessionHasErrors('rsvp');
    }

    public function test_history_retries_only_the_latest_definitely_failed_confirmation(): void
    {
        $event = $this->event();
        $invitation = $this->invitation($event);
        $invitation->update(['response' => 'confirmed']);
        $older = $invitation->messages()->create(['kind' => 'confirmation', 'status' => 'failed']);
        $original = $invitation->messages()->create(['kind' => 'confirmation', 'status' => 'failed']);
        $log = app(SmsManager::class)->record('rsvp_confirmation', $invitation->mobile, [
            'operation_key' => 'rsvp-message:'.$original->id,
            'reference' => 'rsvp-message:'.$original->id,
        ]);
        $original->update(['sms_log_id' => $log->id]);
        $history = route('rsvp.admin.invitation.history', [$event, $invitation]);
        $url = route('rsvp.admin.invitation.message.resend', [$event, $invitation, $original]);
        $oldUrl = route('rsvp.admin.invitation.message.resend', [$event, $invitation, $older]);
        $key = (string) Str::uuid();

        $log->update(['status' => 'uncertain']);
        $this->get($history)->assertOk()->assertDontSee($url, false);
        $this->post($url, ['request_key' => $key, 'confirmed' => '1'])->assertSessionHasErrors('rsvp');
        Queue::assertNothingPushed();

        $log->update(['status' => 'failed']);
        $this->get($history)->assertOk()->assertSee($url, false)->assertDontSee($oldUrl, false);
        $this->post($url, ['request_key' => $key, 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->post($url, ['request_key' => $key, 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->post($url, ['request_key' => (string) Str::uuid(), 'confirmed' => '1'])->assertSessionHasErrors('rsvp');

        $retry = $invitation->messages()->firstOrFail();
        $this->assertSame($original->id, $retry->resend_of);
        $this->assertSame('confirmation', $retry->kind);
        $this->assertSame('queued', $retry->status);
        $this->assertSame('failed', $original->fresh()->status);
        $this->assertSame('confirmed', $invitation->fresh()->response);
        Queue::assertPushed(SendMessage::class, 1);

        config(['sms.providers.iranpayamak.api_key' => 'fixture', 'sms.providers.iranpayamak.line_number' => '3000505']);
        SmsChannel::create(['name' => 'rsvp_confirmation', 'enabled' => true, 'provider' => 'iranpayamak', 'patterns' => [
            'iranpayamak' => ['id' => 'approved-pattern', 'template' => '%acceptance_code%'],
        ]]);
        Http::fake(['api.iranpayamak.com/ws/v1/sms/pattern' => Http::response(['status' => 'success', 'data' => ['id' => 51]])]);
        (new SendMessage($retry->id))->handle(app(CheftSms::class));

        Http::assertSent(fn ($request) => $request['code'] === 'approved-pattern'
            && ((array) $request['attributes'])['acceptance_code'] === $invitation->code);
        $this->assertSame('accepted', $retry->fresh()->smsLog->status);
        $this->get($history)->assertOk()->assertDontSee($url, false);
    }

    public function test_email_and_sms_resends_are_separate_and_unconfirmed_requests_do_nothing(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $m = $i->messages()->create(['kind' => 'digital_invitation', 'status' => 'failed', 'channel' => 'email', 'destination' => $i->guest->email]);
        $url = route('rsvp.admin.invitation.message.resend', [$e, $i, $m]);
        $this->post($url, ['request_key' => (string) Str::uuid()])->assertSessionHasErrors('confirmed');
        $this->post($url, ['request_key' => (string) Str::uuid(), 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2, $i->messages()->where('channel', 'email')->count());
        $this->assertSame(0, $i->messages()->where('channel', 'sms')->count());
    }

    public function test_event_scoping_and_permissions_guard_history_and_resend(): void
    {
        $e = $this->event();
        $i = $this->invitation($this->event());
        $m = $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'failed']);
        $this->get(route('rsvp.admin.invitation.history', [$e, $i]))->assertNotFound();
        $this->post(route('rsvp.admin.invitation.message.resend', [$e, $i, $m]), ['confirmed' => '1', 'request_key' => (string) Str::uuid()])->assertNotFound();
        $this->actingAs($this->makeUser());
        $this->get(route('rsvp.admin.invitation.history', [$i->event, $i]))->assertForbidden();
        $this->post(route('rsvp.admin.invitation.sync', [$i->event, $i, $m]))->assertForbidden();
    }

    public function test_physical_message_uses_configured_delay_and_retains_shipment_revision(): void
    {
        $e = $this->event(['delivery_notification_minutes' => 35]);
        $i = $this->invitation($e);
        $this->address($i);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => ['printed', 'sms']]);
        $s = Shipment::firstOrFail();
        app(Shipments::class)->record($s, ['status' => 'delivered', 'occurred_at' => app(DatePresenter::class)->inputValue(now()), 'request_key' => (string) Str::uuid(), 'note' => '']);
        app(InvitationDispatch::class)->syncShipment($s->id);
        $m = $i->messages()->where('kind', 'printed_delivery')->firstOrFail();
        $this->assertSame($s->fresh()->delivered_at->addMinutes(35)->timestamp, $m->available_at->timestamp);
        $this->assertSame(1, $m->shipment_revision);
        $this->assertSame(2, $i->messages()->count());
    }

    public function test_all_pending_selection_is_event_scoped_and_repeated_submission_is_safe(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $foreign = $this->invitation($this->event());
        $d = ['all_pending' => '1', 'confirmed' => '1'];
        $url = route('rsvp.admin.invitation.launch', $e);
        $this->post($url, $d)->assertSessionHasNoErrors();
        $this->assertNotNull($i->fresh()->launched_at);
        $this->assertNull($foreign->fresh()->launched_at);
        $this->post($url, $d)->assertSessionHasErrors('rsvp', null, 'rsvpGuests');
        $this->assertDatabaseCount('rsvp_messages', 1);
    }

    public function test_unchecking_every_method_does_not_silently_restore_defaults(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $this->post(route('rsvp.admin.invitation.launch', $e), ['confirmed' => '1', 'invitation_ids' => [$i->id], 'methods_present' => [$i->id => '1']])->assertSessionHasErrors('rsvp', null, 'rsvpGuests');
        $this->assertDatabaseCount('rsvp_messages', 0);
    }

    public function test_stale_worker_outcome_becomes_unknown_without_automatic_resend(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        $m = $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'sending', 'updated_at' => now()->subMinutes(10)]);
        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        $this->assertSame('uncertain', $m->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_future_methods_use_the_registry_handler_without_changes_to_dispatch(): void
    {
        app(InvitationMethods::class)->register('future_notice', 'Future notice', Notice::class);
        $e = $this->event(['default_invitation_methods' => ['future_notice']]);
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $this->assertSame(['future_notice'], $i->fresh()->invitation_methods);
        $this->assertSame('notice_invitation', $i->messages()->first()->kind);
    }

    public function test_log_mail_transport_does_not_claim_an_email_was_sent(): void
    {
        $e = $this->event();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => 'digital']);
        $m = $i->messages()->where('channel', 'email')->firstOrFail();
        config(['mail.default' => 'log']);
        (new SendMessage($m->id))->handle(app(CheftSms::class));
        Mail::assertNothingSent();
        $this->assertSame('failed', $m->fresh()->status);
        $this->assertSame('mail_not_configured', $m->fresh()->error);
    }

    public function test_thousand_guest_launch_is_atomic_and_keeps_one_message_per_guest(): void
    {
        $e = $this->event();
        $ids = [];
        for ($n = 0; $n < 1000; $n++) {
            $u = User::factory()->create(['mobile' => '+98913'.str_pad((string) $n, 7, '0', STR_PAD_LEFT)]);
            $ids[] = $this->invitation($e, $u)->id;
        }
        $this->post(route('rsvp.admin.invitation.launch', $e), ['all_pending' => '1', 'confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('rsvp_messages', 1000);
        $this->assertSame(1000, $e->invitations()->whereNotNull('launched_at')->count());
    }

    public function test_unknown_method_or_invalid_delay_is_rejected(): void
    {
        $e = $this->event();
        $this->put(route('rsvp.admin.invitation.plan.save', $e), ['restrict_club_levels' => '0', 'default_invitation_methods' => ['whatsapp'], 'delivery_notification_minutes' => -1])->assertSessionHasErrors(['default_invitation_methods.0', 'delivery_notification_minutes']);
    }
}
