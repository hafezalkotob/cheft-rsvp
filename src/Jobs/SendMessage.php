<?php

namespace Hafezalkotob\CheftRsvp\Jobs;

use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SendMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    public function __construct(public int $messageId) {}

    public function handle(Sms $sms): void
    {
        $pending = Message::find($this->messageId);
        if (! $pending || ($pending->available_at && $pending->available_at->isFuture())) return;
        if (! Message::query()->whereKey($this->messageId)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()])) {
            return;
        }
        $m = Message::with('invitation.event', 'invitation.user')->findOrFail($this->messageId);
        $i = $m->invitation;
        if (! $i->eligible() || $i->event->status !== 'published' || ($m->kind === 'confirmation' && $i->response !== 'confirmed')) {
            $m->update(['status' => 'skipped']);

            return;
        }
        if (in_array($m->kind, ['printed_delivery', 'digital_invitation', 'notice_invitation'], true)) {
            if ($i->response !== 'pending' || ($i->event->response_deadline && $i->event->response_deadline->lte(now())) || ! app(\Hafezalkotob\CheftRsvp\Services\EventAudience::class)->allows($i->event, (int) $i->user_id)) {
                $m->update(['status' => 'skipped']); return;
            }
            if ($m->kind === 'printed_delivery') {
                $shipment = class_exists(\Hafezalkotob\CheftDispatch\Models\Shipment::class) ? \Hafezalkotob\CheftDispatch\Models\Shipment::find($m->shipment_id) : null;
                if (! $shipment || $shipment->status !== 'delivered' || $shipment->revision !== (int) $m->shipment_revision) {
                    $m->update(['status' => 'skipped']); return;
                }
            }
            if ($m->kind === 'digital_invitation' && blank($i->event->catalog_url)) { $m->update(['status'=>'skipped']); return; }
        }
        try {
            $values = ['event' => $i->event->title, 'link' => route('rsvp.guest.show', $i->token)];
            if ($m->kind === 'digital_invitation') $values['catalog'] = route('rsvp.guest.catalog', $i->event_id);
            if ($m->kind === 'confirmation') {
                $values['code'] = $i->code;
            }
            $sms->send('rsvp_'.$m->kind, $i->mobile, $values);
            $m->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            // Do not automatically retry an ambiguous provider timeout (could have sent).
            $m->update(['status' => 'failed', 'error' => class_basename($e)]);
        }
    }

    public function failed(?Throwable $e): void
    {
        Message::whereKey($this->messageId)->whereIn('status', ['queued', 'sending'])->update(['status' => 'failed', 'error' => $e ? class_basename($e) : 'WorkerFailure']);
    }
}
