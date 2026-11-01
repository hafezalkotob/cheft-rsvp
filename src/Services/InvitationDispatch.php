<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\UserAddress;
use Hafezalkotob\CheftDispatch\Events\ShipmentChanged;
use Hafezalkotob\CheftDispatch\Models\Batch;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftDispatch\Services\Shipments;
use Hafezalkotob\CheftRsvp\Models\Event;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InvitationDispatch
{
    public const METHODS = ['printed', 'digital', 'sms'];

    public function launch(Event $event, array $ids, array $overrides = [], array $addresses = []): void
    {
        DB::transaction(function () use ($event, $ids, $overrides, $addresses): void {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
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
                if (! app(EventAudience::class)->allows($e, (int) $i->user_id, true)) {
                    Reservations::fail('event_level_mismatch');
                }
                $method = $overrides[$i->id] ?? app(EventAudience::class)->method($e, (int) $i->user_id);
                if (! in_array($method, self::METHODS, true)) {
                    Reservations::fail('invalid_dispatch_method');
                }
                if ($method === 'digital' && blank($e->catalog_url)) {
                    Reservations::fail('catalog_required');
                }
                if ($method === 'printed') {
                    if (! class_exists(Shipment::class)) {
                        Reservations::fail('dispatch_required');
                    }
                    $address = isset($addresses[$i->id]) && $addresses[$i->id] ? UserAddress::where('user_id', $i->user_id)->find($addresses[$i->id]) : $i->user->postalAddresses()->orderByDesc('is_default')->orderBy('id')->first();
                    if (! $address || blank($address->address)) {
                        Reservations::fail('address_required');
                    }
                    $batch = Batch::firstOrCreate(['source_type' => 'rsvp_event', 'source_id' => $e->id], ['title' => $e->title]);
                    app(Shipments::class)->create($batch, $i->user, $address, __('cheft-rsvp::ui.printed_catalog'), 'rsvp_invitation', $i->id);
                } else {
                    app(Messages::class)->schedule($i, $method === 'digital' ? 'digital_invitation' : 'notice_invitation', now(), 'launch:'.$i->id);
                }
                $i->update(['invitation_method' => $method, 'launched_at' => now()]);
                app(Reservations::class)->audit($i, 'invitation_launched', ['method' => $method]);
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
        if (! $i || $i->invitation_method !== 'printed' || ! $i->launched_at) {
            return;
        }
        Message::where('invitation_id', $i->id)->where('shipment_id', $s->id)->where('status', 'queued')
            ->where('shipment_revision', '!=', $s->revision)->update(['status' => 'skipped']);
        if ($s->status !== 'delivered' || ! $s->delivered_at) {
            return;
        }
        // A delivery correction must not resend a notification already sent or uncertain.
        if (Message::where('invitation_id', $i->id)->where('kind', 'printed_delivery')->whereIn('status', ['sent', 'sending', 'failed'])->exists()) {
            return;
        }
        app(Messages::class)->schedule($i, 'printed_delivery', $s->delivered_at->addHours(2), 'delivery:'.$s->id.':'.$s->revision, ['shipment_id' => $s->id, 'shipment_revision' => $s->revision]);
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
                    ->where(fn ($q) => $q->whereColumn('rsvp_messages.shipment_revision', 'dispatch_shipments.revision')->orWhereIn('rsvp_messages.status', ['sent', 'sending', 'failed']))
                    ->where('rsvp_messages.kind', 'printed_delivery');
            })->chunkById(200, function ($rows): void {
                foreach ($rows as $s) {
                    $this->syncShipment($s->id);
                }
            });
    }
}
