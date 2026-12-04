<?php

use BlackAirplane\SkyLockReporter\Dashboards;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Laravel\Telescope\Telescope;

/*
 * What Telescope, Horizon and Pulse's own permission checks answer a
 * visitor nobody has signed in as. Here against each one's check as its
 * source writes it (tests/Stubs/Dashboards.php); CI asks the real packages
 * the same questions (RealDashboardsTest).
 */

beforeAll(function () {
    require_once __DIR__.'/Stubs/Dashboards.php';
});

beforeEach(function () {
    // Each dashboard as its own config ships it.
    config([
        'telescope' => ['path' => 'telescope', 'domain' => null, 'middleware' => ['web', 'Laravel\\Telescope\\Http\\Middleware\\Authorize']],
        'horizon' => ['path' => 'horizon', 'domain' => null, 'middleware' => ['web']],
        'pulse' => ['path' => 'pulse', 'domain' => null, 'middleware' => ['web', 'Laravel\\Pulse\\Http\\Middleware\\Authorize']],
    ]);
    // And Pulse's gate as its provider defines it.
    Gate::define('viewPulse', fn ($user = null) => app()->environment('local'));
});

afterEach(function () {
    Telescope::$authUsing = null;
    Horizon::$authUsing = null;
});

/**
 * The dashboards' front pages, registered as each package registers its own.
 */
function dashboardsEnabled(string ...$names): void
{
    foreach ($names ?: ['telescope', 'horizon', 'pulse'] as $name) {
        Route::get("/{$name}", fn () => 'the dashboard')->name($name === 'horizon' ? 'horizon.index' : $name);
    }
}

/**
 * @return array<string, array{name: string, enabled: bool, open: bool|null, defaultPath: bool}>
 */
function dashboards(): array
{
    return array_column(Dashboards::installed(), null, 'name');
}

it('says each dashboard’s own check refuses a visitor, as each one ships', function () {
    dashboardsEnabled();

    expect(Dashboards::installed())->toBe([
        ['name' => 'telescope', 'enabled' => true, 'open' => false, 'defaultPath' => true],
        ['name' => 'horizon', 'enabled' => true, 'open' => false, 'defaultPath' => true],
        ['name' => 'pulse', 'enabled' => true, 'open' => false, 'defaultPath' => true],
    ]);
});

it('says a dashboard is open when the app’s own rule lets anyone in', function () {
    dashboardsEnabled();
    Telescope::auth(fn ($request) => true);
    Horizon::auth(fn ($request) => 1);
    Gate::define('viewPulse', fn ($user = null) => true);

    expect(array_column(Dashboards::installed(), 'open', 'name'))->toBe(['telescope' => true, 'horizon' => true, 'pulse' => true]);
});

it('says a dashboard is open in local development, where each one lets everyone in', function () {
    dashboardsEnabled();
    app()->detectEnvironment(fn () => 'local');

    expect(array_column(Dashboards::installed(), 'open', 'name'))->toBe(['telescope' => true, 'horizon' => true, 'pulse' => true]);
});

it('asks as a visitor nobody has signed in as', function () {
    dashboardsEnabled();
    Telescope::auth(fn ($request) => $request->user() !== null);
    Horizon::auth(fn ($request) => auth()->check());
    // A gate that needs someone signed in never lets a visitor through.
    Gate::define('viewPulse', fn (User $user) => true);

    expect(array_column(Dashboards::installed(), 'open', 'name'))->toBe(['telescope' => false, 'horizon' => false, 'pulse' => false]);
});

it('asks from an address that isn’t the server’s own, whichever way the rule reads it', function () {
    dashboardsEnabled('telescope', 'horizon');
    $before = app('request');
    $seen = [];
    Telescope::auth(function ($request) use (&$seen) {
        $seen[] = $request->ip();

        return in_array($request->ip(), ['127.0.0.1', '::1'], true);
    });
    Horizon::auth(function () use (&$seen) {
        $seen[] = request()->ip();

        return request()->ip() === '127.0.0.1';
    });

    expect(array_column(Dashboards::installed(), 'open', 'name'))->toBe(['telescope' => false, 'horizon' => false, 'pulse' => null])
        ->and($seen)->toBe(['203.0.113.7', '203.0.113.7'])
        // And the app's own request is back where it was.
        ->and(app('request'))->toBe($before);
});

it('says it couldn’t tell when the rule fails without someone signed in', function () {
    dashboardsEnabled();
    $before = app('request');
    Telescope::auth(fn ($request) => $request->user()->isAdmin());
    Horizon::auth(fn ($request) => throw new RuntimeException('connection to sentinel-host.internal refused'));
    Gate::define('viewPulse', fn ($user = null) => $user->email === 'sentinel@client.example');

    $installed = Dashboards::installed();

    expect(array_column($installed, 'open', 'name'))->toBe(['telescope' => null, 'horizon' => null, 'pulse' => null])
        ->and(json_encode($installed))->not->toContain('sentinel')
        ->and(app('request'))->toBe($before);
});

it('says it couldn’t tell when the app’s own middleware decides who gets in', function () {
    dashboardsEnabled();
    // Open by its own check, and behind a login the check knows nothing about.
    Horizon::auth(fn () => true);
    config(['horizon.middleware' => ['web', 'auth'], 'telescope.middleware' => ['web'], 'pulse.middleware' => ['web', 'can:sentinel-admin']]);

    $installed = Dashboards::installed();

    expect(array_column($installed, 'open', 'name'))->toBe(['telescope' => null, 'horizon' => null, 'pulse' => null])
        ->and(array_column($installed, 'enabled', 'name'))->toBe(['telescope' => true, 'horizon' => true, 'pulse' => true])
        ->and(json_encode($installed))->not->toContain('sentinel');
});

it('says a dashboard is installed and not enabled when its pages aren’t registered', function () {
    dashboardsEnabled('horizon');
    Telescope::auth(fn () => true);

    expect(dashboards())
        ->telescope->toBe(['name' => 'telescope', 'enabled' => false, 'open' => null, 'defaultPath' => true])
        ->horizon->toBe(['name' => 'horizon', 'enabled' => true, 'open' => false, 'defaultPath' => true])
        ->pulse->toBe(['name' => 'pulse', 'enabled' => false, 'open' => null, 'defaultPath' => true]);
});

it('finds a dashboard’s pages once the app’s routes are looked up by name, too', function () {
    dashboardsEnabled('pulse');
    Route::getRoutes()->refreshNameLookups();

    expect(dashboards()['pulse']['enabled'])->toBeTrue();
});

it('says whether a dashboard is at its usual address, never where it is', function () {
    dashboardsEnabled();
    config(['telescope.path' => 'internal/sentinel-debug', 'horizon.domain' => 'queues.sentinel-client.example']);

    $installed = Dashboards::installed();

    expect(array_column($installed, 'defaultPath', 'name'))->toBe(['telescope' => false, 'horizon' => false, 'pulse' => true])
        ->and(json_encode($installed))->not->toContain('sentinel');
});
