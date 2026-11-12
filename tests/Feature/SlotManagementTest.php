<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserClubMembership;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class SlotManagementTest extends TestCase
{
    use DatabaseMigrations, InteractsWithAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        Queue::fake();
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
    }

    protected function tearDown(): void
    {
        // Multi-level fixtures cannot be downgraded to the previous schema.
        // Remove test-only mappings before DatabaseMigrations rolls it back.
        if ($this->app && Schema::hasTable('rsvp_slot_club_levels')) {
            DB::table('rsvp_slot_club_levels')->delete();
        }
        parent::tearDown();
    }

    private function eventFixture(): Event
    {
        return Event::create(['title' => 'Auction sample', 'venue' => 'Venue', 'status' => 'published', 'max_companions' => 2, 'timezone' => 'UTC']);
    }

    private function level(string $slug): ClubLevel
    {
        return ClubLevel::create(['slug' => $slug, 'title_translations' => ['fa_IR' => $slug], 'is_active' => true]);
    }

    private function slotFixture(Event $event, ?ClubLevel $level = null): Slot
    {
        $slot = $event->slots()->create(['starts_at' => now()->addDays(2)->startOfMinute(), 'ends_at' => now()->addDays(2)->startOfMinute()->addHour(), 'capacity' => 10, 'enabled' => true]);
        if ($level) {
            $slot->clubLevels()->attach($level);
        }

        return $slot;
    }

    private function invite(Event $event, User $user): Invitation
    {
        return Invitation::create(['event_id' => $event->id, 'guest_id' => $user->id, 'mobile' => $user->mobile, 'guest_name' => $user->displayName(), 'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => Str::random(12)]);
    }

    private function data(Slot $slot): array
    {
        return ['starts_at' => $slot->starts_at->setTimezone(config('app.display_timezone'))->format('Y-m-d\TH:i'), 'ends_at' => $slot->ends_at->setTimezone(config('app.display_timezone'))->format('Y-m-d\TH:i'), 'capacity' => $slot->capacity, 'enabled' => 1, 'club_level_ids' => $slot->audienceIds()];
    }

    public function test_vip_is_editable_and_only_marked_slots_show_the_guest_badge(): void
    {
        $event = $this->eventFixture();
        $regular = $this->slotFixture($event);
        $this->assertFalse($regular->fresh()->is_vip);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $data = array_replace($this->data($regular), [
            'starts_at' => $regular->starts_at->addDay()->setTimezone(config('app.display_timezone'))->format('Y-m-d\TH:i'),
            'ends_at' => $regular->ends_at->addDay()->setTimezone(config('app.display_timezone'))->format('Y-m-d\TH:i'),
        ]);
        $this->post(route('rsvp.admin.slots.store', $event), $data + ['is_vip' => 'invalid'])->assertSessionHasErrors('is_vip');
        $this->post(route('rsvp.admin.slots.store', $event), $data + ['is_vip' => '1'])->assertSessionHasNoErrors();
        $vip = $event->slots()->whereKeyNot($regular->id)->firstOrFail();
        $this->assertTrue($vip->is_vip);
        $this->put(route('rsvp.admin.slots.update', [$event, $regular]), $this->data($regular) + ['is_vip' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($regular->fresh()->is_vip);
        $this->put(route('rsvp.admin.slots.update', [$event, $regular]), $this->data($regular) + ['is_vip' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($regular->fresh()->is_vip);

        $guest = $this->makeUser();
        $invitation = $this->invite($event, $guest);
        $page = $this->actingAs($guest)
            ->get(route('rsvp.guest.show', ['token' => $invitation->token, 'step' => 3]))
            ->assertOk()->assertSee($regular->label())->assertSee($vip->label());
        $this->assertSame(1, substr_count($page->getContent(), 'rsvp-vip-badge'));
    }

    public function test_guest_sees_all_and_own_level_and_forged_booking_preserves_capacity(): void
    {
        $event = $this->eventFixture();
        $gold = $this->level('gold');
        $silver = $this->level('silver');
        $user = $this->makeUser();
        UserClubMembership::create(['user_id' => $user->id, 'club_level_id' => $gold->id]);
        $all = $this->slotFixture($event);
        $mine = $this->slotFixture($event, $gold);
        $other = $this->slotFixture($event, $silver);
        $invitation = $this->invite($event, $user);
        $this->actingAs($user)->get(route('rsvp.guest.show', $invitation->token))->assertOk()
            ->assertViewHas('slots', fn ($slots) => $slots->modelKeys() === [$all->id, $mine->id]);
        app(Reservations::class)->reserve($invitation, $mine->id, 1);
        $this->post(route('rsvp.guest.reserve', $invitation->token), ['slot_id' => $other->id, 'companions' => 0])->assertSessionHasErrors('rsvp');
        $this->assertSame(2, $mine->fresh()->reserved);
        $this->assertSame(0, $other->fresh()->reserved);
        $this->assertSame($mine->id, $invitation->fresh()->slot_id);
        $this->assertTrue($mine->fresh()->has_booking_history);
    }

    public function test_no_level_or_disabled_club_cannot_bypass_specific_audience(): void
    {
        $event = $this->eventFixture();
        $gold = $this->level('gold');
        $slot = $this->slotFixture($event, $gold);
        $all = $this->slotFixture($event);
        $user = $this->makeUser();
        $this->assertEquals([$all->id], Slot::forGuest($user->id)->pluck('id')->all());
        UserClubMembership::create(['user_id' => $user->id, 'club_level_id' => $gold->id]);
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '0']);
        $this->assertEquals([$all->id], Slot::forGuest($user->id)->pluck('id')->all());
        $this->expectException(ValidationException::class);
        app(Reservations::class)->reserve($this->invite($event, $user), $slot->id, 0);
    }

    public function test_overlap_is_checked_for_same_audience_and_all_but_allows_distinct_levels(): void
    {
        $event = $this->eventFixture();
        $gold = $this->level('gold');
        $silver = $this->level('silver');
        $slot = $this->slotFixture($event, $gold);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $data = $this->data($slot);
        $this->post(route('rsvp.admin.slots.store', $event), $data)->assertSessionHasErrors('rsvp');
        $this->post(route('rsvp.admin.slots.store', $event), array_replace($data, ['club_level_ids' => [$silver->id]]))->assertSessionHasNoErrors();
        $this->post(route('rsvp.admin.slots.store', $event), array_replace($data, ['club_level_ids' => []]))->assertSessionHasErrors('rsvp');
        $this->assertDatabaseCount('rsvp_slots', 2);
        $silver->update(['is_active' => false]);
        $this->post(route('rsvp.admin.slots.store', $event), array_replace($data, ['starts_at' => now()->addDays(4)->format('Y-m-d\TH:i'), 'ends_at' => now()->addDays(4)->addHour()->format('Y-m-d\TH:i'), 'club_level_ids' => [$silver->id]]))->assertSessionHasErrors('rsvp');
    }

    public function test_only_never_booked_slot_can_be_deleted_and_history_locks_time_and_audience(): void
    {
        $event = $this->eventFixture();
        $root = $this->makeUser(Role::SUPER_ADMIN);
        $user = $this->makeUser();
        $empty = $this->slotFixture($event);
        $booked = $this->slotFixture($event, $this->level('gold'));
        UserClubMembership::create(['user_id' => $user->id, 'club_level_id' => $booked->audienceIds()[0]]);
        $i = $this->invite($event, $user);
        app(Reservations::class)->reserve($i, $booked->id, 0);
        app(Reservations::class)->cancel($i->fresh());
        $this->assertSame(0, $booked->fresh()->reserved);
        $this->actingAs($root)->delete(route('rsvp.admin.slots.destroy', [$event, $booked]))->assertSessionHasErrors('rsvp');
        $this->put(route('rsvp.admin.slots.update', [$event, $booked]), array_replace($this->data($booked), ['club_level_ids' => []]))->assertSessionHasErrors('rsvp');
        $this->delete(route('rsvp.admin.slots.destroy', [$event, $empty]))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('rsvp_slots', ['id' => $empty->id]);
        $this->assertDatabaseHas('rsvp_slots', ['id' => $booked->id]);
        $this->delete(route('rsvp.admin.slots.destroy', [$this->eventFixture(), $booked]))->assertNotFound();
        $this->actingAs($user)->delete(route('rsvp.admin.slots.destroy', [$event, $booked]))->assertForbidden();
    }

    public function test_shared_table_dialogs_event_actions_and_validation_reopen(): void
    {
        $this->level('gold');
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $url = route('rsvp.admin.show', $event);
        $this->get($url)->assertOk()->assertSee(__('cheft-rsvp::ui.manage_slots'))->assertSee($event->title)
            ->assertSee('class="ui-table"', false)->assertSee('data-ui-dialog-open="rsvp-slot-new"', false)
            ->assertSee(__('ui.actions.add'))->assertSee('href="'.route('rsvp.admin.index').'"', false)
            ->assertSee('data-ui-dialog-open="rsvp-slot-edit-'.$slot->id.'"', false)
            ->assertSee('data-ui-multi-select', false)->assertSee('name="club_level_ids[]"', false)->assertDontSee('href="'.route('rsvp.admin.edit', $event).'"', false);
        $this->get(route('rsvp.admin.index'))->assertOk()->assertSee('data-ui-dialog-open="rsvp-event-edit-'.$event->id.'"', false);
        $this->from($url)->post(route('rsvp.admin.slots.store', $event), ['_slot_form' => 'new', 'capacity' => 0])->assertSessionHasErrors(['capacity']);
        $this->get($url)->assertOk()->assertSee('data-rsvp-slot-reopen="new"', false);
    }

    public function test_club_level_used_by_a_slot_cannot_be_deleted_even_without_memberships(): void
    {
        $level = $this->level('protected-level');
        $this->slotFixture($this->eventFixture(), $level);
        $this->expectException(ValidationException::class);
        $level->delete();
    }

    public function test_migration_preserves_cancelled_booking_history(): void
    {
        $event = $this->eventFixture();
        $slot = $this->slotFixture($event);
        $empty = $this->slotFixture($event);
        $i = $this->invite($event, $this->makeUser());
        app(Reservations::class)->reserve($i, $slot->id, 0);
        app(Reservations::class)->cancel($i->fresh());
        $migration = require __DIR__.'/../../database/migrations/2026_10_31_000001_add_slot_club_audience.php';
        $multi = require __DIR__.'/../../database/migrations/2026_10_31_100000_support_multiple_slot_club_levels.php';
        $multi->down();
        $migration->down();
        $migration->up();
        $multi->up();
        $this->assertTrue($slot->fresh()->has_booking_history);
        $this->assertFalse($empty->fresh()->has_booking_history);
    }

    public function test_multiple_levels_are_saved_and_each_level_can_view_and_reserve_the_slot(): void
    {
        $event = $this->eventFixture();
        $gold = $this->level('gold');
        $silver = $this->level('silver');
        $bronze = $this->level('bronze');
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $template = $this->slotFixture($event);
        $data = $this->data($template);
        $template->delete();
        $this->post(route('rsvp.admin.slots.store', $event), [...$data, 'club_level_ids' => [$gold->id, $silver->id]])->assertSessionHasNoErrors();
        $slot = $event->slots()->firstOrFail();
        $this->assertSame([$gold->id, $silver->id], $slot->audienceIds());
        foreach ([$gold, $silver] as $level) {
            $user = $this->makeUser();
            UserClubMembership::create(['user_id' => $user->id, 'club_level_id' => $level->id]);
            $this->assertTrue(Slot::forGuest($user->id)->whereKey($slot->id)->exists());
            app(Reservations::class)->reserve($this->invite($event, $user), $slot->id, 0);
        }
        $this->assertSame(2, $slot->fresh()->reserved);
        $outsider = $this->makeUser();
        UserClubMembership::create(['user_id' => $outsider->id, 'club_level_id' => $bronze->id]);
        $this->assertFalse(Slot::forGuest($outsider->id)->whereKey($slot->id)->exists());
        $this->expectException(ValidationException::class);
        app(Reservations::class)->reserve($this->invite($event, $outsider), $slot->id, 0);
    }

    public function test_overlapping_sets_and_booked_audience_changes_are_rejected(): void
    {
        $event = $this->eventFixture();
        $gold = $this->level('gold');
        $silver = $this->level('silver');
        $slot = $this->slotFixture($event, $gold);
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->post(route('rsvp.admin.slots.store', $event), [...$this->data($slot), 'club_level_ids' => [$gold->id, $silver->id]])->assertSessionHasErrors('rsvp');
        $this->put(route('rsvp.admin.slots.update', [$event, $slot]), [...$this->data($slot), 'club_level_ids' => [$gold->id, $silver->id]])->assertSessionHasNoErrors();
        $slot->update(['has_booking_history' => true]);
        $this->put(route('rsvp.admin.slots.update', [$event, $slot]), [...$this->data($slot), 'club_level_ids' => [$gold->id]])->assertSessionHasErrors('rsvp');
        $this->assertSame([$gold->id, $silver->id], $slot->audienceIds());
    }

    public function test_multi_level_migration_preserves_single_audiences_and_refuses_lossy_rollback(): void
    {
        $event = $this->eventFixture();
        $gold = $this->level('gold');
        $silver = $this->level('silver');
        $slot = $this->slotFixture($event, $gold);
        $migration = require __DIR__.'/../../database/migrations/2026_10_31_100000_support_multiple_slot_club_levels.php';
        $migration->down();
        $this->assertSame($gold->id, (int) DB::table('rsvp_slots')->where('id', $slot->id)->value('club_level_id'));
        $migration->up();
        $this->assertSame([$gold->id], $slot->audienceIds());
        $slot->clubLevels()->attach($silver);
        try {
            $migration->down();
            $this->fail('Rollback must not discard additional audiences.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Multiple club levels', $error->getMessage());
        }
        $this->assertSame([$gold->id, $silver->id], $slot->audienceIds());
    }
}
