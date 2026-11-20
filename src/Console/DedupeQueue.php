<?php

namespace Hafezalkotob\CheftRsvp\Console;

use Hafezalkotob\CheftRsvp\Jobs\SendMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DedupeQueue extends Command
{
    protected $signature = 'cheft-rsvp:dedupe-queue {--connection= : Database queue connection name} {--queue= : Queue name} {--apply : Delete only redundant, unreserved legacy jobs}';

    protected $description = 'Preview redundant RSVP send jobs; use --apply to remove waiting duplicates safely';

    public function handle(): int
    {
        $name = $this->option('connection') ?: config('queue.default');
        $settings = config('queue.connections.'.$name, []);
        if (($settings['driver'] ?? null) !== 'database') {
            $this->error('This command supports only database queue connections.');

            return self::FAILURE;
        }
        $queue = $this->option('queue') ?: config('cheft-rsvp.queue');
        $db = DB::connection($settings['connection'] ?? null);
        $table = $settings['table'] ?? 'jobs';
        $groups = [];
        $db->table($table)->where('queue', $queue)->select('id', 'payload')->chunkById(500, function ($rows) use (&$groups): void {
            foreach ($rows as $row) {
                if ($message = $this->message($row->payload)) {
                    $groups[$message['id']][] = $row->id;
                }
            }
        });
        $count = 0;
        foreach ($groups as $messageId => $ids) {
            if (count($ids) < 2) {
                continue;
            }
            // Re-read and lock: a worker may have reserved or deleted a row since the scan.
            $count += $db->transaction(function () use ($db, $table, $queue, $messageId, $ids): int {
                $rows = collect();
                foreach (array_chunk($ids, 200) as $chunk) {
                    $rows = $rows->concat($db->table($table)->where('queue', $queue)->whereIn('id', $chunk)
                        ->orderBy('id')->lockForUpdate()->get(['id', 'payload', 'reserved_at']));
                }
                $removable = $this->redundant($rows, (int) $messageId);
                if ($this->option('apply')) {
                    foreach (array_chunk($removable, 200) as $chunk) {
                        $db->table($table)->whereIn('id', $chunk)->whereNull('reserved_at')->delete();
                    }
                }

                return count($removable);
            });
        }
        $this->info(($this->option('apply') ? 'Removed ' : 'Preview: ').$count.' redundant waiting RSVP jobs on queue '.$queue.'.');
        $this->line('Reserved jobs, unique-lock owners, other job types, messages and SMS logs are preserved.');

        return self::SUCCESS;
    }

    private function message(string $payload): ?array
    {
        $data = json_decode($payload, true);
        if (($data['data']['commandName'] ?? null) !== SendMessage::class || ! is_string($data['data']['command'] ?? null)) {
            return null;
        }
        // Never instantiate queue payload classes or invoke their unserialization hooks.
        $job = @unserialize($data['data']['command'], ['allowed_classes' => false]);
        $values = is_object($job) ? (array) $job : [];
        if (($values['__PHP_Incomplete_Class_Name'] ?? null) !== SendMessage::class || ! is_int($values['messageId'] ?? null) || $values['messageId'] < 1) {
            return null;
        }

        return ['id' => $values['messageId'], 'owner' => ! empty($values['uniqueLockOwner'])];
    }

    private function redundant(Collection $rows, int $messageId): array
    {
        $waiting = [];
        $protected = false;
        foreach ($rows->sortBy('id') as $row) {
            $message = $this->message($row->payload);
            if (! $message || $message['id'] !== $messageId) {
                continue;
            }
            if ($row->reserved_at !== null || $message['owner']) {
                $protected = true;
            } else {
                $waiting[] = $row->id;
            }
        }
        if (! $protected) {
            array_shift($waiting); // Keep the oldest waiting job if none is already protected.
        }

        return $waiting;
    }
}
