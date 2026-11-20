<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Services\VisitHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class VisitReportController
{
    public function index(Request $request, Event $event, VisitHistory $history): View|StreamedResponse
    {
        $filters = $request->validate(['q' => 'nullable|string|max:100', 'kind' => ['nullable', Rule::in(['regular', 'repeat', 'unlisted', 'exception'])],
            'slot_id' => ['nullable', 'integer', Rule::exists('rsvp_slots', 'id')->where('event_id', $event->id)],
            'from' => 'nullable|date_format:Y-m-d', 'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')]]);
        $query = $history->query($event, $filters);
        if ($request->boolean('csv')) {
            return response()->streamDownload(function () use ($query, $history): void {
                $file = fopen('php://output', 'w');
                fputcsv($file, ['Guest', 'Mobile', 'Visit type', 'Arrival UTC', 'Arrival slot', 'Companions', 'Operator', 'Verification', 'Reason', 'RSVP at arrival', 'Without RSVP', 'Original blocker'], ',', '"', '');
                $query->chunk(100, function ($keys) use ($file, $history): void {
                    foreach ($history->rows($keys) as $row) {
                        $values = [$row['name'], $row['mobile'], $row['kind'], $row['arrived_at']->toIso8601String(), $row['slot'], $row['companions'], $row['operator'], $row['method'], $row['reason'], $row['response'], $row['without_rsvp'] === null ? '' : ($row['without_rsvp'] ? 'yes' : 'no'), $row['blocked_reason']];
                        $values = array_map(fn ($v) => is_string($v) && preg_match('/^[=+@\-\t\r\n]/', $v) ? "'".$v : $v, $values);
                        fputcsv($file, $values, ',', '"', '');
                    }
                });
                fclose($file);
            }, 'rsvp-visits-'.$event->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $visits = (clone $query)->paginate(30)->withQueryString();
        $stats = ['visit_count' => $visits->total(), 'unique_guests' => (clone $query)->distinct()->count('guest_id'),
            'person_visits' => (int) (clone $query)->sum(DB::raw('1 + companions'))];

        return view('cheft-rsvp::admin.visits', ['event' => $event, 'visits' => $visits, 'rows' => $history->rows($visits->items()), 'stats' => $stats]);
    }
}
