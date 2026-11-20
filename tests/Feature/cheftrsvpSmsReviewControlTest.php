<?php

namespace Tests\Feature;

use App\Jobs\SendReviewedSms;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsChannel;
use App\Models\SmsLog;
use App\Services\Community\Referrals;
use App\Sms\SmsManager;
use App\Sms\SmsRegistry;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class cheftrsvpSmsReviewControlTest extends TestCase
{
    use DatabaseMigrations, InteractsWithAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        DB::table('account_storage_policies')->where('group', 'identity')->update(['mode' => 'encrypted']);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['api.sms.ir/*' => Http::response(['status' => 1, 'data' => ['messageId' => 42]])]);
        config(['sms.providers.smsir.api_key' => 'fixture', 'sms.messages.otp.provider' => 'smsir',
            'sms.messages.otp.patterns.smsir.id' => '123456', 'sms.messages.otp.patterns.smsir.parameters.code' => 'CODE']);
        Setting::updateOrCreate(['group' => 'sms', 'key' => 'manual_review'], ['value' => '1']);
        app(SmsRegistry::class)->channel('review_probe', 'core', 'sms.template_text', ['tracking']);
        SmsChannel::create(['name' => 'review_probe', 'enabled' => true, 'provider' => 'smsir',
            'patterns' => ['smsir' => ['id' => '123456', 'template' => 'Hello %tracking%']]]);
    }

    private function hold(string $key = 'review:one'): SmsLog
    {
        app(SmsManager::class)->send('review_probe', '+989121234567', ['tracking' => 'Private review text'], ['operation_key' => $key]);

        return SmsLog::where('operation_key', $key)->firstOrFail();
    }

    private function review(SmsLog $log, string $action = 'approve')
    {
        return $this->post(route('panel.sms.review.update'), ['action' => $action, 'ids' => [$log->id]]);
    }

    private function queuedReferral(): SmsLog
    {
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'referrals_enabled'], ['value' => '1']);
        SmsChannel::firstOrCreate(['name' => 'referral_invitation'], ['enabled' => true, 'provider' => 'smsir',
            'patterns' => ['smsir' => ['id' => '123456', 'template' => '%invitee_name% from %inviter_name%']]]);
        $result = app(Referrals::class)->invite(auth()->user(), $this->nextMobile(), 'Queued', 'Guest');

        return $result['invitation']->smsLog;
    }

    private function rsvpHold(): array
    {
        $event = Event::create(['title' => 'Review event', 'venue' => 'Hall', 'status' => 'published', 'response_deadline' => now()->addDays(3)]);
        $guest = $this->makeUser();
        $invitation = $event->invitations()->create(['guest_id' => $guest->id, 'guest_name' => 'Guest', 'mobile' => $guest->mobile,
            'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'FIXTURE', 'launched_at' => now()]);
        SmsChannel::create(['name' => 'rsvp_notice_invitation', 'enabled' => true, 'provider' => 'smsir',
            'patterns' => ['smsir' => ['id' => '123456', 'template' => '%event% %guest_name%']]]);
        $message = $invitation->messages()->create(['kind' => 'notice_invitation']);
        (new SendMessage($message->id))->handle(app(CheftSms::class));

        return [$event, $invitation, $message->fresh(), $message->fresh()->smsLog];
    }

    public function test_rsvp_eligibility_is_rechecked_after_approval_before_provider_submission(): void
    {
        [$event, $invitation, $message, $log] = $this->rsvpHold();
        $this->assertSame('held', $message->status);
        $this->review($log);
        $event->update(['status' => 'cancelled']);
        (new SendReviewedSms($log->id))->handle(app(SmsManager::class));
        $this->assertSame('skipped', $log->fresh()->status);
        $this->assertSame('skipped', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_released_rsvp_invitation_records_submission_and_plans_followups(): void
    {
        SmsChannel::create(['name' => 'rsvp_response_reminder', 'enabled' => true, 'provider' => 'smsir', 'patterns' => []]);
        [$event, $invitation, $message, $log] = $this->rsvpHold();
        $this->assertNull($message->sent_at);
        $this->assertSame(0, $invitation->messages()->where('kind', 'response_reminder')->count());
        $this->review($log);
        (new SendReviewedSms($log->id))->handle(app(SmsManager::class));
        $this->assertSame('accepted', $message->fresh()->status);
        $this->assertNotNull($message->fresh()->sent_at);
        $this->assertSame(1, $invitation->messages()->where('kind', 'response_reminder')->count());
        Http::assertSentCount(1);
    }
}
