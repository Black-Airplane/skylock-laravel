<?php

use BlackAirplane\SkyLockReporter\Dashboards;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Telescope\Telescope;

/*
 * The questions DashboardsTest asks, asked of the real Telescope, Horizon
 * and Pulse, and each answer held against what a visitor's request to the
 * dashboard actually gets. The other file only knows each package as it
 * was read once; this one fails when a release changes a route's name, the
 * middleware its config ships with, or how its check is asked.
 *
 * CI installs the three on every Laravel they support (SKYLOCK_DASHBOARDS=1).
 */

beforeEach(function () {
    if (getenv('SKYLOCK_DASHBOARDS') !== '1') {
        $this->markTestSkipped('Runs with Telescope, Horizon and Pulse installed: SKYLOCK_DASHBOARDS=1.');
    }
});

afterEach(function () {
    if (getenv('SKYLOCK_DASHBOARDS') === '1') {
        Telescope::$authUsing = null;
        Horizon::$authUsing = null;
    }
});

/**
 * The app has the dashboards: each one's provider registered and booted,
 * as package discovery does it.
 *
 * @param  array<string, mixed>  $config  set first, as the app's own config files would
 */
function dashboardsInstalled(array $config = []): void
{
    // The dashboards' pages are behind the `web` middleware, which needs a key for its cookies.
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), ...$config]);
    foreach (['Livewire\\LivewireServiceProvider', 'Laravel\\Telescope\\TelescopeServiceProvider', 'Laravel\\Horizon\\HorizonServiceProvider', 'Laravel\\Pulse\\PulseServiceProvider'] as $provider) {
        app()->register($provider);
    }
}

/**
 * What a visitor who isn't signed in gets from each dashboard's front page:
 * refused (403), or anything else.
 *
 * @return array<string, bool>
 */
function visitorIsRefused(): array
{
    $refused = [];
    foreach (['telescope', 'horizon', 'pulse'] as $name) {
        $refused[$name] = test()->get('/'.config($name.'.path'))->getStatusCode() === 403;
    }

    return $refused;
}

it('finds each dashboard as it ships: enabled, at its usual address, and refusing a visitor', function () {
    dashboardsInstalled();

    expect(Dashboards::installed())->toBe([
        ['name' => 'telescope', 'enabled' => true, 'open' => false, 'defaultPath' => true],
        ['name' => 'horizon', 'enabled' => true, 'open' => false, 'defaultPath' => true],
        ['name' => 'pulse', 'enabled' => true, 'open' => false, 'defaultPath' => true],
    ])
        // And that's what a visitor's request gets.
        ->and(visitorIsRefused())->toBe(['telescope' => true, 'horizon' => true, 'pulse' => true]);
});

it('says a dashboard is open when the app’s rule lets anyone in, and a visitor gets past its check', function () {
    dashboardsInstalled();
    Telescope::auth(fn ($request) => true);
    Horizon::auth(fn ($request) => true);
    Gate::define('viewPulse', fn ($user = null) => true);

    expect(array_column(Dashboards::installed(), 'open', 'name'))->toBe(['telescope' => true, 'horizon' => true, 'pulse' => true])
        ->and(visitorIsRefused())->toBe(['telescope' => false, 'horizon' => false, 'pulse' => false]);
});

it('answers for each dashboard on its own', function () {
    dashboardsInstalled();
    Horizon::auth(fn ($request) => true);

    expect(array_column(Dashboards::installed(), 'open', 'name'))->toBe(['telescope' => false, 'horizon' => true, 'pulse' => false])
        ->and(visitorIsRefused())->toBe(['telescope' => true, 'horizon' => false, 'pulse' => true]);
});

it('says a dashboard that’s switched off isn’t enabled', function () {
    dashboardsInstalled(['telescope.enabled' => false]);

    expect(array_column(Dashboards::installed(), 'enabled', 'name'))->toBe(['telescope' => false, 'horizon' => true, 'pulse' => true])
        ->and(array_column(Dashboards::installed(), 'open', 'name')['telescope'])->toBeNull();
});

it('says where a dashboard has been moved only as not at its usual address', function () {
    dashboardsInstalled(['horizon.path' => 'internal/queues']);

    expect(array_column(Dashboards::installed(), 'defaultPath', 'name'))->toBe(['telescope' => true, 'horizon' => false, 'pulse' => true])
        // Moved, and its own check still decides.
        ->and(array_column(Dashboards::installed(), 'open', 'name')['horizon'])->toBeFalse()
        ->and(visitorIsRefused()['horizon'])->toBeTrue();
});

it('says it couldn’t tell once the app puts its own middleware on a dashboard', function () {
    dashboardsInstalled(['horizon.middleware' => ['web', 'auth']]);
    Horizon::auth(fn ($request) => true);

    expect(array_column(Dashboards::installed(), 'open', 'name')['horizon'])->toBeNull();
});
