<?php

use BlackAirplane\SkyLockReporter\AptSources;
use BlackAirplane\SkyLockReporter\DebianVersion;
use BlackAirplane\SkyLockReporter\Listening;
use BlackAirplane\SkyLockReporter\Packages;
use BlackAirplane\SkyLockReporter\Processes;
use BlackAirplane\SkyLockReporter\ServerFiles;
use BlackAirplane\SkyLockReporter\Stack;
use BlackAirplane\SkyLockReporter\Workers;
use Illuminate\Support\Facades\DB;

/*
 * On a real Ubuntu server, held against apt itself: the security updates the
 * reporter counts from apt's lists, the order it puts versions in, and
 * (from 0.7) the whole package list.
 * Fixtures only show the cases someone thought of; these show the archive.
 * CI runs them on Ubuntu 22.04 and 24.04 (SKYLOCK_REAL_SERVER=1, with
 * python3-apt installed and apt's lists fresh).
 */

beforeEach(function () {
    if (getenv('SKYLOCK_REAL_SERVER') !== '1') {
        $this->markTestSkipped('Runs on an Ubuntu server with python3-apt: SKYLOCK_REAL_SERVER=1.');
    }
});

afterEach(function () {
    ServerFiles::$root = '';
    Workers::$app = null;
});

/**
 * @return array{count: int, pairs: list<array{string, string, int}>, madeOlder: int}
 */
function aptSays(string ...$arguments): array
{
    $script = __DIR__.'/RealServer/apt_security_updates.py';
    exec('/usr/bin/python3 '.implode(' ', array_map('escapeshellarg', [$script, ...$arguments])).' 2>&1', $output, $code);
    expect($code)->toBe(0, implode("\n", $output));

    return json_decode((string) end($output), true, flags: JSON_THROW_ON_ERROR);
}

function reporterCounts(string $root = ''): ?int
{
    ServerFiles::$root = $root;

    return Closure::bind(fn (): ?int => Stack::securityUpdates(), null, Stack::class)();
}

it('puts versions in the order apt does, for every package with more than one', function () {
    $pairs = aptSays()['pairs'];
    $wrong = array_values(array_filter($pairs, fn (array $pair): bool => DebianVersion::compare($pair[0], $pair[1]) !== ($pair[2] <=> 0)));

    expect(count($pairs))->toBeGreaterThan(1000)
        ->and(array_slice($wrong, 0, 10))->toBe([]);
});

it('counts the security updates apt would say this server is missing', function () {
    expect(reporterCounts())->toBe(aptSays()['count']);
});

it('counts the same as apt once some packages are behind', function () {
    $root = sys_get_temp_dir().'/skylock-real-server-'.bin2hex(random_bytes(4));
    mkdir("{$root}/etc", recursive: true);
    mkdir("{$root}/var/lib/dpkg", recursive: true);
    mkdir("{$root}/var/lib/apt");
    copy('/etc/os-release', "{$root}/etc/os-release");
    symlink('/var/lib/apt/lists', "{$root}/var/lib/apt/lists");

    try {
        $made = aptSays('--write-older', "{$root}/var/lib/dpkg/status")['madeOlder'];
        $apt = aptSays('--status', "{$root}/var/lib/dpkg/status")['count'];

        expect($made)->toBeGreaterThan(5)
            ->and($apt)->toBeGreaterThanOrEqual($made)
            ->and(reporterCounts($root))->toBe($apt);
    } finally {
        exec('rm -rf '.escapeshellarg($root));
    }
});

it('reads every list in seconds, a few megabytes at a time', function () {
    $memory = memory_get_usage();
    memory_reset_peak_usage();
    $started = hrtime(true);

    reporterCounts();

    $seconds = (hrtime(true) - $started) / 1e9;
    $megabytes = (memory_get_peak_usage() - $memory) / 1024 / 1024;
    fwrite(STDERR, sprintf("\nCounted in %.2f s, peak %.1f MB more.\n", $seconds, $megabytes));

    expect($seconds)->toBeLessThan(5)
        ->and($megabytes)->toBeLessThan(48);
});

/*
 * From 0.7, the server's package list, held against apt's own account of
 * what's installed and what each source offers (python3-apt reads the same
 * lists through apt's own code). Which sources are public ones is the
 * reporter's own table: the tests for that are in PackagesTest.
 */

/**
 * @return list<array{name: string, arch: string, version: string, held: bool, versions: list<array{version: string, order: int, lists: list<array{string, string}>}>}>
 */
function aptLists(string ...$arguments): array
{
    $script = __DIR__.'/RealServer/apt_package_list.py';
    exec('/usr/bin/python3 '.implode(' ', array_map('escapeshellarg', [$script, ...$arguments])).' 2>&1', $output, $code);
    expect($code)->toBe(0, implode("\n", array_slice($output, -20)));

    return json_decode((string) end($output), true, flags: JSON_THROW_ON_ERROR)['packages'];
}

/**
 * Where the reporter's list and apt's account differ, a line each: none
 * when every installed package is named or counted as apt has it.
 *
 * @param  array<string, mixed>  $list
 * @param  list<array{name: string, arch: string, version: string, held: bool, versions: list<array{version: string, order: int, lists: list<array{string, string}>}>}>  $apt
 * @return list<string>
 */
function differencesFromApt(array $list, array $apt): array
{
    $position = [];
    foreach ($list['sources'] as $i => $source) {
        $position["{$source['id']}|{$source['suite']}|{$source['component']}"] = $i;
    }
    // The list file apt read a version from, as the place in the reporter's sources; null when it isn't a public one.
    $ids = [];
    $sourceOf = function (string $file) use ($position, &$ids): ?int {
        $named = AptSources::named($file);
        if ($named === null) {
            return null;
        }
        $id = $ids[$named['at'].'|'.$named['suite']] ??= AptSources::id($named['at'], $named['suite']) ?? false;

        return $id === false ? null : ($position["{$id}|{$named['suite']}|{$named['component']}"] ?? -1);
    };

    // What Ubuntu Pro offers a server that isn't attached to it isn't in apt's own account: that's held against the
    // Pro client's, in a test of its own.
    $attached = fn (int|array $place): bool => ! isset($list['sources'][is_array($place) ? $place['from'] : $place]['unattached']);
    $mine = [];
    foreach ($list['packages'] as $package) {
        $package['from'] = array_values(array_filter($package['from'], $attached));
        $package['newer'] = array_values(array_filter($package['newer'] ?? [], $attached));
        if ($package['newer'] === []) {
            unset($package['newer']);
        }
        $mine[$package['name'].':'.$package['arch']] = $package;
    }

    $differences = [];
    $named = 0;
    foreach ($apt as $package) {
        $key = $package['name'].':'.$package['arch'];
        $from = $newer = [];
        $builtFrom = null;
        foreach ($package['versions'] as $version) {
            foreach ($version['lists'] as [$file, $source]) {
                $at = $sourceOf($file);
                if ($at === null) {
                    continue;
                }
                // Newest first: the first public list seen says what the package is built from now.
                $builtFrom ??= $source;
                if ($version['order'] === 0) {
                    $from[$at] = $at;
                } elseif ($version['order'] > 0) {
                    $newer[$at] ??= ['from' => $at, 'version' => $version['version']];
                }
            }
        }

        if ($builtFrom === null) {
            // No public source has it: counted, never named.
            if (isset($mine[$key])) {
                $differences[] = "{$key} is named, and no public source carries it";
            }

            continue;
        }

        $named++;
        ksort($from);
        ksort($newer);
        $expected = [
            'name' => $package['name'],
            'arch' => $package['arch'],
            'from' => array_values($from),
            ...($builtFrom !== $package['name'] ? ['sourcePackage' => $builtFrom] : []),
            ...($newer !== [] ? ['newer' => array_values($newer)] : []),
            ...($package['held'] ? ['held' => true] : []),
        ];
        $row = $mine[$key] ?? null;
        $version = $row['version'] ?? null;
        unset($row['version']);
        ksort($expected);
        if ($row !== null) {
            ksort($row);
        }

        if ($row !== $expected) {
            $differences[] = "{$key}: apt says ".json_encode($expected).', the reporter '.json_encode($row);
        } elseif ($version !== $package['version'] && ($version !== null || $from !== [])) {
            // A version a public source has is always sent; one it withholds is the only other answer.
            $differences[] = "{$key}: apt has {$package['version']} installed, the reporter sends ".json_encode($version);
        }
    }

    if (count($list['packages']) !== $named || $list['unlisted'] !== count($apt) - $named) {
        $differences[] = sprintf('apt has %d installed, %d of them in a public source; the reporter names %d and counts %d more', count($apt), $named, count($list['packages']), $list['unlisted']);
    }

    return $differences;
}

/**
 * @return array<string, mixed>
 */
function reporterLists(string $root = ''): array
{
    ServerFiles::$root = $root;

    return (array) Packages::list();
}

it('lists every installed package as apt has it: where its version is, and what’s newer in each source', function () {
    $list = reporterLists();
    $apt = aptLists();
    $rows = collect($list['packages']);
    fwrite(STDERR, sprintf(
        "\nPackages: %d named (%d with a newer version waiting, %d with the version withheld, %d held), %d counted, %d sources not public. Public sources: %s. %d bytes.\n",
        $rows->count(),
        $rows->filter(fn (array $package): bool => isset($package['newer']))->count(),
        $rows->whereNull('version')->count(),
        $rows->filter(fn (array $package): bool => $package['held'] ?? false)->count(),
        $list['unlisted'],
        $list['unknownSources'],
        collect($list['sources'])->countBy('id')->map(fn (int $lists, string $id): string => "{$id} ({$lists})")->implode(', '),
        strlen((string) json_encode($list)),
    ));
    fwrite(STDERR, 'Waiting outside Ubuntu’s archive: '.$rows->filter(fn (array $package): bool => collect($package['newer'] ?? [])->contains(fn (array $newer): bool => ! str_starts_with($list['sources'][$newer['from']]['id'], 'ubuntu')))->pluck('name')->take(12)->implode(', ')."\n");

    expect(count($apt))->toBeGreaterThan(200)
        ->and(array_slice(differencesFromApt($list, $apt), 0, 10))->toBe([])
        // Ubuntu's archive on whichever mirror the machine uses, and the three sources CI added.
        ->and(array_values(array_unique(array_column($list['sources'], 'id'))))->toContain('ubuntu', 'pgdg', 'redis', 'sury-php')
        // The PHP-FPM CI installed from Ondřej Surý's own source is named, with its version, as that source's.
        ->and($rows->contains(fn (array $package): bool => preg_match('/^php\d\.\d-fpm$/', $package['name']) === 1 && $package['version'] !== null && collect($package['from'])->contains(fn (int $source): bool => $list['sources'][$source]['id'] === 'sury-php')))->toBeTrue()
        // The programs CI installed from Ubuntu's archive, with a newer build waiting in a source nothing installs from.
        ->and($rows->contains(fn (array $package): bool => collect($package['newer'] ?? [])->contains(fn (array $newer): bool => in_array($list['sources'][$newer['from']]['id'], ['pgdg', 'redis'], true))))->toBeTrue()
        ->and(strlen((string) json_encode($list)))->toBeLessThan(500_000);
});

it('finds the fixes only Ubuntu Pro has for this server, as Ubuntu’s own Pro client counts them', function () {
    // The Pro client keeps what Pro offers on a server that isn't attached, and says so at sign-in ("22 additional
    // security updates can be applied with ESM Apps"). CI installs ImageMagick, which has had such fixes for years.
    exec('pro security-status --format json 2>/dev/null', $output, $code);
    expect($code)->toBe(0);
    $pro = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
    expect($pro['summary']['ua']['attached'])->toBeFalse();
    $offered = collect($pro['packages'])->where('status', 'pending_attach')->pluck('version', 'package')->sortKeys()->all();

    $list = reporterLists();
    $mine = collect($list['packages'])
        ->mapWithKeys(fn (array $package): array => [$package['name'] => collect($package['newer'] ?? [])->first(fn (array $newer): bool => ($list['sources'][$newer['from']]['unattached'] ?? false)
            && str_ends_with($list['sources'][$newer['from']]['suite'], '-security'))['version'] ?? null])
        ->filter()->sortKeys()->all();
    fwrite(STDERR, sprintf("\nOnly with Ubuntu Pro: %d packages (%s). Its sources: %s.\n", count($mine), implode(', ', array_slice(array_keys($mine), 0, 8)), collect($list['sources'])->where('unattached', true)->pluck('suite')->implode(', ')));

    expect($offered)->not->toBe([])
        ->and($mine)->toBe($offered)
        ->and(collect($list['sources'])->where('unattached', true)->pluck('id')->unique()->values()->all())->each->toBeIn(AptSources::PRO);
});

it('lists them as apt does once some packages are behind', function () {
    $root = sys_get_temp_dir().'/skylock-real-server-'.bin2hex(random_bytes(4));
    mkdir("{$root}/var/lib/dpkg", recursive: true);
    mkdir("{$root}/var/lib/apt");
    symlink('/var/lib/apt/lists', "{$root}/var/lib/apt/lists");

    try {
        $made = aptSays('--write-older', "{$root}/var/lib/dpkg/status")['madeOlder'];
        $list = reporterLists($root);

        expect($made)->toBeGreaterThan(5)
            ->and(collect($list['packages'])->filter(fn (array $package): bool => isset($package['newer']))->count())->toBeGreaterThanOrEqual($made)
            ->and(array_slice(differencesFromApt($list, aptLists('--status', "{$root}/var/lib/dpkg/status")), 0, 10))->toBe([]);
    } finally {
        exec('rm -rf '.escapeshellarg($root));
    }
});

it('builds the whole list in seconds, a few megabytes at a time, and keeps it for the next minute', function () {
    $memory = memory_get_usage();
    memory_reset_peak_usage();
    $started = hrtime(true);

    $built = Packages::current(fresh: true);

    $seconds = (hrtime(true) - $started) / 1e9;
    $megabytes = (memory_get_peak_usage() - $memory) / 1024 / 1024;
    $started = hrtime(true);
    $kept = Packages::current();
    $again = (hrtime(true) - $started) / 1e9;
    fwrite(STDERR, sprintf("\nPackage list built in %.2f s, peak %.1f MB more; read back in %.3f s.\n", $seconds, $megabytes, $again));

    expect($built)->not->toBeNull()
        ->and($seconds)->toBeLessThan(3)
        ->and($megabytes)->toBeLessThan(48)
        ->and($kept)->toBe($built)
        ->and($again)->toBeLessThan(0.5)
        ->and(Packages::hash())->toBe($built['hash']);
});

/*
 * From 0.7, what the reporter reads about the server itself, each fact
 * held against the tool an administrator would ask: ss for what listens,
 * systemd and ps for what runs and since when, apt-mark for what's held,
 * ufw for ufw, dpkg for what a package owns. CI starts the programs on the
 * reporter's list first, and the tests run as a user who isn't root, as
 * the reporter does.
 */

/**
 * What a command prints. The reporter never runs one; the tests do, to ask
 * the server's own tools the same question.
 */
function serverSays(string $command): string
{
    exec($command.' 2>&1', $output, $code);
    expect($code)->toBe(0, $command."\n".implode("\n", $output));

    return trim(implode("\n", $output));
}

/**
 * @return list<array{port: int, scope: string}>
 */
function ssSays(): array
{
    [$from, $to] = array_map(intval(...), (array) preg_split('/\s+/', trim((string) file_get_contents('/proc/sys/net/ipv4/ip_local_port_range'))));
    $ports = [];
    foreach (explode("\n", serverSays('ss -Htln')) as $line) {
        // "LISTEN 0 511 0.0.0.0:80 0.0.0.0:*": the fourth column is where it listens.
        if (preg_match('/^(.*):(\d+)$/', preg_split('/\s+/', trim($line))[3] ?? '', $local) !== 1) {
            continue;
        }

        // "127.0.0.53%lo", "[::1]", "[fe80::1%eth0]", "*" for every address of both kinds.
        $address = (string) preg_replace('/%.*$/', '', trim($local[1], '[]'));
        $address = str_starts_with(strtolower($address), '::ffff:') && str_contains($address, '.') ? substr($address, 7) : $address;
        $scope = match (true) {
            in_array($address, ['*', '0.0.0.0', '::'], true) => 'any',
            str_starts_with($address, '127.') || $address === '::1' => 'loopback',
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false => 'private',
            default => 'public',
        };
        $port = (int) $local[2];
        if (! ($scope === 'loopback' && $port >= $from && $port <= $to)) {
            $ports[sprintf('%05d|%s', $port, $scope)] = ['port' => $port, 'scope' => $scope];
        }
    }
    ksort($ports);

    return array_values($ports);
}

/**
 * When systemd's main process for a unit started, by ps, and its id.
 *
 * @return array{id: int, started: int}
 */
function systemdSays(string $unit): array
{
    $id = (int) serverSays('systemctl show -p MainPID --value '.escapeshellarg($unit));
    expect($id)->toBeGreaterThan(0, "{$unit} isn't running");

    return ['id' => $id, 'started' => (int) serverSays('date -d "$(ps -o lstart= -p '.$id.')" +%s')];
}

/**
 * The units of the programs on the reporter's list that are running here,
 * by how the reporter names each: "nginx|", "php-fpm|8.3", "postgres|16".
 *
 * @return array<string, string>
 */
function listedUnits(): array
{
    $units = ['nginx|' => 'nginx', 'mysqld|' => 'mysql', 'redis-server|' => 'redis-server', 'memcached|' => 'memcached', 'sshd|' => 'ssh'];
    // By systemd, not by a process id file: Ondřej Surý's PHP packages keep none.
    preg_match_all('/^php(\d+\.\d+)-fpm\.service\b/m', serverSays("systemctl list-units 'php*-fpm.service' --state=running --no-legend --plain"), $versions);
    foreach ($versions[1] as $version) {
        $units["php-fpm|{$version}"] = "php{$version}-fpm";
    }
    foreach (glob('/run/postgresql/*-main.pid') ?: [] as $file) {
        $version = basename($file, '-main.pid');
        $units["postgres|{$version}"] = "postgresql@{$version}-main";
    }

    return $units;
}

/**
 * A running PHP-FPM's unit, one that keeps a process id file or one that doesn't.
 */
function phpFpmUnit(bool $keepsIdFile): string
{
    foreach (listedUnits() as $key => $unit) {
        if (str_starts_with($key, 'php-fpm|') && file_exists("/run/php/{$unit}.pid") === $keepsIdFile) {
            return $unit;
        }
    }

    throw new RuntimeException('No PHP-FPM here '.($keepsIdFile ? 'keeps' : 'goes without').' a process id file.');
}

/**
 * @return array<string, array{name: string, variant: string|null, startedAt: string, startedAtLatest: string|null, programChangedAt: string|null}>
 */
function reporterSeesRunning(): array
{
    ServerFiles::$root = '';
    $running = [];
    foreach ((array) Processes::running() as $process) {
        $running[$process['name'].'|'.$process['variant']] = $process;
    }

    return $running;
}

function realPatching(): array
{
    ServerFiles::$root = '';

    return (array) ubuntuPatching();
}

it('lists the ports ss says this server listens on, bound the same way', function () {
    ServerFiles::$root = '';

    // What listens can change between the two looks: ask again before calling it a difference.
    for ($try = 0; $try < 3 && Listening::ports() !== ssSays(); $try++) {
        usleep(500_000);
    }
    $ports = Listening::ports();
    fwrite(STDERR, "\nListening: ".json_encode($ports)."\n");

    expect($ports)->toBe(ssSays())
        ->and($ports)->toContain(['port' => 80, 'scope' => 'any'], ['port' => 22, 'scope' => 'any'])
        ->and(count((array) $ports))->toBeGreaterThan(4);
});

it('says since when each program on its list has run, as systemd and ps do', function () {
    $units = listedUnits();
    $running = reporterSeesRunning();
    fwrite(STDERR, "\nRunning: ".json_encode(array_values($running))."\n");

    // CI starts all of these; each is found, once, and nothing else is named.
    expect(array_keys($units))->toContain('nginx|', 'mysqld|', 'redis-server|', 'memcached|', 'sshd|')
        ->and(count(preg_grep('/^php-fpm\|/', array_keys($units)) ?: []))->toBeGreaterThan(0)
        ->and(count(preg_grep('/^postgres\|/', array_keys($units)) ?: []))->toBeGreaterThan(0)
        ->and(array_keys($running))->toEqualCanonicalizing(array_keys($units));

    foreach ($units as $key => $unit) {
        $started = strtotime($running[$key]['startedAt']);
        $latest = strtotime((string) $running[$key]['startedAtLatest']);

        expect(abs($started - systemdSays($unit)['started']))->toBeLessThanOrEqual(2, $unit);
        // Exactly when, but for a PHP-FPM that keeps no process id file: no later than its first workers, started with it.
        str_starts_with($key, 'php-fpm|') && ! file_exists("/run/php/{$unit}.pid")
            ? expect($latest)->toBeGreaterThanOrEqual($started, $unit)->toBeLessThanOrEqual($started + 5, $unit)
            : expect($latest)->toBe($started, $unit);
    }
    // CI has both: Ubuntu's own PHP-FPM, which keeps the file, and Ondřej Surý's, as a Forge server has it.
    expect(phpFpmUnit(keepsIdFile: true))->not->toBe(phpFpmUnit(keepsIdFile: false));
});

it('says when each running program was put on the server, as stat does', function () {
    $programs = ['nginx|' => '/usr/sbin/nginx', 'mysqld|' => '/usr/sbin/mysqld', 'redis-server|' => '/usr/bin/redis-server', 'memcached|' => '/usr/bin/memcached', 'sshd|' => '/usr/sbin/sshd'];
    foreach (reporterSeesRunning() as $key => $process) {
        $program = $programs[$key] ?? ($process['name'] === 'php-fpm' ? "/usr/sbin/php-fpm{$process['variant']}" : "/usr/lib/postgresql/{$process['variant']}/bin/postgres");

        expect($process['programChangedAt'])->toBe(gmdate('Y-m-d\TH:i:s\Z', (int) serverSays('stat -L -c %Z '.escapeshellarg($program))), $key);
    }
});

it('counts a program from its reload when it loads its program again in the same process', function (string $program) {
    $unit = $program === 'sshd' ? 'ssh' : phpFpmUnit(keepsIdFile: true);
    $key = (string) array_search($unit, listedUnits(), true);
    $before = systemdSays($unit);
    sleep(2);
    $reloaded = time();

    serverSays('sudo systemctl reload '.escapeshellarg($unit));
    sleep(2);
    $process = reporterSeesRunning()[$key];

    // The same process, started when it was, and running the program as it is now.
    expect(systemdSays($unit))->toBe($before)
        ->and(strtotime($process['startedAt']))->toBeGreaterThanOrEqual($reloaded)->toBeLessThanOrEqual(time())
        ->and($process['startedAtLatest'])->toBe($process['startedAt']);
})->with(['PHP-FPM that keeps a process id file' => 'php-fpm', 'sshd' => 'sshd']);

it('says a PHP-FPM that keeps no process id file reloaded no later than its oldest worker started', function () {
    $unit = phpFpmUnit(keepsIdFile: false);
    $key = (string) array_search($unit, listedUnits(), true);
    $before = systemdSays($unit);
    sleep(2);
    $reloaded = time();

    serverSays('sudo systemctl reload '.escapeshellarg($unit));
    sleep(3);
    $process = reporterSeesRunning()[$key];
    fwrite(STDERR, '
Reloaded without a process id file: '.json_encode($process).'
');

    // The same process, and nothing on the server says when it loaded its program again: only that every worker started since.
    // A worker's start is counted from when the server booted, which can be a second or two off the clock.
    expect(systemdSays($unit))->toBe($before)
        ->and(file_exists("/run/php/{$unit}.pid"))->toBeFalse()
        ->and(abs(strtotime($process['startedAt']) - $before['started']))->toBeLessThanOrEqual(2)
        ->and($before['started'])->toBeLessThan($reloaded - 10)
        ->and(strtotime((string) $process['startedAtLatest']))->toBeGreaterThanOrEqual($reloaded - 2)->toBeLessThanOrEqual(time() + 2);
});

it('counts the packages apt-mark says are held', function () {
    $held = fn (): int => count(array_filter(explode("\n", serverSays('apt-mark showhold'))));

    expect(realPatching()['held'])->toBe($held());

    serverSays('sudo apt-mark hold tzdata');
    try {
        expect(realPatching()['held'])->toBe($held())->toBeGreaterThan(0);
    } finally {
        serverSays('sudo apt-mark unhold tzdata');
    }
});

it('says the days apt refreshed its lists and automatic updates ran, as the stamps’ own dates do', function () {
    $patching = realPatching();
    fwrite(STDERR, "\nPatching: ".json_encode(array_diff_key($patching, ['kernel' => 0]))."\n");

    foreach (['listsRefreshedOn' => 'update-success-stamp', 'autoUpdatesRanOn' => 'unattended-upgrades-stamp', 'autoUpdatesSucceededOn' => 'upgrade-stamp', 'listsRefreshedCleanlyOn' => 'update-stamp'] as $fact => $stamp) {
        $file = "/var/lib/apt/periodic/{$stamp}";

        expect($patching[$fact])->toBe(is_file($file) ? serverSays('date -u -r '.escapeshellarg($file).' +%F') : null, $fact);
    }

    // CI refreshed the lists and ran unattended-upgrade (a dry run) a moment ago.
    expect($patching['listsRefreshedOn'])->toBeIn([gmdate('Y-m-d'), gmdate('Y-m-d', time() - 3600)])
        ->and($patching['autoUpdatesRanOn'])->toBeIn([gmdate('Y-m-d'), gmdate('Y-m-d', time() - 3600)]);
});

it('says whether ufw is on, as ufw does', function () {
    ServerFiles::$root = '';
    $reporter = fn (): ?bool => Closure::bind(fn (): ?bool => Stack::ufw(), null, Stack::class)();
    $ufw = fn (): bool => str_contains(serverSays('sudo ufw status'), 'Status: active');
    $was = $ufw();

    expect($reporter())->toBe($was);

    try {
        serverSays('sudo ufw --force enable');
        expect($ufw())->toBeTrue()->and($reporter())->toBeTrue();

        serverSays('sudo ufw disable');
        expect($ufw())->toBeFalse()->and($reporter())->toBeFalse();
    } finally {
        serverSays($was ? 'sudo ufw --force enable' : 'sudo ufw disable');
    }
});

it('counts the programs in /usr/local that dpkg says no package owns', function () {
    ServerFiles::$root = '';
    $dpkg = (int) serverSays('n=0; for f in /usr/local/bin/* /usr/local/sbin/*; do [ -e "$f" ] || [ -L "$f" ] || continue; dpkg -S "$f" >/dev/null 2>&1 || n=$((n+1)); done; echo $n');
    $counted = Closure::bind(fn (): int => Stack::handInstalled(), null, Stack::class)();
    fwrite(STDERR, "\nInstalled by hand: {$counted}\n");

    expect($counted)->toBe($dpkg);
});

it('says automatic updates are on or off as apt itself reads its settings, whichever file says so', function () {
    $apt = fn (): bool => preg_match('/^APT::Periodic::Unattended-Upgrade "([^"]*)";$/m', serverSays('apt-config dump'), $set) === 1 && ! in_array($set[1], ['', '0'], true);

    expect(realPatching()['autoUpdates'])->toBe($apt());

    // A file apt reads after Ubuntu's own (20auto-upgrades), written each way apt allows.
    $file = '/etc/apt/apt.conf.d/99zz-skylock-real-server';
    try {
        foreach ([
            "APT::Periodic::Unattended-Upgrade \"0\";\n" => false,
            "// Off, and on again.\nAPT {\n  Periodic {\n    Unattended-Upgrade \"1\"; /* nightly */\n  };\n};\n" => true,
            "APT::Periodic { Unattended-Upgrade \"0\"; };\n" => false,
        ] as $settings => $on) {
            serverSays('printf %s '.escapeshellarg($settings).' | sudo tee '.$file.' > /dev/null');

            expect($apt())->toBe($on, $settings)
                ->and(realPatching()['autoUpdates'])->toBe($on, $settings);
        }
    } finally {
        serverSays('sudo rm -f '.$file);
    }
});

it('counts the packages dpkg left half installed, as dpkg’s own list of states does', function () {
    // dpkg's three letters for a package: what's wanted, where it got to, and whether it must be installed again.
    $dpkg = fn (): int => (int) serverSays("dpkg-query -W -f='\${db:Status-Abbrev}\\n' | grep -cE '^.[HUFWt]|^..R' || true");

    expect(realPatching()['halfInstalled'])->toBe($dpkg());

    // A package unpacked and not set up, which is where an upgrade that was cut short leaves one.
    $folder = sys_get_temp_dir().'/skylock-half-'.bin2hex(random_bytes(4));
    mkdir($folder);
    try {
        serverSays('cd '.escapeshellarg($folder).' && apt-get download -qq hello && sudo dpkg --unpack hello_*.deb');

        expect($dpkg())->toBeGreaterThan(0)
            ->and(realPatching()['halfInstalled'])->toBe($dpkg());
    } finally {
        exec('sudo dpkg --purge hello 2>&1; rm -rf '.escapeshellarg($folder));
    }

    expect(realPatching()['halfInstalled'])->toBe($dpkg());
});

it('rests on apt putting every source’s release file in its lists again on each refresh, changed or not', function () {
    ServerFiles::$root = '';
    $placed = function (): array {
        clearstatcache();
        $files = [];
        foreach (glob('/var/lib/apt/lists/*Release') ?: [] as $file) {
            $files[basename($file)] = (int) filectime($file);
        }

        return $files;
    };

    $before = $placed();
    sleep(2);
    serverSays('sudo apt-get update -qq');
    $after = $placed();
    fwrite(STDERR, "\nRelease files: ".count($after)."\n");

    // A source whose file stays as it was would read as one apt couldn't refresh, a day on.
    expect(count($before))->toBeGreaterThan(4)
        ->and(array_keys($after))->toEqualCanonicalizing(array_keys($before));
    foreach ($after as $file => $at) {
        expect($at)->toBeGreaterThan($before[$file], $file);
    }

    // And refreshed together, none is behind the rest.
    expect(AptSources::notRefreshed())->toBe(['named' => [], 'unnamed' => 0]);
});

it('says how much memory the server has and how often it ran out, as the kernel does', function () {
    ServerFiles::$root = '';
    $memory = Closure::bind(fn (): ?array => Stack::memory(), null, Stack::class)();
    fwrite(STDERR, "\nMemory: ".json_encode($memory)."\n");

    expect($memory)->toBe([
        'totalMb' => intdiv((int) serverSays("awk '/^MemTotal:/ { print \$2 }' /proc/meminfo"), 1024),
        'swapMb' => intdiv((int) serverSays("awk '/^SwapTotal:/ { print \$2 }' /proc/meminfo"), 1024),
        'oomKills' => (int) serverSays("awk '\$1 == \"oom_kill\" { print \$2 }' /proc/vmstat"),
        'bootedOn' => serverSays('date -u -d "$(uptime -s)" +%F'),
    ])->and($memory['totalMb'])->toBeGreaterThan(1000);
});

it('finds a real worker by the folder it runs in and the word after artisan, started when ps says', function () {
    ServerFiles::$root = '';
    $app = sys_get_temp_dir().'/skylock-real-app-'.bin2hex(random_bytes(4));
    mkdir("{$app}/.git/logs", recursive: true);
    file_put_contents("{$app}/artisan", "<?php sleep(120);\n");
    Workers::$app = $app;
    $start = fn (string $command): int => (int) serverSays('cd '.escapeshellarg($app).' && (nohup php artisan '.$command.' > /dev/null 2>&1 & echo $!)');

    $ids = [];
    try {
        $ids[] = $start('queue:work redis --queue=sentinel-queue --sleep=3');
        // A command that ends is nobody's worker, whatever it's given.
        $ids[] = $start('sentinel:import --secret=sentinel-argument');
        sleep(2);
        // The checkout moves: a deploy, with one worker left running from before it.
        file_put_contents("{$app}/.git/logs/HEAD", "0000 1111 pull: Fast-forward\n");
        sleep(2);
        $ids[] = $start('queue:work redis');
        $ids[] = $start('horizon');
        usleep(500_000);

        $workers = Workers::running();
        fwrite(STDERR, "\nWorkers: ".json_encode($workers)."\n");

        expect($workers['deployedAt'])->toBe(gmdate('Y-m-d\TH:i:s\Z', (int) filemtime("{$app}/.git/logs/HEAD")))
            ->and($workers['running'])->toHaveCount(2)
            ->and($workers['running'][0])->toMatchArray(['kind' => 'queue:work', 'count' => 2, 'stale' => 1])
            ->and($workers['running'][1])->toMatchArray(['kind' => 'horizon', 'count' => 1, 'stale' => 0])
            ->and(abs(strtotime($workers['running'][0]['oldestStartedAt']) - (int) serverSays('date -d "$(ps -o lstart= -p '.$ids[0].')" +%s')))->toBeLessThanOrEqual(2)
            ->and(json_encode($workers))->not->toContain('sentinel');
    } finally {
        foreach ($ids as $id) {
            exec('kill '.$id.' 2>/dev/null');
        }
        exec('rm -rf '.escapeshellarg($app));
    }
});

it('tells a superuser from an account of the app’s own, on a real database', function (string $product, array $connection, bool $superuser) {
    config(['database.connections.real' => $connection]);
    DB::purge('real');

    $answer = Closure::bind(fn (): ?bool => Stack::superuser(DB::connection('real'), $product), null, Stack::class)();

    expect($answer)->toBe($superuser);
})->with(function () {
    // The accounts CI makes for this (see the workflow): one as Forge gives an app, one as an app should have.
    $postgres = fn (string $user): array => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'database' => 'postgres', 'username' => $user, 'password' => 'real-server-only', 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer'];
    $mysql = fn (string $user): array => ['driver' => 'mysql', 'host' => 'localhost', 'unix_socket' => '/var/run/mysqld/mysqld.sock', 'database' => 'skylock_real_app', 'username' => $user, 'password' => 'real-server-only', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];

    return [
        'PostgreSQL, the server’s superuser' => ['postgresql', $postgres('skylock_real_super'), true],
        'PostgreSQL, an account of its own' => ['postgresql', $postgres('skylock_real_app'), false],
        'MySQL, every right on the server' => ['mysql', $mysql('skylock_real_super'), true],
        'MySQL, every right on its own database only' => ['mysql', $mysql('skylock_real_app'), false],
    ];
});

it('reads the whole server in a moment, into a report well under SkyLock’s limit', function () {
    ServerFiles::$root = '';
    $started = hrtime(true);

    $stack = Stack::collect();

    $seconds = (hrtime(true) - $started) / 1e9;
    fwrite(STDERR, sprintf("\nRead in %.2f s, %d bytes.\n", $seconds, strlen((string) json_encode($stack))));

    expect($stack['server'])->not->toBeNull()
        ->and(array_filter((array) $stack['server'], fn (mixed $fact): bool => $fact === null))->toBe([])
        ->and($stack['app'])->not->toBeNull()
        ->and(strlen((string) json_encode($stack)))->toBeLessThan(16 * 1024)
        ->and($seconds)->toBeLessThan(8);
});
