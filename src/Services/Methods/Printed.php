<?php

namespace Hafezalkotob\CheftRsvp\Services\Methods;

use App\Models\UserAddress;
use Hafezalkotob\CheftDispatch\Models\Batch;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftDispatch\Services\Shipments;
use Hafezalkotob\CheftRsvp\Contracts\InvitationMethod;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\Reservations;

final class Printed implements InvitationMethod
{
    public function launch(Invitation $i, ?int $addressId): void
    {
        if (! class_exists(Shipment::class)) {
            Reservations::fail('dispatch_required');
        }
        $address = $addressId ? UserAddress::where('user_id', $i->guest_id)->find($addressId) : $i->guest->postalAddresses()->orderByDesc('is_default')->orderBy('id')->first();
        if (! $address || blank($address->address)) {
            Reservations::fail('address_required');
        }
        $batch = Batch::firstOrCreate(['source_type' => 'rsvp_event', 'source_id' => $i->event_id], ['title' => $i->event->title]);
        app(Shipments::class)->create($batch, $i->guest, $address, __('cheft-rsvp::ui.printed_catalog'), 'rsvp_invitation', $i->id);
    }
}
