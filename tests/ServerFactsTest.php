<?php

use BlackAirplane\SkyLockReporter\Listening;
use BlackAirplane\SkyLockReporter\Processes;
use BlackAirplane\SkyLockReporter\ServerFiles;
use BlackAirplane\SkyLockReporter\Stack;

/*
 * What 0.7 reads about the server itself: the ports it listens on, which of
 * a fixed list of programs are running, whether automatic updates ran,
 * whether ufw is on and how many programs were installed by hand. Each is
 * read from a pretend server's files, so they run on any system; CI holds
 * the same facts against a real Ubuntu's own tools (RealServerTest).
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/skylock-server-'.bin2hex(random_bytes(4));
    mkdir($this->root, recursive: true);
    ServerFiles::$root = $this->root;
});

afterEach(function () {
    ServerFiles::$root = '';
    exec('rm -rf '.escapeshellarg($this->root));
});

/**
 * One of Stack's own readers, called directly so it runs on any system.
 */
function stackReads(string $fact): mixed
{
    return Closure::bind(fn (): mixed => Stack::{$fact}(), null, Stack::class)();
}

function isoTime(int $at): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $at);
}

it('says which ports the server listens on and where each is bound, never an address', function () {
    tcpSockets([
        ['0.0.0.0', 22],
        ['127.0.0.1', 6379],
        ['127.0.0.53', 53],
        ['10.124.0.7', 3306],
        ['172.16.4.2', 9200],
        ['192.168.1.4', 8080],
        ['169.254.169.254', 5000],
        // The range private overlays like Tailscale use.
        ['100.101.102.103', 41641],
        ['203.0.113.9', 8443],
        ['172.32.0.1', 8444],
        ['::', 80],
        ['::1', 5432],
        ['::ffff:192.168.1.4', 9000],
        ['::ffff:0.0.0.0', 9001],
        ['fd12:3456:789a::1', 11211],
        ['fe80::1', 546],
        ['2001:db8::7', 443],
        // A connection to a database elsewhere isn't something this server listens on.
        ['10.124.0.7', 3307, '01'],
    ]);

    $ports = Listening::ports();

    expect($ports)->toBe([
        ['port' => 22, 'scope' => 'any'],
        ['port' => 53, 'scope' => 'loopback'],
        ['port' => 80, 'scope' => 'any'],
        ['port' => 443, 'scope' => 'public'],
        ['port' => 546, 'scope' => 'private'],
        ['port' => 3306, 'scope' => 'private'],
        ['port' => 5000, 'scope' => 'private'],
        ['port' => 5432, 'scope' => 'loopback'],
        ['port' => 6379, 'scope' => 'loopback'],
        ['port' => 8080, 'scope' => 'private'],
        ['port' => 8443, 'scope' => 'public'],
        ['port' => 8444, 'scope' => 'public'],
        ['port' => 9000, 'scope' => 'private'],
        ['port' => 9001, 'scope' => 'any'],
        ['port' => 9200, 'scope' => 'private'],
        ['port' => 11211, 'scope' => 'private'],
        ['port' => 41641, 'scope' => 'private'],
    ])
        // Only numbers and four words: nothing that could be an address.
        ->and(json_encode($ports))->toMatch('/^[\[\]{}",:a-z0-9]+$/')
        ->and(array_values(array_unique(array_column($ports, 'scope'))))->toEqualCanonicalizing(['any', 'loopback', 'private', 'public']);
});

it('lists a port once for each way it’s bound, whichever table it’s in', function () {
    tcpSockets([['0.0.0.0', 443], ['::', 443], ['127.0.0.1', 8000], ['10.0.0.5', 8000], ['::1', 8000]]);

    expect(Listening::ports())->toBe([
        ['port' => 443, 'scope' => 'any'],
        ['port' => 8000, 'scope' => 'loopback'],
        ['port' => 8000, 'scope' => 'private'],
    ]);
});

it('leaves out a port a program was handed for talking to itself', function () {
    tcpSockets([['127.0.0.1', 45123], ['::1', 39001], ['0.0.0.0', 45123], ['127.0.0.1', 33060], ['127.0.0.1', 8025]]);

    expect(Listening::ports())->toBe([['port' => 8025, 'scope' => 'loopback'], ['port' => 45123, 'scope' => 'any']]);

    // The server says which ports it hands out.
    serverFile('/proc/sys/net/ipv4/ip_local_port_range', "40000\t50000\n");

    expect(Listening::ports())->toBe([['port' => 8025, 'scope' => 'loopback'], ['port' => 33060, 'scope' => 'loopback'], ['port' => 39001, 'scope' => 'loopback'], ['port' => 45123, 'scope' => 'any']]);
});

it('says nothing listens only when it could read the kernel’s table', function () {
    expect(Listening::ports())->toBeNull();

    tcpSockets([['10.0.0.5', 51234, '01']]);

    expect(Listening::ports())->toBe([]);
});

it('says it can’t tell when the table holds more listening sockets than it read', function () {
    $line = fn (int $port, string $state): string => sprintf('%4d: 00000000:%04X 00000000:0000 %s 00000000:00000000 00:00000000 00000000   101        0 9651437 1 0000000000000000 100 0 0 10 0', $port, $port, $state);
    $table = fn (string $state): string => implode("\n", array_map(fn (int $port): string => $line($port, $state), range(1, 12000)));

    serverFile('/proc/net/tcp', $table('0A'));

    expect(strlen($table('0A')))->toBeGreaterThan(1024 * 1024)
        ->and(Listening::ports())->toBeNull();

    // A busy server's table is long with connections, which come after everything that listens.
    serverFile('/proc/net/tcp', $line(443, '0A')."\n".$table('01'));

    expect(Listening::ports())->toBe([['port' => 443, 'scope' => 'any']]);
});

it('says which programs from its list are running, since when, and when each program was put there', function () {
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(2197, 'nginx', 1, 120);
    serverProcess(2198, 'nginx', 2197, 121);
    serverProcess(2199, 'nginx', 2197, 121);
    serverProcess(900, 'php-fpm8.3', 1, 90);
    serverProcess(901, 'php-fpm8.3', 900, 91);
    serverProcess(950, 'php-fpm8.4', 1, 95);
    serverProcess(1200, 'postgres', 1, 100);
    serverProcess(1201, 'postgres', 1200, 101);
    serverProcess(1300, 'redis-server', 1, 110);
    serverProcess(700, 'sshd', 1, 30);
    // Someone signed in over SSH: the same program, started by the one that listens.
    serverProcess(4100, 'sshd', 700, 5000);
    serverProcess(1400, 'mysqld', 1, 130);
    serverProcess(3001, 'sentinel-daemon', 1, 140);
    processIdFile('/run/postgresql/17-main.pid', 1200, BOOTED + 100);
    foreach (['/usr/sbin/nginx', '/usr/sbin/php-fpm8.3', '/usr/lib/postgresql/17/bin/postgres', '/usr/bin/redis-server', '/usr/sbin/sshd'] as $program) {
        serverFile($program, 'the program');
    }
    $placed = fn (string $program): string => isoTime((int) filectime($this->root.$program));

    $running = Processes::running();

    expect($running)->toBe([
        ['name' => 'nginx', 'variant' => null, 'startedAt' => isoTime(BOOTED + 120), 'startedAtLatest' => isoTime(BOOTED + 120), 'programChangedAt' => $placed('/usr/sbin/nginx')],
        // Neither PHP-FPM keeps a process id file, so a reload since can't be seen: before its oldest worker started, or no saying.
        ['name' => 'php-fpm', 'variant' => '8.3', 'startedAt' => isoTime(BOOTED + 90), 'startedAtLatest' => isoTime(BOOTED + 91), 'programChangedAt' => $placed('/usr/sbin/php-fpm8.3')],
        // Its program isn't where the package puts it, so there's no saying when it changed.
        ['name' => 'php-fpm', 'variant' => '8.4', 'startedAt' => isoTime(BOOTED + 95), 'startedAtLatest' => null, 'programChangedAt' => null],
        ['name' => 'mysqld', 'variant' => null, 'startedAt' => isoTime(BOOTED + 130), 'startedAtLatest' => isoTime(BOOTED + 130), 'programChangedAt' => null],
        ['name' => 'postgres', 'variant' => '17', 'startedAt' => isoTime(BOOTED + 100), 'startedAtLatest' => isoTime(BOOTED + 100), 'programChangedAt' => $placed('/usr/lib/postgresql/17/bin/postgres')],
        ['name' => 'redis-server', 'variant' => null, 'startedAt' => isoTime(BOOTED + 110), 'startedAtLatest' => isoTime(BOOTED + 110), 'programChangedAt' => $placed('/usr/bin/redis-server')],
        // The people signed in aren't its workers: a reload leaves them be, so they say nothing of when it was.
        ['name' => 'sshd', 'variant' => null, 'startedAt' => isoTime(BOOTED + 30), 'startedAtLatest' => null, 'programChangedAt' => $placed('/usr/sbin/sshd')],
    ])
        // Nothing of a program that isn't on the list, and nothing of anyone's command line or environment.
        ->and(json_encode($running))->not->toContain('sentinel');
});

it('counts a program that loaded a new copy of itself from when it wrote its id again', function () {
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(900, 'php-fpm8.3', 1, 90);
    serverProcess(2197, 'nginx', 1, 120);
    // PHP-FPM reloaded an hour after it started: the same process, running the program as it is now.
    processIdFile('/run/php/php8.3-fpm.pid', 900, BOOTED + 3690);
    // Another program's id in nginx's file says nothing about this nginx.
    processIdFile('/run/nginx.pid', 31337, BOOTED + 9000);

    $running = (array) Processes::running();

    expect(array_column($running, 'startedAt', 'name'))->toBe([
        'nginx' => isoTime(BOOTED + 120),
        'php-fpm' => isoTime(BOOTED + 3690),
    ])
        // The file says exactly when, so the earliest and the latest are the same.
        ->and(array_column($running, 'startedAtLatest', 'name'))->toBe(array_column($running, 'startedAt', 'name'));
});

it('says only how late a PHP-FPM that keeps no process id file can have loaded its program', function () {
    serverProcess(1, 'systemd', 0, 1);
    // Ondřej Surý's packages, as a Forge server has them: the process from boot, and no file written on a reload.
    serverProcess(900, 'php-fpm8.4', 1, 90);
    // A deploy reloaded it two hours in. PHP-FPM ended every worker first, so each one now started after.
    serverProcess(5210, 'php-fpm8.4', 900, 7300);
    serverProcess(5211, 'php-fpm8.4', 900, 7300);
    serverProcess(6400, 'php-fpm8.4', 900, 9100);
    // Another PHP-FPM's worker, and a program a worker started, say nothing of this one.
    serverProcess(950, 'php-fpm8.3', 1, 95);
    serverProcess(951, 'php-fpm8.3', 950, 96);
    serverProcess(5300, 'sh', 5210, 100);
    processIdFile('/run/php/php8.3-fpm.pid', 950, BOOTED + 95);
    // sshd with its file, written again when it reloaded.
    serverProcess(700, 'sshd', 1, 30);
    processIdFile('/run/sshd.pid', 700, BOOTED + 400);

    expect(array_map(fn (array $process): array => [$process['name'].$process['variant'], $process['startedAt'], $process['startedAtLatest']], (array) Processes::running()))->toBe([
        ['php-fpm8.3', isoTime(BOOTED + 95), isoTime(BOOTED + 95)],
        ['php-fpm8.4', isoTime(BOOTED + 90), isoTime(BOOTED + 7300)],
        ['sshd', isoTime(BOOTED + 400), isoTime(BOOTED + 400)],
    ]);
});

it('tells PostgreSQL’s version from the file it names after it, and nothing else of the name', function () {
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(1200, 'postgres', 1, 100);
    serverProcess(1500, 'postgres', 1, 200);
    processIdFile('/run/postgresql/16-sentinel-client.pid', 1200);
    serverFile('/usr/lib/postgresql/16/bin/postgres', 'the program');

    $running = Processes::running();

    expect($running)->toHaveCount(2)
        // One with no file of its own is still running: which version isn't known.
        ->and(array_column((array) $running, 'variant'))->toBe([null, '16'])
        ->and($running[0]['programChangedAt'])->toBeNull()
        ->and($running[1]['programChangedAt'])->not->toBeNull()
        ->and(json_encode($running))->not->toContain('sentinel');
});

it('names one of two of the same program, the one that has run longest', function () {
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(1300, 'redis-server', 1, 500);
    serverProcess(1350, 'redis-server', 1, 110);

    expect(Processes::running())->toBe([['name' => 'redis-server', 'variant' => null, 'startedAt' => isoTime(BOOTED + 110), 'startedAtLatest' => isoTime(BOOTED + 110), 'programChangedAt' => null]]);
});

it('leaves a container’s processes to the container', function (string $cgroup) {
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(5000, 'redis-server', 4999, 300, $cgroup);
    serverProcess(1400, 'mysqld', 1, 130);

    expect(array_column((array) Processes::running(), 'name'))->toBe(['mysqld']);
})->with([
    "0::/system.slice/docker-4f2a9c.scope\n",
    "12:pids:/docker/4f2a9c\n11:memory:/docker/4f2a9c\n",
    "0::/kubepods.slice/kubepods-burstable.slice/cri-containerd-4f2a9c.scope\n",
    "0::/machine.slice/libpod-4f2a9c.scope\n",
    "0::/lxc.payload.web/system.slice/redis.service\n",
]);

it('isn’t fooled by a process that names itself like the kernel’s own line', function () {
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(6000, 'x) S 1 (nginx', 1, 100);
    serverProcess(6001, 'tmux: server', 1, 100);
    serverProcess(6002, 'nginx-debug', 1, 100);
    serverProcess(6003, 'php-fpm; rm', 1, 100);

    expect(Processes::running())->toBe([]);
});

it('says it can’t tell what’s running when it can’t see other users’ processes', function () {
    // Nothing of /proc at all.
    expect(Processes::running())->toBeNull();

    // Only its own, as on a server that hides the rest (hidepid).
    serverProcess(8000, 'php', 7999, 100);

    expect(Processes::running())->toBeNull();

    // And everything but when the server booted.
    serverProcess(1, 'systemd', 0, 1);
    serverFile('/proc/stat', "cpu  4705 356 584\n");

    expect(Processes::running())->toBeNull();
});

it('says the days automatic updates last ran, from the stamps apt keeps for itself', function () {
    ubuntuServer();

    expect(ubuntuPatching())
        ->listsRefreshedOn->toBe('2026-12-04')
        ->autoUpdatesRanOn->toBe('2026-12-04')
        ->autoUpdatesSucceededOn->toBe('2026-12-03');

    // Just before midnight UTC is still that day, whatever the server's own time zone.
    touch($this->root.'/var/lib/apt/periodic/upgrade-stamp', (int) strtotime('2026-11-30 23:59:59 UTC'));
    unlink($this->root.'/var/lib/apt/periodic/unattended-upgrades-stamp');

    expect(ubuntuPatching())
        ->autoUpdatesSucceededOn->toBe('2026-11-30')
        // No stamp: it never ran, or the server doesn't keep one. Either way, nothing to say.
        ->autoUpdatesRanOn->toBeNull()
        // Switched on is a different question, and still answered.
        ->autoUpdates->toBeTrue();
});

it('counts the installed packages held back from updates, and names none', function () {
    ubuntuServer();

    expect(ubuntuPatching())->held->toBe(0);

    serverFile('/var/lib/dpkg/status', packageList(
        packageEntry('nginx', '1.28.1-1~jammy', 'NGINX Packaging <nginx-packaging@f5.com>', 'hold ok installed'),
        packageEntry('sentinel-client-pinned', '1.0', 'Sentinel Ops <ops@sentinel-client.example>', 'hold ok installed'),
        // Removed, with its config left behind: not installed, so not held.
        packageEntry('redis-server', '5:7.0.15-1', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>', 'hold ok config-files'),
    ));

    expect(ubuntuPatching())->held->toBe(2)
        ->and(json_encode(ubuntuPatching()))->not->toContain('sentinel');

    unlink($this->root.'/var/lib/dpkg/status');

    expect(ubuntuPatching())->held->toBeNull();
});

it('says whether ufw is switched on, from its own config', function (?string $config, ?bool $on) {
    if ($config !== null) {
        serverFile('/etc/ufw/ufw.conf', $config);
    }

    expect(stackReads('ufw'))->toBe($on);
})->with([
    'on' => ["# /etc/ufw/ufw.conf\nENABLED=yes\nLOGLEVEL=low\n", true],
    'off' => ["ENABLED=no\nLOGLEVEL=low\n", false],
    'not installed' => [null, false],
    'a config that doesn’t say' => ["LOGLEVEL=low\n", null],
    'a value it doesn’t know' => ["ENABLED=maybe\n", null],
]);

it('counts the programs someone installed by hand, and names none', function () {
    expect(stackReads('handInstalled'))->toBe(0);

    serverFile('/usr/local/bin/composer', 'downloaded');
    serverFile('/usr/local/bin/sentinel-tool', 'downloaded');
    serverFile('/usr/local/sbin/sentinel-agent', 'downloaded');
    serverFile('/usr/local/bin/packaged-tool', 'from a package that doesn’t follow the rules');
    // What's in /opt is often a package's own, so it isn't counted.
    serverFile('/opt/sentinel-suite/bin/run', 'something');
    serverFile('/var/lib/dpkg/info/coreutils.list', "/.\n/usr\n/usr/bin\n/usr/bin/ls\n");
    serverFile('/var/lib/dpkg/info/vendor-tool.list', "/.\n/usr/local/bin\n/usr/local/bin/packaged-tool\n");

    expect(stackReads('handInstalled'))->toBe(3)
        ->and(json_encode(stackReads('handInstalled')))->toBe('3');
});
