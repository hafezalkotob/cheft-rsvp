<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\ClubLevel;
use App\Models\User;
use App\Support\DatePresenter;
use Carbon\CarbonImmutable;
use Hafezalkotob\CheftRsvp\Models\EventAudit;

final class EventTimeline
{
    public function changes(EventAudit $audit): array
    {
        $data = $audit->data ?? [];
        $before = $data['previous'] ?? [];
        $after = $data['current'] ?? array_diff_key($data, ['previous' => true]);
        $rows = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if ($key === 'id') {
                continue;
            }
            $old = $this->value($key, $before[$key] ?? null);
            $new = $this->value($key, $after[$key] ?? null);
            if ($old !== $new) {
                $rows[] = ['label' => __('cheft-rsvp::ui.'.match ($key) {
                    'title' => 'event_title', 'mode' => 'invitation_mode', 'levels' => 'allowed_levels',
                    'methods', 'rules' => 'invitation_methods', 'default_invitation_methods' => 'default_invitation_method',
                    'delivery_notification_minutes' => 'delivery_delay', 'is_vip' => 'vip', default => $key,
                }), 'before' => $old, 'after' => $new];
            }
        }

        return $rows;
    }

    private function value(string $key, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }
        if (in_array($key, ['starts_at', 'ends_at', 'response_deadline', 'change_deadline'], true)) {
            return app(DatePresenter::class)->dateTime(CarbonImmutable::parse($value));
        }
        if (in_array($key, ['enabled', 'is_vip', 'catalog_private', 'restrict_club_levels'], true)) {
            return __('cheft-rsvp::ui.'.($value ? 'enabled' : 'disabled'));
        }
        if ($key === 'operators') {
            return User::withTrashed()->whereIn('id', $value)->get()->map->displayName()->implode(' - ') ?: '—';
        }
        if ($key === 'levels') {
            return ClubLevel::whereIn('id', $value)->get()->map->title()->implode(' - ') ?: '—';
        }
        if (is_array($value)) {
            return collect($value)->map(function ($methods, $id): string {
                if (is_array($methods)) {
                    return (ClubLevel::find($id)?->title() ?? '#'.$id).': '.implode(' / ', array_map(fn ($method) => __('cheft-rsvp::ui.'.$method), $methods));
                }

                return __('cheft-rsvp::ui.'.$methods);
            })->implode(' · ');
        }
        if (in_array($key, ['status', 'invitation_mode', 'mode'], true)) {
            return __('cheft-rsvp::ui.'.($key === 'status' ? $value : 'mode_'.$value));
        }

        return (string) $value;
    }
}
