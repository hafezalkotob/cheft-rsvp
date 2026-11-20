<?php

namespace Tests\Feature;

use App\Events\SmsStatusChanged;
use App\Models\ClubLevel;
use App\Models\ClubLevelPlan;
use App\Models\PaidClubMembership;
use App\Models\PaymentOrder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsAttempt;
use App\Models\SmsChannel;
use App\Models\SmsLog;
use App\Models\User;
use App\Models\UserClubMembership;
use App\Models\UserReferral;
use App\Sms\QueuedSmsPreview;
use App\Sms\SmsRegistry;
use App\Sms\SmsSettings;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Cheft\RecordSmsStatus;
use Hafezalkotob\CheftRsvp\Cheft\SmsSource;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Challenge;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\GuestDirectory;
use Hafezalkotob\CheftRsvp\Services\GuestInvitations;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Hafezalkotob\CheftRsvp\Services\Reception;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class RsvpLifecycleTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->travelTo(now()->setDate(2026, 11, 12)->setTime(10, 0));
        config(['app.display_timezone' => 'UTC', 'sms.providers.smsir.api_key' => 'fixture']);
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        Queue::fake();
        Http::preventStrayRequests();
        $capture = function ($kind, $mobile, $values): void {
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
    }

    private function fixture(array $attributes = []): array
    {
        $e = Event::create($attributes + ['title' => 'Auction', 'venue' => 'Hall', 'timezone' => 'UTC', 'status' => 'published',
            'max_companions' => 2, 'early_minutes' => 30, 'late_minutes' => 15, 'response_deadline' => now()->addDays(3)])->fresh();
        $s = $e->slots()->create(['starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'capacity' => 100, 'enabled' => true])->fresh();

        return [$e, $s];
    }

    private function invitation(Event $e, ?User $user = null, array $extra = []): Invitation
    {
        $user ??= $this->makeUser();

        return $e->invitations()->create($extra + ['guest_id' => $user->id, 'guest_name' => 'Guest', 'mobile' => $user->mobile,
            'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'R'.strtoupper(bin2hex(random_bytes(6)))])->fresh();
    }

    private function channel(string $kind, array $timing = [], bool $enabled = true): SmsChannel
    {
        return SmsChannel::updateOrCreate(['name' => 'rsvp_'.$kind], ['enabled' => $enabled, 'provider' => 'smsir',
            'patterns' => ['smsir' => ['id' => '123456', 'template' => '%event% %guest_name%']],
            'timing' => $timing + (in_array($kind, Notifications::FOLLOWUPS, true) ? ['quiet_start' => 0, 'quiet_end' => 0, 'cooldown_minutes' => 0, 'daily_limit' => 20] : [])]);
    }

    private function send(Message $m, bool $realAdapter = false): void
    {
        (new SendMessage($m->id))->handle($realAdapter ? app(CheftSms::class) : app(Sms::class));
    }

    public function test_retired_invitation_channel_is_absent_and_old_jobs_cannot_send(): void
    {
        $this->assertArrayNotHasKey('rsvp_invitation', app(SmsRegistry::class)->channels());
        $this->assertArrayNotHasKey('rsvp_invitation', config('sms.messages'));
        $this->get('/panel/settings?tab=sms')->assertOk()->assertDontSee('sms-channel-rsvp_invitation', false);
        [$event] = $this->fixture();
        $invitation = $this->invitation($event);
        $message = $invitation->messages()->create(['kind' => 'invitation']);
        $this->send($message);
        $this->assertSame('skipped', $message->fresh()->status);
        $this->assertSame('unsupported_message_kind', $message->fresh()->error);
        $this->assertSame([], $this->sent);
        Http::assertNothingSent();
    }

    public function test_retirement_cleanup_only_removes_the_legacy_channel_and_cancels_its_pending_sends(): void
    {
        [$event] = $this->fixture();
        $invitation = $this->invitation($event);
        $this->channel('invitation');
        $current = $this->channel('notice_invitation');
        $old = $invitation->messages()->create(['kind' => 'invitation']);
        $new = $invitation->messages()->create(['kind' => 'notice_invitation']);
        $log = SmsLog::create(['operation_key' => 'retired:fixture', 'channel' => 'rsvp_invitation',
            'module' => 'rsvp', 'mobile' => $invitation->mobile, 'status' => 'queued']);
        $migration = require __DIR__.'/../../database/migrations/2026_11_12_230200_remove_legacy_invitation_sms.php';
        $migration->up();
        $migration->up();
        $this->assertDatabaseMissing('sms_channels', ['name' => 'rsvp_invitation']);
        $this->assertTrue($current->fresh()->enabled);
        $this->assertSame('skipped', $old->fresh()->status);
        $this->assertSame('queued', $new->fresh()->status);
        $this->assertSame('cancelled', $log->fresh()->status);
        $this->assertSame(2, $invitation->messages()->count());
        Http::assertNothingSent();
    }

    public function test_paid_level_is_used_for_event_slot_and_candidate_selection_and_expires(): void
    {
        [$e, $s] = $this->fixture(['restrict_club_levels' => true]);
        $silver = ClubLevel::factory()->create(['slug' => 'silver', 'is_active' => true]);
        $e->clubLevels()->attach($silver->id, ['method' => 'sms']);
        $s->clubLevels()->attach($silver->id);
        $user = $this->makeUser();
        $order = PaymentOrder::factory()->create(['user_id' => $user->id, 'status' => 'paid']);
        $paid = PaidClubMembership::factory()->create(['user_id' => $user->id, 'club_level_id' => $silver->id, 'payment_order_id' => $order->id]);
        $this->assertTrue(app(EventAudience::class)->allows($e, $user->id));
        $this->assertTrue(Slot::forGuest($user->id)->whereKey($s->id)->exists());
        $this->assertTrue(app(GuestInvitations::class)->candidates($e)->whereKey($user->id)->exists());
        $paid->update(['ends_at' => now()->subSecond()]);
        $this->assertFalse(app(EventAudience::class)->allows($e, $user->id));
        $this->assertFalse(app(GuestInvitations::class)->candidates($e)->whereKey($user->id)->exists());
    }

    public function test_identical_reservation_is_a_no_op_and_real_change_gets_a_new_revision(): void
    {
        [$e, $s] = $this->fixture();
        $i = $this->invitation($e);
        app(Reservations::class)->reserve($i, $s->id, 0, []);
        app(Reservations::class)->reserve($i, $s->id, 0, []);
        $this->assertSame(1, $i->fresh()->reservation_revision);
        $this->assertSame(1, $s->fresh()->reserved);
        $this->assertSame(1, $i->messages()->where('kind', 'confirmation')->count());
        $other = $e->slots()->create(['starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour(), 'capacity' => 100]);
        app(Reservations::class)->reserve($i, $other->id, 0, []);
        $this->assertSame(2, $i->fresh()->reservation_revision);
        $this->assertSame(0, $s->fresh()->reserved);
        $this->assertSame('skipped', $i->messages()->where('kind', 'confirmation')->reorder('id')->first()->status);
    }

    public function test_dispatcher_recovers_attendance_reminder_enabled_after_its_due_time(): void
    {
        $channel = $this->channel('attendance_reminder', ['before_minutes' => '180'], false);
        [$event, $slot] = $this->fixture();
        $slot->update(['starts_at' => now()->addHours(4), 'ends_at' => now()->addHours(5)]);
        $invitation = $this->invitation($event);
        app(Reservations::class)->reserve($invitation, $slot->id, 0);
        $this->assertSame(0, $invitation->messages()->where('kind', 'attendance_reminder')->count());

        $this->travel(75)->minutes();
        $channel->update(['enabled' => true]);
        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        $message = $invitation->messages()->where('kind', 'attendance_reminder')->sole();
        $this->assertSame('queued', $message->status);
        $this->assertTrue($message->available_at->equalTo(now()->subMinutes(15)));
        Queue::assertPushed(SendMessage::class, fn ($job) => $job->messageId === $message->id);

        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        $this->assertSame(1, $invitation->messages()->where('kind', 'attendance_reminder')->count());
        $this->send($message);
        $this->send($message);
        $this->assertSame('sent', $message->fresh()->status);
        $this->assertCount(1, $this->sent);
        Http::assertNothingSent();
    }

    public function test_late_booking_gets_both_confirmation_and_immediate_missed_reminder(): void
    {
        $this->channel('attendance_reminder', ['before_minutes' => 180]);
        [$e, $s] = $this->fixture();
        $s->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
        $i = $this->invitation($e);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $messages = $i->messages()->whereIn('kind', ['confirmation', 'attendance_reminder'])->get();
        $this->assertCount(2, $messages);
        foreach ($messages as $m) {
            $this->assertTrue($m->available_at->lte(now()));
            $this->send($m);
            $this->send($m);
        }
        $this->assertCount(2, $this->sent);
    }

    public function test_unanswered_delay_is_configurable_and_changed_timing_is_rechecked_by_worker(): void
    {
        $channel = $this->channel('response_reminder', ['delay_hours' => '36']);
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $this->send($i->messages()->where('kind', 'notice_invitation')->firstOrFail());
        $m = $i->messages()->where('kind', 'response_reminder')->firstOrFail();
        $this->assertTrue($m->available_at->equalTo(now()->addHours(36)));
        $channel->update(['timing' => ['delay_hours' => '48', 'quiet_start' => '0', 'quiet_end' => '0', 'cooldown_minutes' => '0', 'daily_limit' => '20']]);
        $this->travel(36)->hours();
        $this->send($m);
        $this->assertSame('queued', $m->fresh()->status);
        $this->assertTrue($m->fresh()->available_at->equalTo(now()->addHours(12)));
        $this->travel(12)->hours();
        $this->send($m);
        $this->assertCount(2, $this->sent);
    }

    public function test_reconcile_recovers_missing_reminders_from_existing_string_timing_settings(): void
    {
        $channel = $this->channel('response_reminder', ['delay_hours' => '6', 'quiet_start' => '0', 'quiet_end' => '0', 'cooldown_minutes' => '60', 'daily_limit' => '2']);
        [$event] = $this->fixture();
        $i = $this->invitation($event, extra: ['launched_at' => now()->subHours(7)]);
        $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'sent', 'sent_at' => now()->subHours(7)]);
        $this->assertSame('6', $channel->fresh()->timing['delay_hours']);
        $this->assertSame(6, app(SmsSettings::class)->timing('rsvp_response_reminder')['delay_hours']);
        app(Notifications::class)->reconcile();
        $message = $i->messages()->where('kind', 'response_reminder')->firstOrFail();
        $this->assertTrue($message->available_at->equalTo(now()->subHour()));
        $this->assertSame('queued', $message->status);
        app(Notifications::class)->reconcile();
        $this->assertSame(1, $i->messages()->where('kind', 'response_reminder')->count());
        $this->send($message);
        $this->assertSame('sent', $message->fresh()->status);
        $this->assertCount(1, $this->sent);
    }

    public function test_manual_followup_targets_only_unanswered_launched_guests_and_is_idempotent(): void
    {
        $this->channel('response_reminder');
        [$e, $s] = $this->fixture();
        $pending = $this->invitation($e, extra: ['launched_at' => now()]);
        $pending->messages()->create(['kind' => 'notice_invitation', 'status' => 'sent', 'sent_at' => now()]);
        $this->invitation($e);
        $this->invitation($e, extra: ['launched_at' => now(), 'response' => 'declined']);
        $confirmed = $this->invitation($e, extra: ['launched_at' => now()]);
        app(Reservations::class)->reserve($confirmed, $s->id, 0);
        $this->assertSame(1, app(Notifications::class)->preview($e)['response_reminder']);
        $key = (string) Str::uuid();
        $this->assertSame(1, app(Notifications::class)->manual($e, 'response_reminder', $key, now()));
        $this->assertSame(0, app(Notifications::class)->manual($e, 'response_reminder', $key, now()));
        $this->assertSame($pending->id, Message::where('kind', 'response_reminder')->first()->invitation_id);
        $pending->update(['response' => 'declined']);
        $m = Message::where('kind', 'response_reminder')->first();
        $this->send($m);
        $this->assertSame('skipped', $m->fresh()->status);
        $this->assertCount(0, $this->sent);
    }

    public function test_no_show_respects_end_grace_and_delay_and_rechecks_admission(): void
    {
        $this->channel('no_show', ['delay_minutes' => 30]);
        [$e, $s] = $this->fixture();
        $i = $this->invitation($e);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $m = $i->messages()->where('kind', 'no_show')->firstOrFail();
        $this->assertTrue($m->available_at->equalTo($s->ends_at->addMinutes(45)));
        $this->travelTo($s->ends_at->addMinutes(44));
        $this->send($m);
        $this->assertSame('queued', $m->fresh()->status);
        Checkin::create(['invitation_id' => $i->id, 'slot_id' => $s->id, 'companions' => 0, 'arrived_at' => now(), 'timing' => 'on_time']);
        $this->travel(1)->minutes();
        $this->send($m);
        $this->assertSame('skipped', $m->fresh()->status);
        $this->assertSame('already_checked_in', $m->fresh()->error);
    }

    public function test_manual_no_show_excludes_pending_cancelled_present_and_future_slots(): void
    {
        $this->channel('no_show', ['delay_minutes' => 0]);
        [$e, $s] = $this->fixture();
        $absent = $this->invitation($e);
        $present = $this->invitation($e);
        app(Reservations::class)->reserve($absent, $s->id, 0);
        app(Reservations::class)->reserve($present, $s->id, 0);
        Checkin::create(['invitation_id' => $present->id, 'slot_id' => $s->id, 'companions' => 0, 'arrived_at' => now(), 'timing' => 'on_time']);
        $this->invitation($e, extra: ['response' => 'cancelled']);
        $this->invitation($e);
        $future = $e->slots()->create(['starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour(), 'capacity' => 100]);
        app(Reservations::class)->reserve($this->invitation($e), $future->id, 0);
        $this->travelTo($s->ends_at->addMinutes(16));
        $this->assertSame(1, app(Notifications::class)->manual($e, 'no_show', (string) Str::uuid(), now()));
    }

    public function test_quiet_hours_defer_nonurgent_messages_and_daily_cap_defers_next_day(): void
    {
        $channel = $this->channel('response_reminder', ['quiet_start' => 21, 'quiet_end' => 9, 'daily_limit' => 1]);
        [$e] = $this->fixture();
        $i = $this->invitation($e, extra: ['launched_at' => now()]);
        $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'sent', 'sent_at' => now()]);
        $this->travelTo(now()->setTime(22, 0));
        app(Notifications::class)->manual($e, 'response_reminder', (string) Str::uuid(), now());
        $m = $i->messages()->where('kind', 'response_reminder')->first();
        $this->send($m);
        $this->assertSame('queued', $m->fresh()->status);
        $this->assertSame('09:00', $m->fresh()->available_at->format('H:i'));
        $this->travelTo($m->fresh()->available_at);
        $this->send($m);
        $this->assertSame('sent', $m->fresh()->status);
        app(Notifications::class)->manual($e, 'response_reminder', (string) Str::uuid(), now());
        $second = $i->messages()->where('kind', 'response_reminder')->first();
        $this->send($second);
        $this->assertSame('queued', $second->fresh()->status);
        $this->assertTrue($second->fresh()->available_at->isTomorrow());
    }

    public function test_admission_schedules_welcome_and_only_primary_referrer_once(): void
    {
        $this->channel('welcome');
        $this->channel('referrer_arrival');
        [$e, $s] = $this->fixture();
        $guest = $this->makeUser();
        $primary = $this->makeUser();
        $secondary = $this->makeUser();
        UserReferral::create(['user_id' => $guest->id, 'referrer_id' => $primary->id, 'secondary_referrer_id' => $secondary->id]);
        $i = $this->invitation($e, $guest);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $this->travelTo($s->starts_at);
        $checkin = app(Reception::class)->checkin($i, 0);
        app(Notifications::class)->arrived($i->fresh(), $checkin);
        $messages = $i->messages()->whereIn('kind', ['welcome', 'referrer_arrival'])->get();
        $this->assertCount(2, $messages);
        foreach ($messages as $m) {
            $this->send($m);
        }
        $this->assertEqualsCanonicalizing([$guest->mobile, $primary->mobile], array_column($this->sent, 'mobile'));
        $referrerMessage = $messages->firstWhere('kind', 'referrer_arrival');
        $this->assertSame($primary->id, $referrerMessage->recipient_id);
        $this->assertNotSame($primary->mobile, DB::table('rsvp_messages')->where('id', $referrerMessage->id)->value('destination'));
    }

    public function test_disabled_channel_is_skipped_in_both_module_and_core_without_http(): void
    {
        $this->channel('notice_invitation', enabled: false);
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $m = $i->messages()->first();
        $this->send($m, true);
        $this->assertSame('skipped', $m->fresh()->status);
        $this->assertSame('skipped', $m->fresh()->smsLog->status);
        $this->assertNull($m->fresh()->sent_at);
        Http::assertNothingSent();
    }

    public function test_confirmation_preview_and_encrypted_snapshot_are_allowed_but_otp_is_sensitive(): void
    {
        $channel = $this->channel('confirmation');
        $channel->update(['patterns' => ['smsir' => ['id' => '123456', 'template' => 'Card %acceptance_code%']]]);
        [$e, $s] = $this->fixture();
        $i = $this->invitation($e);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $m = $i->messages()->first();
        $row = (object) ['channel' => 'rsvp_confirmation', 'mobile' => $i->mobile, 'reference' => 'rsvp-message:'.$m->id];
        $this->assertSame('Card '.$i->code, app(QueuedSmsPreview::class)->forRow($row));
        Http::assertNothingSent();
        Http::fake(['api.sms.ir/v1/send/verify' => Http::response(['status' => 1, 'data' => ['messageId' => 123]])]);
        $this->send($m, true);
        $attempt = SmsAttempt::first();
        $this->assertSame('accepted', $m->fresh()->status);
        $this->assertSame('Card '.$i->code, $attempt->rendered_message);
        $this->assertNotSame($attempt->rendered_message, DB::table('sms_attempts')->value('rendered_message'));
        $this->assertTrue(app(SmsRegistry::class)->definition('rsvp_reception_otp')['sensitive']);
    }

    public function test_automatic_events_invite_only_eligible_users_and_reconcile_new_members_without_duplicates(): void
    {
        [$automatic] = $this->fixture(['invitation_mode' => 'automatic', 'restrict_club_levels' => true]);
        [$manual] = $this->fixture(['restrict_club_levels' => true]);
        $gold = ClubLevel::factory()->create(['slug' => 'gold', 'is_active' => true]);
        $automatic->clubLevels()->attach($gold->id, ['method' => 'sms']);
        $manual->clubLevels()->attach($gold->id, ['method' => 'sms']);
        $a = $this->makeUser();
        UserClubMembership::create(['user_id' => $a->id, 'club_level_id' => $gold->id]);
        $this->makeUser();
        $this->assertSame(1, app(GuestInvitations::class)->synchronize());
        $this->assertSame(0, app(GuestInvitations::class)->synchronize());
        $this->assertSame(1, $automatic->invitations()->whereNotNull('launched_at')->count());
        $this->assertSame(0, $manual->invitations()->count());
        $b = $this->makeUser();
        UserClubMembership::create(['user_id' => $b->id, 'club_level_id' => $gold->id]);
        $this->assertSame(1, app(GuestInvitations::class)->synchronize());
        $this->assertSame(2, Message::where('kind', 'notice_invitation')->count());
        $this->actingAs($b)->post(route('rsvp.event.join', $manual))->assertForbidden();
    }

    public function test_combined_sms_and_digital_invitation_schedules_one_sms(): void
    {
        [$e] = $this->fixture(['catalog_url' => 'https://example.test/catalog']);
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => ['sms', 'digital']]);
        $this->assertSame(1, $i->messages()->where('channel', 'sms')->count());
        $this->assertSame('digital_invitation', $i->messages()->where('channel', 'sms')->first()->kind);
    }

    public function test_slot_change_notifies_only_affected_reservations_and_replaces_reminder_revision(): void
    {
        $this->channel('event_changed');
        $this->channel('attendance_reminder');
        [$e, $s] = $this->fixture();
        $other = $e->slots()->create(['starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour(), 'capacity' => 100]);
        $a = $this->invitation($e);
        $b = $this->invitation($e);
        app(Reservations::class)->reserve($a, $s->id, 0);
        app(Reservations::class)->reserve($b, $other->id, 0);
        $payload = ['starts_at' => $s->starts_at->addHours(2)->format('Y-m-d\\TH:i'), 'ends_at' => $s->ends_at->addHours(2)->format('Y-m-d\\TH:i'), 'capacity' => 100, 'enabled' => 1, 'club_level_ids' => [], 'notify_affected' => 1];
        $this->put(route('rsvp.admin.slots.update', [$e, $s]), $payload)->assertSessionHasNoErrors();
        $this->assertSame(2, $a->fresh()->reservation_revision);
        $this->assertSame(1, $b->fresh()->reservation_revision);
        $this->assertSame([$a->id], Message::where('kind', 'event_changed')->pluck('invitation_id')->all());
        $this->assertSame(1, $s->fresh()->reserved);
        $this->assertSame(1, $e->audits()->where('action', 'slot_updated')->count());
    }

    public function test_cancelled_event_notifies_its_invitees_and_invalidates_pending_reminders(): void
    {
        $this->channel('event_cancelled');
        $this->channel('attendance_reminder');
        [$e, $s] = $this->fixture();
        $i = $this->invitation($e, extra: ['launched_at' => now()]);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $this->put(route('rsvp.admin.update', $e), ['title' => $e->title, 'venue' => $e->venue, 'status' => 'cancelled', 'max_companions' => 2, 'early_minutes' => 30, 'late_minutes' => 15])->assertSessionHasNoErrors();
        $m = $i->messages()->where('kind', 'event_cancelled')->firstOrFail();
        $this->assertSame(0, $i->messages()->where('kind', 'attendance_reminder')->where('status', 'queued')->count());
        $this->send($m);
        $this->assertSame('sent', $m->fresh()->status);
    }

    public function test_report_only_role_can_read_shared_workspace_and_history_but_cannot_send(): void
    {
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        $reader = $this->makeUser();
        $reader->role->permissions()->sync(Permission::where('name', 'rsvp.report')->pluck('id'));
        $this->actingAs($reader->fresh('role.permissions'));
        $this->get(route('rsvp.admin.event.guests', ['event' => $e, 'view' => 'attendance']))->assertOk()->assertDontSee('name="confirmed"', false);
        $this->get(route('rsvp.admin.invitation.history', [$e, $i]))->assertForbidden();
        $reader->role->permissions()->attach(Permission::where('name', 'activity.logs.view')->value('id'));
        $this->actingAs($reader->fresh('role.permissions'));
        $this->get(route('rsvp.admin.invitation.history', [$e, $i]))->assertOk()->assertSee(__('cheft-rsvp::ui.lifecycle_timeline'));
        $this->post(route('rsvp.admin.notifications.store', $e), ['kind' => 'response_reminder', 'request_key' => (string) Str::uuid(), 'confirmed' => 1])->assertForbidden();
        $this->post(route('rsvp.admin.event.guests.store', $e), ['guest_ids' => [$reader->id]])->assertForbidden();
        $this->get(route('rsvp.admin.index'))->assertOk()->assertDontSee('data-ui-dialog-open="rsvp-event-new"', false);
    }

    public function test_settings_store_hour_delay_next_to_module_pattern_and_validate_bounds(): void
    {
        $payload = ['channels' => []];
        foreach (app(SmsRegistry::class)->channels() as $id => $definition) {
            $payload['channels'][$id] = ['enabled' => $definition['required'] ? 1 : 0, 'provider' => 'smsir'];
        }
        $payload['channels']['rsvp_response_reminder']['enabled'] = 1;
        $payload['channels']['rsvp_response_reminder']['timing'] = ['delay_hours' => '42', 'quiet_start' => '21', 'quiet_end' => '9', 'cooldown_minutes' => '60', 'daily_limit' => '2'];
        $this->put(route('panel.settings.sms.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(42, app(SmsSettings::class)->timing('rsvp_response_reminder')['delay_hours']);
        $this->assertSame(42, SmsChannel::where('name', 'rsvp_response_reminder')->firstOrFail()->timing['delay_hours']);
        $this->get('/panel/settings?tab=sms')->assertOk()->assertSee('name="channels[rsvp_response_reminder][timing][delay_hours]"', false)->assertSee('value="42"', false);
        $payload['channels']['rsvp_response_reminder']['timing']['quiet_start'] = 24;
        $this->put(route('panel.settings.sms.update'), $payload)->assertSessionHasErrors('channels.rsvp_response_reminder.timing.quiet_start');
    }

    public function test_private_catalog_requires_eligible_owner_and_public_catalog_stays_public(): void
    {
        [$e] = $this->fixture(['catalog_private' => true, 'catalog_url' => 'https://example.test/catalog', 'restrict_club_levels' => true]);
        $level = ClubLevel::factory()->create(['is_active' => true]);
        $e->clubLevels()->attach($level->id, ['method' => 'sms']);
        $user = $this->makeUser();
        $this->invitation($e, $user);
        $this->actingAs($user)->get(route('rsvp.guest.catalog', $e))->assertForbidden();
        UserClubMembership::create(['user_id' => $user->id, 'club_level_id' => $level->id]);
        $this->get(route('rsvp.guest.catalog', $e))->assertRedirect('https://example.test/catalog');
        $e->update(['catalog_private' => false]);
        auth()->logout();
        $this->get(route('rsvp.guest.catalog', $e))->assertRedirect('https://example.test/catalog');
    }

    public function test_checkout_return_is_local_encrypted_and_only_shown_on_owned_paid_result(): void
    {
        Setting::updateOrCreate(['group' => 'club_payments', 'key' => 'enabled'], ['value' => '1']);
        [$e] = $this->fixture();
        $user = $this->makeUser();
        $this->actingAs($user);
        $this->get(route('panel.club.checkout', ['return_to' => '//evil.example/path']))->assertStatus(422);
        $return = route('rsvp.event.show', $e, false);
        $order = PaymentOrder::factory()->create(['user_id' => $user->id, 'status' => 'paid', 'return_to' => $return]);
        $this->assertNotSame($return, DB::table('payment_orders')->where('id', $order->id)->value('return_to'));
        $this->assertArrayNotHasKey('return_to', $order->toArray());
        $this->get(route('panel.payments.result', $order->public_id))->assertOk()->assertSee('href="'.$return.'"', false);
        $other = $this->makeUser();
        $this->actingAs($other)->get(route('panel.payments.result', $order->public_id))->assertNotFound();
    }

    public function test_provider_timeout_is_uncertain_and_duplicate_worker_does_not_retry(): void
    {
        $this->channel('notice_invitation');
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $m = $i->messages()->first();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('fixture timeout');
        });
        $this->send($m, true);
        $this->send($m, true);
        $this->assertSame(1, $calls);
        $this->assertSame('uncertain', $m->fresh()->status);
        $this->assertSame('uncertain', $m->fresh()->smsLog->status);
        $this->post(route('panel.sms.logs.resend', $m->fresh()->sms_log_id))->assertStatus(422);
    }

    public function test_operator_assignment_window_and_revocation_are_enforced_before_admission(): void
    {
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_window'], ['value' => '1']);
        [$e, $s] = $this->fixture();
        $i = $this->invitation($e);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $operator = $this->makeUser();
        $operator->role->permissions()->sync(Permission::whereIn('name', ['rsvp.checkin', 'profile.access'])->pluck('id'));
        $other = $this->makeUser();
        $e->operators()->attach($other->id);
        $this->actingAs($operator->fresh('role.permissions'));
        $payload = ['identifier' => $i->code];
        $this->post(route('rsvp.reception.lookup', $e), $payload)->assertForbidden();
        $e->operators()->sync([$operator->id]);
        $this->post(route('rsvp.reception.lookup', $e), $payload)->assertRedirect(route('rsvp.reception.exception', $e));
        $this->assertDatabaseCount('rsvp_challenges', 0);
        $this->travelTo($s->starts_at);
        $this->post(route('rsvp.reception.lookup', $e), $payload)->assertSessionHasNoErrors();
        $challenge = Challenge::firstOrFail();
        $code = $this->sent[0]['values']['code'];
        $this->assertSame('rsvp_reception_otp', $this->sent[0]['kind']);
        $this->post(route('rsvp.reception.verify', $e), ['challenge' => $challenge->id, 'code' => '000001'])->assertSessionHasErrors('rsvp');
        $this->post(route('rsvp.reception.verify', $e), ['challenge' => $challenge->id, 'code' => $code])->assertSessionHasNoErrors();
        $this->assertSame(1, $i->audits()->where('action', 'otp_verified')->count());
        foreach ($i->audits as $audit) {
            $this->assertArrayNotHasKey('code', $audit->data ?? []);
            $this->assertNotContains($code, array_values($audit->data ?? []));
        }
        $e->operators()->sync([$other->id]);
        $this->post(route('rsvp.reception.checkin', [$e, $i]), ['companions' => 0])->assertForbidden();
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_invitation_without_successful_initial_send_is_not_an_unanswered_followup_target(): void
    {
        $this->channel('response_reminder');
        [$e] = $this->fixture();
        $i = $this->invitation($e, extra: ['launched_at' => now()]);
        $m = $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'queued']);
        $this->assertSame(0, app(Notifications::class)->preview($e)['response_reminder']);
        $m->update(['status' => 'undelivered', 'sent_at' => now()]);
        $this->assertSame(0, app(Notifications::class)->preview($e)['response_reminder']);
        $m->update(['status' => 'accepted']);
        $this->assertSame(1, app(Notifications::class)->preview($e)['response_reminder']);
    }

    public function test_automatic_selection_requires_explicit_levels_and_cannot_be_started_by_reporter(): void
    {
        [$e] = $this->fixture();
        $payload = ['invitation_mode' => 'automatic', 'restrict_club_levels' => 0, 'default_invitation_methods' => ['sms']];
        $this->put(route('rsvp.admin.invitation.plan.save', $e), $payload)->assertSessionHasErrors('rsvp');
        $this->assertSame('manual', $e->fresh()->invitation_mode);
        $reader = $this->makeUser();
        $reader->role->permissions()->sync(Permission::where('name', 'rsvp.report')->pluck('id'));
        $this->actingAs($reader->fresh('role.permissions'))->put(route('rsvp.admin.invitation.plan.save', $e), $payload)->assertForbidden();
    }

    public function test_core_integration_has_no_direct_module_imports_or_route_special_cases(): void
    {
        foreach ([
            'app/Http/Controllers/Panel/SmsLogController.php', 'app/Sms/QueuedSmsPreview.php',
            'resources/views/panel/dashboard.blade.php', 'resources/views/panel/sms/logs.blade.php',
            'config/panel_preview.php', 'app/Http/Middleware/NormalizePanelPreview.php',
        ] as $path) {
            $source = file_get_contents(base_path($path));
            $this->assertStringNotContainsString('CheftRsvp', $source);
            $this->assertStringNotContainsString('rsvp-', $source);
            $this->assertStringNotContainsString('rsvp.', $source);
        }
    }

    public function test_delivery_poll_updates_do_not_consume_todays_followup_cap(): void
    {
        $this->channel('response_reminder', ['daily_limit' => 1, 'cooldown_minutes' => 60]);
        [$e] = $this->fixture();
        $i = $this->invitation($e, extra: ['launched_at' => now()->subDays(2)]);
        $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'sent', 'sent_at' => now()->subDays(2)]);
        $i->messages()->create(['kind' => 'response_reminder', 'status' => 'delivered', 'sent_at' => now()->subDay(), 'updated_at' => now()]);
        app(Notifications::class)->manual($e, 'response_reminder', (string) Str::uuid(), now());
        $m = $i->messages()->where('kind', 'response_reminder')->first();
        $this->send($m);
        $this->assertSame('sent', $m->fresh()->status);
    }

    public function test_change_and_cancellation_messages_are_visible_in_guest_and_lifecycle_views(): void
    {
        [$e, $s] = $this->fixture();
        $i = $this->invitation($e);
        app(Reservations::class)->reserve($i, $s->id, 0);
        $this->get(route('rsvp.admin.invitation.history', [$e, $i]))->assertOk()->assertSee(__('cheft-rsvp::ui.audit_reserved'));
        $e->update(['status' => 'cancelled']);
        $this->actingAs($i->guest)->get(route('rsvp.guest.show', $i->token))->assertOk()
            ->assertSee(__('cheft-rsvp::ui.event_cancelled_guest'))->assertDontSee('data-rsvp-card', false);
    }

    public function test_recovering_an_accepted_operation_preserves_the_original_submission_time(): void
    {
        $this->channel('notice_invitation');
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        app(InvitationDispatch::class)->launch($e, [$i->id]);
        $m = $i->messages()->first();
        Http::fake(['api.sms.ir/v1/send/verify' => Http::response(['status' => 1, 'data' => ['messageId' => 123]])]);
        $this->send($m, true);
        $original = $m->fresh()->sent_at;
        $this->travel(30)->minutes();
        $m->update(['status' => 'queued']);
        $this->send($m, true);
        Http::assertSentCount(1);
        $this->assertTrue($m->fresh()->sent_at->equalTo($original));
    }

    public function test_invitation_plan_audit_keeps_symmetric_previous_and_current_values(): void
    {
        [$e] = $this->fixture();
        $this->put(route('rsvp.admin.invitation.plan.save', $e), ['invitation_mode' => 'manual', 'restrict_club_levels' => 0,
            'default_invitation_methods' => ['sms'], 'delivery_notification_minutes' => 180])->assertSessionHasNoErrors();
        $audit = $e->audits()->where('action', 'invitation_plan_updated')->firstOrFail();
        $this->assertArrayHasKey('delivery_notification_minutes', $audit->data['previous']);
        $this->assertSame(180, $audit->data['current']['delivery_notification_minutes']);
        $this->get(route('rsvp.admin.show', $e))->assertOk()->assertSee('event-audit-'.$audit->id, false);
    }

    public function test_workspace_counts_distinguish_selection_submission_delivery_and_actual_people(): void
    {
        [$e, $s] = $this->fixture();
        $a = $this->invitation($e, extra: ['launched_at' => now()]);
        $this->invitation($e);
        $log = SmsLog::create(['operation_key' => (string) Str::uuid(), 'channel' => 'rsvp_notice_invitation', 'module' => 'rsvp', 'mobile' => $a->mobile, 'status' => 'delivered']);
        $a->messages()->create(['kind' => 'notice_invitation', 'sms_log_id' => $log->id, 'status' => 'sent', 'sent_at' => now()]);
        Checkin::create(['invitation_id' => $a->id, 'slot_id' => $s->id, 'companions' => 2, 'arrived_at' => now(), 'timing' => 'on_time']);
        $summary = app(GuestDirectory::class)->summary($e);
        $this->assertSame(2, $summary['selected']);
        $this->assertSame(1, $summary['invited']);
        $this->assertSame(1, $summary['submitted']);
        $this->assertSame(1, $summary['delivered']);
        $this->assertSame(3, $summary['actual_people']);
        foreach (range(1, 2) as $n) {
            $a->messages()->create(['kind' => 'confirmation', 'available_at' => now()->subMinutes(10)]);
        }
        $this->assertSame(2, app(GuestDirectory::class)->health($e)['pending_work']);
    }

    public function test_super_admin_queue_cancellation_is_audited_with_actor(): void
    {
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        $m = $i->messages()->create(['kind' => 'notice_invitation']);
        $payload = ['data' => ['command' => serialize(new SendMessage($m->id))]];
        DB::transaction(fn () => app(SmsSource::class)->cancelQueued($payload));
        $this->assertSame('cancelled', $m->fresh()->status);
        $audit = $i->audits()->where('action', 'message_cancelled')->firstOrFail();
        $this->assertSame(auth()->id(), (int) $audit->actor_id);
    }

    public function test_reception_otp_delivery_is_correlated_without_recording_the_code(): void
    {
        [$e] = $this->fixture();
        $i = $this->invitation($e);
        $log = SmsLog::create(['operation_key' => (string) Str::uuid(), 'channel' => 'rsvp_reception_otp', 'module' => 'rsvp', 'mobile' => $i->mobile, 'reference' => 'rsvp-invitation:'.$i->id, 'status' => 'delivered']);
        app(RecordSmsStatus::class)->handle(new SmsStatusChanged($log->id, 'delivered', 'accepted'));
        $audit = $i->audits()->where('action', 'otp_status_changed')->firstOrFail();
        $this->assertSame('delivered', $audit->data['status']);
        $this->assertSame($log->id, $audit->data['sms_log_id']);
        $this->assertArrayNotHasKey('code', $audit->data);
    }

    public function test_historical_sent_status_does_not_override_a_skipped_transport_log(): void
    {
        [$e] = $this->fixture();
        $i = $this->invitation($e, extra: ['launched_at' => now()]);
        $log = SmsLog::create(['operation_key' => (string) Str::uuid(), 'channel' => 'rsvp_notice_invitation', 'module' => 'rsvp', 'mobile' => $i->mobile, 'status' => 'skipped']);
        $i->messages()->create(['kind' => 'notice_invitation', 'status' => 'sent', 'sms_log_id' => $log->id, 'sent_at' => now()]);
        $summary = app(GuestDirectory::class)->summary($e);
        $this->assertSame(1, $summary['invited']);
        $this->assertSame(0, $summary['submitted']);
    }

    public function test_upgrade_checkout_offers_only_event_eligible_purchasable_levels(): void
    {
        Setting::updateOrCreate(['group' => 'club_payments', 'key' => 'enabled'], ['value' => '1']);
        [$e] = $this->fixture(['restrict_club_levels' => true]);
        $allowed = ClubLevel::factory()->create(['slug' => 'allowed-upgrade', 'is_active' => true, 'position' => 1]);
        $other = ClubLevel::factory()->create(['slug' => 'unrelated-upgrade', 'is_active' => true, 'position' => 2]);
        ClubLevelPlan::factory()->create(['club_level_id' => $allowed->id]);
        ClubLevelPlan::factory()->create(['club_level_id' => $other->id]);
        $e->clubLevels()->attach($allowed->id, ['method' => 'sms']);
        $user = $this->makeUser();
        $i = $this->invitation($e, $user);
        $this->actingAs($user)->get(route('rsvp.guest.show', $i->token))->assertOk()
            ->assertViewHas('upgradeParameters', fn ($params) => $params['levels'] === [$allowed->id]);
        $return = route('rsvp.guest.show', $i->token, false);
        $this->get(route('panel.club.checkout', ['levels' => [$allowed->id], 'level' => $other->id, 'return_to' => $return]))->assertOk()
            ->assertViewHas('levels', fn ($levels) => $levels->modelKeys() === [$allowed->id])
            ->assertViewHas('level', fn ($level) => $level->id === $allowed->id)
            ->assertSee('name="levels[]"', false);
    }

    public function test_read_only_workspace_default_highlights_the_attendance_view(): void
    {
        [$e] = $this->fixture();
        $reader = $this->makeUser();
        $reader->role->permissions()->sync(Permission::where('name', 'rsvp.report')->pluck('id'));
        $this->actingAs($reader->fresh('role.permissions'))->get(route('rsvp.admin.event.guests', $e))->assertOk()
            ->assertSee('view=attendance" aria-current="page"', false);
    }
}
