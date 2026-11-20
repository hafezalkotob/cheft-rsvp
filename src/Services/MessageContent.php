<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\Setting;
use App\Sms\SmsTemplate;
use App\Support\DatePresenter;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Models\Message;

final class MessageContent
{
    public function mobile(Message $message): ?string
    {
        return $message->destination ?: $message->invitation?->mobile;
    }

    public function values(Message $message): array
    {
        $i = $message->invitation;
        $event = $i->event;
        $dates = app(DatePresenter::class);
        $personal = in_array($message->kind, ['confirmation', 'attendance_reminder', 'day_reminder', 'no_show', 'welcome', 'event_changed', 'event_cancelled'], true);
        $link = $personal ? route('rsvp.guest.show', $i->token) : route('rsvp.mine');
        $values = [
            'event' => $event->title, 'link' => $link, 'guest_name' => $i->guest_name,
            'site_name' => Setting::translatedValueFor('general', 'site_name', config('app.name')),
            'venue' => $event->venue, 'response_deadline' => $dates->dateTime($event->response_deadline),
            'max_companions' => $event->max_companions,
            'full_link' => $link, 'slug_link' => SmsTemplate::linkSlug($link),
        ];
        if ($personal || $message->kind === 'referrer_arrival') {
            $values += [
                'slot_start' => $dates->dateTime($i->slot?->starts_at),
                'slot_end' => $dates->dateTime($i->slot?->ends_at),
                'companions' => $i->companions,
                'change_deadline' => $dates->dateTime($event->change_deadline ?? $event->response_deadline),
            ];
        }
        if ($message->kind === 'confirmation') {
            $values += ['code' => $i->code, 'acceptance_code' => $i->code];
        }
        if ($message->kind === 'digital_invitation') {
            $catalog = route('rsvp.guest.catalog', $i->event_id);
            $values += ['catalog' => $catalog, 'full_catalog_link' => $catalog, 'slug_catalog_link' => SmsTemplate::linkSlug($catalog)];
        }
        if ($message->kind === 'printed_delivery') {
            $shipment = class_exists(Shipment::class) ? Shipment::find($message->shipment_id) : null;
            $values['delivered_at'] = $dates->dateTime($shipment?->delivered_at);
        }
        if ($message->kind === 'referrer_arrival') {
            $values += ['referrer_name' => $message->recipient?->salutationName(), 'arrived_at' => $dates->dateTime($i->checkin?->arrived_at)];
        }
        if ($message->kind === 'event_changed') {
            $values['change_summary'] = __($message->context['change_key'] ?? 'cheft-rsvp::ui.event_updated');
        }

        return $values;
    }
}
