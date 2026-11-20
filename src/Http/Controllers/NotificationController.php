<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Services\Notifications;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NotificationController
{
    public function store(Request $request, Event $event, Notifications $notifications)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['response_reminder', 'no_show'])],
            'request_key' => 'required|uuid', 'confirmed' => 'accepted',
            'send_at' => 'prohibited',
        ]);
        $count = $notifications->manual($event, $data['kind'], $data['request_key'], now());

        return back()->with('status', __('cheft-rsvp::ui.followup_queued', ['count' => $count]));
    }
}
