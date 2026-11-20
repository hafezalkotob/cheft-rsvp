<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Sms\SmsRegistry;
use Hafezalkotob\CheftRsvp\Services\Messages;

final class SmsChannels
{
    public const KINDS = Messages::KINDS;

    public static function defaults(): array
    {
        $defaults = [];
        foreach (self::KINDS as $kind) {
            $defaults['rsvp_'.$kind] = ['enabled' => false, 'provider' => 'smsir', 'patterns' => []];
        }
        // Independent channel, initially compatible with the host's configured OTP transport.
        $defaults['rsvp_reception_otp'] = config('sms.messages.otp', ['provider' => 'smsir', 'patterns' => []]);

        return $defaults;
    }

    private static function field(string $label, int $default, int $min = 0, int $max = 43200): array
    {
        return ['label' => 'cheft-rsvp::ui.'.$label, 'default' => $default, 'min' => $min, 'max' => $max];
    }

    public static function register(SmsRegistry $registry): void
    {
        foreach (self::KINDS as $kind) {
            $variables = ['event', 'link'];
            $hidden = ['link'];
            $optional = ['guest_name', 'site_name', 'venue', 'response_deadline', 'max_companions', 'full_link', 'slug_link'];
            if ($kind === 'confirmation') {
                $variables[] = 'code';
                $hidden[] = 'code';
                $optional[] = 'acceptance_code';
            }
            if (in_array($kind, ['confirmation', 'attendance_reminder', 'day_reminder', 'no_show', 'welcome', 'referrer_arrival', 'event_changed'], true)) {
                array_push($optional, 'slot_start', 'slot_end', 'companions', 'change_deadline');
            }
            if ($kind === 'digital_invitation') {
                $variables[] = 'catalog';
                $hidden[] = 'catalog';
                array_push($optional, 'full_catalog_link', 'slug_catalog_link');
            }
            if ($kind === 'printed_delivery') {
                $optional[] = 'delivered_at';
            }
            if ($kind === 'referrer_arrival') {
                array_push($optional, 'referrer_name', 'arrived_at');
            }
            if ($kind === 'event_changed') {
                $optional[] = 'change_summary';
            }
            $timing = match ($kind) {
                'response_reminder' => ['delay_hours' => self::field('timing_after_invitation_hours', 24, 1, 720)],
                'response_final' => ['before_minutes' => self::field('timing_before_deadline', 1440, 1)],
                'attendance_reminder' => ['before_minutes' => self::field('timing_before_slot', 180, 1)],
                'day_reminder' => ['before_minutes' => self::field('timing_before_slot', 1440, 1)],
                'no_show' => ['delay_minutes' => self::field('timing_after_grace', 0)],
                'feedback' => ['delay_minutes' => self::field('timing_after_event', 1440, 1)],
                default => [],
            };
            if (in_array($kind, ['response_reminder', 'response_final', 'no_show', 'feedback', 'day_reminder'], true)) {
                $timing += ['quiet_start' => self::field('timing_quiet_start', 21, 0, 23),
                    'quiet_end' => self::field('timing_quiet_end', 9, 0, 23),
                    'cooldown_minutes' => self::field('timing_cooldown', 60),
                    'daily_limit' => self::field('timing_daily_limit', 2, 1, 20)];
            }
            $descriptions = [];
            foreach (array_unique(array_merge($variables, $optional)) as $variable) {
                $descriptions[$variable] = 'cheft-rsvp::ui.sms_variables.'.$variable;
            }
            $registry->channel('rsvp_'.$kind, 'rsvp', 'cheft-rsvp::ui.sms_'.$kind, $variables, false, null, $optional, $hidden,
                ['sensitive' => false, 'timing' => $timing, 'descriptions' => $descriptions]);
        }
        $registry->channel('rsvp_reception_otp', 'rsvp', 'cheft-rsvp::ui.sms_reception_otp', ['code'], true,
            options: ['sensitive' => true]);
    }
}
