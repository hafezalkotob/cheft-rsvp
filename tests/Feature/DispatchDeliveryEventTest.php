<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Support\DatePresenter;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftDispatch\Services\Shipments;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class DispatchDeliveryEventTest extends TestCase
{
    use DatabaseMigrations, InteractsWithAccess;

    public function test_committed_delivery_automatically_creates_scheduled_message_without_recovery_command(): void
    {
        $this->setUpAccess();
        config(['app.display_timezone' => 'Asia/Tehran']);
        Queue::fake();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $u = $this->makeUser();
        $u->postalAddresses()->create(['title' => 'Home', 'address' => 'Street', 'building_number' => '1', 'unit' => '1']);
        $e = Event::create(['title' => 'Event', 'venue' => 'Venue', 'status' => 'published', 'timezone' => 'UTC']);
        $i = $e->invitations()->create(['guest_id' => $u->id, 'mobile' => $u->mobile, 'guest_name' => 'Recipient', 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'R123']);
        app(InvitationDispatch::class)->launch($e, [$i->id], [$i->id => 'printed']);
        $s = Shipment::firstOrFail();
        app(Shipments::class)->record($s, ['status' => 'delivered', 'occurred_at' => app(DatePresenter::class)->inputValue(now()), 'request_key' => (string) Str::uuid(), 'note' => '']);
        $this->assertDatabaseCount('rsvp_messages', 1);
        $this->assertTrue(Message::firstOrFail()->available_at->gt(now()->addMinutes(119)));
    }

    public function test_existing_invitation_messages_are_backfilled_as_already_launched(): void
    {
        $this->setUpAccess();
        config(['app.display_timezone' => 'Asia/Tehran']);
        $u = $this->makeUser();
        $e = Event::create(['title' => 'Event', 'venue' => 'Venue', 'status' => 'published', 'timezone' => 'UTC']);
        $i = $e->invitations()->create(['guest_id' => $u->id, 'mobile' => $u->mobile, 'guest_name' => 'Recipient', 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'LEGACY']);
        $migration = require __DIR__.'/../../database/migrations/2026_11_01_000002_add_invitation_dispatch.php';
        $channels = require __DIR__.'/../../database/migrations/2026_11_01_200000_expand_invitation_channels.php';
        $lifecycle = require __DIR__.'/../../database/migrations/2026_11_12_230100_add_rsvp_lifecycle.php';
        $lifecycle->down();
        $channels->down();
        $migration->down();
        DB::table('rsvp_messages')->insert(['invitation_id' => $i->id, 'kind' => 'invitation', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]);
        $migration->up();
        $channels->up();
        $lifecycle->up();
        $this->assertNotNull($i->fresh()->launched_at);
        $this->assertSame('sms', $i->fresh()->invitation_method);
    }
}
