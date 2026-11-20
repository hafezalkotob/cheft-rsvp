<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use Hafezalkotob\CheftRsvp\Models\Checkin;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\ReceptionEntry;
use Hafezalkotob\CheftRsvp\Services\AdmissionExceptions;
use Hafezalkotob\CheftRsvp\Services\Reception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class AdmissionExceptionController
{
    public function show(Request $request, Event $event, AdmissionExceptions $service): View
    {
        [$context, $guest] = $service->context($event, $request);
        $previous = Checkin::with('operator.identityProfile', 'slot')->whereHas('invitation', fn ($q) => $q->where('event_id', $event->id)->where('guest_id', $guest->id))->whereNotIn('id', ReceptionEntry::where('event_id', $event->id)->whereNotNull('checkin_id')->select('checkin_id'))->orderByDesc('arrived_at')->get();
        $entries = ReceptionEntry::with('operator.identityProfile', 'slot')->where('event_id', $event->id)->where('guest_id', $guest->id)->latest('id')->limit(10)->get();
        $arrivals = $entries->toBase()->concat($previous)->sortByDesc('arrived_at');
        $slots = $event->slots()->where('enabled', true)->get();

        return view('cheft-rsvp::reception.exception', compact('event', 'guest', 'context', 'arrivals', 'slots'));
    }

    public function store(Request $request, Event $event, AdmissionExceptions $service): RedirectResponse
    {
        $service->context($event, $request);
        $request->merge(['reason' => is_string($request->input('reason')) ? trim($request->input('reason')) : $request->input('reason')]);
        $data = $request->validate(['request_key' => 'required|uuid', 'reason' => 'required|string|min:10|max:2000',
            'identity_confirmed' => 'required|accepted', 'slot_id' => 'nullable|integer',
            'companions' => 'required|integer|min:0|max:'.Reception::MAX_ACTUAL_COMPANIONS]);
        $service->admit($event, $request, $data);
        $request->session()->forget('rsvp.admission_review.'.$event->id);

        return to_route('rsvp.reception.index', $event)->with('status', __('cheft-rsvp::ui.exception_admitted'));
    }
}
