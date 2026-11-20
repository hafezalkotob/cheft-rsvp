<?php

namespace Tests\Feature;

use App\Models\SmsAttempt;
use App\Models\SmsChannel;
use App\Models\SmsLog;
use App\Services\OtpService;
use App\Sms\SmsManager;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class cheftrsvpPishgamRayanSmsTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private const TOKEN = 'test-pishgam-token';

    private const MOBILE = '+989121234567';

    private const SEND = 'smsapi.pishgamrayan.com/Messages/SendOtp';

    private const DELIVERY = 'smsapi.pishgamrayan.com/Messages/GetDelivery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        Http::preventStrayRequests();
        config([
            'sms.providers.pishgamrayan' => ['api_key' => self::TOKEN, 'line_number' => '50003123'],
            'sms.messages.otp.provider' => 'pishgamrayan',
            'sms.messages.otp.patterns.pishgamrayan' => ['id' => '1025', 'parameters' => ['code' => '0']],
        ]);
    }

    private function send(): void
    {
        app(SmsManager::class)->send('otp', self::MOBILE, ['code' => '654321'], ['operation_key' => 'pishgam-otp']);
    }

    public function test_login_and_reception_otp_use_independently_configured_pishgam_templates(): void
    {
        Http::fake([self::SEND => Http::response(['statusCode' => 32, 'messageId' => 9611])]);
        app(OtpService::class)->request(self::MOBILE);
        $code = Http::recorded()->first()[0]['parameters'][0];
        $guest = app(OtpService::class)->verify(self::MOBILE, $code);
        $event = Event::create(['title' => 'Pishgam event', 'venue' => 'Hall', 'status' => 'published']);
        $invitation = $event->invitations()->create(['guest_id' => $guest->id, 'guest_name' => $guest->displayName(),
            'mobile' => $guest->mobile, 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'PISHGAM', 'response' => 'pending']);
        SmsChannel::create(['name' => 'rsvp_reception_otp', 'enabled' => true, 'provider' => 'pishgamrayan',
            'patterns' => ['pishgamrayan' => ['id' => '2048', 'parameters' => ['code' => '0']]]]);
        app(CheftSms::class)->sendReception($invitation, '123456', (string) Str::uuid());
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['otpId'] === 2048 && $r['parameters'] === ['123456']);
        $this->assertSame('1025', SmsAttempt::oldest('id')->firstOrFail()->pattern);
        $this->assertSame('2048', SmsAttempt::latest('id')->firstOrFail()->pattern);
        $this->assertSame(2, SmsLog::where('provider', 'pishgamrayan')->where('status', 'accepted')->count());
    }

    public static function submissionFailures(): array
    {
        return [
            'rejected template' => [['statusCode' => 31], false],
            'unapproved token' => [['statusCode' => 34], false],
            'missing status' => [['messageId' => 9611], true],
            'boolean status' => [['statusCode' => true, 'messageId' => 9611], true],
            'float status' => [['statusCode' => 32.5, 'messageId' => 9611], true],
            'unrecognized status' => [['statusCode' => 999, 'messageId' => 9611], true],
            'wrong method success' => [['statusCode' => 1, 'messageId' => 9611], true],
            'missing receipt' => [['statusCode' => 32], true],
            'boolean receipt' => [['statusCode' => 32, 'messageId' => true], true],
            'blacklist exclusion' => [['statusCode' => 32, 'messageId' => 9611, 'blackListCount' => 1], false],
            'invalid recipient' => [['statusCode' => 32, 'messageId' => 9611, 'invalidInputs' => [['recipientNumber' => '989121234567', 'messageBody' => 'private']]], false],
            'unrelated invalid recipient' => [['statusCode' => 32, 'messageId' => 9611, 'invalidInputs' => [['recipientNumber' => '989131234567']]], true],
            'malformed exclusions' => [['statusCode' => 32, 'messageId' => 9611, 'invalidInputs' => 'bad'], true],
        ];
    }

    public static function deliveryStates(): array
    {
        return [[1, 'delivered'], ['1', 'delivered'], [2, 'undelivered'], [14, 'undelivered'], [15, 'undelivered'],
            [18, 'undelivered'], [26, 'undelivered'], [3, 'accepted'], [35, 'accepted'], [0, 'unknown'],
            [34, 'unknown'], [999, 'unknown'], [true, 'unknown'], [1.5, 'unknown'], [null, 'unknown']];
    }
}
