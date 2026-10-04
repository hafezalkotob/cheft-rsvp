<?php

namespace Hafezalkotob\CheftRsvp;

use App\Models\User;
use App\Support\ModuleRegistry;
use App\Support\SettingsTabRegistry;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Cheft\SettingsData;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class RsvpServiceProvider extends ServiceProvider
{
    public const PERMISSIONS = ['rsvp' => ['rsvp.manage', 'rsvp.invite', 'rsvp.report', 'rsvp.checkin', 'rsvp.override'], 'settings.rsvp' => ['settings.rsvp.view', 'settings.rsvp.update']];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cheft-rsvp.php', 'cheft-rsvp');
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
                                ],
                                'permission' => 'rsvp.manage',
                            ],
                            [
                                'label' => 'cheft-rsvp::ui.invite',
                                'route' => 'rsvp.admin.users',
                                'active' => 'rsvp.admin.users',
                                'permission' => 'rsvp.invite',
                            ],
                            [
                                'label' => 'cheft-rsvp::ui.reports',
                                'route' => 'rsvp.admin.reports',
                                'active' => 'rsvp.admin.report*',
                                'permission' => 'rsvp.report',
                            ],
                            [
                                'label' => 'cheft-rsvp::ui.reception',
                                'route' => 'rsvp.reception.index',
                                'active' => 'rsvp.reception.*',
                                'permission' => 'rsvp.checkin',
                            ],
                        ],
                    ],
                    [
                        'area' => 'account',
                        'label' => 'cheft-rsvp::ui.my_invitations',
                        'route' => 'rsvp.mine',
                        'active' => 'rsvp.mine*',
                        'permission' => null,
                    ],
                    [
                        'area' => 'account',
                        'label' => 'cheft-rsvp::ui.reception',
                        'route' => 'rsvp.reception.index',
                        'active' => 'rsvp.reception.*',
                        'permission' => 'rsvp.checkin',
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
