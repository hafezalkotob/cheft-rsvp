<?php

namespace Hafezalkotob\CheftRsvp;

use App\Models\ClubLevel;
use App\Models\User;
use App\Support\ModuleRegistry;
use App\Support\SettingsTabRegistry;
use App\Support\UserProfileTabRegistry;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Cheft\InvitationsTab;
use Hafezalkotob\CheftRsvp\Cheft\SettingsData;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;

final class RsvpServiceProvider extends ServiceProvider
{
    public const PERMISSIONS = ['rsvp' => ['rsvp.manage', 'rsvp.invite', 'rsvp.report', 'rsvp.checkin', 'rsvp.override'], 'settings.rsvp' => ['settings.rsvp.view', 'settings.rsvp.update']];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cheft-rsvp.php', 'cheft-rsvp');
        $defaults = require __DIR__.'/../config/cheft-rsvp.php';
        config(['cheft-rsvp.messages' => array_replace($defaults['messages'], config('cheft-rsvp.messages', []))]);
        $this->app->bindIf(Sms::class, CheftSms::class);
        $this->app->singletonIf(SettingsTabRegistry::class);
        $groups = config('access.permissions', []);
        foreach (self::PERMISSIONS as $group => $names) {
            $groups[$group] = array_values(array_unique(array_merge($groups[$group] ?? [], $names)));
        }
        config(['access.permissions' => $groups]);
        config(['sms.messages' => array_replace(config('cheft-rsvp.messages', []), config('sms.messages', []))]);
        if ($this->app->runningInConsole()) {
            $this->commands([Console\Install::class, Console\Prune::class, Console\DispatchPending::class]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            if (class_exists(\Hafezalkotob\CheftDispatch\Events\ShipmentChanged::class)) {
                \Illuminate\Support\Facades\Event::listen(\Hafezalkotob\CheftDispatch\Events\ShipmentChanged::class, [\Hafezalkotob\CheftRsvp\Services\InvitationDispatch::class, 'shipmentChanged']);
            }
        });
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule): void {
            $schedule->command('cheft-rsvp:dispatch-pending')->everyMinute()->withoutOverlapping(5)->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('rsvp_messages'));
        });
        ClubLevel::deleting(function ($level): void {
            if (\Hafezalkotob\CheftRsvp\Models\Event::whereHas('clubLevels', fn ($q) => $q->where('club_levels.id', $level->id))->exists()) {
                throw ValidationException::withMessages(['level' => __('cheft-rsvp::ui.level_in_use_by_events')]);
            }
            if (Slot::whereHas('clubLevels', fn ($levels) => $levels->where('club_levels.id', $level->id))->exists()) {
                throw ValidationException::withMessages(['level' => __('cheft-rsvp::ui.level_in_use_by_slots')]);
            }
        });
        app(UserProfileTabRegistry::class)->register('rsvp', InvitationsTab::class);
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cheft-rsvp');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'cheft-rsvp');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/cheft-rsvp.php' => config_path('cheft-rsvp.php')], 'cheft-rsvp-config');
        $this->publishes([__DIR__.'/../resources/assets' => public_path('vendor/cheft-rsvp')], 'cheft-rsvp-assets');
        app(SettingsTabRegistry::class)->register('rsvp', 'cheft-rsvp::ui.settings', 'settings.rsvp.view', 'settings.rsvp.update', 'cheft-rsvp::settings.form', SettingsData::class);
        foreach (self::PERMISSIONS as $names) {
            foreach ($names as $name) {
                Gate::define($name, fn (User $u): bool => ! $u->trashed() && ! $u->isRestricted() && $u->hasPermission($name));
            }
        }
        if (class_exists(ModuleRegistry::class)) {
            $this->app->singletonIf(ModuleRegistry::class);
            app(ModuleRegistry::class)->register('rsvp', [
                'name' => 'cheft-rsvp::ui.title', 'version' => '1.0.0',
                'camera_routes' => ['rsvp.reception.index' => 'rsvp.checkin'],
                'private_routes' => ['rsvp.*'],
                'navigation' => [
                    [
                        'area' => 'panel',
                        'label' => 'cheft-rsvp::ui.title',
                        'active' => [
                            'rsvp.admin.*',
                            'rsvp.reception.*',
                        ],
                        'children' => [
                            [
                                'label' => 'cheft-rsvp::ui.events',
                                'route' => 'rsvp.admin.index',
                                'active' => [
                                    'rsvp.admin.index',
                                    'rsvp.admin.create',
                                    'rsvp.admin.edit',
                                    'rsvp.admin.show',
                                    'rsvp.admin.report',
                                    'rsvp.admin.invitation.*',
                                    'rsvp.admin.event.users',
                                ],
                                'permission' => 'rsvp.manage',
                            ],
                            [
                                'label' => 'cheft-rsvp::ui.reception',
                                'route' => 'rsvp.reception.index',
                                'active' => 'rsvp.reception.*',
                                'permission' => 'rsvp.checkin',
                            ],
                        ],
                    ],
                ],
            ]);
        }
        foreach (['fa_IR', 'en_US', 'fa', 'en'] as $locale) {
            $this->app['translator']->get('access.intro', [], $locale);
            $lines = [];
            foreach (self::PERMISSIONS as $group => $names) {
                $lines['access.groups.'.$group] = __('cheft-rsvp::ui.title', [], $locale);
                foreach ($names as $name) {
                    $lines['access.permissions.'.$name] = __('cheft-rsvp::ui.permission_'.str_replace('.', '_', $name), [], $locale);
                }
            }
            $this->app['translator']->addLines($lines, $locale);
        }
    }
}
