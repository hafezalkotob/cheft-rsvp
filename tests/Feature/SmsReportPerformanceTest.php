<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SmsLog;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class SmsReportPerformanceTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    public function test_sms_report_does_not_query_each_already_recorded_queue_job(): void
    {
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->freezeTime();
        Queue::fake();
        Http::preventStrayRequests();
        $event = Event::create(['title' => 'Fixture', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC']);
        $user = $this->makeUser();
        $invitation = $event->invitations()->create(['guest_id' => $user->id, 'mobile' => $user->mobile, 'guest_name' => 'Guest', 'token' => 'fixture', 'card_token' => 'card', 'code' => 'fixture']);
        for ($n = 0; $n < 200; $n++) {
            $m = $invitation->messages()->create(['kind' => 'notice_invitation', 'status' => 'accepted']);
            $log = SmsLog::create(['channel' => 'rsvp_notice_invitation', 'module' => 'rsvp', 'mobile' => $user->mobile, 'status' => 'accepted', 'operation_key' => 'rsvp-message:'.$m->id, 'reference' => 'rsvp-message:'.$m->id]);
            $m->update(['sms_log_id' => $log->id]);
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => SendMessage::class, 'data' => ['command' => serialize(new SendMessage($m->id))]]), 'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->get(route('panel.sms.logs'))->assertOk();
            $queries = array_filter(DB::getQueryLog(), fn ($q) => ! str_contains($q['query'], '"settings"') && ! str_contains($q['query'], 'sqlite_master'));
        } finally {
            DB::disableQueryLog();
        }
        if (getenv('LIST_PERF_STATS')) {
            fwrite(STDERR, 'SMS report: '.count($queries)." queries\n");
        }
        $this->assertLessThan(100, count($queries), 'SMS report executed '.count($queries).' queries for 200 already-recorded jobs.');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_mixed_persisted_and_queue_rows_remain_unique_and_ordered_across_pages(): void
    {
        $this->setUpAccess();
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->freezeTime();
        Queue::fake();
        Http::preventStrayRequests();
        $event = Event::create(['title' => 'Fixture', 'venue' => 'Hall', 'status' => 'published', 'timezone' => 'UTC']);
        $user = $this->makeUser();
        $i = $event->invitations()->create(['guest_id' => $user->id, 'mobile' => $user->mobile, 'guest_name' => 'Guest', 'token' => 'fixture', 'card_token' => 'card', 'code' => 'fixture']);
        $expected = [];
        for ($n = 0; $n < 60; $n++) {
            $at = now()->addSeconds($n);
            $m = $i->messages()->create(['kind' => 'notice_invitation', 'status' => $n % 2 ? 'queued' : 'accepted']);
            if ($n % 2 === 0) {
                $log = SmsLog::create(['channel' => 'rsvp_notice_invitation', 'module' => 'rsvp', 'mobile' => $user->mobile, 'status' => 'accepted', 'provider' => 'smsir', 'operation_key' => 'rsvp-message:'.$m->id, 'reference' => 'rsvp-message:'.$m->id, 'created_at' => $at]);
                $m->update(['sms_log_id' => $log->id]);
                $expected[] = 'log:'.$log->id;
            } else {
                $id = DB::table('jobs')->insertGetId(['queue' => 'default', 'payload' => json_encode(['displayName' => SendMessage::class, 'data' => ['command' => serialize(new SendMessage($m->id))]]), 'attempts' => 0, 'available_at' => $at->timestamp, 'created_at' => $at->timestamp]);
                $expected[] = 'job:'.$id;
            }
        }
        $expected = array_reverse($expected);
        $seen = [];
        $hydrated = 0;
        SmsLog::retrieved(function () use (&$hydrated): void {
            $hydrated++;
        });
        foreach ([1, 2, 3] as $page) {
            $hydrated = 0;
            $response = $this->get(route('panel.sms.logs', ['page' => $page]))->assertOk();
            $this->assertLessThanOrEqual(25, $hydrated, 'Earlier pages must not hydrate SMS logs again.');
            $actual = $response->viewData('rows')->map(fn ($row) => $row->source.':'.$row->id)->all();
            $this->assertSame(array_slice($expected, ($page - 1) * 25, 25), $actual);
            $seen = [...$seen, ...$actual];
            $this->assertSame($page < 3, $response->viewData('nextUrl') !== null);
        }
        $this->assertCount(60, array_unique($seen));
        $filtered = $this->get(route('panel.sms.logs', ['provider' => ['smsir']]))->assertOk();
        $this->assertSame(['log'], $filtered->viewData('rows')->pluck('source')->unique()->values()->all());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
