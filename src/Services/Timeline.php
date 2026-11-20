<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Support\DatePresenter;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftRsvp\Models\Audit;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Illuminate\Support\Facades\Lang;

final class Timeline
{
    public function forInvitation(Invitation $i)
    {
        $slots = $i->event->slots()->get()->keyBy('id');

        return $i->audits()->with('actor.identityProfile')->reorder('id')->get()->map(function (Audit $audit) use ($slots): array {
            $data = $audit->data ?? [];
            $detail = [];
            if (isset($data['kind'])) {
                $detail[] = __('cheft-rsvp::ui.sms_'.$data['kind']);
            }
            if (isset($data['slot_id'])) {
                $detail[] = $slots->get($data['slot_id'])?->label();
            }
            if (isset($data['venue'])) {
                $detail[] = $data['venue'];
            }
            if (isset($data['companions'])) {
                $detail[] = __('cheft-rsvp::ui.companions').': '.$data['companions'];
            }
            if (isset($data['previous']['slot_id']) && $data['previous']['slot_id'] !== ($data['slot_id'] ?? null)) {
                $detail[] = __('cheft-rsvp::ui.previous_slot').': '.($slots->get($data['previous']['slot_id'])?->label() ?? '—');
            }
            if (isset($data['methods'])) {
                $detail[] = implode(' / ', array_map(fn ($method) => __('cheft-rsvp::ui.'.$method), $data['methods']));
            }
            if (isset($data['status'])) {
                $detail[] = Lang::has('sms.statuses.'.$data['status']) ? __('sms.statuses.'.$data['status']) : __('cheft-rsvp::ui.'.$data['status']);
            }
            if (isset($data['due_at'])) {
                $detail[] = __('cheft-rsvp::ui.due_at').': '.app(DatePresenter::class)->dateTime(CarbonImmutable::parse($data['due_at']));
            }
            if (isset($data['reason'])) {
                $detail[] = Lang::has('cheft-rsvp::ui.error_'.$data['reason']) ? __('cheft-rsvp::ui.error_'.$data['reason']) : $data['reason'];
            }
            if (isset($data['verification_method'])) {
                $detail[] = __('cheft-rsvp::ui.verification_'.$data['verification_method']);
            }
            if (! empty($data['without_rsvp'])) {
                $detail[] = __('cheft-rsvp::ui.without_rsvp');
            }
            if (isset($data['response_at_arrival'])) {
                $detail[] = __('cheft-rsvp::ui.response_at_arrival').': '.__('cheft-rsvp::ui.'.$data['response_at_arrival']);
            }
            if (isset($data['source'])) {
                $detail[] = __('cheft-rsvp::ui.source_'.$data['source']);
            }

            return ['at' => $audit->created_at, 'action' => __('cheft-rsvp::ui.audit_'.$audit->action),
                'actor' => $audit->actor?->displayName() ?? __('cheft-rsvp::ui.system_actor'), 'detail' => implode(' · ', array_filter($detail))];
        });
    }
}
