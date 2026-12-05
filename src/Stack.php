<?php

namespace BlackAirplane\SkyLockReporter;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * What this app runs on: the operating system and whether it's waiting on
 * security updates or a restart, the PHP running the scheduler and serving
 * web requests, which nginx is installed and whether it's the one running,
 * Laravel, the database and Redis versions and where
 * each lives, the deployed commit, the hosting, and whether an error monitor
 * is configured. From 0.7, on a server: the ports it listens on, which of a
 * fixed list of programs are running and since when, whether ufw is on and
 * how many programs were installed by hand. And everywhere, what a deploy
 * left in the app that production doesn't need (see AppFacts). From 0.8:
 * whether apt could refresh every source and whether dpkg left a package
 * half installed, the server's memory and how often it ran out, this app's
 * workers and whether a deploy left any running old code, whether the app
 * signs in to its database as a superuser, and how many failed jobs it keeps.
 *
 * It only reads plain files (through ServerFiles, the one class that reads
 * the server's) and asks PHP and the app's own connections; it never runs a
 * command. Of the database it asks two more things from 0.8, each one
 * read-only select: what the app's own account may do, and how many rows
 * the failed jobs table holds. It never reads a job. It sends names from fixed lists, versions, counts
 * and booleans: never a hostname, an address, a connection name or an
 * environment value. Where a database lives is worked out here, from its
 * host, into a name from a fixed list; the host never leaves the app.
 * Anything it can't read is sent as null.
 */
final class Stack
{
    /**
     * Error monitors, and the config each one is configured by. Only whether
     * it's set leaves the app.
     */
    private const ERROR_MONITORS = [
        'sentry.dsn',
        'bugsnag.api_key',
        'flare.key',
        'honeybadger.api_key',
        'logging.channels.rollbar.access_token',
        'nightwatch.token',
    ];

    /**
     * Where a database or cache lives, by the end of its host's name: the
     * provider runs and patches it. A host that matches none of these is
     * `other`; one on this machine is `local`; one on a private network
     * (an address like 10.0.0.5, or a one-word name like `mysql` from
     * Docker) is `private-network`, most likely another server we manage.
     */
    private const PROVIDERS = [
        '.rds.amazonaws.com' => 'aws-rds',
        '.cache.amazonaws.com' => 'aws-elasticache',
        '.neon.tech' => 'neon',
        '.upstash.io' => 'upstash',
        '.db.ondigitalocean.com' => 'digitalocean',
        '.laravel.cloud' => 'laravel-cloud',
        '.supabase.co' => 'supabase',
        '.supabase.com' => 'supabase',
        '.psdb.cloud' => 'planetscale',
        '.redis-cloud.com' => 'redis-cloud',
        '.redislabs.com' => 'redis-cloud',
        '.database.azure.com' => 'azure',
        '.redis.cache.windows.net' => 'azure',
    ];

    /** The package manager's own list of what's installed, on Debian and Ubuntu. */
    private const PACKAGES = '/var/lib/dpkg/status';

    /** That list is a few megabytes on a busy server; every other file read stops at 64 KB. */
    private const PACKAGES_BYTES = 16 * 1024 * 1024;

    /** apt's copy of what each of the server's sources offers, saved by every `apt update`. */
    private const APT_LISTS = '/var/lib/apt/lists';

    /** Where apt notes when its lists were refreshed and when automatic updates ran. */
    private const APT_STAMPS = '/var/lib/apt/periodic';

    /** ufw's own note of whether it's switched on. */
    private const UFW = '/etc/ufw/ufw.conf';

    /** Where a program installed by hand goes, and dpkg's lists of the files each package owns. */
    private const BY_HAND = ['/usr/local/bin', '/usr/local/sbin'];

    private const OWNED_FILES = '/var/lib/dpkg/info/*.list';

    /** Where dpkg says a package got to, when it stopped partway through installing it. */
    private const HALF_INSTALLED = ['half-installed', 'unpacked', 'half-configured', 'triggers-awaited', 'triggers-pending'];

    /** Where nginx writes its process id when it starts, and its program: every packager's nginx uses these. */
    private const NGINX_PID = '/run/nginx.pid';

    private const NGINX_PROGRAM = '/usr/sbin/nginx';

    /**
     * The only packages ever looked for in it, each under the product it
     * means. No other package's name or version leaves the server.
     */
    private const INSTALLED = [
        'nginx' => ['nginx', 'nginx-core', 'nginx-full', 'nginx-light', 'nginx-extras'],
    ];

    /**
     * Platforms, from variables only they set (their names, never their values).
     */
    private const HOSTING_VARIABLES = [
        'VAPOR_ARTIFACT_NAME' => 'vapor',
        'AWS_LAMBDA_FUNCTION_NAME' => 'aws-lambda',
        'DYNO' => 'heroku',
        'RENDER' => 'render',
        'FLY_APP_NAME' => 'fly',
        'K_SERVICE' => 'cloud-run',
        'WEBSITE_SITE_NAME' => 'azure-app-service',
        'RAILWAY_ENVIRONMENT' => 'railway',
        'PLATFORM_APPLICATION_NAME' => 'platform-sh',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function collect(): array
    {
        $os = self::attempt(self::os(...));
        $server = is_array($os) && $os['container'] === false && in_array($os['id'], ['ubuntu', 'debian'], true);
        // A note of which PHP served a request, from before the server's packages last changed, says
        // nothing about which one serves now: it's left out until a request since then writes another.
        $changed = $server ? self::packagesChangedAt() : null;
        $web = WebRuntime::read();
        $web = $web !== null && ($changed === null || $web['at'] >= $changed) ? $web : null;

        return [
            'schema' => 1,
            'os' => $os,
            'patching' => is_array($os) && $os['container'] === false ? self::attempt(fn (): ?array => self::patching($os['id'])) : null,
            'php' => [
                'cli' => PHP_VERSION,
                'web' => $web['version'] ?? null,
                'webSapi' => $web['sapi'] ?? null,
            ],
            'installed' => $server ? self::attempt(self::installed(...)) : null,
            'laravel' => app()->version(),
            'database' => self::attempt(self::database(...)),
            'cache' => self::attempt(self::redis(...)),
            'deployedCommit' => self::attempt(self::commit(...)),
            'hosting' => self::attempt(self::hosting(...)),
            'serverKey' => is_array($os) && $os['container'] === false ? self::serverKey() : null,
            'errorMonitoring' => self::attempt(self::errorMonitoring(...)),
            // From 0.7. What the server itself is doing, whichever app asks.
            'server' => $server ? [
                'listening' => self::attempt(Listening::ports(...)),
                'ufw' => self::attempt(self::ufw(...)),
                'processes' => self::attempt(Processes::running(...)),
                'handInstalledPrograms' => self::attempt(self::handInstalled(...)),
                // From 0.8.
                'memory' => self::attempt(self::memory(...)),
            ] : null,
            // And what a deploy left in this app that production doesn't need. From 0.8, on a server, which of
            // its workers are running; and everywhere, how many failed jobs it keeps.
            'app' => self::attempt(fn (): array => [
                ...AppFacts::collect(),
                'workers' => $server ? self::attempt(Workers::running(...)) : null,
                'failedJobs' => self::attempt(self::failedJobs(...)),
            ]),
        ];
    }

    /**
     * Changes with every deploy, and whenever the server's packages change
     * (an upgrade, unattended or not), so what the app runs on is read again
     * straight after either rather than up to an hour later. Only ever part
     * of a cache key: none of it leaves the app.
     */
    public static function deployFingerprint(): string
    {
        $mtime = fn (string $path): int|false => is_file($path) ? filemtime($path) : false;

        return sha1((string) json_encode([
            self::attempt(self::commit(...)),
            getenv('LARAVEL_CLOUD_DEPLOY_UUID'),
            getenv('FORGE_DEPLOY_COMMIT'),
            getenv('VAPOR_COMMIT_HASH'),
            // A deploy builds the dependencies and caches the config again,
            // and a changed environment variable means a new deploy.
            $mtime(base_path('vendor/composer/installed.php')),
            $mtime(app()->getCachedConfigPath()),
            self::packagesChangedAt(),
            // And when nginx or another program on the list starts: a restart after an upgrade is what puts the fix to work.
            ServerFiles::changedAt(self::NGINX_PID),
            self::attempt(Processes::starts(...)),
        ]));
    }

    /**
     * The distribution this server runs (`ubuntu`), or null when the app
     * isn't on a server of its own: a container, or not Linux.
     */
    public static function serverSystem(): ?string
    {
        $os = self::attempt(self::os(...));

        return is_array($os) && $os['container'] === false ? $os['id'] : null;
    }

    /**
     * @return array{type: string, id: string|null, version: string|null, container: bool}
     */
    private static function os(): array
    {
        $type = strtolower(PHP_OS_FAMILY);
        if ($type !== 'linux') {
            return ['type' => $type, 'id' => null, 'version' => null, 'container' => false];
        }

        $release = self::keyValues((string) ServerFiles::read('/etc/os-release'));
        $id = strtolower($release['ID'] ?? '');
        $version = $release['VERSION_ID'] ?? '';
        $cgroup = (string) ServerFiles::read('/proc/1/cgroup');

        return [
            'type' => 'linux',
            'id' => preg_match('/^[a-z0-9._-]{1,32}$/', $id) === 1 ? $id : null,
            'version' => preg_match('/^[0-9][0-9.]{0,15}$/', $version) === 1 ? $version : null,
            'container' => ServerFiles::exists('/.dockerenv') || preg_match('/docker|kubepods|containerd|libpod/', $cgroup) === 1 || getenv('KUBERNETES_SERVICE_HOST') !== false,
        ];
    }

    /**
     * Debian and Ubuntu only: pending security updates (on Ubuntu, counted
     * from apt's own lists; see securityUpdates()), whether a restart is
     * needed to finish installing them (since when, and whether it's for a
     * new kernel), which kernel is running (Ubuntu), whether security
     * updates install themselves, and whether Ubuntu Pro's extended support
     * is on. Other systems: null.
     *
     * From 0.7, whether automatic updates did run, which being switched on
     * doesn't say: the days apt last refreshed its lists, an automatic
     * update last ran to its end, and the daily job last finished without
     * an error, from the stamp files apt keeps for itself. And how many
     * installed packages are held back from updates. Days, not times: a
     * time would change what's sent several times a day.
     *
     * From 0.8, whether automatic updates are switched on is read from all
     * of apt's settings, as apt reads them, not one file. And what stops
     * them quietly: the day apt's own refresh last ended with no error
     * (`listsRefreshedOn` only says some source answered), the sources it
     * left behind when it last refreshed the rest, and how many packages
     * dpkg left half installed, which makes the nightly job give up before
     * it starts.
     *
     * @return array{securityUpdates: int|null, restartPending: bool|null, restartPendingSince: string|null, restartForKernel: bool|null, kernel: array{version: string, flavour: string}|null, autoUpdates: bool, extendedSupport: bool, listsRefreshedOn: string|null, autoUpdatesRanOn: string|null, autoUpdatesSucceededOn: string|null, held: int|null, listsRefreshedCleanlyOn: string|null, sourcesNotRefreshed: array{named: list<array{id: string, suite: string, since: string}>, unnamed: int}|null, halfInstalled: int|null}|null
     */
    private static function patching(?string $id): ?array
    {
        if (! in_array($id, ['ubuntu', 'debian'], true)) {
            return null;
        }

        // Ubuntu's own count, as update-notifier writes it for the login message.
        $notice = ServerFiles::read('/var/lib/update-notifier/updates-available');
        $security = null;
        if ($notice !== null) {
            $security = preg_match('/(\d+)\s+(?:of these\s+)?updates?\s+(?:are|is)\s+(?:standard\s+)?security updates?/i', $notice, $match) === 1 ? (int) $match[1] : 0;
        }

        if ($id === 'ubuntu') {
            $security = self::attempt(self::securityUpdates(...)) ?? $security;
        }

        $states = self::attempt(self::packageStates(...));

        return [
            'securityUpdates' => $security,
            ...self::restart(),
            'kernel' => $id === 'ubuntu' ? self::kernel() : null,
            'autoUpdates' => self::attempt(AptSettings::automaticUpdates(...)) ?? false,
            'extendedSupport' => ServerFiles::exists('/etc/apt/sources.list.d/ubuntu-esm-infra.sources') || ServerFiles::exists('/etc/apt/sources.list.d/ubuntu-esm-infra.list'),
            // apt touches this after every `apt update` that worked.
            'listsRefreshedOn' => self::day(self::APT_STAMPS.'/update-success-stamp'),
            // unattended-upgrade writes this when a run reaches its end, whatever it found to do.
            'autoUpdatesRanOn' => self::day(self::APT_STAMPS.'/unattended-upgrades-stamp'),
            // And the daily job touches this only when that run reported no error.
            'autoUpdatesSucceededOn' => self::day(self::APT_STAMPS.'/upgrade-stamp'),
            'held' => $states['held'] ?? null,
            // From 0.8. apt touches this only when every source answered,
            'listsRefreshedCleanlyOn' => self::day(self::APT_STAMPS.'/update-stamp'),
            // and these are the ones that didn't.
            'sourcesNotRefreshed' => self::attempt(AptSources::notRefreshed(...)),
            'halfInstalled' => $states['halfInstalled'] ?? null,
        ];
    }

    /**
     * The day (UTC) a file on the server was last written.
     */
    private static function day(string $file): ?string
    {
        $changed = ServerFiles::changedAt($file);

        return $changed === null ? null : gmdate('Y-m-d', $changed);
    }

    /**
     * How many installed packages are held back from updates (`apt-mark
     * hold`), and how many dpkg left partway through installing (unpacked
     * and not set up, or to be installed again), from dpkg's own list. An
     * upgrade that was cut short leaves these, and apt then refuses every
     * other install until someone finishes it. Only the counts leave the
     * server. Null when the list can't be read whole.
     *
     * @return array{held: int, halfInstalled: int}|null
     */
    private static function packageStates(): ?array
    {
        $held = 0;
        $half = 0;
        $whole = ServerFiles::eachEntry(ServerFiles::path(self::PACKAGES), function (array $entry) use (&$held, &$half): void {
            $status = $entry['Status'] ?? '';
            // Held and removed with its config left behind isn't installed, so there's nothing to hold back.
            if ($status === 'hold ok installed') {
                $held++;
            }
            // "install reinst-required half-installed": what's wanted, whether it must be installed again, and where it got to.
            $words = explode(' ', $status);
            if (($words[1] ?? '') === 'reinst-required' || in_array($words[2] ?? '', self::HALF_INSTALLED, true)) {
                $half++;
            }
        });

        return $whole ? ['held' => $held, 'halfInstalled' => $half] : null;
    }

    /**
     * How much memory and swap the server has, how many times its kernel
     * has killed a process for want of memory since it started, and the day
     * that was. How much is free this minute isn't sent: it would change
     * what's sent every time, and one reading an hour says little.
     *
     * @return array{totalMb: int, swapMb: int|null, oomKills: int|null, bootedOn: string|null}|null
     */
    private static function memory(): ?array
    {
        $memory = (string) ServerFiles::read('/proc/meminfo');
        if (preg_match('/^MemTotal:\s+(\d+) kB$/m', $memory, $total) !== 1) {
            return null;
        }

        $booted = Processes::bootedAt();

        return [
            'totalMb' => intdiv((int) $total[1], 1024),
            'swapMb' => preg_match('/^SwapTotal:\s+(\d+) kB$/m', $memory, $swap) === 1 ? intdiv((int) $swap[1], 1024) : null,
            'oomKills' => preg_match('/^oom_kill (\d+)$/m', (string) ServerFiles::read('/proc/vmstat'), $kills) === 1 ? (int) $kills[1] : null,
            'bootedOn' => $booted === null ? null : gmdate('Y-m-d', $booted),
        ];
    }

    /**
     * Whether ufw, the firewall Ubuntu ships, is switched on, from its own
     * config. Not installed is off. It says nothing about a firewall in
     * front of the server, or rules written straight to the kernel.
     */
    private static function ufw(): ?bool
    {
        if (! ServerFiles::exists(self::UFW)) {
            return false;
        }

        return match (strtolower(self::keyValues((string) ServerFiles::read(self::UFW))['ENABLED'] ?? '')) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }

    /**
     * How many programs someone put on the server by hand: what's in
     * /usr/local/bin and /usr/local/sbin that no package owns, by dpkg's
     * lists of each package's files. Nothing installed that way is in the
     * package manager's list, so nothing tells anyone when it needs an
     * update. Only the count leaves the server, never a name.
     */
    private static function handInstalled(): int
    {
        $programs = [];
        foreach (self::BY_HAND as $folder) {
            foreach (ServerFiles::matching($folder.'/*') ?? [] as $path) {
                $programs[substr($path, strlen(ServerFiles::$root))] = true;
            }
        }

        foreach ($programs === [] ? [] : ServerFiles::matching(self::OWNED_FILES) ?? [] as $list) {
            $owned = ServerFiles::readPath($list, self::PACKAGES_BYTES);
            // Packages aren't meant to put anything there, so nearly every list is passed over.
            if ($owned !== null && str_contains($owned, '/usr/local/')) {
                foreach (explode("\n", $owned) as $path) {
                    unset($programs[$path]);
                }
            }
        }

        return count($programs);
    }

    /**
     * How many installed packages have a newer version in the release's
     * security pocket (`noble-security`), from the two lists apt keeps
     * itself: what's installed (/var/lib/dpkg/status), and what each source
     * offers (/var/lib/apt/lists, saved by every `apt update`).
     *
     * Ubuntu's own count imagines `apt full-upgrade` and counts everything it
     * would take from the security pocket, new packages included. A library
     * that an upgrade from `-updates` newly needs counts as a security update
     * though nothing on the server is missing a fix, and unattended upgrades,
     * which only upgrade what's installed, never clear it. This counts only
     * what's installed. Newer is by dpkg's own order (DebianVersion),
     * whichever source the installed version came from, so a package that's
     * held back, or pinned to another source, still counts while the
     * security pocket has a version it doesn't.
     *
     * Only the count leaves the server, never a package's name or version.
     * Null when it can't tell (no lists for the release's security pocket,
     * lists apt keeps compressed, a list it can't read whole): Ubuntu's own
     * count is sent instead, never a guess of 0.
     */
    private static function securityUpdates(): ?int
    {
        $release = self::keyValues((string) ServerFiles::read('/etc/os-release'));
        $codename = $release['VERSION_CODENAME'] ?? $release['UBUNTU_CODENAME'] ?? '';
        $lists = preg_match('/^[a-z]{2,20}$/', $codename) === 1 ? self::securityLists($codename) : null;
        if ($lists === null) {
            return null;
        }

        /** @var array<string, string> $installed each installed package's version, by name and architecture */
        $installed = [];
        $whole = ServerFiles::eachEntry(ServerFiles::path(self::PACKAGES), function (array $entry) use (&$installed): void {
            // "install ok installed", or "hold ok installed": not removed, half-installed or only configured.
            if (str_ends_with($entry['Status'] ?? '', ' installed')) {
                $installed["{$entry['Package']}:{$entry['Architecture']}"] = $entry['Version'];
            }
        });
        if (! $whole || $installed === []) {
            return null;
        }

        /** @var array<string, true> $behind installed packages with a newer version in the security pocket */
        $behind = [];
        foreach ($lists as $list) {
            $whole = ServerFiles::eachEntry($list, function (array $entry) use ($installed, &$behind): void {
                $key = "{$entry['Package']}:{$entry['Architecture']}";
                if (isset($installed[$key]) && DebianVersion::compare($entry['Version'], $installed[$key]) > 0) {
                    $behind[$key] = true;
                }
            });
            if (! $whole) {
                return null;
            }
        }

        return count($behind);
    }

    /**
     * The release's security pocket's package lists, one per component and
     * architecture, from Ubuntu's own archive: its Release file says
     * `Origin: Ubuntu`, whichever mirror served it. Null when there are
     * none, or apt keeps them compressed (Docker's Ubuntu images do), since
     * reading those would take a command or an extension.
     *
     * @return non-empty-list<string>|null
     */
    private static function securityLists(string $codename): ?array
    {
        $pocket = "_dists_{$codename}-security_";
        $paths = ServerFiles::matching(self::APT_LISTS.'/*'.$pocket.'*');
        if ($paths === null) {
            return null;
        }

        $lists = [];
        foreach ($paths as $path) {
            if (preg_match('/^(.+'.preg_quote($pocket, '/').')[a-z0-9-]+_binary-[a-z0-9]+_Packages(.*)$/', basename($path), $match) !== 1) {
                continue;
            }
            if ($match[2] !== '') {
                return null;
            }
            if (self::fromUbuntu(dirname($path).'/'.$match[1])) {
                $lists[] = $path;
            }
        }

        return $lists === [] ? null : $lists;
    }

    /**
     * Whether a source's Release file, saved beside its lists, says it's
     * Ubuntu's archive. The field is near the top, inside the 64 KB read.
     */
    private static function fromUbuntu(string $release): bool
    {
        foreach (['InRelease', 'Release'] as $file) {
            $contents = ServerFiles::readPath($release.$file);
            if ($contents !== null) {
                return preg_match('/^Origin: Ubuntu$/m', $contents) === 1;
            }
        }

        return false;
    }

    /**
     * The running kernel's build and flavour, from the line Ubuntu writes for
     * exactly this: "Ubuntu 5.15.0-125.135-generic 5.15.167" becomes
     * 5.15.0-125.135 and generic. SkyLock looks up what that build is missing.
     * Anything else (a custom kernel, a file it can't read) is null.
     *
     * @return array{version: string, flavour: string}|null
     */
    private static function kernel(): ?array
    {
        $signature = trim((string) ServerFiles::read('/proc/version_signature'));
        $pattern = '/^Ubuntu (\d+\.\d+\.\d+-\d+\.\d+(?:\.\d+)?(?:~\d+\.\d+(?:\.\d+)?)?)-([a-z][a-z0-9]*(?:-[a-z0-9]+)*) \d/';

        if (preg_match($pattern, $signature, $match) !== 1 || strlen($match[1]) > 40 || strlen($match[2]) > 30) {
            return null;
        }

        return ['version' => $match[1], 'flavour' => $match[2]];
    }

    /**
     * Whether a restart is pending (the flag file Debian and Ubuntu write),
     * when the flag was last written, and whether a new kernel is among the
     * packages waiting on it. Every install that needs a restart writes the
     * flag again, so the time means "pending since at least". Only a yes or
     * no about the kernel leaves the server, never the package names.
     *
     * Null when it can't look: open_basedir hides /var/run, and "couldn't
     * check" must never read as "no restart needed".
     *
     * @return array{restartPending: bool|null, restartPendingSince: string|null, restartForKernel: bool|null}
     */
    private static function restart(): array
    {
        if (! ServerFiles::isDirectory('/var/run')) {
            return ['restartPending' => null, 'restartPendingSince' => null, 'restartForKernel' => null];
        }

        if (! ServerFiles::exists('/var/run/reboot-required')) {
            return ['restartPending' => false, 'restartPendingSince' => null, 'restartForKernel' => null];
        }

        $written = ServerFiles::changedAt('/var/run/reboot-required');
        $packages = ServerFiles::read('/var/run/reboot-required.pkgs');

        return [
            'restartPending' => true,
            'restartPendingSince' => $written === null ? null : gmdate('Y-m-d\TH:i:s\Z', $written),
            'restartForKernel' => $packages === null ? null : preg_match('/^linux-(?:image|modules|base)\b/m', $packages) === 1,
        ];
    }

    /**
     * The default connection's server, as a product from a fixed list and its
     * version; who built it, when the version says (`pgdg`, `ubuntu`,
     * `debian`: PostgreSQL says "17.6 (Ubuntu 17.6-1.pgdg24.04+1)"); and where
     * it lives, from its host, as a provider from a fixed list.
     *
     * From 0.8, whether the app's own account is a superuser there, which
     * turns one flaw in the app into the whole database server (see superuser()).
     *
     * @return array{product: string, version: string, build: string|null, provider: string, superuser: bool|null}|null
     */
    private static function database(): ?array
    {
        $connection = DB::connection();
        $raw = (string) $connection->getServerVersion();

        $product = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => str_contains(strtolower($raw), 'mariadb') ? 'mariadb' : 'mysql',
            'pgsql' => 'postgresql',
            'sqlite' => 'sqlite',
            default => null,
        };
        // MariaDB can say "5.5.5-10.11.8-MariaDB": the real version is the one before "-MariaDB".
        $pattern = $product === 'mariadb' ? '/(\d+\.\d+(?:\.\d+)?)-MariaDB/i' : '/^(\d+(?:\.\d+){0,2})/';
        if ($product === null || preg_match($pattern, $raw, $match) !== 1) {
            return null;
        }

        $config = (array) config('database.connections.'.$connection->getName());

        return [
            'product' => $product,
            'version' => $match[1],
            'build' => self::build($raw),
            'provider' => $product === 'sqlite' ? 'local' : self::provider($config['host'] ?? null, $config['url'] ?? null, $config['unix_socket'] ?? null),
            'superuser' => self::attempt(fn (): ?bool => self::superuser($connection, $product)),
        ];
    }

    /**
     * Whether the account the app signs in to its database with can do
     * anything on that server: PostgreSQL's superuser, or on MySQL and
     * MariaDB an account that may reconfigure the server or make accounts.
     * One read-only select about the app's own account, answered yes or no.
     * Null for any other database, or when it couldn't ask.
     */
    private static function superuser(ConnectionInterface $connection, string $product): ?bool
    {
        $answer = match ($product) {
            'postgresql' => $connection->selectOne('select case when rolsuper then 1 else 0 end as answer from pg_roles where rolname = current_user'),
            'mysql', 'mariadb' => $connection->selectOne("select count(*) as answer from information_schema.user_privileges where replace(grantee, '''', '') = current_user() and privilege_type in ('SUPER', 'CREATE USER')"),
            default => null,
        };

        return is_object($answer) && is_numeric($answer->answer ?? null) ? (int) $answer->answer > 0 : null;
    }

    /**
     * How many failed jobs the app keeps, and the day of the oldest: one
     * read-only select of a count and a date from its failed jobs table. A
     * queue that fails quietly shows nowhere else. It never reads a job:
     * not its name, what it carried, or why it failed. Null when failed
     * jobs aren't kept in a database table, or it couldn't ask.
     *
     * @return array{count: int, oldestOn: string|null}|null
     */
    private static function failedJobs(): ?array
    {
        $kept = (array) config('queue.failed');
        $table = $kept['table'] ?? null;
        // As Laravel reads it: no driver named and a table means the database.
        $driver = array_key_exists('driver', $kept) ? $kept['driver'] : 'database';
        if (! in_array($driver, ['database', 'database-uuids'], true) || ! is_string($table) || $table === '') {
            return null;
        }

        $failed = DB::connection($kept['database'] ?? null)->table($table)->selectRaw('count(*) as failed, min(failed_at) as oldest')->first();
        if (! is_object($failed) || ! is_numeric($failed->failed ?? null)) {
            return null;
        }

        return [
            'count' => (int) $failed->failed,
            'oldestOn' => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($failed->oldest ?? ''), $day) === 1 ? $day[0] : null,
        ];
    }

    /**
     * Who built a server, from what its version says about itself: PGDG's
     * packages, or a distribution's. Only these words, or nothing.
     */
    private static function build(string $version): ?string
    {
        return match (true) {
            preg_match('/pgdg/i', $version) === 1 => 'pgdg',
            preg_match('/ubuntu/i', $version) === 1 => 'ubuntu',
            preg_match('/debian|\+deb\d/i', $version) === 1 => 'debian',
            default => null,
        };
    }

    /**
     * Where a database or cache lives, from its host, as a name from a fixed
     * list. The host is read here and goes no further.
     */
    public static function provider(mixed $host, mixed $url = null, mixed $socket = null): string
    {
        if (is_array($host)) {
            $host = $host[0] ?? null;
        }
        if ((! is_string($host) || $host === '') && is_string($url) && $url !== '') {
            $host = parse_url($url, PHP_URL_HOST);
        }
        if (is_string($host) && str_contains($host, '://')) {
            $host = parse_url($host, PHP_URL_HOST);
        }
        $host = is_string($host) ? strtolower(trim($host, " []\t\n")) : '';

        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_starts_with($host, '/') || (is_string($socket) && $socket !== '')) {
            return 'local';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false ? 'private-network' : 'other';
        }
        if (! str_contains($host, '.')) {
            return 'private-network';
        }

        foreach (self::PROVIDERS as $suffix => $provider) {
            if (str_ends_with($host, $suffix)) {
                return $provider;
            }
        }

        return 'other';
    }

    /**
     * Redis or Valkey, only when the app's cache, queue or sessions use it,
     * and where it lives, as a provider from a fixed list.
     *
     * @return array{product: string, version: string, provider: string}|null
     */
    private static function redis(): ?array
    {
        $uses = in_array('redis', [
            config('cache.stores.'.config('cache.default').'.driver'),
            config('queue.connections.'.config('queue.default').'.driver'),
            config('session.driver'),
        ], true);
        if (! $uses) {
            return null;
        }

        $info = Redis::connection()->command('info', ['server']);
        $server = is_array($info) ? ($info['Server'] ?? $info) : [];
        $valkey = is_string($server['valkey_version'] ?? null) ? $server['valkey_version'] : null;
        $version = $valkey ?? (is_string($server['redis_version'] ?? null) ? $server['redis_version'] : null);

        $config = (array) config('database.redis.default');

        return $version !== null && preg_match('/^\d+(?:\.\d+){0,2}$/', $version) === 1
            ? ['product' => $valkey !== null ? 'valkey' : 'redis', 'version' => $version, 'provider' => self::provider($config['host'] ?? null, $config['url'] ?? null, $config['path'] ?? null)]
            : null;
    }

    /**
     * The commit that's deployed: SKYLOCK_COMMIT, a platform's own variable,
     * or the git checkout the app runs from.
     */
    private static function commit(): ?string
    {
        $candidates = [
            config('skylock-reporter.commit'),
            getenv('VERCEL_GIT_COMMIT_SHA'),
            getenv('RENDER_GIT_COMMIT'),
            getenv('HEROKU_SLUG_COMMIT'),
            getenv('SOURCE_VERSION'),
            self::gitHead(),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match('/^[0-9a-f]{40}$/', strtolower(trim($candidate))) === 1) {
                return strtolower(trim($candidate));
            }
        }

        return null;
    }

    private static function gitHead(): ?string
    {
        $git = base_path('.git');
        $head = trim((string) ServerFiles::readPath($git.'/HEAD'));
        if (! str_starts_with($head, 'ref: ')) {
            return $head === '' ? null : $head;
        }

        $ref = substr($head, 5);
        if (preg_match('#^refs/[A-Za-z0-9._/-]+$#', $ref) !== 1) {
            return null;
        }

        $loose = ServerFiles::readPath($git.'/'.$ref);
        if ($loose !== null) {
            return trim($loose);
        }

        foreach (explode("\n", (string) ServerFiles::readPath($git.'/packed-refs')) as $line) {
            if (str_ends_with($line, ' '.$ref)) {
                return strtok($line, ' ') ?: null;
            }
        }

        return null;
    }

    /**
     * Where it runs, from a fixed list: worked out here, so no variable name leaves the app.
     */
    public static function hosting(): ?string
    {
        foreach (self::HOSTING_VARIABLES as $variable => $hosting) {
            if (getenv($variable) !== false) {
                return $hosting;
            }
        }

        if (array_key_exists('laravel-cloud-socket', (array) config('logging.channels'))) {
            return 'laravel-cloud';
        }

        return match (true) {
            str_starts_with(base_path(), '/home/forge/') => 'forge',
            str_starts_with(base_path(), '/home/ploi/') => 'ploi',
            default => null,
        };
    }

    /**
     * Which nginx is installed and who packaged it, from the package
     * manager's own list: a plain file, read by the scheduler, so it needs no
     * visitor and works on a site nobody has opened in days. Only nginx's
     * entry is looked at, and only once it's fully installed (a package
     * removed with its configuration kept stays in the list). What leaves
     * is the upstream version (`1.28.1`, without the packaging revision)
     * and the packager, from a fixed list: `nginx-org`, `ondrej`, `ubuntu`,
     * `debian` or `other`. A distribution's own build carries fixes its
     * version doesn't show, so who packaged it decides how it's judged.
     * And whether that nginx is the one running (`running`).
     *
     * @return array{nginx: array{version: string, packager: string, running: bool|null}}|null
     */
    private static function installed(): ?array
    {
        $list = ServerFiles::read(self::PACKAGES, self::PACKAGES_BYTES);
        if ($list === null) {
            return null;
        }

        $installed = [];
        foreach (self::INSTALLED as $product => $packages) {
            foreach ($packages as $package) {
                $entry = self::packageEntry($list, $package);
                if ($entry !== null) {
                    $installed[$product] = $entry;
                    break;
                }
            }
        }

        return isset($installed['nginx']) ? ['nginx' => [...$installed['nginx'], 'running' => self::nginxRunsInstalled()]] : null;
    }

    /**
     * Whether the nginx that's running is the one that's installed. An
     * upgrade replaces the program on disk, and nginx keeps running the old
     * one until it's restarted (a reload doesn't load it). nginx writes its
     * process id file when it starts, so: started since its program was put
     * there, it's the installed one (true); started before, it's still the
     * old one and waits on a restart (false). Two file times, no file read,
     * no command, no visitor. Null when either can't be seen.
     */
    private static function nginxRunsInstalled(): ?bool
    {
        $started = ServerFiles::changedAt(self::NGINX_PID);
        // When the file itself was put there, not the date inside the package.
        $installed = ServerFiles::placedAt(self::NGINX_PROGRAM);

        return $started === null || $installed === null ? null : $started >= $installed;
    }

    /**
     * @return array{version: string, packager: string}|null
     */
    private static function packageEntry(string $list, string $package): ?array
    {
        if (preg_match('/^Package: '.preg_quote($package, '/').'\n(.*?)(?:\n\n|\z)/ms', $list, $entry) !== 1
            || preg_match('/^Status: install ok installed$/m', $entry[1]) !== 1
            || preg_match('/^Version: (?:\d+:)?(\d+(?:\.\d+){1,3})(?:[-+~]\S*)?$/m', $entry[1], $version) !== 1) {
            return null;
        }

        $maintainer = preg_match('/^Maintainer: (.*)$/m', $entry[1], $match) === 1 ? strtolower($match[1]) : '';
        $revision = preg_match('/^Version: (\S+)$/m', $entry[1], $match) === 1 ? strtolower($match[1]) : '';

        return [
            'version' => $version[1],
            'packager' => match (true) {
                // Ondřej Surý's PPA builds say so in the version, which also names the Ubuntu release they're for.
                str_contains($revision, 'sury.org') || str_contains($maintainer, 'sury') => 'ondrej',
                str_contains($maintainer, 'nginx packaging') || str_contains($maintainer, '@f5.com') || str_contains($maintainer, '@nginx.') => 'nginx-org',
                str_contains($maintainer, 'ubuntu') => 'ubuntu',
                str_contains($maintainer, 'debian') => 'debian',
                default => 'other',
            },
        ];
    }

    /**
     * When the server's packages last changed: when its package manager
     * last wrote its list. Null when there's no such list to see.
     */
    private static function packagesChangedAt(): ?int
    {
        return ServerFiles::changedAt(self::PACKAGES);
    }

    /**
     * The same for every app on this server and different on every other,
     * without the machine id itself leaving it (systemd's app-specific id).
     * Null when it can't be read.
     */
    public static function serverKey(): ?string
    {
        return self::attempt(self::machineKey(...));
    }

    private static function machineKey(): ?string
    {
        $machine = trim((string) ServerFiles::read('/etc/machine-id'));

        return preg_match('/^[0-9a-f]{32}$/', $machine) === 1 ? hash_hmac('sha256', 'skylock-reporter', $machine) : null;
    }

    /**
     * Whether an error monitor is configured: a few config lookups, so the
     * minute report asks it every time and a deploy that adds one shows
     * within a minute.
     */
    public static function errorMonitoring(): bool
    {
        foreach (self::ERROR_MONITORS as $key) {
            $value = config($key);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private static function keyValues(string $contents): array
    {
        $values = [];
        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $match) === 1) {
                $values[$match[1]] = trim($match[2], "\"' ");
            }
        }

        return $values;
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
