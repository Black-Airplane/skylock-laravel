<?php

namespace BlackAirplane\SkyLockReporter;

use Composer\InstalledVersions;
use Throwable;

/**
 * What a deploy left in this app that production doesn't need: Composer's
 * dev-only packages, dashboards a visitor might open, and what sits at the
 * top of public/ beside the app's own files. It works wherever the app
 * runs, a container included.
 *
 * It sends counts, yes or no, and names from the fixed lists below: never a
 * package's name that isn't on a list, and never a file's name.
 */
final class AppFacts
{
    /**
     * Development tools, by the Composer package each comes in. Only these
     * are ever named, and only when they were installed as dev-only.
     */
    private const DEV_TOOLS = [
        'barryvdh/laravel-debugbar' => 'debugbar',
        'fruitcake/laravel-debugbar' => 'debugbar',
        'spatie/laravel-ignition' => 'ignition',
        'facade/ignition' => 'ignition',
        'laravel/telescope' => 'telescope',
        'itsgoingd/clockwork' => 'clockwork',
        'spatie/laravel-web-tinker' => 'web-tinker',
        'spatie/laravel-ray' => 'ray',
        'spatie/ray' => 'ray',
        'laravel/dusk' => 'dusk',
        'phpunit/phpunit' => 'phpunit',
        'laravel/sail' => 'sail',
        'laravel/boost' => 'boost',
    ];

    /**
     * Tools recognised at the top of public/ by the name they're usually
     * left under. A match says the name is there, not what the file does.
     */
    private const PUBLIC_TOOLS = [
        'adminer' => '/^adminer([-_.][^\/]*)?\.php$/i',
        'phpinfo' => '/^(phpinfo|php_info|info)\.php$/i',
        'phpmyadmin' => '/^(phpmyadmin|pma)$/i',
        'tinyfilemanager' => '/^tinyfilemanager\.php$/i',
    ];

    /**
     * Laravel Cloud's own health check, which it puts at the top of public/
     * in every app it runs, always under this name ("Laravel Cloud" in
     * base64). There it isn't something a deploy left behind. Anywhere
     * else a file by this name is counted like any other.
     */
    private const CLOUD_HEALTH_CHECK = 'healthz-TGFyYXZlbCBDbG91ZCAK.php';

    /**
     * Sign-in tokens by how each kind starts, which is all that's ever
     * looked at of one. Only the kind leaves the server.
     */
    private const TOKEN_KINDS = [
        'ghs_' => 'github-app',
        'ghp_' => 'github-personal',
        'github_pat_' => 'github-personal',
        'gho_' => 'github-oauth',
        'ghu_' => 'github-app-user',
        'glpat-' => 'gitlab-personal',
    ];

    /** A database dump or an archive, by how its name ends. */
    private const DUMP = '/\.(sql|dump|bak|tar|tgz|zip|7z|rar)(\.(gz|bz2|xz|zip))?$/i';

    /**
     * Tests say what Composer installed: each package's name, and whether it's dev-only.
     *
     * @var array<string, bool>|null
     */
    public static ?array $installed = null;

    /**
     * @return array{devPackages: int|null, devTools: list<string>|null, dashboards: list<array{name: string, enabled: bool, open: bool|null, defaultPath: bool}>|null, public: array{envFile: bool, gitFolder: bool, phpFiles: int, known: list<string>, dumps: int}|null, git: array{remoteToken: string, configReadableByAll: bool|null}|null}
     */
    public static function collect(): array
    {
        $dev = self::attempt(self::devPackages(...));

        return [
            'devPackages' => $dev === null ? null : count($dev),
            'devTools' => $dev === null ? null : self::tools($dev),
            'dashboards' => self::attempt(Dashboards::installed(...)),
            'public' => self::attempt(self::publicFolder(...)),
            // From 0.8.
            'git' => self::attempt(self::git(...)),
        ];
    }

    /**
     * Whether the checkout the app runs from keeps a sign-in token in its
     * remote's address (https://name:token@github.com/…), where a deploy
     * tool or a person put it, and whether every account on the server can
     * read the file it's in. A token there opens whatever its owner can
     * open, for as long as it lasts, to anyone who can read that file.
     *
     * What leaves is the kind of token, from the list above (`other` for
     * one it doesn't know, `none` for no token), and a yes or no. Never the
     * token, the address, or who it signs in as. Null when the app isn't a
     * git checkout.
     *
     * @return array{remoteToken: string, configReadableByAll: bool|null}|null
     */
    private static function git(): ?array
    {
        $file = base_path('.git/config');
        $settings = ServerFiles::readPath($file);
        if ($settings === null) {
            return null;
        }

        $kind = 'none';
        preg_match_all('/^\s*(?:push)?url\s*=\s*https?:\/\/([^\/@\s]+)@/mi', $settings, $remotes);
        foreach ($remotes[1] as $signIn) {
            // "name:token", "token:x-oauth-basic" or the token alone: a token is known by how it starts, wherever it sits.
            $parts = explode(':', $signIn, 2);
            $known = array_filter(self::TOKEN_KINDS, fn (string $start): bool => str_starts_with($parts[0], $start) || str_starts_with($parts[1] ?? '', $start), ARRAY_FILTER_USE_KEY);
            // A name with nothing after it says who signs in, not what signs them in.
            $found = $known !== [] ? reset($known) : (($parts[1] ?? '') !== '' ? 'other' : null);
            if ($found !== null) {
                $kind = $found;
                break;
            }
        }

        return ['remoteToken' => $kind, 'configReadableByAll' => ServerFiles::readableByAll($file)];
    }

    /**
     * The packages Composer installed only because development needs them
     * (`require-dev`), which `composer install --no-dev` leaves out, from
     * Composer's own record of what it installed.
     *
     * @return list<string>
     */
    private static function devPackages(): array
    {
        return array_keys(array_filter(self::$installed ?? self::installed()));
    }

    /**
     * @return array<string, bool>
     */
    private static function installed(): array
    {
        $packages = [];
        foreach (InstalledVersions::getAllRawData() as $record) {
            foreach ($record['versions'] as $name => $package) {
                // A package another one replaces or provides is listed without a version: it isn't installed.
                if (isset($package['version']) || isset($package['pretty_version'])) {
                    $packages[$name] ??= $package['dev_requirement'];
                }
            }
        }

        return $packages;
    }

    /**
     * @param  list<string>  $packages
     * @return list<string>
     */
    private static function tools(array $packages): array
    {
        $tools = array_values(array_unique(array_intersect_key(self::DEV_TOOLS, array_flip($packages))));
        sort($tools);

        return $tools;
    }

    /**
     * The top of public/ only: whether an environment file or a git folder
     * is there, how many PHP files besides index.php (and, on Laravel
     * Cloud, the health check it puts there itself), which of the tools
     * above, and how many database dumps and archives. Null when the folder
     * can't be listed.
     *
     * @return array{envFile: bool, gitFolder: bool, phpFiles: int, known: list<string>, dumps: int}|null
     */
    private static function publicFolder(): ?array
    {
        $names = ServerFiles::namesIn(public_path());
        if ($names === null) {
            return null;
        }

        $matching = fn (string $pattern): array => array_values(array_filter($names, fn (string $name): bool => preg_match($pattern, $name) === 1));
        $platforms = Stack::hosting() === 'laravel-cloud' ? [self::CLOUD_HEALTH_CHECK] : [];
        $known = array_keys(array_filter(self::PUBLIC_TOOLS, fn (string $pattern): bool => $matching($pattern) !== []));

        return [
            'envFile' => $matching('/^\.env(\.|$)/i') !== [],
            'gitFolder' => in_array('.git', $names, true),
            'phpFiles' => count(array_filter($matching('/\.php$/i'), fn (string $name): bool => strtolower($name) !== 'index.php' && ! in_array($name, $platforms, true))),
            'known' => $known,
            'dumps' => count($matching(self::DUMP)),
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private static function attempt(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }
}
