<?php

declare(strict_types=1);

use App\Console\Commands\MakeModuleCommand;
use App\Console\Commands\ModuleCacheCommand;
use App\Console\Commands\ModuleClearCommand;
use App\Console\Commands\ModuleListCommand;
use App\Console\Commands\ModuleSyncCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Modules\IvrMenus\Services\IvrPromptService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Thin wrappers that delegate to the underlying command classes while
// keeping these convenient command names (including the plural aliases).
// Each wrapper returns the wrapped command's exit code so scripts and CI
// can detect failures.
Artisan::command('module:cache', function () {
    return $this->call(ModuleCacheCommand::class);
})->purpose('Generate module cache files');

Artisan::command('module:clear', function () {
    return $this->call(ModuleClearCommand::class);
})->purpose('Remove module cache files');

Artisan::command('modules:cache', function () {
    return $this->call(ModuleCacheCommand::class);
})->purpose('Generate module cache files');

Artisan::command('modules:clear', function () {
    return $this->call(ModuleClearCommand::class);
})->purpose('Remove module cache files');

Artisan::command('modules:list', function () {
    return $this->call(ModuleListCommand::class);
})->purpose('List registered modules');

Artisan::command('modules:sync {--only-local}', function () {
    return $this->call(ModuleSyncCommand::class, [
        '--only-local' => $this->option('only-local'),
    ]);
})->purpose('Synchronize module manifests from the filesystem into the database');

Artisan::command('make:module {name} {--display-name=} {--description=} {--category=}', function () {
    return $this->call(MakeModuleCommand::class, [
        'name' => $this->argument('name'),
        '--display-name' => $this->option('display-name'),
        '--description' => $this->option('description'),
        '--category' => $this->option('category'),
    ]);
})->purpose('Scaffold a new module');

Schedule::command('media:reconcile --retry-failed --delete-orphans')
    ->daily()
    ->withoutOverlapping();

Schedule::call(fn () => app(IvrPromptService::class)->reconcile())
    ->name('ivr-prompts:reconcile')
    ->everyFiveMinutes()
    ->when(fn (): bool => Schema::hasTable('ivr_menu_prompts'))
    ->withoutOverlapping();

Schedule::command('broadcast:reconcile-outcomes')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Reconcile call records that exhausted their delivery retries into MariaDB.
// The scheduler's sandbox must be able to write the CDR spool and quarantine
// directories (see tallpbx-scheduler.service).
Schedule::command('cdr:drain-spool')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Report CDR records that did not land. The ingestion path fails soft at every
// layer, so without this scheduled check a broken fast entry looks healthy.
Schedule::command('cdr:health')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('security:verify')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('security:reconcile')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// The hourly tick is cheap for feeds configured with longer intervals: the
// command itself honours each feed's own sync_interval and skips the rest.
Schedule::command('security:sync-threat-feeds')
    ->hourly()
    ->withoutOverlapping();

// Weekly Geo-IP zone refresh keeps country allow/deny sets current; the
// command itself skips disabled or country-less geo rules, so scheduling
// is safe for every install.
Schedule::command('security:sync-geoip')
    ->weekly()
    ->withoutOverlapping();

Schedule::command('certificates:renew')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/certificates-renewal.log'));
