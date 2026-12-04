<?php

namespace BlackAirplane\SkyLockReporter;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Telescope, Horizon and Pulse, when the app has them: whether each one's
 * pages are registered, whether it's at its usual address, and what its own
 * permission check answers a visitor nobody has signed in as.
 *
 * Each decides who gets in with a check the app defines, and each one's
 * default lets nobody in outside local development. The reporter asks that
 * same check, inside the app, the question a visitor's request would ask
 * it. Nothing is requested from outside, no page is loaded, and only yes,
 * no or "couldn't tell" leaves the app.
 *
 * It isn't whether anyone can reach the dashboard: a login in front of it,
 * a firewall or a proxy may still stop them. When the app has put its own
 * middleware on the dashboard, the check isn't what decides, and the answer
 * is "couldn't tell".
 */
final class Dashboards
{
    /**
     * The visitor's address: one reserved for examples, so it's nobody's,
     * and above all not this server's own, which an app may let straight in.
     */
    private const VISITOR = '203.0.113.7';

    /**
     * Each dashboard's class, the name of the route to its front page, and
     * the middleware its config ships with. With that middleware, the
     * dashboard's own check is what decides who gets in.
     */
    private const DASHBOARDS = [
        'telescope' => [
            'class' => 'Laravel\\Telescope\\Telescope',
            'route' => 'telescope',
            'middleware' => ['web', 'Laravel\\Telescope\\Http\\Middleware\\Authorize'],
        ],
        'horizon' => [
            'class' => 'Laravel\\Horizon\\Horizon',
            'route' => 'horizon.index',
            'middleware' => ['web'],
        ],
        'pulse' => [
            'class' => 'Laravel\\Pulse\\Pulse',
            'route' => 'pulse',
            'middleware' => ['web', 'Laravel\\Pulse\\Http\\Middleware\\Authorize'],
        ],
    ];

    /**
     * The dashboards the app has installed. `enabled`: its pages are
     * registered. `open`: its own check would let in a visitor who isn't
     * signed in; null when it isn't enabled, the check couldn't be asked,
     * or the app's own middleware decides instead. `defaultPath`: it's at
     * the address it ships with.
     *
     * @return list<array{name: string, enabled: bool, open: bool|null, defaultPath: bool}>
     */
    public static function installed(): array
    {
        $installed = [];
        foreach (self::DASHBOARDS as $name => $dashboard) {
            if (! self::has($dashboard['class'])) {
                continue;
            }

            $enabled = self::registered($dashboard['route']);
            $installed[] = [
                'name' => $name,
                'enabled' => $enabled,
                'open' => $enabled && config($name.'.middleware') === $dashboard['middleware'] ? self::open($name) : null,
                'defaultPath' => config($name.'.path') === $name && config($name.'.domain') === null,
            ];
        }

        return $installed;
    }

    /**
     * Whether the app has a dashboard's package: none of them is something the reporter needs.
     */
    private static function has(string $class): bool
    {
        return class_exists($class);
    }

    private static function registered(string $route): bool
    {
        $routes = Route::getRoutes();
        if ($routes->hasNamedRoute($route)) {
            return true;
        }

        // A name given to a route after it was added isn't in the lookup until that's rebuilt.
        foreach ($routes->getRoutes() as $candidate) {
            if ($candidate->getName() === $route) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the dashboard's own check answers a visitor. For as long as it's
     * asked, the visitor's request is the app's current one, so a check
     * that reads `request()` sees the visitor and not the scheduler.
     */
    private static function open(string $name): ?bool
    {
        $visitor = Request::create('/'.$name, 'GET', server: ['REMOTE_ADDR' => self::VISITOR]);
        $visitor->setUserResolver(fn () => null);
        $current = app()->bound('request') ? app('request') : null;

        try {
            app()->instance('request', $visitor);

            return (bool) match ($name) {
                // The app's own rule, given to Telescope::auth() or Horizon::auth().
                'telescope', 'horizon' => self::DASHBOARDS[$name]['class']::check($visitor),
                // Pulse asks the app's `viewPulse` gate.
                default => app(Gate::class)->forUser(null)->allows('viewPulse'),
            };
        } catch (Throwable) {
            // A check that fails without someone signed in doesn't say who it would let in.
            return null;
        } finally {
            $current === null ? app()->forgetInstance('request') : app()->instance('request', $current);
        }
    }
}
