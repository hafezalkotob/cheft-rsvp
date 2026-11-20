<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\InvitationMethods;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class InvitationBatchController
{
    private const SIZE = 100;

    public function start(Request $request, Event $event): JsonResponse
    {
        $request->validate(['confirmed' => 'required|accepted']);
        $this->open($event);
        // Freeze the audience. New invitations added while processing require a new confirmation.
        $ids = $event->invitations()->whereNull('launched_at')->where('response', 'pending')->orderBy('id')->pluck('id')->all();
        if (! $ids) {
            Reservations::fail('select_recipients');
        }
        $run = Str::random(64);
        Cache::put('rsvp:dispatch:'.$run, [
            'event' => $event->id, 'actor' => $request->user()->getAuthIdentifier(),
            'ids' => $ids, 'expires' => now()->addHours(2)->timestamp,
        ], now()->addHours(2));

        return response()->json(['run' => $run, 'total' => count($ids)]);
    }

    public function process(Request $request, Event $event, InvitationDispatch $dispatch): JsonResponse
    {
        $input = $request->validate([
            'confirmed' => 'required|accepted',
            'run' => 'nullable|string|size:64', 'cursor' => 'required_with:run|integer|min:0',
            'invitation_ids' => 'required_without:run|array|min:1|max:100',
            'invitation_ids.*' => 'required|integer|distinct',
            'methods' => 'nullable|array|max:100', 'methods.*' => 'present|array|max:20',
            'methods.*.*' => ['required', 'string', Rule::in(app(InvitationMethods::class)->keys())],
            'addresses' => 'nullable|array|max:100', 'addresses.*' => 'nullable|integer',
        ]);
        $this->open($event->fresh());
        $run = $input['run'] ?? null;
        $cursor = $input['cursor'] ?? 0;
        $scope = $run ? Cache::get('rsvp:dispatch:'.$run) : null;
        if ($run && (! is_array($scope) || $scope['event'] !== $event->id
            || $scope['actor'] !== $request->user()->getAuthIdentifier() || $scope['expires'] < now()->timestamp
            || $cursor % self::SIZE !== 0 || $cursor >= count($scope['ids']))) {
            Reservations::fail('dispatch_run_expired');
        }
        $ids = $run ? array_slice($scope['ids'], $cursor, self::SIZE) : $input['invitation_ids'];
        $records = $event->invitations()->whereIn('id', $ids)->get()->keyBy('id');
        // Explicit selections never cross event boundaries. Deleted snapshot records are reported below.
        abort_if(! $run && $records->count() !== count($ids), 404);
        $resultKey = $run ? 'rsvp:dispatch:'.$run.':'.$cursor : null;
        if ($resultKey && ($previous = Cache::get($resultKey))) {
            return response()->json($previous);
        }
        $ready = 0;
        $failures = [];
        foreach ($ids as $id) {
            $invitation = $records->get($id);
            if (! $invitation) {
                $failures[] = ['id' => $id, 'name' => (string) $id, 'reason' => __('cheft-rsvp::ui.guest_unavailable')];

                continue;
            }
            try {
                // Each guest is atomic across all methods. An invalid address must not block other guests.
                $dispatch->launch($event, [$id], $run ? [] : ($input['methods'] ?? []), $run ? [] : ($input['addresses'] ?? []));
                $ready++;
            } catch (ValidationException $exception) {
                $failures[] = ['id' => $id, 'name' => $invitation->guest_name, 'reason' => collect($exception->errors())->flatten()->implode(' ')];
            }
        }
        $next = $cursor + count($ids);
        $result = ['processed' => count($ids), 'ready' => $ready, 'failures' => $failures,
            'cursor' => $next, 'more' => $run && $next < count($scope['ids'])];
        if ($resultKey) {
            Cache::put($resultKey, $result, now()->setTimestamp($scope['expires']));
        }

        return response()->json($result);
    }

    private function open(Event $event): void
    {
        if ($event->status !== 'published' || ($event->response_deadline && $event->response_deadline->lte(now()))) {
            Reservations::fail('event_closed');
        }
    }
}
