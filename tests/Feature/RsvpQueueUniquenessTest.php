<?php

namespace Tests\Feature;

use App\Models\User;
use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Hafezalkotob\CheftRsvp\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class RsvpQueueUniquenessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        Http::preventStrayRequests();
    }

    public function test_repeated_dispatch_keeps_one_job_per_message_across_queues(): void
    {
        SendMessage::dispatch(101)->onQueue('default');
        SendMessage::dispatch(101)->onQueue('default');
        SendMessage::dispatch(101)->onQueue('rsvp');
        SendMessage::dispatch(102)->onQueue('default');

        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseMissing('jobs', ['queue' => 'rsvp']);
        Http::assertNothingSent();
    }

    public function test_recurring_dispatcher_does_not_duplicate_waiting_outbox_jobs(): void
    {
        $event = Event::create(['title' => 'Queue fixture', 'venue' => 'Hall', 'timezone' => 'UTC', 'status' => 'draft']);
        $guest = User::factory()->create(['mobile' => '09120000000']);
        $invitation = $event->invitations()->create(['guest_id' => $guest->id, 'guest_name' => 'Guest',
            'mobile' => $guest->mobile, 'token' => 'queue-fixture', 'card_token' => 'queue-card', 'code' => 'QUEUE-101']);
        $invitation->messages()->create(['kind' => 'confirmation', 'available_at' => now()]);

        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        $this->artisan('cheft-rsvp:dispatch-pending')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();
    }

    public function test_waiting_job_remains_unique_until_processed_then_can_be_recovered(): void
    {
        SendMessage::dispatch(101)->onQueue('default');
        $this->travel(90)->minutes();
        SendMessage::dispatch(101)->onQueue('default');
        $this->assertDatabaseCount('jobs', 1);

        // A missing outbox row makes the real handler a safe no-op.
        $job = Queue::connection('database')->pop('default');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertDatabaseCount('jobs', 0);

        SendMessage::dispatch(101)->onQueue('default');
        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();
    }

    public function test_queue_cleanup_previews_then_removes_only_redundant_legacy_jobs(): void
    {
        $queue = Queue::connection('database');
        $first = $queue->push(new SendMessage(101), '', 'default');
        $duplicate = $queue->push(new SendMessage(101), '', 'default');
        $single = $queue->push(new SendMessage(102), '', 'default');
        $otherQueue = $queue->push(new SendMessage(101), '', 'other');
        $malformed = $queue->pushRaw('{invalid', 'default');
        $unrelated = $queue->pushRaw(json_encode(['data' => ['commandName' => 'OtherJob', 'command' => serialize(new SendMessage(101))]]), 'default');

        $this->artisan('cheft-rsvp:dedupe-queue', ['--queue' => 'default'])->expectsOutputToContain('Preview: 1 redundant')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 6);
        $this->artisan('cheft-rsvp:dedupe-queue', ['--apply' => true, '--queue' => 'default'])->expectsOutputToContain('Removed 1 redundant')->assertSuccessful();
        $this->assertDatabaseMissing('jobs', ['id' => $duplicate]);
        foreach ([$first, $single, $otherQueue, $malformed, $unrelated] as $id) {
            $this->assertDatabaseHas('jobs', ['id' => $id]);
        }
        $this->assertDatabaseCount('jobs', 5);
        Http::assertNothingSent();
    }

    public function test_queue_cleanup_preserves_reserved_jobs_and_unique_lock_owners(): void
    {
        $queue = Queue::connection('database');
        $reserved = $queue->push(new SendMessage(101), '', 'default');
        DB::table('jobs')->where('id', $reserved)->update(['reserved_at' => now()->timestamp]);
        $duplicate = $queue->push(new SendMessage(101), '', 'default');
        $legacy = $queue->push(new SendMessage(102), '', 'default');
        $owned = new SendMessage(102);
        $owned->uniqueLockOwner = 'fixture-owner';
        $owner = $queue->push($owned, '', 'default');

        $this->artisan('cheft-rsvp:dedupe-queue', ['--apply' => true, '--queue' => 'default'])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseHas('jobs', ['id' => $reserved]);
        $this->assertDatabaseHas('jobs', ['id' => $owner]);
        $this->assertDatabaseMissing('jobs', ['id' => $duplicate]);
        $this->assertDatabaseMissing('jobs', ['id' => $legacy]);
        Http::assertNothingSent();
    }

    public function test_queue_cleanup_rejects_non_database_connections(): void
    {
        $this->artisan('cheft-rsvp:dedupe-queue', ['--connection' => 'sync'])->assertFailed();
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_released_job_keeps_its_unique_lock(): void
    {
        SendMessage::dispatch(101)->onQueue('default');
        $job = Queue::connection('database')->pop('default');
        $this->assertNotNull($job);
        $job->release(60);

        SendMessage::dispatch(101)->onQueue('default');
        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();
    }
}
