<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\UserClubMembership;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class EventGuestsTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    public function test_event_selection_is_scoped_idempotent_and_does_not_send_sms(): void
    {
        $this->setUpAccess();
        Queue::fake();
        $root = $this->makeUser(Role::SUPER_ADMIN);
        $user = $this->makeUser();
        $a = Event::create(['title' => 'Event A', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $b = Event::create(['title' => 'Event B', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $this->actingAs($root)->get(route('rsvp.admin.event.guests', $a))->assertOk()->assertSee('Event A')
            ->assertSee('data-rsvp-select-all', false)->assertDontSee('data-rsvp-match-toggle', false)
            ->assertSee('rsvp-guests-toolbar', false)->assertSee('ui-filter-popover', false)
            ->assertSee('data-ui-ajax-clear', false)->assertSee(route('rsvp.admin.index'), false)
            ->assertSee(__('ui.actions.add'))
            ->assertDontSee(__('cheft-rsvp::ui.dispatch_workflow_hint'));
        $this->get(route('rsvp.admin.invitation.preview', [$a, 'state' => 'attention', 'q' => 'Guest']))
            ->assertRedirect(route('rsvp.admin.event.guests', ['event' => $a, 'q' => 'Guest', 'state' => 'attention']));
        $url = route('rsvp.admin.event.guests.store', $a);
        $this->post($url, ['event_id' => $b->id, 'guest_ids' => [$user->id]])->assertRedirect(route('rsvp.admin.event.guests', $a));
        $this->post($url, ['guest_ids' => [$user->id]])->assertSessionHasNoErrors();
        $this->assertSame(1, Invitation::where('event_id', $a->id)->where('guest_id', $user->id)->count());
        $this->assertSame(0, Invitation::where('event_id', $b->id)->count());
        $this->get(route('rsvp.admin.event.guests', $a))->assertOk()->assertViewHas('invitations', fn ($invitations) => $invitations->contains('guest_id', $user->id))->assertViewHas('candidates', fn ($guests) => ! $guests->contains('id', $user->id));
        Queue::assertNothingPushed();
        $this->actingAs($user)->get(route('rsvp.admin.event.guests', $a))->assertForbidden();
        $this->post($url, ['guest_ids' => [$root->id]])->assertForbidden();
    }

    public function test_picker_filters_by_club_level_and_search_without_filtering_existing_members(): void
    {
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
        $a = $this->makeUser(attributes: ['name' => 'Picker Alpha']);
        $b = $this->makeUser(attributes: ['name' => 'Picker Beta']);
        $level = ClubLevel::create(['slug' => 'gold', 'title_translations' => ['fa_IR' => 'گلد'], 'is_active' => true]);
        UserClubMembership::create(['user_id' => $a->id, 'club_level_id' => $level->id]);
        $event = Event::create(['title' => 'Filtered event', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $member = $this->makeUser(attributes: ['name' => 'Existing Guest']);
        $this->post(route('rsvp.admin.event.guests.store', $event), ['guest_ids' => [$member->id]])->assertSessionHasNoErrors();
        $this->get(route('rsvp.admin.event.guests', [$event, 'picker' => 1, 'club_level_id' => $level->id, 'q' => 'Picker']))->assertOk()
            ->assertSee('data-rsvp-guest-reopen', false)
            ->assertViewHas('candidates', fn ($guests) => $guests->contains('id', $a->id) && ! $guests->contains('id', $b->id))
            ->assertViewHas('invitations', fn ($invitations) => $invitations->contains('guest_id', $member->id));

        $this->get(route('rsvp.admin.event.guests', [$event, 'q' => 'Existing', 'picker' => 1, 'guest_q' => 'Picker Alpha']))
            ->assertOk()
            ->assertSee(route('rsvp.admin.invitation.launch', $event), false)
            ->assertViewHas('invitations', fn ($invitations) => $invitations->contains('guest_id', $member->id))
            ->assertViewHas('candidates', fn ($guests) => $guests->contains('id', $a->id) && ! $guests->contains('id', $b->id));
    }

    public function test_large_selection_adds_all_eligible_guests_and_never_sends_sms(): void
    {
        $this->setUpAccess();
        Queue::fake();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = Event::create(['title' => 'Bulk event', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $url = route('rsvp.admin.event.guests.store', $event);
        $ids = [];
        for ($index = 0; $index < 205; $index++) {
            $ids[] = $this->makeUser()->id;
        }

        $invalid = $this->makeUser(attributes: ['restricted_at' => now()]);
        $this->post($url, ['guest_selection' => implode(',', [...$ids, $invalid->id])])->assertSessionHasErrors([], null, 'rsvpGuests');
        $this->assertSame(0, Invitation::where('event_id', $event->id)->count());

        $this->post($url, ['guest_selection' => implode(',', $ids)])->assertSessionHasNoErrors();
        $this->post($url, ['guest_selection' => implode(',', array_slice($ids, 0, 2))])->assertSessionHasNoErrors();
        $this->assertSame($ids, Invitation::where('event_id', $event->id)->orderBy('guest_id')->pluck('guest_id')->all());
        Queue::assertNothingPushed();
    }

    public function test_large_selection_rejects_duplicates_and_more_than_the_limit(): void
    {
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $event = Event::create(['title' => 'Bulk event', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $url = route('rsvp.admin.event.guests.store', $event);
        $this->post($url, ['guest_selection' => '1,1'])->assertSessionHasErrors('guest_selection', null, 'rsvpGuests');
        $this->post($url, ['guest_selection' => implode(',', range(1, 1001))])->assertSessionHasErrors('guest_selection', null, 'rsvpGuests');
        $this->assertSame(0, Invitation::where('event_id', $event->id)->count());
    }

    public function test_all_matching_guests_are_added_in_batches_without_duplicates_or_sms(): void
    {
        $this->setUpAccess();
        Queue::fake();
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $this->actingAs($admin);
        $event = Event::create(['title' => 'Batch event', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $otherEvent = Event::create(['title' => 'Other event', 'venue' => 'Venue', 'status' => 'draft', 'timezone' => 'UTC']);
        $level = ClubLevel::create(['slug' => 'batch-gold', 'title_translations' => ['fa_IR' => 'گلد'], 'is_active' => true]);
        $excluded = $this->makeUser();
        $last = null;
        $memberships = [];
        $now = now();
        for ($index = 0; $index < 1001; $index++) {
            $last = $this->makeUser();
            $memberships[] = ['user_id' => $last->id, 'club_level_id' => $level->id, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($memberships, 200) as $chunk) {
            DB::table('user_club_memberships')->insert($chunk);
        }
        $differentNumber = $this->makeUser(attributes: ['mobile' => '+989350000001']);
        UserClubMembership::create(['user_id' => $differentNumber->id, 'club_level_id' => $level->id]);

        $url = route('rsvp.admin.event.guests.matching', $event);
        $first = $this->postJson($url, ['q' => '091210', 'club_level_id' => $level->id])
            ->assertOk()->assertJsonPath('added', 1000)->assertJsonPath('more', true);
        $run = $first->json('run');
        $this->assertIsString($run);
        $this->postJson(route('rsvp.admin.event.guests.matching', $otherEvent), ['run' => $run])->assertUnprocessable();
        $this->actingAs($excluded)->postJson($url, ['run' => $run])->assertForbidden();
        $this->actingAs($admin);
        $new = $this->makeUser();
        UserClubMembership::create(['user_id' => $new->id, 'club_level_id' => $level->id]);

        $this->postJson($url, ['run' => $run])->assertOk()->assertJsonPath('added', 1)->assertJsonPath('more', false);
        $this->postJson($url, ['run' => $run])->assertOk()->assertJsonPath('added', 0)->assertJsonPath('more', false);
        $this->assertSame(1001, Invitation::where('event_id', $event->id)->count());
        $this->assertDatabaseHas('rsvp_invitations', ['event_id' => $event->id, 'guest_id' => $last->id]);
        foreach ([$excluded, $differentNumber, $new] as $guest) {
            $this->assertDatabaseMissing('rsvp_invitations', ['event_id' => $event->id, 'guest_id' => $guest->id]);
        }
        Queue::assertNothingPushed();
    }
}
