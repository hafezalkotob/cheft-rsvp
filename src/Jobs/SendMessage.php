<?php

namespace Hafezalkotob\CheftRsvp\Jobs;

use App\Models\Setting;
use App\Sms\SmsTemplate;
use App\Support\DatePresenter;
use Hafezalkotob\CheftDispatch\Models\Shipment;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Contracts\TrackedSms;
use Hafezalkotob\CheftRsvp\Mail\CatalogInvitation;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Models\Message;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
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
        if (! $pending || ($pending->available_at && $pending->available_at->isFuture())) {
            return;
        }
        if (! Message::query()->whereKey($this->messageId)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()])) {
            return;
        }
        $m = Message::with('invitation.event', 'invitation.guest')->findOrFail($this->messageId);
        $i = $m->invitation;
        if (! $i->eligible() || $i->event->status !== 'published' || ($m->kind === 'confirmation' && $i->response !== 'confirmed')) {
            $m->update(['status' => 'skipped']);

            return;
        }
        $shipment = null;
        if (in_array($m->kind, ['printed_delivery', 'digital_invitation', 'notice_invitation'], true)) {
            if ($i->response !== 'pending' || ($i->event->response_deadline && $i->event->response_deadline->lte(now())) || ! app(EventAudience::class)->allows($i->event, (int) $i->guest_id)) {
                $m->update(['status' => 'skipped']);

                return;
            }
            if ($m->kind === 'printed_delivery') {
                $shipment = class_exists(Shipment::class) ? Shipment::find($m->shipment_id) : null;
                if (! $shipment || $shipment->status !== 'delivered' || $shipment->revision !== (int) $m->shipment_revision) {
                    $m->update(['status' => 'skipped']);

                    return;
                }
            }
            if ($m->kind === 'digital_invitation' && blank($i->event->catalog_url)) {
                $m->update(['status' => 'skipped']);

                return;
            }
        }
        try {
            $values = ['event' => $i->event->title, 'link' => route('rsvp.mine')];
            if ($m->kind === 'confirmation') {
                $values['link'] = route('rsvp.guest.show', $i->token);
                $values['code'] = $i->code;
            }
            if ($m->kind === 'digital_invitation') {
                $values['catalog'] = route('rsvp.guest.catalog', $i->event_id);
            }
            if ($m->channel !== 'email' && class_exists(SmsTemplate::class)) {
                $values += $this->templateValues($i, $m->kind, $shipment);
                if (method_exists(SmsTemplate::class, 'linkSlug')) {
                    $values['full_link'] = $values['link'];
                    $values['slug_link'] = SmsTemplate::linkSlug($values['link']);
                    if ($m->kind === 'confirmation') {
                        $values['acceptance_code'] = $values['code'];
                    }
                    if ($m->kind === 'digital_invitation') {
                        $values['full_catalog_link'] = $values['catalog'];
                        $values['slug_catalog_link'] = SmsTemplate::linkSlug($values['catalog']);
                    }
                }
            }
            if ($m->channel === 'email') {
                if (! $i->guest->email_verified_at || ! $m->destination || $m->destination !== $i->guest->email) {
                    $m->update(['status' => 'skipped', 'error' => 'email_not_verified']);

                    return;
                }
                if (in_array(config('mail.default'), ['log', 'array'], true)) {
                    $m->update(['status' => 'failed', 'error' => 'mail_not_configured']);

                    return;
                }
                Mail::to($m->destination)->send(new CatalogInvitation($i));
            } elseif ($sms instanceof TrackedSms) {
                $sms->sendTracked('rsvp_'.$m->kind, $i->mobile, $values, $m->id);
            } else {
                $sms->send('rsvp_'.$m->kind, $i->mobile, $values);
            }
            $m->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            // Do not automatically retry an ambiguous provider timeout (could have sent).
            $m->update(['status' => 'failed', 'error' => class_basename($e)]);
        }
    }

    private function templateValues(Invitation $invitation, string $kind, ?Shipment $shipment): array
    {
        $event = $invitation->event;
        $dates = app(DatePresenter::class);
        $values = [
            'guest_name' => $invitation->guest_name,
            'site_name' => Setting::translatedValueFor('general', 'site_name', config('app.name')),
            'venue' => $event->venue,
            'response_deadline' => $dates->dateTime($event->response_deadline),
            'max_companions' => $event->max_companions,
        ];
        if ($kind === 'confirmation') {
            $slot = $invitation->slot;
            $values += [
                'slot_start' => $dates->dateTime($slot?->starts_at),
                'slot_end' => $dates->dateTime($slot?->ends_at),
                'companions' => $invitation->companions,
                'change_deadline' => $dates->dateTime($event->change_deadline ?? $event->response_deadline),
            ];
        }
        if ($kind === 'printed_delivery') {
            $values['delivered_at'] = $dates->dateTime($shipment?->delivered_at);
        }

        return $values;
    }

    public function failed(?Throwable $e): void
    {
        Message::whereKey($this->messageId)->whereIn('status', ['queued', 'sending'])->update(['status' => 'failed', 'error' => $e ? class_basename($e) : 'WorkerFailure']);
    }
}
