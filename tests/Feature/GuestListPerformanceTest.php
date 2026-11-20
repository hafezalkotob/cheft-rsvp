<?php

namespace Tests\Feature;

use App\Models\ClubLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsChannel;
use App\Models\SmsLog;
use App\Models\User;
use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\GuestDirectory;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class GuestListPerformanceTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        Queue::fake();
        Http::preventStrayRequests();
        Setting::updateOrCreate(['group' => 'accounts', 'key' => 'club_enabled'], ['value' => '1']);
        $level = ClubLevel::create(['slug' => 'gold', 'title_translations' => ['en_US' => 'Gold'], 'position' => 20, 'is_active' => true]);
        $this->event = Event::create(['title' => 'Performance fixture', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC', 'restrict_club_levels' => true]);
        $this->event->clubLevels()->attach($level->id, ['method' => 'sms', 'methods' => '["sms"]']);
        $users = User::factory()->count(120)->sequence(fn ($sequence) => ['mobile' => '+98935'.str_pad((string) (1000000 + $sequence->index), 7, '0', STR_PAD_LEFT)])->create(['role_id' => Role::where('name', Role::USER)->value('id')]);
        foreach ($users as $user) {
            DB::table('user_club_memberships')->insert(['user_id' => $user->id, 'club_level_id' => $level->id]);
            $i = $this->event->invitations()->create(['guest_id' => $user->id, 'mobile' => $user->mobile, 'guest_name' => 'Guest '.$user->id, 'token' => 'fixture-'.$user->id, 'card_token' => 'card-'.$user->id, 'code' => 'code-'.$user->id, 'launched_at' => now()->subDays(2)]);
            $i->messages()->create(['kind' => 'notice_invitation', 'channel' => 'sms', 'status' => 'sent', 'sent_at' => now()->subDays(2)]);
        }
    }

    private function queries(callable $action): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $action();

            // Test transactions deliberately bypass SettingsStore caching; exclude that test-only noise.
            return array_values(array_filter(DB::getQueryLog(), fn ($q) => ! str_contains($q['query'], '"settings"') && ! str_contains($q['query'], 'sqlite_master')));
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_disabled_automatic_notifications_do_not_scan_the_guest_directory(): void
    {
        foreach (['response_reminder', 'response_final', 'attendance_reminder', 'day_reminder', 'no_show', 'feedback'] as $kind) {
            SmsChannel::updateOrCreate(['name' => 'rsvp_'.$kind], ['enabled' => false, 'provider' => 'smsir', 'patterns' => []]);
        }
        $queries = $this->queries(fn () => app(Notifications::class)->reconcile());
        $scans = array_filter($queries, fn ($q) => str_contains($q['query'], 'rsvp_invitations'));
        $this->assertCount(0, $scans, 'Disabled followups must not lock and inspect every guest.');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_followup_preview_counts_without_loading_every_guest_or_message(): void
    {
        $queries = $this->queries(function () {
            $this->assertSame(['response_reminder' => 120, 'no_show' => 0], app(Notifications::class)->preview($this->event->fresh()));
        });
        if (getenv('LIST_PERF_STATS')) {
            fwrite(STDERR, 'followup preview: '.count($queries)." queries\n");
        }
        $this->assertLessThan(20, count($queries), 'Followup preview executed '.count($queries).' non-settings queries for 120 guests.');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_manual_followup_records_batches_without_sending_or_dispatching_in_the_web_request(): void
    {
        SmsChannel::updateOrCreate(['name' => 'rsvp_response_reminder'], ['enabled' => true, 'provider' => 'smsir', 'patterns' => []]);
        config(['queue.default' => 'sync']);
        $key = (string) Str::uuid();
        $queries = $this->queries(function () use ($key): void {
            $this->assertSame(120, app(Notifications::class)->manual($this->event, 'response_reminder', $key, now()));
        });
        fwrite(STDERR, 'manual followup: '.count($queries)." queries for 120 guests\n");
        $this->assertLessThan(40, count($queries));
        $messages = Message::where('kind', 'response_reminder')->get();
        $this->assertCount(120, $messages);
        foreach ($messages as $message) {
            $this->assertSame('queued', $message->status);
            $this->assertSame(auth()->id(), (int) $message->actor_id);
            $this->assertSame(['source' => 'manual'], $message->context);
        }
        $this->assertSame(120, DB::table('rsvp_audits')->where('action', 'message_scheduled')->count());
        $this->assertSame(0, app(Notifications::class)->manual($this->event, 'response_reminder', $key, now()));
        $this->assertSame(120, DB::table('rsvp_audits')->where('action', 'message_scheduled')->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_manual_followup_handles_1920_recipients_with_bounded_database_work(): void
    {
        $levelId = $this->event->clubLevels()->value('club_levels.id');
        $users = User::factory()->count(1800)->sequence(fn ($sequence) => ['mobile' => '+98936'.str_pad((string) (1000000 + $sequence->index), 7, '0', STR_PAD_LEFT)])
            ->create(['role_id' => Role::where('name', Role::USER)->value('id')]);
        $memberships = [];
        $invitations = [];
        foreach ($users as $user) {
            $memberships[] = ['user_id' => $user->id, 'club_level_id' => $levelId];
            $invitations[] = ['event_id' => $this->event->id, 'guest_id' => $user->id, 'mobile' => $user->mobile,
                'guest_name' => 'Synthetic guest', 'token' => 'fixture-'.$user->id, 'card_token' => 'card-'.$user->id,
                'code' => 'code-'.$user->id, 'launched_at' => now()->subDays(2)];
        }
        foreach (array_chunk($memberships, 100) as $batch) {
            DB::table('user_club_memberships')->insert($batch);
        }
        foreach (array_chunk($invitations, 100) as $batch) {
            DB::table('rsvp_invitations')->insert($batch);
        }
        $this->event->invitations()->whereIn('guest_id', $users->modelKeys())->chunkById(100, function ($rows): void {
            Message::insert($rows->map(fn ($i) => ['invitation_id' => $i->id, 'kind' => 'notice_invitation',
                'status' => 'sent', 'sent_at' => now()->subDays(2)])->all());
        });
        SmsChannel::updateOrCreate(['name' => 'rsvp_response_reminder'], ['enabled' => true, 'provider' => 'smsir', 'patterns' => []]);
        $start = microtime(true);
        $queries = $this->queries(function (): void {
            $this->assertSame(1920, app(Notifications::class)->manual($this->event, 'response_reminder', (string) Str::uuid(), now()));
        });
        fwrite(STDERR, 'manual followup 1920: '.count($queries).' queries, '.round(microtime(true) - $start, 3)." seconds\n");
        $this->assertLessThan(140, count($queries));
        $this->assertSame(1920, Message::where('kind', 'response_reminder')->count());
        $this->assertSame(1920, DB::table('rsvp_audits')->where('action', 'message_scheduled')->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_sql_preview_preserves_authoritative_eligibility_for_mixed_guest_and_delivery_states(): void
    {
        $rows = $this->event->invitations()->with('guest')->orderBy('id')->take(12)->get();
        $rows[0]->guest->update(['restricted_at' => now()]);
        $rows[1]->guest->update(['mobile' => '+989361234567']);
        $rows[2]->guest->delete();
        $inactive = ClubLevel::create(['slug' => 'inactive', 'title_translations' => ['en_US' => 'Inactive'], 'position' => 30, 'is_active' => false]);
        $this->event->clubLevels()->attach($inactive->id, ['method' => 'sms']);
        DB::table('user_club_memberships')->where('user_id', $rows[3]->guest_id)->update(['club_level_id' => $inactive->id]);
        $rows[4]->messages()->update(['status' => 'failed']);
        foreach ([5 => 'accepted', 6 => 'undelivered', 7 => 'undelivered'] as $index => $status) {
            $log = SmsLog::create(['channel' => 'rsvp_notice_invitation', 'module' => 'rsvp', 'mobile' => $rows[$index]->mobile, 'status' => $status, 'operation_key' => 'fixture:'.$index]);
            $rows[$index]->messages()->update(['sms_log_id' => $log->id, 'status' => $index === 5 ? 'failed' : 'sent', 'channel' => $index === 7 ? 'email' : 'sms']);
        }
        $rows[8]->update(['launched_at' => null]);
        $slot = $this->event->slots()->create(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2), 'capacity' => 10, 'enabled' => true]);
        $disabled = $this->event->slots()->create(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2), 'capacity' => 10, 'enabled' => false]);
        $rows[9]->update(['response' => 'confirmed', 'slot_id' => $slot->id]);
        $rows[10]->update(['response' => 'confirmed', 'slot_id' => $disabled->id]);
        $rows[11]->update(['response' => 'confirmed', 'slot_id' => $slot->id]);
        $rows[11]->checkin()->create(['slot_id' => $slot->id, 'operator_id' => auth()->id(), 'timing' => 'on_time', 'companions' => 0, 'arrived_at' => now()]);
        $expected = ['response_reminder' => 0, 'no_show' => 0];
        $service = app(Notifications::class);
        foreach ($this->event->invitations()->with('guest', 'event', 'slot', 'checkin')->get() as $invitation) {
            foreach (array_keys($expected) as $kind) {
                if ($kind === 'response_reminder' && ($invitation->response !== 'pending' || ! $invitation->launched_at || $invitation->checkin)) {
                    continue;
                }
                if ($kind === 'no_show' && ($invitation->response !== 'confirmed' || ! $invitation->slot || $invitation->checkin || $invitation->slot->ends_at->addMinutes($this->event->late_minutes)->isFuture())) {
                    continue;
                }
                $probe = new Message(['kind' => $kind, 'reservation_revision' => $invitation->reservation_revision]);
                $probe->setRelation('invitation', $invitation);
                if ($service->skipReason($probe) === null) {
                    $expected[$kind]++;
                }
            }
        }
        $this->assertSame(1, $expected['no_show']);
        $this->assertSame($expected, $service->preview($this->event->fresh()));
        foreach ($expected as $kind => $count) {
            SmsChannel::updateOrCreate(['name' => 'rsvp_'.$kind], ['enabled' => true, 'provider' => 'smsir', 'patterns' => []]);
            $this->assertSame($count, $service->manual($this->event->fresh(), $kind, (string) Str::uuid(), now()));
        }
        $this->event->update(['response_deadline' => now()->subMinute()]);
        $this->assertSame(['response_reminder' => 0, 'no_show' => 1], $service->preview($this->event->fresh()));
        $this->event->update(['status' => 'cancelled']);
        $this->assertSame(['response_reminder' => 0, 'no_show' => 0], $service->preview($this->event->fresh()));
    }

    public function test_disabled_club_excludes_event_eligibility_without_changing_manual_membership_filters(): void
    {
        Setting::where('group', 'accounts')->where('key', 'club_enabled')->update(['value' => '0']);
        $audience = app(ClubAudience::class);
        $users = User::query();
        $audience->filter($users, $this->event->clubLevels()->pluck('club_levels.id')->all());
        $this->assertSame(120, $users->count());
        $this->assertSame(['response_reminder' => 0, 'no_show' => 0], app(Notifications::class)->preview($this->event->fresh()));
    }

    public function test_legacy_club_adapter_preserves_its_own_eligibility_without_sql_assumptions(): void
    {
        $guestId = (int) $this->event->invitations()->value('guest_id');
        $levelId = (int) $this->event->clubLevels()->value('club_levels.id');
        $this->app->instance(ClubAudience::class, new class($guestId, $levelId) implements ClubAudience
        {
            public function __construct(private int $guestId, private int $level) {}

            public function levelId(int $guestId, bool $lock = false): ?int
            {
                return $guestId === $this->guestId ? $this->level : null;
            }

            public function filter(Builder $users, array $levelIds): void
            {
                throw new \RuntimeException('Legacy preview must use authoritative levelId.');
            }
        });
        $this->assertSame(['response_reminder' => 1, 'no_show' => 0], app(Notifications::class)->preview($this->event->fresh()));
        SmsChannel::updateOrCreate(['name' => 'rsvp_response_reminder'], ['enabled' => true, 'provider' => 'smsir', 'patterns' => []]);
        $this->assertSame(1, app(Notifications::class)->manual($this->event->fresh(), 'response_reminder', (string) Str::uuid(), now()));
        $rows = app(EventAudience::class)->forGuests($this->event->fresh(), [$guestId, 0]);
        $this->assertTrue($rows[$guestId]['allowed']);
        $this->assertFalse($rows[0]['allowed']);
    }

    public function test_directory_only_hydrates_three_latest_messages_but_filters_full_history(): void
    {
        $i = $this->event->invitations()->firstOrFail();
        $i->messages()->firstOrFail()->update(['status' => 'failed']);
        for ($n = 0; $n < 15; $n++) {
            $i->messages()->create(['kind' => 'response_reminder', 'status' => 'sent']);
        }
        $rows = app(GuestDirectory::class)->query($this->event, ['state' => 'attention'])->get();
        $this->assertCount(1, $rows);
        $this->assertCount(3, $rows->first()->messages);
        $this->assertSame(['sent'], $rows->first()->messages->pluck('status')->unique()->values()->all());
        $this->assertSame(16, $i->messages()->count());
    }

    public function test_first_guest_page_does_not_run_per_guest_audience_queries(): void
    {
        $queries = $this->queries(fn () => $this->get(route('rsvp.admin.event.guests', $this->event))->assertOk());
        if (getenv('LIST_PERF_STATS')) {
            fwrite(STDERR, 'guest page: '.count($queries)." queries\n");
        }
        $this->assertLessThan(120, count($queries), 'First guest page executed '.count($queries).' non-settings queries.');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
