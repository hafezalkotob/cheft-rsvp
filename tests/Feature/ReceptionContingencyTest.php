<?php

namespace Tests\Feature;

use App\Models\LoginOtp;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OtpService;
use App\Support\LoginDestinationRegistry;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Models\Challenge;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\GuestDirectory;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class ReceptionContingencyTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private array $sent = [];

    private bool $smsFails = false;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake();
        $capture = function ($values): void {
            if ($this->smsFails) {
                throw new \RuntimeException('Fixture SMS outage');
            }
            $this->sent[] = $values['code'];
        };
        $this->app->instance(Sms::class, new class($capture) implements Sms
        {
            public function __construct(private \Closure $capture) {}

            public function send(string $message, string $mobile, array $values): void
            {
                ($this->capture)($values);
            }
        });
        $this->staff = $this->operator();
        $this->actingAs($this->staff);
    }

    private function operator(): User
    {
        $role = new Role(['title' => 'Reception']);
        $role->name = 'reception_'.Str::random(8);
        $role->save();
        $role->permissions()->sync(Permission::where('name', 'rsvp.checkin')->pluck('id'));

        return $this->makeUser(attributes: ['role_id' => $role->id]);
    }

    private function invitation(bool $reserved = true): Invitation
    {
        $event = Event::create(['title' => 'Reception fixture', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC', 'max_companions' => 3]);
        $slot = $event->slots()->create(['starts_at' => now()->addMinutes(5), 'ends_at' => now()->addHour(), 'capacity' => 10]);
        $user = $this->makeUser();
        $i = $event->invitations()->create(['guest_id' => $user->id, 'guest_name' => 'Fixture Guest', 'mobile' => $user->mobile,
            'token' => Str::random(12), 'card_token' => Str::random(64), 'code' => 'R'.strtoupper(bin2hex(random_bytes(6)))]);
        if ($reserved) {
            app(Reservations::class)->reserve($i, $slot->id, 1);
        }

        return $i->fresh();
    }

    private function lookup(Invitation $i, ?string $identifier = null): Challenge
    {
        $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => $identifier ?? $i->code])
            ->assertRedirect(route('rsvp.reception.code', $i->event_id));

        return Challenge::where('invitation_id', $i->id)->where('actor_id', auth()->id())->latest('created_at')->firstOrFail();
    }

    private function verify(Invitation $i, Challenge $challenge, string $code = '000000'): void
    {
        $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => $code])
            ->assertRedirect(route('rsvp.reception.guest', [$i->event_id, $i]));
    }

    public function test_reception_permission_alone_allows_staff_code_for_qr_and_records_its_provenance(): void
    {
        $i = $this->invitation();
        $this->assertFalse($this->staff->can('rsvp.override'));
        $challenge = $this->lookup($i, 'CHEFT-RSVP:'.$i->card_token);
        $this->verify($i, $challenge, '۰۰۰۰۰۰');
        $this->get(route('rsvp.reception.guest', [$i->event_id, $i]))->assertOk()->assertSee(__('cheft-rsvp::ui.verification_staff_code'));
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 1])->assertSessionHasNoErrors();
        $c = $i->checkin()->firstOrFail();
        $this->assertSame('staff_code', $c->verification_method);
        $this->assertSame($this->staff->id, $c->operator_id);
        $this->assertNotNull($c->verified_at);
        $this->assertFalse($c->without_rsvp);
        $this->assertSame('confirmed', $c->response_at_arrival);
        $this->assertFalse($c->exception);
        $this->assertSame('staff_code', $challenge->fresh()->verification_method);
        $this->assertSame(1, $i->audits()->where('action', 'reception_staff_verified')->count());
        $this->assertSame(0, $i->audits()->where('action', 'otp_verified')->count());
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 1])->assertForbidden();
        $this->assertDatabaseCount('rsvp_checkins', 1);
        Http::assertNothingSent();
    }

    public function test_pending_invitee_can_enter_with_explicit_confirmation_without_changing_rsvp_or_capacity(): void
    {
        $i = $this->invitation(false);
        $this->verify($i, $this->lookup($i, $i->mobile));
        $this->get(route('rsvp.reception.guest', [$i->event_id, $i]))->assertOk()->assertSee('name="accept_without_rsvp"', false);
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 2])->assertSessionHasErrors('accept_without_rsvp');
        $this->assertDatabaseCount('rsvp_checkins', 0);
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 2, 'accept_without_rsvp' => 1])->assertSessionHasNoErrors();
        $c = $i->checkin()->firstOrFail();
        $this->assertTrue($c->without_rsvp);
        $this->assertSame('pending', $c->response_at_arrival);
        $this->assertSame('unreserved', $c->timing);
        $this->assertSame(2, $c->companions);
        $this->assertNull($c->slot_id);
        $this->assertSame('pending', $i->fresh()->response);
        $this->assertNull($i->fresh()->confirmed_at);
        $this->assertSame(0, (int) $i->event->slots()->sum('reserved'));
        $data = $i->audits()->where('action', 'checked_in')->firstOrFail()->data;
        $this->assertTrue($data['without_rsvp']);
        $this->assertSame('staff_code', $data['verification_method']);
        $this->assertSame('pending', $data['response_at_arrival']);
    }

    public function test_sms_outage_still_provides_a_staff_code_path(): void
    {
        $this->smsFails = true;
        $i = $this->invitation();
        $challenge = $this->lookup($i);
        $this->assertSame('failed', $challenge->sms_status);
        $this->get(route('rsvp.reception.code', $i->event_id))->assertOk()->assertSee(__('cheft-rsvp::ui.reception_sms_unavailable'));
        $this->verify($i, $challenge);
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 0])->assertSessionHasNoErrors();
        $this->assertSame('staff_code', $i->checkin()->firstOrFail()->verification_method);
    }

    public function test_operator_can_skip_sms_submission_explicitly_to_avoid_gateway_waiting(): void
    {
        $i = $this->invitation();
        $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => $i->code, 'staff_verification' => 1])
            ->assertRedirect(route('rsvp.reception.code', $i->event_id));
        $challenge = Challenge::firstOrFail();
        $this->assertSame('not_requested', $challenge->sms_status);
        $this->assertCount(0, $this->sent);
        $this->verify($i, $challenge);
        $this->assertSame(1, $i->audits()->where('action', 'reception_sms_skipped')->count());
        Http::assertNothingSent();
    }

    public function test_rescanning_reuses_the_same_challenge_without_resending_or_waiting(): void
    {
        $i = $this->invitation();
        $first = $this->lookup($i);
        $second = $this->lookup($i);
        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $this->sent);
        $this->assertDatabaseCount('rsvp_challenges', 1);
    }

    public function test_another_operator_can_continue_during_sms_cooldown_with_an_independent_staff_challenge(): void
    {
        $i = $this->invitation();
        $original = $this->lookup($i);
        $this->actingAs($this->operator());
        $second = $this->lookup($i);
        $this->assertSame('throttled', $second->sms_status);
        $this->assertNotSame($original->id, $second->id);
        $this->assertCount(1, $this->sent);
        $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $original->id, 'code' => '000000'])->assertSessionHasErrors('rsvp');
        $this->assertNull($original->fresh()->used_at);
        $this->verify($i, $second);
    }

    public function test_sms_code_and_staff_code_are_recorded_as_distinct_verification_methods(): void
    {
        $i = $this->invitation();
        $challenge = $this->lookup($i);
        $this->verify($i, $challenge, $this->sent[0]);
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 0])->assertSessionHasNoErrors();
        $this->assertSame('sms_otp', $i->checkin()->firstOrFail()->verification_method);
        $this->assertSame(1, $i->audits()->where('action', 'otp_verified')->count());
        foreach ($i->audits as $audit) {
            $this->assertArrayNotHasKey('code', $audit->data ?? []);
            $this->assertArrayNotHasKey('code_hash', $audit->data ?? []);
        }
    }

    public function test_staff_fallback_survives_exhausted_sms_code_attempts_but_not_expiry_or_replay(): void
    {
        $i = $this->invitation();
        $challenge = $this->lookup($i);
        for ($n = 0; $n < 5; $n++) {
            $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => '000001'])->assertSessionHasErrors('rsvp');
        }
        $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => $this->sent[0]])->assertSessionHasErrors('rsvp');
        $this->verify($i, $challenge);
        $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => '000000'])->assertSessionHasErrors('rsvp');
        $other = $this->invitation();
        $expired = $this->lookup($other);
        $this->travel(181)->seconds();
        $this->post(route('rsvp.reception.verify', $other->event_id), ['challenge' => $expired->id, 'code' => '000000'])->assertSessionHasErrors('rsvp');
        $this->assertNull($expired->fresh()->used_at);
    }

    public function test_staff_code_does_not_bypass_event_session_or_revoked_assignment(): void
    {
        $i = $this->invitation();
        $challenge = $this->lookup($i);
        $other = $this->invitation();
        $this->post(route('rsvp.reception.verify', $other->event_id), ['challenge' => $challenge->id, 'code' => '000000'])->assertNotFound();
        $this->withSession(['rsvp.binding' => 'different-session'])->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => '000000'])->assertSessionHasErrors('rsvp');
        $i->event->operators()->sync([$this->operator()->id]);
        $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => '000000'])->assertForbidden();
        $this->assertNull($challenge->fresh()->used_at);
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_declined_and_cancelled_require_reasoned_review_while_unknown_and_restricted_are_denied(): void
    {
        foreach (['declined', 'cancelled'] as $response) {
            $i = $this->invitation(false);
            $i->update(['response' => $response]);
            $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => $i->code])->assertRedirect(route('rsvp.reception.exception', $i->event_id));
        }
        $i = $this->invitation(false);
        $i->guest->forceFill(['restricted_at' => now()])->save();
        $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => $i->code])->assertSessionHasErrors('rsvp');
        $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => '09129999999'])->assertSessionHasErrors('rsvp');
        $this->assertDatabaseCount('rsvp_challenges', 0);
    }

    public function test_pending_admission_keeps_event_companion_and_optional_time_limits(): void
    {
        $i = $this->invitation(false);
        $this->verify($i, $this->lookup($i));
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 4, 'accept_without_rsvp' => 1])->assertSessionHasErrors('rsvp');
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'enforce_reception_window'], ['value' => '1']);
        $this->travel(2)->hours();
        $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => $i->code])->assertRedirect(route('rsvp.reception.exception', $i->event_id));
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_arrived_pending_guest_is_excluded_from_response_reminders(): void
    {
        $i = $this->invitation(false);
        $i->update(['launched_at' => now()]);
        $reminder = $i->messages()->create(['kind' => 'response_reminder', 'status' => 'queued']);
        $this->verify($i, $this->lookup($i));
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 0, 'accept_without_rsvp' => 1])->assertSessionHasNoErrors();
        $this->assertSame('already_checked_in', app(Notifications::class)->skipReason($reminder->fresh()));
        $this->assertSame(0, app(Notifications::class)->preview($i->event)['response_reminder']);
    }

    public function test_reports_and_csv_filter_staff_verification_and_without_rsvp_without_inventing_old_history(): void
    {
        $i = $this->invitation(false);
        $this->verify($i, $this->lookup($i));
        $this->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 2, 'accept_without_rsvp' => 1])->assertSessionHasNoErrors();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $response = $this->get(route('rsvp.admin.report', [$i->event_id, 'verification_method' => 'staff_code', 'rsvp_completion' => 'without_rsvp']))->assertOk();
        $this->assertCount(1, $response->viewData('invitations'));
        $this->assertSame(1, $response->viewData('summary')['without_rsvp']);
        $this->assertSame(1, $response->viewData('summary')['staff_verified']);
        $response->assertSee(__('cheft-rsvp::ui.verification_staff_code'))->assertSee(__('cheft-rsvp::ui.without_rsvp'));
        $csv = $this->get(route('rsvp.admin.report', [$i->event_id, 'csv' => 1, 'verification_method' => 'staff_code']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Verification method', $csv);
        $this->assertStringContainsString('staff_code', $csv);
        $this->assertStringContainsString('pending,yes,staff_code', $csv);
        $this->assertSame(0, app(GuestDirectory::class)->query($i->event, ['verification_method' => 'sms_otp'])->count());
        $c = $i->checkin()->firstOrFail();
        $c->update(['verification_method' => null, 'verified_at' => null, 'without_rsvp' => null, 'response_at_arrival' => null]);
        $this->assertSame(1, app(GuestDirectory::class)->query($i->event, ['verification_method' => 'unrecorded', 'rsvp_completion' => 'unrecorded'])->count());
        $this->assertSame(0, app(GuestDirectory::class)->query($i->event, ['rsvp_completion' => 'without_rsvp'])->count());
    }

    public function test_staff_code_is_not_a_login_otp(): void
    {
        $mobile = $this->nextMobile();
        LoginOtp::create(['mobile' => $mobile, 'code_hash' => hash_hmac('sha256', $mobile.'|123456', config('app.key')),
            'attempts' => 0, 'expires_at' => now()->addMinutes(3)]);
        $this->expectException(ValidationException::class);
        app(OtpService::class)->verify($mobile, '000000');
    }

    public function test_event_operators_have_only_their_assigned_events_and_removal_revokes_pending_admission(): void
    {
        $person = $this->makeUser();
        $originalRole = $person->role_id;
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $i = $this->invitation();
        $other = $this->invitation();
        $unassigned = $this->invitation();
        $this->actingAs($admin);
        foreach ([$i, $other] as $invitation) {
            $this->post(route('rsvp.admin.operators.store', $invitation->event_id), ['user_id' => $person->id])->assertSessionHasNoErrors();
        }
        $this->assertSame($originalRole, $person->fresh()->role_id);
        $this->assertTrue($person->fresh()->can('rsvp.checkin'));
        $this->assertFalse($person->fresh()->can('rsvp.report'));
        $this->assertSame(route('rsvp.admin.index'), app(LoginDestinationRegistry::class)->forUser($person->fresh()));
        $this->actingAs($person);
        $response = $this->get(route('rsvp.admin.index'))->assertOk();
        $this->assertEqualsCanonicalizing([$i->event_id, $other->event_id], $response->viewData('events')->modelKeys());
        $this->get(route('rsvp.reception.index', $unassigned->event_id))->assertForbidden();
        $this->verify($i, $this->lookup($i));
        $this->delete(route('rsvp.admin.operators.destroy', [$i->event_id, $person]))->assertForbidden();
        $this->get(route('rsvp.admin.operators.index', $i->event_id))->assertForbidden();
        $this->actingAs($admin)->delete(route('rsvp.admin.operators.destroy', [$i->event_id, $person]))->assertSessionHasNoErrors();
        $this->assertTrue($person->fresh()->can('rsvp.checkin'));
        $this->assertTrue($i->event->fresh()->reception_team_managed);
        $this->assertDatabaseHas('rsvp_event_operators', ['event_id' => $other->event_id, 'user_id' => $person->id]);
        $this->actingAs($person)->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 0])->assertForbidden();
        $this->get(route('rsvp.reception.index', $other->event_id))->assertOk();
        $this->actingAs($admin)->delete(route('rsvp.admin.operators.destroy', [$other->event_id, $person]))->assertSessionHasNoErrors();
        $this->assertFalse($person->fresh()->can('rsvp.checkin'));
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_settings_hash_the_shared_code_keep_blank_values_and_never_flash_it(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $this->actingAs($admin)->from(route('panel.settings.index', ['tab' => 'rsvp']))
            ->put(route('rsvp.settings.update'), ['reception_staff_code' => '۱۲۳۴۵۶'])->assertSessionHasNoErrors();
        $hash = Setting::valueFor('rsvp', 'reception_staff_code_hash');
        $this->assertNotSame('123456', $hash);
        $this->assertTrue(Hash::check('123456', $hash));
        $this->get(route('panel.settings.index', ['tab' => 'rsvp']))->assertOk()->assertDontSee('123456')->assertDontSee($hash);
        $this->put(route('rsvp.settings.update'), ['reception_staff_code' => ''])->assertSessionHasNoErrors();
        $this->assertSame($hash, Setting::valueFor('rsvp', 'reception_staff_code_hash'));
        $this->put(route('rsvp.settings.update'), ['reception_staff_code' => '654321', 'allow_staff_code' => 'invalid'])->assertSessionHasErrors('allow_staff_code');
        $this->assertNull(session()->getOldInput('reception_staff_code'));
        $this->actingAs($this->staff);
        $i = $this->invitation();
        $challenge = $this->lookup($i);
        $this->post(route('rsvp.reception.verify', $i->event_id), ['challenge' => $challenge->id, 'code' => '000000'])->assertSessionHasErrors('rsvp');
        $this->verify($i, $challenge, '123456');
    }

    public function test_rotating_or_disabling_staff_code_revokes_unfinished_staff_grants_but_sms_verification_still_works(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $i = $this->invitation();
        $this->verify($i, $this->lookup($i));
        $this->actingAs($admin)->put(route('rsvp.settings.update'), ['reception_staff_code' => '654321'])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 0])->assertForbidden();
        $other = $this->invitation();
        $this->verify($other, $this->lookup($other), '654321');
        $this->actingAs($admin)->put(route('rsvp.settings.update'), ['allow_staff_code' => 0])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('rsvp.reception.checkin', [$other->event_id, $other]), ['companions' => 0])->assertForbidden();
        $smsGuest = $this->invitation();
        $this->get(route('rsvp.reception.index', $smsGuest->event_id))->assertOk()->assertDontSee('name="staff_verification"', false);
        $this->post(route('rsvp.reception.lookup', $smsGuest->event_id), ['identifier' => $smsGuest->code, 'staff_verification' => 1])->assertSessionHasErrors('rsvp');
        $challenge = $this->lookup($smsGuest);
        $this->post(route('rsvp.reception.verify', $smsGuest->event_id), ['challenge' => $challenge->id, 'code' => '654321'])->assertSessionHasErrors('rsvp');
        $this->verify($smsGuest, $challenge, $this->sent[array_key_last($this->sent)]);
        $this->post(route('rsvp.reception.checkin', [$smsGuest->event_id, $smsGuest]), ['companions' => 0])->assertSessionHasNoErrors();
        $this->assertSame('sms_otp', $smsGuest->checkin()->firstOrFail()->verification_method);
    }

    public function test_without_rsvp_setting_is_rechecked_at_final_admission(): void
    {
        $i = $this->invitation(false);
        $this->verify($i, $this->lookup($i));
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN))->put(route('rsvp.settings.update'), ['allow_without_rsvp' => 0])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->post(route('rsvp.reception.checkin', [$i->event_id, $i]), ['companions' => 0, 'accept_without_rsvp' => 1])->assertForbidden();
        $this->post(route('rsvp.reception.lookup', $i->event_id), ['identifier' => $i->code])->assertRedirect(route('rsvp.reception.exception', $i->event_id));
        $this->assertDatabaseCount('rsvp_checkins', 0);
    }

    public function test_event_team_search_is_ajax_ready_bounded_and_excludes_assigned_unavailable_people(): void
    {
        $i = $this->invitation();
        $selected = $this->makeUser(attributes: ['name' => 'Searchable Reception Person']);
        $restricted = $this->makeUser(attributes: ['name' => 'Searchable Reception Person', 'restricted_at' => now()]);
        $deleted = $this->makeUser(attributes: ['name' => 'Searchable Reception Person']);
        $deleted->delete();
        for ($n = 0; $n < 35; $n++) {
            $this->makeUser(attributes: ['name' => 'Searchable Reception Person']);
        }
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->post(route('rsvp.admin.operators.store', $i->event_id), ['user_id' => $selected->id])->assertSessionHasNoErrors();
        $this->post(route('rsvp.admin.operators.store', $i->event_id), ['user_id' => $selected->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $i->event->operators()->count());
        $response = $this->get(route('rsvp.admin.operators.index', ['event' => $i->event_id, 'q' => 'Searchable Reception Person']), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertCount(30, $response->viewData('candidates'));
        $this->assertSame([$selected->id], $response->viewData('operators')->modelKeys());
        foreach ([$selected, $restricted, $deleted] as $excluded) {
            $this->assertNotContains($excluded->id, $response->viewData('candidates')->modelKeys());
        }
        $response->assertSee('data-ui-ajax-filter', false)->assertSee('data-ui-ajax-target="#rsvp-operator-results"', false)
            ->assertSee('type="search"', false)->assertSee(__('cheft-rsvp::ui.remove_from_event'));
        foreach ([$restricted->id, $deleted->id, 99999999] as $id) {
            $this->post(route('rsvp.admin.operators.store', $i->event_id), ['user_id' => $id])->assertSessionHasErrors('user_id');
        }
        $this->get(route('rsvp.admin.operators.index', $i->event_id))->assertOk()->assertViewHas('candidates', fn ($rows) => $rows->isEmpty());
        $this->get(route('panel.settings.index', ['tab' => 'rsvp']))->assertOk()->assertDontSee('name="reception_user_ids[]"', false)->assertDontSee('rsvp-operator-search', false);
    }

    public function test_removing_last_operator_does_not_reopen_event_to_role_based_reception(): void
    {
        $i = $this->invitation();
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $this->actingAs($admin)->post(route('rsvp.admin.operators.store', $i->event_id), ['user_id' => $this->staff->id])->assertSessionHasNoErrors();
        $this->actingAs($this->staff)->get(route('rsvp.reception.index', $i->event_id))->assertOk();
        $this->actingAs($admin)->delete(route('rsvp.admin.operators.destroy', [$i->event_id, $this->staff]))->assertSessionHasNoErrors();
        $this->assertTrue($this->staff->fresh()->can('rsvp.checkin'));
        $this->actingAs($this->staff)->get(route('rsvp.reception.index', $i->event_id))->assertForbidden();
        $this->assertTrue($i->event->fresh()->reception_team_managed);
    }

    public function test_global_individual_roster_no_longer_grants_access_and_cannot_be_saved(): void
    {
        $person = $this->makeUser();
        Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'reception_user_ids'], ['value' => json_encode([$person->id])]);
        $this->assertFalse($person->fresh()->can('rsvp.checkin'));
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN))->put(route('rsvp.settings.update'), ['reception_user_ids' => [$person->id]])->assertSessionHasErrors('reception_user_ids');
    }

    public function test_event_team_removal_is_scoped_and_audited_and_does_not_delete_the_account(): void
    {
        $first = $this->invitation();
        $other = $this->invitation();
        $person = $this->makeUser();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->post(route('rsvp.admin.operators.store', $other->event_id), ['user_id' => $person->id])->assertSessionHasNoErrors();
        $this->delete(route('rsvp.admin.operators.destroy', [$first->event_id, $person]))->assertNotFound();
        $this->assertDatabaseHas('rsvp_event_operators', ['event_id' => $other->event_id, 'user_id' => $person->id]);
        $this->delete(route('rsvp.admin.operators.destroy', [$other->event_id, $person]))->assertSessionHasNoErrors();
        $this->assertNotNull($person->fresh());
        $this->assertSame(1, $other->event->audits()->where('action', 'reception_operator_added')->count());
        $this->assertSame(1, $other->event->audits()->where('action', 'reception_operator_removed')->count());
    }

    public function test_events_created_from_the_panel_require_an_explicit_reception_team(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN))->post(route('rsvp.admin.store'), [
            'title' => 'Explicit team event', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC',
            'max_companions' => 0, 'early_minutes' => 30, 'late_minutes' => 15,
        ])->assertSessionHasNoErrors();
        $event = Event::where('title', 'Explicit team event')->firstOrFail();
        $this->assertTrue($event->reception_team_managed);
        $this->actingAs($this->staff)->get(route('rsvp.reception.index', $event))->assertForbidden();
    }
}
