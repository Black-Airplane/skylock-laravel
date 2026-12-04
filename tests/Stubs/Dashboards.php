<?php

/*
 * Telescope, Horizon and Pulse as far as the reporter touches them, for an
 * app that has them installed: each one's permission check, written as the
 * real one is. CI also runs the reporter against the real packages
 * (RealDashboardsTest), where these aren't loaded.
 */

namespace Laravel\Telescope {
    if (! class_exists(Telescope::class)) {
        class Telescope
        {
            public static $authUsing;

            public static function auth($callback)
            {
                static::$authUsing = $callback;

                return new static;
            }

            public static function check($request)
            {
                return (static::$authUsing ?: function () {
                    return app()->environment('local');
                })($request);
            }
        }
    }
}

namespace Laravel\Horizon {
    if (! class_exists(Horizon::class)) {
        class Horizon
        {
            public static $authUsing;

            public static function auth($callback)
            {
                static::$authUsing = $callback;

                return new static;
            }

            public static function check($request)
            {
                return (static::$authUsing ?: function () {
                    return app()->environment('local');
                })($request);
            }
        }
    }
}

namespace Laravel\Pulse {
    if (! class_exists(Pulse::class)) {
        class Pulse {}
    }
}
