<?php

namespace Hafezalkotob\CheftRsvp;

use App\Events\CollectSmsHealth;
use App\Events\SmsStatusChanged;
use App\Models\ClubLevel;
use App\Models\User;
use App\Sms\SmsRegistry;
use App\Sms\SmsSourceRegistry;
use App\Support\DashboardWidgetRegistry;
use App\Support\LoginDestinationRegistry;
use App\Support\ModuleRegistry;
use App\Support\SettingsTabRegistry;
use App\Support\UserProfileTabRegistry;
use Hafezalkotob\CheftDispatch\Events\ShipmentChanged;
use Hafezalkotob\CheftRsvp\Cheft\CheftSms;
use Hafezalkotob\CheftRsvp\Cheft\DashboardInvitations;
use Hafezalkotob\CheftRsvp\Cheft\EffectiveClubAudience;
use Hafezalkotob\CheftRsvp\Cheft\InvitationsTab;
use Hafezalkotob\CheftRsvp\Cheft\RecordSmsStatus;
use Hafezalkotob\CheftRsvp\Cheft\SettingsData;
use Hafezalkotob\CheftRsvp\Cheft\SmsChannels;
use Hafezalkotob\CheftRsvp\Cheft\SmsSource;
use Hafezalkotob\CheftRsvp\Contracts\ClubAudience;
use Hafezalkotob\CheftRsvp\Contracts\Sms;
use Hafezalkotob\CheftRsvp\Models\Slot;
use Hafezalkotob\CheftRsvp\Services\InvitationDispatch;
use Hafezalkotob\CheftRsvp\Services\InvitationMethods;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;

final class RsvpServiceProvider extends ServiceProvider
{
    public const PERMISSIONS = ['rsvp' => ['rsvp.manage', 'rsvp.invite', 'rsvp.report', 'rsvp.checkin', 'rsvp.override'], 'settings.rsvp' => ['settings.rsvp.view', 'settings.rsvp.update']];

    public function register(): void
    {
        $this->app->afterResolving(ExceptionHandler::class,
            fn ($handler) => $handler->dontFlash(['reception_staff_code']));
        $this->callAfterResolving('events', fn ($events) => $events->listen(CollectSmsHealth::class, [Cheft\SmsHealth::class, 'handle']));
        $this->mergeConfigFrom(__DIR__.'/../config/cheft-rsvp.php', 'cheft-rsvp');
        config(['queue.worker_queues' => array_values(array_unique([
            ...config('queue.worker_queues', []), config('cheft-rsvp.queue', 'sms'),
        ]))]);
        $defaults = require __DIR__.'/../config/cheft-rsvp.php';
        config(['cheft-rsvp.messages' => array_replace($defaults['messages'], config('cheft-rsvp.messages', []))]);
        $this->app->bindIf(Sms::class, CheftSms::class);
        $this->app->singleton(InvitationMethods::class);
        $this->app->bindIf(ClubAudience::class, EffectiveClubAudience::class);
        $this->callAfterResolving(SmsRegistry::class, fn ($registry) => SmsChannels::register($registry));
        $this->callAfterResolving(SmsSourceRegistry::class, fn ($registry) => $registry->register(SmsSource::class));
        $this->app->singletonIf(SettingsTabRegistry::class);
        $groups = config('access.permissions', []);
        foreach (self::PERMISSIONS as $group => $names) {
            $groups[$group] = array_values(array_unique(array_merge($groups[$group] ?? [], $names)));
        }
        config(['access.permissions' => $groups]);
        config(['sms.messages' => array_replace(SmsChannels::defaults(), config('cheft-rsvp.messages', []), config('sms.messages', []))]);
        if ($this->app->runningInConsole()) {
            $this->commands([Console\Install::class, Console\Prune::class, Console\DispatchPending::class, Console\DedupeQueue::class]);
        }
    }

    public function boot(): void
    {
        if (class_exists(DashboardWidgetRegistry::class)) {
            app(DashboardWidgetRegistry::class)->register('primary', 'rsvp-invitations', DashboardInvitations::class, 'personal', 10);
        }
        Event::listen(SmsStatusChanged::class, [RecordSmsStatus::class, 'handle']);
        Gate::define('rsvp.events', fn (User $u): bool => $u->can('rsvp.manage') || $u->can('rsvp.workspace') || $u->can('rsvp.checkin'));
        $this->app->booted(function (): void {
            if (class_exists(ShipmentChanged::class)) {
                Event::listen(ShipmentChanged::class, [InvitationDispatch::class, 'shipmentChanged']);
            }
        });
        $this->callAfterResolving(Schedule::class, function ($schedule): void {
            $schedule->command('cheft-rsvp:dispatch-pending')->everyMinute()->withoutOverlapping(30)->runInBackground()->when(fn () => Schema::hasTable('rsvp_messages'));
        });
        ClubLevel::deleting(function ($level): void {
            if (Models\Event::whereHas('clubLevels', fn ($q) => $q->where('club_levels.id', $level->id))->exists()) {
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
        // Host permission gates are registered during boot; apply module rules after all providers.
        $this->app->booted(function (): void {
            foreach (self::PERMISSIONS as $names) {
                foreach ($names as $name) {
                    Gate::define($name, fn (User $u): bool => ! $u->trashed() && ! $u->isRestricted() && ($u->hasPermission($name) || ($name === 'rsvp.checkin' && app(Services\OperatorAccess::class)->assignedAnywhere($u))));
                }
            }
        });
        app(LoginDestinationRegistry::class)->register('rsvp-reception', Cheft\ReceptionDestination::class);
        Gate::define('rsvp.workspace', fn (User $u): bool => $u->can('rsvp.report') || ($u->can('rsvp.invite') && $u->can('users.view')));
        if (class_exists(ModuleRegistry::class)) {
            $this->app->singletonIf(ModuleRegistry::class);
            app(ModuleRegistry::class)->register('rsvp', [
                'name' => 'cheft-rsvp::ui.title', 'version' => '1.0.0',
                'views' => ['settings.rsvp.actions' => ['cheft-rsvp::settings.actions']],
                'camera_routes' => ['rsvp.reception.index' => 'rsvp.checkin'],
                'private_routes' => ['rsvp.*'],
                'preview_read_routes' => ['rsvp.event.show', 'rsvp.mine', 'rsvp.legacy.panel.mine', 'rsvp.legacy.mine', 'rsvp.guest.show', 'rsvp.guest.qr', 'rsvp.admin.index', 'rsvp.admin.create', 'rsvp.admin.show', 'rsvp.admin.edit', 'rsvp.admin.event.guests', 'rsvp.admin.report', 'rsvp.admin.invitation.plan', 'rsvp.admin.visits', 'rsvp.admin.operators.index', 'rsvp.admin.invitation.history', 'rsvp.admin.invitation.preview', 'rsvp.reception.index', 'rsvp.reception.exception', 'rsvp.reception.code', 'rsvp.reception.guest'],
                'preview_navigation_posts' => ['rsvp.mine.open', 'rsvp.legacy.mine.open'],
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
                                    'rsvp.admin.event.guests',
                                    'rsvp.reception.*',
                                ],
                                'permission' => 'rsvp.events',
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
