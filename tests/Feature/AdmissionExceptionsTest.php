<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SmsChannel;
use App\Models\User;
use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Hafezalkotob\CheftRsvp\Services\GuestDirectory;
use Hafezalkotob\CheftRsvp\Services\VisitHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class AdmissionExceptionsTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private Event $event;

    private User $staff;

    private int $slotId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake();
        $this->staff = $this->makeUser();
        $this->event = Event::create(['title' => 'Admission cases', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'Asia/Tehran', 'max_companions' => 3, 'reception_team_managed' => true]);
        $this->event->operators()->attach($this->staff->id);
        $this->slotId = $this->event->slots()->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'capacity' => 50, 'reserved' => 2])->id;
        $this->actingAs($this->staff);
    }

    private function invite(User $guest, string $response = 'confirmed'): Invitation
    {
        return $this->event->invitations()->create(['guest_id' => $guest->id, 'guest_name' => $guest->displayName(), 'mobile' => $guest->mobile,
            'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'R'.strtoupper(bin2hex(random_bytes(6))),
            'response' => $response, 'slot_id' => $this->slotId, 'companions' => 1, 'confirmed_at' => $response === 'confirmed' ? now()->subDay() : null]);
    }

    private function firstArrival(Invitation $i): Checkin
    {
        return $i->checkin()->create(['operator_id' => $this->staff->id, 'slot_id' => $this->slotId, 'companions' => 1,
            'arrived_at' => now()->subDay(), 'timing' => 'on_time', 'verification_method' => 'sms_otp',
            'verified_at' => now()->subDay(), 'without_rsvp' => false, 'response_at_arrival' => 'confirmed']);
    }

    private function lookup(User $guest, array $extra = []): array
    {
        $this->post(route('rsvp.reception.lookup', $this->event), ['identifier' => $guest->mobile] + $extra)
            ->assertRedirect(route('rsvp.reception.exception', $this->event));
        $this->get(route('rsvp.reception.exception', $this->event))->assertOk()->assertSee($guest->displayName());

        return session()->get('rsvp.admission_review.'.$this->event->id);
    }

    private function payload(array $context, array $extra = []): array
    {
        return $extra + ['request_key' => $context['request_key'], 'reason' => 'Known guest requested another auction day',
            'identity_confirmed' => 1, 'companions' => 0, 'slot_id' => $this->slotId];
    }

    public function test_repeat_visit_preserves_first_arrival_booking_and_verification_and_is_audited(): void
    {
        $guest = $this->makeUser();
        $i = $this->invite($guest);
        $first = $this->firstArrival($i);
        $original = $first->fresh()->getRawOriginal();
        $reservation = $i->fresh()->getRawOriginal();
        $context = $this->lookup($guest);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, ['companions' => 2]))->assertRedirect(route('rsvp.reception.index', $this->event))->assertSessionHasNoErrors();
        $entry = ReceptionEntry::firstOrFail();
        $this->assertSame('repeat', $entry->kind);
        $this->assertSame($this->staff->id, (int) $entry->operator_id);
        $this->assertSame($this->slotId, (int) $entry->slot_id);
        $this->assertSame(2, (int) $entry->companions);
        $this->assertSame($original, $first->fresh()->getRawOriginal());
        $this->assertSame($reservation, $i->fresh()->getRawOriginal());
        $this->assertSame(2, (int) $this->event->slots()->sum('reserved'));
        $this->assertDatabaseCount('rsvp_checkins', 1);
        $this->assertSame(1, $i->audits()->where('action', 'reception_exception_admitted')->count());
        $this->assertSame(1, $this->event->audits()->where('action', 'reception_exception_admitted')->count());
        Http::assertNothingSent();
    }

    public function test_known_unlisted_guest_is_admitted_without_fabricating_an_invitation_or_rsvp(): void
    {
        $guest = $this->makeUser(attributes: ['name' => 'Known customer']);
        $context = $this->lookup($guest);
        $reason = 'Invited personally but omitted from the invitation list';
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, ['reason' => $reason]))->assertSessionHasNoErrors();
        $entry = ReceptionEntry::firstOrFail();
        $this->assertSame('unlisted', $entry->kind);
        $this->assertNull($entry->invitation_id);
        $this->assertTrue($entry->without_rsvp);
        $this->assertSame($reason, $entry->reason);
        $this->assertNotSame($reason, $entry->getRawOriginal('reason'));
        $this->assertNotSame($guest->mobile, $entry->getRawOriginal('mobile'));
        $this->assertDatabaseCount('rsvp_invitations', 0);
        $this->assertDatabaseCount('rsvp_checkins', 0);
        $this->assertSame(1, app(GuestDirectory::class)->summary($this->event)['present']);
        Http::assertNothingSent();
    }

    public function test_declined_or_cancelled_invitation_can_have_reasoned_arrival_without_changing_its_response(): void
    {
        foreach (['declined', 'cancelled'] as $response) {
            $guest = $this->makeUser();
            $i = $this->invite($guest, $response);
            $context = $this->lookup($guest);
            $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertSessionHasNoErrors();
            $this->assertSame($response, $i->fresh()->response);
            $this->assertSame($response, $i->checkin()->firstOrFail()->response_at_arrival);
            $this->assertSame('operator_exception', $i->checkin()->firstOrFail()->verification_method);
        }
        $this->assertSame(2, app(VisitHistory::class)->query($this->event)->count());
    }

    public function test_reason_identity_confirmation_and_correct_request_key_are_required(): void
    {
        $guest = $this->makeUser();
        $context = $this->lookup($guest);
        foreach ([['reason' => ' '], ['reason' => 'short'], ['identity_confirmed' => 0]] as $extra) {
            $field = array_key_first($extra);
            $this->from(route('rsvp.reception.exception', $this->event))->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, $extra))->assertSessionHasErrors($field);
        }
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, ['request_key' => (string) Str::uuid()]))->assertForbidden();
        $this->assertDatabaseCount('rsvp_reception_entries', 0);
    }

    public function test_duplicate_submit_and_stale_reviews_cannot_record_the_same_visit_twice(): void
    {
        $guest = $this->makeUser();
        $context = $this->lookup($guest);
        $payload = $this->payload($context);
        $this->post(route('rsvp.reception.exception.store', $this->event), $payload)->assertSessionHasNoErrors();
        $this->post(route('rsvp.reception.exception.store', $this->event), $payload)->assertForbidden();
        $this->assertDatabaseCount('rsvp_reception_entries', 1);
        $next = $this->lookup($guest);
        $i = $this->invite($guest);
        $this->firstArrival($i);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($next))->assertSessionHasErrors('rsvp');
        $this->assertDatabaseCount('rsvp_reception_entries', 1);
    }

    public function test_review_is_event_actor_assignment_and_guest_state_bound(): void
    {
        $guest = $this->makeUser();
        $context = $this->lookup($guest);
        $other = Event::create(['title' => 'Other event', 'venue' => 'Other hall', 'status' => 'published']);
        $other->operators()->attach($this->staff->id);
        $this->post(route('rsvp.reception.exception.store', $other), $this->payload($context))->assertForbidden();
        $second = $this->makeUser();
        $this->event->operators()->attach($second->id);
        $this->actingAs($second)->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertForbidden();
        $this->actingAs($this->staff);
        $guest->forceFill(['restricted_at' => now()])->save();
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertForbidden();
        $this->assertDatabaseCount('rsvp_reception_entries', 0);
    }

    public function test_revocation_expiry_closed_event_and_foreign_or_disabled_slot_block_admission(): void
    {
        $guest = $this->makeUser();
        $context = $this->lookup($guest);
        $other = Event::create(['title' => 'Other event', 'venue' => 'Other hall', 'status' => 'published']);
        $foreign = $other->slots()->create(['starts_at' => now(), 'ends_at' => now()->addHour(), 'capacity' => 10]);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, ['slot_id' => $foreign->id]))->assertSessionHasErrors('rsvp');
        $this->event->slots()->whereKey($this->slotId)->update(['enabled' => false]);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertSessionHasErrors('rsvp');
        $this->event->operators()->detach($this->staff->id);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertForbidden();
        $this->assertDatabaseCount('rsvp_reception_entries', 0);
    }

    public function test_expired_review_and_closed_event_cannot_be_admitted(): void
    {
        $guest = $this->makeUser();
        $context = $this->lookup($guest);
        $this->travel(16)->minutes();
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertForbidden();
        $context = $this->lookup($guest);
        $this->event->update(['status' => 'closed']);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertForbidden();
    }

    public function test_report_and_csv_include_all_visits_once_and_keep_distinct_people_and_visit_counts(): void
    {
        $guest = $this->makeUser();
        $this->firstArrival($this->invite($guest));
        $context = $this->lookup($guest);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, ['companions' => 2]))->assertSessionHasNoErrors();
        $unlisted = $this->makeUser();
        $context = $this->lookup($unlisted);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context, ['reason' => '=Unlisted known customer note']))->assertSessionHasNoErrors();
        $summary = app(GuestDirectory::class)->summary($this->event);
        $this->assertSame(2, $summary['present']);
        $this->assertSame(3, $summary['visit_count']);
        $this->assertSame(1, $summary['repeat_visits']);
        $this->assertSame(1, $summary['unlisted_visits']);
        $this->assertSame(6, $summary['actual_people']);
        $this->get(route('rsvp.admin.visits', $this->event))->assertForbidden();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->get(route('rsvp.admin.visits', $this->event))->assertOk()->assertViewHas('rows', fn ($rows) => count($rows) === 3)
            ->assertViewHas('stats', fn ($stats) => $stats['unique_guests'] === 2 && $stats['person_visits'] === 6);
        $this->get(route('rsvp.admin.visits', ['event' => $this->event, 'kind' => 'repeat']))->assertOk()->assertViewHas('rows', fn ($rows) => count($rows) === 1)
            ->assertViewHas('stats', fn ($stats) => $stats['unique_guests'] === 1 && $stats['person_visits'] === 3);
        $csv = $this->get(route('rsvp.admin.visits', ['event' => $this->event, 'csv' => 1]))->assertOk()->streamedContent();
        $this->assertStringContainsString('repeat', $csv);
        $this->assertStringContainsString('operator_exception', $csv);
        $this->assertStringContainsString("'=Unlisted known customer note", $csv);
    }

    public function test_explicit_manual_path_is_not_labelled_as_sms_and_does_not_duplicate_first_admission(): void
    {
        $guest = $this->makeUser();
        $i = $this->invite($guest);
        $context = $this->lookup($guest, ['manual_admission' => 1]);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('rsvp_checkins', 1);
        $this->assertSame('operator_exception', $i->checkin()->firstOrFail()->verification_method);
        $this->assertSame(1, app(VisitHistory::class)->query($this->event)->count());
        Http::assertNothingSent();
    }

    public function test_unknown_and_restricted_people_cannot_use_reasoned_admission(): void
    {
        $this->get(route('rsvp.reception.exception', $this->event))->assertForbidden();
        $this->post(route('rsvp.reception.lookup', $this->event), ['identifier' => '09129999999'])->assertSessionHasErrors('rsvp');
        $guest = $this->makeUser(attributes: ['restricted_at' => now()]);
        $this->post(route('rsvp.reception.lookup', $this->event), ['identifier' => $guest->mobile])->assertSessionHasErrors('rsvp');
        $this->assertDatabaseCount('rsvp_reception_entries', 0);
    }

    public function test_unlisted_person_can_return_again_and_snapshot_and_counts_remain_correct(): void
    {
        $guest = $this->makeUser(attributes: ['name' => 'Original customer name']);
        $context = $this->lookup($guest);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertSessionHasNoErrors();
        $first = ReceptionEntry::firstOrFail();
        $label = $first->slot_label;
        $guest->update(['name' => 'Current customer name']);
        $this->event->slots()->whereKey($this->slotId)->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
        $context = $this->lookup($guest);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertSessionHasNoErrors();
        $this->assertSame('repeat', ReceptionEntry::latest('id')->firstOrFail()->kind);
        $this->assertSame('Original customer name', $first->fresh()->guest_name);
        $this->assertSame($label, $first->fresh()->slot_label);
        $this->assertArrayNotHasKey('reason', $first->toArray());
        $summary = app(GuestDirectory::class)->summary($this->event);
        $this->assertSame(1, $summary['present']);
        $this->assertSame(2, $summary['visit_count']);
        $this->assertSame(2, app(VisitHistory::class)->query($this->event)->count());
        $this->assertDatabaseCount('rsvp_invitations', 0);
    }

    public function test_manual_admission_records_welcome_in_outbox_without_dispatching_even_with_sync_queue(): void
    {
        config(['queue.default' => 'sync']);
        SmsChannel::updateOrCreate(['name' => 'rsvp_welcome'], ['enabled' => true, 'provider' => 'smsir', 'patterns' => []]);
        $guest = $this->makeUser();
        $i = $this->invite($guest);
        $context = $this->lookup($guest, ['manual_admission' => 1]);
        $this->post(route('rsvp.reception.exception.store', $this->event), $this->payload($context))->assertSessionHasNoErrors();
        $this->assertSame(1, $i->messages()->where('kind', 'welcome')->where('status', 'queued')->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
