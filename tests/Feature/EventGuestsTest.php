<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\UserClubMembership;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->actingAs($root)->get(route('rsvp.admin.event.guests', $a))->assertOk()->assertSee('Event A');
        $url = route('rsvp.admin.event.guests.store', $a);
        $this->post($url, ['event_id' => $b->id, 'guest_ids' => [$user->id]])->assertRedirect(route('rsvp.admin.event.guests', $a));
        $this->post($url, ['guest_ids' => [$user->id]])->assertSessionHasNoErrors();
        $this->assertSame(1, Invitation::where('event_id', $a->id)->where('guest_id', $user->id)->count());
        $this->assertSame(0, Invitation::where('event_id', $b->id)->count());
        $this->get(route('rsvp.admin.event.guests', $a))->assertOk()->assertViewHas('guests', fn ($guests) => $guests->contains('id', $user->id))->assertViewHas('candidates', fn ($guests) => ! $guests->contains('id', $user->id));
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
        $this->get(route('rsvp.admin.event.guests', [$event, 'picker' => 1, 'club_level_id' => $level->id, 'q' => 'Picker']))->assertOk()
            ->assertSee('data-rsvp-guest-reopen', false)
            ->assertViewHas('candidates', fn ($guests) => $guests->contains('id', $a->id) && ! $guests->contains('id', $b->id))
            ->assertViewHas('guests', fn ($guests) => $guests->isEmpty());
    }
}
