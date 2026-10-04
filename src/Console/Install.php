<?php

namespace Hafezalkotob\CheftRsvp\Console;

use App\Models\Permission;
use App\Support\ModuleRegistry;
use Hafezalkotob\CheftRsvp\RsvpServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class Install extends Command
{
    protected $signature = 'cheft-rsvp:install';

    protected $description = 'Validate the Cheft module API and register RSVP permissions without changing roles';

    public function handle(): int
    {
        if (
            ! class_exists(ModuleRegistry::class)
            || ! defined(ModuleRegistry::class.'::API_VERSION')
            || ModuleRegistry::API_VERSION !== 1
        ) {
            $this->error(
                'This package requires Cheft module API v1. Update Cheft before installing RSVP.'
            );

            return self::FAILURE;
        }
        if (! Schema::hasTable('rsvp_events')) {
            $this->error('Run php artisan migrate first.');

            return self::FAILURE;
        }
        foreach (RsvpServiceProvider::PERMISSIONS as $group => $names) {
            foreach ($names as $name) {
                Permission::firstOrCreate(['name' => $name], ['group' => $group]);
            }
        }
        $this->call('vendor:publish', ['--tag' => 'cheft-rsvp-assets', '--force' => true]);
        $this->info('RSVP installed. Configure SMS patterns, start the queue worker, then assign permissions in Cheft.');

        return self::SUCCESS;
    }
}
