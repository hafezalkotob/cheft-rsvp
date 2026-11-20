<?php

namespace Hafezalkotob\CheftRsvp\Services;

use Hafezalkotob\CheftDispatch\Events\ShipmentChanged;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InvitationDispatch
{
    /** @deprecated Use InvitationMethods::keys() for extensible method lists. */
    public const METHODS = ['printed', 'digital', 'sms'];

    public function launch(Event $event, array $ids, array $overrides = [], array $addresses = [], bool $automatic = false): void
    {
        DB::transaction(function () use ($event, $ids, $overrides, $addresses, $automatic): void {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($automatic && $e->invitation_mode !== 'automatic') {
                Reservations::fail('automatic_disabled');
            }
            if ($e->status !== 'published' || ($e->response_deadline && $e->response_deadline->lte(now()))) {
                Reservations::fail('event_closed');
            }
            $records = $e->invitations()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($records->count() !== count($ids)) {
                abort(404);
            }
            foreach ($records as $i) {
                if ($i->launched_at) {
                    continue;
                }
                if (! $i->eligible() || $i->response !== 'pending') {
                    Reservations::fail('guest_unavailable');
                }
                if (! app(EventAudience::class)->allows($e, (int) $i->guest_id, true)) {
                    Reservations::fail('event_level_mismatch');
                }
                $methods = $overrides[$i->id] ?? app(EventAudience::class)->methods($e, (int) $i->guest_id);
                $methods = is_array($methods) ? array_values(array_unique($methods)) : [$methods];
                if (! $methods || array_diff($methods, app(InvitationMethods::class)->keys())) {
                    Reservations::fail('invalid_dispatch_method');
                }
                $i->setRelation('event', $e);
                foreach ($methods as $method) {
                    if ($method === 'sms' && in_array('digital', $methods, true)) {
                        continue;
                    }
                    app(InvitationMethods::class)->handler($method)->launch($i, ! empty($addresses[$i->id]) ? (int) $addresses[$i->id] : null);
                }
                $i->update(['invitation_method' => $methods[0], 'invitation_methods' => $methods, 'launched_at' => now()]);
                app(Reservations::class)->audit($i, 'invitation_launched', ['methods' => $methods]);
            }
        }, 3);
    }

    public function shipmentChanged(ShipmentChanged $event): void
    {
        $this->syncShipment($event->shipmentId);
    }

    public function syncShipment(int $id): void
    {
        if (! class_exists(Shipment::class)) {
            return;
        }
        $s = Shipment::find($id);
        if (! $s || $s->source_type !== 'rsvp_invitation') {
            return;
        }
        $i = Invitation::find($s->source_id);
        if (! $i || ! in_array('printed', $i->invitation_methods ?: [$i->invitation_method], true) || ! $i->launched_at) {
            return;
        }
        Message::where('invitation_id', $i->id)->where('shipment_id', $s->id)->where('status', 'queued')
            ->where('shipment_revision', '!=', $s->revision)->update(['status' => 'skipped']);
        if ($s->status !== 'delivered' || ! $s->delivered_at) {
            return;
        }
        // A delivery correction must not resend a notification already sent or uncertain.
        if (Message::where('invitation_id', $i->id)->where('kind', 'printed_delivery')->whereIn('status', ['sent', 'accepted', 'delivered', 'undelivered', 'unknown', 'sending', 'failed', 'uncertain'])->exists()) {
            return;
        }
        app(Messages::class)->schedule($i, 'printed_delivery', $s->delivered_at->addMinutes($i->event->delivery_notification_minutes ?? 120), 'delivery:'.$s->id.':'.$s->revision, ['shipment_id' => $s->id, 'shipment_revision' => $s->revision]);
    }

    public function recoverDeliveries(): void
    {
        if (! class_exists(Shipment::class) || ! Schema::hasTable('dispatch_shipments')) {
            return;
        }
        Shipment::where('source_type', 'rsvp_invitation')->where('status', 'delivered')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('rsvp_messages')
                    ->whereColumn('rsvp_messages.shipment_id', 'dispatch_shipments.id')
                    ->where(fn ($q) => $q->whereColumn('rsvp_messages.shipment_revision', 'dispatch_shipments.revision')->orWhereIn('rsvp_messages.status', ['sent', 'accepted', 'delivered', 'undelivered', 'unknown', 'sending', 'failed', 'uncertain']))
                    ->where('rsvp_messages.kind', 'printed_delivery');
            })->chunkById(200, function ($rows): void {
                foreach ($rows as $s) {
                    $this->syncShipment($s->id);
                }
            });
    }
}
