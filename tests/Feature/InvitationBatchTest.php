<?php

namespace Tests\Feature;

use App\Models\Role;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class InvitationBatchTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function event(): Event
    {
        return Event::create(['title' => 'Batch event', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC'])->fresh();
    }

    private function invitation(Event $event): Invitation
    {
        $user = $this->makeUser();

        return $event->invitations()->create(['guest_id' => $user->id, 'mobile' => $user->mobile, 'guest_name' => $user->displayName(), 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => Str::random(12)]);
    }

    public function test_more_than_one_thousand_pending_guests_run_in_hundreds_and_replaying_a_batch_is_safe(): void
    {
        $event = $this->event();
        for ($n = 0; $n < 1001; $n++) {
            $this->invitation($event);
        }
        $other = $this->invitation($this->event());
        $start = $this->postJson(route('rsvp.admin.invitation.batch.start', $event), ['confirmed' => true])->assertOk()->assertJsonPath('total', 1001);
        $new = $this->invitation($event);
        $payload = ['run' => $start->json('run'), 'cursor' => 0, 'confirmed' => true];
        $url = route('rsvp.admin.invitation.batch', $event);
        $first = $this->postJson($url, $payload)->assertOk()->assertJsonPath('processed', 100)->assertJsonPath('ready', 100);
        $this->assertSame(100, $event->invitations()->whereNotNull('launched_at')->count());
        $this->postJson($url, $payload)->assertExactJson($first->json());
        $payload['cursor'] = 100;
        do {
            $result = $this->postJson($url, $payload)->assertOk();
            $this->assertLessThanOrEqual(100, $result->json('processed'));
            $this->assertSame([], $result->json('failures'));
            $payload['cursor'] = $result->json('cursor');
        } while ($result->json('more'));
        $this->assertSame(1001, $event->invitations()->whereNotNull('launched_at')->count());
        $this->assertDatabaseCount('rsvp_messages', 1001);
        Queue::assertPushed(SendMessage::class, 1001);
        $this->assertNull($new->fresh()->launched_at);
        $this->assertNull($other->fresh()->launched_at);
    }

    public function test_batch_errors_are_per_guest_and_do_not_create_partial_physical_invitations(): void
    {
        $event = $this->event();
        $good = $this->invitation($event);
        $bad = $this->invitation($event);
        $empty = $this->invitation($event);
        $data = ['confirmed' => true, 'invitation_ids' => [$good->id, $bad->id, $empty->id],
            'methods' => [$good->id => ['sms'], $bad->id => ['sms', 'printed'], $empty->id => []]];
        $url = route('rsvp.admin.invitation.batch', $event);
        $this->postJson($url, $data)->assertOk()->assertJsonPath('processed', 3)->assertJsonPath('ready', 1)->assertJsonCount(2, 'failures')->assertJsonPath('failures.0.id', $bad->id);
        $this->assertNotNull($good->fresh()->launched_at);
        $this->assertNull($bad->fresh()->launched_at);
        $this->assertNull($empty->fresh()->launched_at);
        $this->assertDatabaseCount('rsvp_messages', 1);
        $this->assertDatabaseCount('dispatch_shipments', 0);
        $this->postJson($url, $data)->assertOk()->assertJsonPath('ready', 1);
        $this->assertDatabaseCount('rsvp_messages', 1);
    }

    public function test_batch_requires_confirmation_permissions_scope_and_at_most_one_hundred_ids(): void
    {
        $event = $this->event();
        $foreign = $this->invitation($this->event());
        $url = route('rsvp.admin.invitation.batch', $event);
        $this->postJson($url, ['invitation_ids' => [$foreign->id]])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->postJson($url, ['confirmed' => true, 'invitation_ids' => [$foreign->id]])->assertNotFound();
        $this->postJson($url, ['confirmed' => true, 'invitation_ids' => range(1, 101)])->assertUnprocessable()->assertJsonValidationErrors('invitation_ids');
        $this->actingAs($this->makeUser());
        $this->postJson($url, ['confirmed' => true, 'invitation_ids' => [$foreign->id]])->assertForbidden();
        $this->postJson(route('rsvp.admin.invitation.batch.start', $event), ['confirmed' => true])->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_snapshots_are_bound_to_actor_event_and_expiry_and_closed_events_cannot_send(): void
    {
        $event = $this->event();
        $this->invitation($event);
        $start = route('rsvp.admin.invitation.batch.start', $event);
        $token = $this->postJson($start, ['confirmed' => true])->assertOk()->json('run');
        $payload = ['run' => $token, 'cursor' => 0, 'confirmed' => true];
        $this->postJson(route('rsvp.admin.invitation.batch', $this->event()), $payload)->assertUnprocessable();
        $actor = auth()->user();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->postJson(route('rsvp.admin.invitation.batch', $event), $payload)->assertUnprocessable();
        $this->actingAs($actor);
        $this->postJson(route('rsvp.admin.invitation.batch', $event), $payload)->assertOk();
        $token = $this->postJson($start, ['confirmed' => true])->assertUnprocessable();
        $this->invitation($event);
        $token = $this->postJson($start, ['confirmed' => true])->assertOk()->json('run');
        Cache::forget('rsvp:dispatch:'.$token);
        $this->postJson(route('rsvp.admin.invitation.batch', $event), ['confirmed' => true, 'run' => $token, 'cursor' => 0])->assertUnprocessable();
        $token = $this->postJson($start, ['confirmed' => true])->assertOk()->json('run');
        $this->travel(121)->minutes();
        $this->postJson(route('rsvp.admin.invitation.batch', $event), ['confirmed' => true, 'run' => $token, 'cursor' => 0])->assertUnprocessable();
        $this->travelBack();
        $event->update(['status' => 'closed']);
        $this->postJson($start, ['confirmed' => true])->assertUnprocessable();
    }

    public function test_lazy_rows_are_event_scoped_relative_filterable_and_do_not_render_the_whole_page(): void
    {
        $event = $this->event();
        for ($n = 0; $n < 51; $n++) {
            $this->invitation($event);
        }
        $other = $this->invitation($this->event());
        $this->get(route('rsvp.admin.event.guests', $event))->assertOk()
            ->assertSee('data-rsvp-autoload', false)->assertSee('data-rsvp-launch', false)
            ->assertViewHas('candidates', fn ($candidates) => str_starts_with($candidates->path(), '/panel/rsvp/'))
            ->assertDontSee(__('ui.page', ['current' => 1, 'last' => 2]));
        $result = $this->getJson(route('rsvp.admin.event.guests', [$event, 'guests_fragment' => 1, 'state' => 'pending']))->assertOk()->assertJsonPath('total', 51);
        $this->assertStringStartsWith('/panel/rsvp/', $result->json('next'));
        $this->assertStringContainsString('state=pending', $result->json('next'));
        $this->assertStringNotContainsString('rsvp-guest-picker', $result->json('rows'));
        $last = $this->getJson($result->json('next').'&guests_fragment=1')->assertOk()->assertJsonPath('next', null);
        $this->assertSame(1, substr_count($last->json('rows'), 'data-rsvp-invitation-id'));
        $this->assertStringNotContainsString('data-rsvp-invitation-id="'.$other->id.'"', $last->json('rows'));
        Queue::assertNothingPushed();
    }

    public function test_redirected_guest_errors_cannot_leak_into_sms_logs_even_with_a_forged_error_bag(): void
    {
        $event = $this->event();
        $response = $this->from(route('panel.sms.logs'))->post(route('rsvp.admin.invitation.launch', $event), ['_error_bag' => 'default', 'confirmed' => true, 'all_pending' => true]);
        $response->assertSessionHasErrors('rsvp', null, 'rsvpGuests');
        $this->assertTrue(session('errors')->getBag('default')->isEmpty());
        $this->get(route('panel.sms.logs'))->assertOk()->assertDontSee(__('cheft-rsvp::ui.select_recipients'));
        $this->postJson(route('rsvp.admin.invitation.batch', $event), ['confirmed' => true])->assertUnprocessable();
        $this->assertTrue(session('errors') === null || session('errors')->getBag('default')->isEmpty());
    }
}
