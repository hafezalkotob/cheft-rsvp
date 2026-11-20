<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SmsChannel;
use App\Sms\SmsManager;
use App\Sms\SmsRegistry;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class cheftrsvpSmsSystemTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        app(SmsRegistry::class)->channel('test_signature', 'test_module', 'sms.login_otp', ['code'], true);
        app(SmsRegistry::class)->channel('test_submitted', 'test_module', 'sms.login_otp', ['tracking'], false, ['test_module', 'submitted']);
        Http::preventStrayRequests();
        config([
            'sms.providers.smsir.api_key' => 'private-smsir-key',
            'sms.providers.iranpayamak.api_key' => 'private-iran-key',
            'sms.providers.iranpayamak.line_number' => '90008361',
            'sms.messages.otp.provider' => 'smsir',
            'sms.messages.otp.patterns.smsir.id' => '123456',
            'sms.messages.otp.patterns.smsir.parameters.code' => 'CODE',
        ]);
    }

    private function useIran(): void
    {
        SmsChannel::create(['name' => 'otp', 'enabled' => true, 'provider' => 'iranpayamak', 'patterns' => [
            'iranpayamak' => ['id' => 'pattern-code', 'parameters' => ['code' => 'otp']],
        ]]);
    }

    private function send(array $context = []): void
    {
        app(SmsManager::class)->send('otp', '+989121234567', ['code' => '654321'], $context);
    }

    private function settingsInput(): array
    {
        $data = ['providers' => [], 'channels' => []];
        foreach (app(SmsRegistry::class)->providers() as $id => $p) {
            // Provider activation is managed in Integrations.
        }
        foreach (app(SmsRegistry::class)->channels() as $id => $channel) {
            $data['channels'][$id] = ['enabled' => (int) $channel['required'], 'provider' => 'smsir', 'patterns' => []];
            foreach (app(SmsRegistry::class)->providers() as $provider => $p) {
                $mapping = [];
                foreach ($channel['variables'] as $position => $v) {
                    $mapping[$v] = $provider === 'pishgamrayan' ? (string) $position : strtoupper($v);
                }
                $data['channels'][$id]['patterns'][$provider] = ['id' => $provider === 'iranpayamak' ? 'pattern-code' : '123456', 'parameters' => $mapping];
            }
        }

        return $data;
    }

    public function test_rsvp_pattern_guides_are_specific_and_otp_keeps_its_code_field(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN))
            ->get(route('panel.settings.index', ['tab' => 'sms']))
            ->assertOk()
            ->assertSee('css/sms-settings.css', false)
            ->assertDontSee('<code dir="ltr">%', false)
            ->assertSee('channels[otp][patterns][smsir][parameters][code]', false)
            ->assertDontSee('channels[otp][patterns][smsir][template]', false)
            ->assertSee('channels[rsvp_confirmation][patterns][smsir][template]', false)
            ->assertDontSee('channels[rsvp_confirmation][patterns][smsir][parameters][code]', false)
            ->assertSee('<code dir="ltr">first_name</code>', false)
            ->assertSee('<code dir="ltr">salutation</code>', false)
            ->assertDontSee('<code dir="ltr">event_description</code>', false)
            ->assertSee('<code dir="ltr">slot_start</code>', false)
            ->assertSee('<code dir="ltr">full_catalog_link</code>', false)
            ->assertSee('<code dir="ltr">slug_catalog_link</code>', false)
            ->assertSee('<code dir="ltr">full_link</code>', false)
            ->assertSee('<code dir="ltr">slug_link</code>', false)
            ->assertSee('<code dir="ltr">acceptance_code</code>', false)
            ->assertDontSee('<code dir="ltr">catalog</code>', false)
            ->assertDontSee('<code dir="ltr">link</code>', false)
            ->assertDontSee('<code dir="ltr">code</code>', false)
            ->assertDontSee('<code dir="ltr">login_url</code>', false)
            ->assertSee('<code dir="ltr">delivered_at</code>', false);
    }

    public function test_rsvp_job_supplies_event_and_guest_data_for_the_selected_pattern(): void
    {
        $guest = $this->makeUser(attributes: ['first_name' => 'پارسا']);
        $event = Event::create(['title' => 'Auction', 'venue' => 'Hall A', 'status' => 'published']);
        $invitation = $event->invitations()->create([
            'guest_id' => $guest->id, 'mobile' => $guest->mobile, 'guest_name' => 'Guest',
            'token' => Str::random(32), 'card_token' => Str::random(64), 'code' => 'RSVP123',
        ]);
        $message = $invitation->messages()->create(['kind' => 'notice_invitation']);
        SmsChannel::create(['name' => 'rsvp_notice_invitation', 'enabled' => true, 'provider' => 'smsir', 'patterns' => [
            'smsir' => ['id' => '123456', 'template' => '%guest_name%: #EVENT# at %venue% for #FIRST_NAME#'],
        ]]);
        Http::fake(['api.sms.ir/v1/send/verify' => Http::response(['status' => 1, 'data' => ['messageId' => 89545112]])]);

        (new SendMessage($message->id))->handle(app(CheftSms::class));

        $this->assertSame('accepted', $message->fresh()->status);
        Http::assertSent(fn ($request) => $request['parameters'] === [
            ['name' => 'GUEST_NAME', 'value' => 'Guest'],
            ['name' => 'EVENT', 'value' => 'Auction'],
            ['name' => 'VENUE', 'value' => 'Hall A'],
            ['name' => 'FIRST_NAME', 'value' => 'پارسا'],
        ]);
    }

    public function test_confirmation_sends_the_card_code_and_both_link_forms_and_keeps_legacy_patterns_working(): void
    {
        $guest = $this->makeUser();
        $event = Event::create(['title' => 'Auction', 'venue' => 'Hall A', 'status' => 'published']);
        $token = Str::random(12);
        $invitation = $event->invitations()->create([
            'guest_id' => $guest->id, 'mobile' => $guest->mobile, 'guest_name' => 'Guest',
            'token' => $token, 'card_token' => Str::random(64), 'code' => 'RSVP123', 'response' => 'confirmed',
        ]);
        $url = route('rsvp.guest.show', $token);
        $channel = SmsChannel::create(['name' => 'rsvp_confirmation', 'enabled' => true, 'provider' => 'iranpayamak', 'patterns' => [
            'iranpayamak' => ['id' => 'new-pattern', 'template' => '%acceptance_code% %full_link% %slug_link%'],
        ]]);
        Http::fake(['api.iranpayamak.com/ws/v1/sms/pattern' => Http::response(['status' => 'success', 'data' => ['id' => 51]])]);

        $message = $invitation->messages()->create(['kind' => 'confirmation']);
        (new SendMessage($message->id))->handle(app(CheftSms::class));

        $this->assertSame('accepted', $message->fresh()->status);
        Http::assertSent(fn ($request) => (array) $request['attributes'] === [
            'acceptance_code' => 'RSVP123', 'full_link' => $url, 'slug_link' => $token,
        ]);

        $channel->update(['patterns' => ['iranpayamak' => [
            'id' => 'legacy-pattern', 'parameters' => ['event' => 'event', 'link' => 'url', 'code' => 'card'],
        ]]]);
        $legacyMessage = $invitation->messages()->create(['kind' => 'confirmation']);
        (new SendMessage($legacyMessage->id))->handle(app(CheftSms::class));

        $this->assertSame('accepted', $legacyMessage->fresh()->status);
        Http::assertSent(function ($request) use ($url): bool {
            $attributes = (array) $request['attributes'];
            ksort($attributes);

            return $attributes === ['card' => 'RSVP123', 'event' => 'Auction', 'url' => $url];
        });
    }
}
