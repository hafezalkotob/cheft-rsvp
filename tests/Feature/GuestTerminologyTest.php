<?php

namespace Tests\Feature;

use App\Models\Role;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class GuestTerminologyTest extends TestCase
{
    use DatabaseMigrations, InteractsWithAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        Queue::fake();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
    }

    private function event(): Event
    {
        return Event::create(['title' => 'Auction', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC']);
    }

    public function test_event_actions_follow_the_requested_order_and_guest_route(): void
    {
        $event = $this->event();
        $html = $this->get(route('rsvp.admin.index'))->assertOk()->assertSee('میهمانان')->assertSee('بازه‌های زمانی')->assertDontSee('مدیریت کاربران')->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $actions = (new \DOMXPath($document))->query('//tbody/tr[1]/td[last()]//*[self::a or self::button]');
        $this->assertSame(5, $actions->length);
        $this->assertSame('rsvp-event-edit-'.$event->id, $actions->item(0)->getAttribute('data-ui-dialog-open'));
        $this->assertSame(route('rsvp.admin.show', $event), $actions->item(1)->getAttribute('href'));
        $this->assertSame(route('rsvp.admin.operators.index', $event), $actions->item(2)->getAttribute('href'));
        $this->assertSame(route('rsvp.admin.event.guests', $event), $actions->item(3)->getAttribute('href'));
        $this->assertSame(route('rsvp.reception.index', $event), $actions->item(4)->getAttribute('href'));
        $this->get(route('rsvp.admin.event.guests', $event))->assertOk()->assertSee(route('rsvp.admin.event.guests', ['event' => $event, 'view' => 'attendance']), false);
        $this->assertSame(url('/panel/rsvp/events/'.$event->id.'/guests'), route('rsvp.admin.event.guests', $event));
        $this->get('/panel/rsvp/events/'.$event->id.'/users')->assertNotFound();
    }

    public function test_guest_selection_uses_guest_payload_and_existing_core_accounts(): void
    {
        $event = $this->event();
        $guest = $this->makeUser();
        $url = route('rsvp.admin.event.guests', $event);
        $this->get($url)->assertOk()->assertSee('name="guest_ids[]"', false)->assertSee('guest-picker.js')->assertDontSee('user-picker.js');
        $this->post(route('rsvp.admin.event.guests.store', $event), ['guest_ids' => [$guest->id]])->assertSessionHasNoErrors()->assertRedirect($url);
        $invitation = Invitation::firstOrFail();
        $this->assertSame($guest->id, $invitation->guest_id);
        $this->assertTrue($invitation->guest->is($guest));
        $this->assertDatabaseCount('rsvp_invitations', 1);
        $this->post(route('rsvp.admin.event.guests.store', $event), ['user_ids' => [$guest->id]])->assertSessionHasErrors('guest_ids', null, 'rsvpGuests');
        $this->actingAs($guest)->get($url)->assertForbidden();
    }

    public function test_guest_key_migration_preserves_children_and_reverses_without_data_loss(): void
    {
        $event = $this->event();
        $guest = $this->makeUser();
        $i = $event->invitations()->create(['guest_id' => $guest->id, 'guest_name' => 'Guest', 'mobile' => $guest->mobile, 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => Str::random(12)]);
        $i->guests()->create(['position' => 0, 'first_name' => 'First', 'last_name' => 'Last', 'phone' => '+989121234567']);
        $i->messages()->create(['kind' => 'notice_invitation']);
        $migration = require __DIR__.'/../../database/migrations/2026_11_01_010000_rename_invitation_guest_key.php';
        $migration->down();
        $this->assertSame($guest->id, (int) DB::table('rsvp_invitations')->where('id', $i->id)->value('user_id'));
        $this->assertFalse(Schema::hasColumn('rsvp_invitations', 'guest_id'));
        $this->assertDatabaseCount('rsvp_companions', 1);
        $this->assertDatabaseCount('rsvp_messages', 1);
        $migration->up();
        $this->assertTrue(Schema::hasColumn('rsvp_invitations', 'guest_id'));
        $this->assertFalse(Schema::hasColumn('rsvp_invitations', 'user_id'));
        $this->assertSame($guest->id, $i->fresh()->guest_id);
        $this->assertDatabaseCount('rsvp_companions', 1);
        $this->assertDatabaseCount('rsvp_messages', 1);
        $this->assertTrue(collect(Schema::getIndexes('rsvp_invitations'))->contains(fn ($index) => $index['unique'] && $index['columns'] === ['event_id', 'guest_id']));
        $this->assertTrue(collect(Schema::getForeignKeys('rsvp_invitations'))->contains(fn ($key) => $key['columns'] === ['guest_id'] && $key['foreign_table'] === 'users'));
    }
}
