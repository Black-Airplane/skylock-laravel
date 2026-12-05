<?php

use BlackAirplane\SkyLockReporter\LocalState;
use BlackAirplane\SkyLockReporter\SkyLockReporterServiceProvider;
use BlackAirplane\SkyLockReporter\Stack;
use BlackAirplane\SkyLockReporter\TaskEvents;
use BlackAirplane\SkyLockReporter\Tests\TestCase;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(TestCase::class)->in(__DIR__);

const TOKEN = 'slr_tttttttttttttttttttttttttttttttttttttttt';

/**
 * Configure the reporter, then boot the provider again the way an app with
 * a token in .env would boot it.
 */
function reporterConfigured(): void
{
    config(['skylock-reporter.url' => 'https://skylock.example', 'skylock-reporter.token' => TOKEN]);
    (new SkyLockReporterServiceProvider(app()))->boot();
}

function scheduledEvent(string $command, string $expression = '0 2 * * *'): Event
{
    $event = new Event(app(CacheEventMutex::class), $command, 'UTC');
    $event->cron($expression);

    return $event;
}

/**
 * Fakes SkyLock and returns every task event sent to it, one at a time or in
 * a batch, as "label:event", or "label:skipped:reason".
 * Anything else, like the minute report's health, is answered but not listed.
 *
 * @param  array<string, string>  $labels  task keys to names, to keep assertions readable
 * @param  bool|ArrayObject<string, bool>  $reachable  an ArrayObject's `up` can change mid-test
 * @param  bool  $batches  whether it tells the minute report it takes batches (SkyLock from November 2026)
 */
function skyLock(array $labels, bool|ArrayObject $reachable = true, bool $batches = false): ArrayObject
{
    $sent = new ArrayObject;
    $told = fn (array $event): string => ($labels[$event['key']] ?? '?').':'.$event['event'].(isset($event['reason']) ? ':'.$event['reason'] : '');
    Http::fake(function (Request $request) use ($sent, $told, $reachable, $batches) {
        $up = is_bool($reachable) ? $reachable : $reachable['up'];
        if (str_ends_with($request->url(), '/task-events/batch')) {
            if ($up) {
                foreach ($request['events'] as $event) {
                    $sent[] = $told($event);
                }
            }

            return $up ? Http::response(['accepted' => true], 202) : Http::failedConnection()($request);
        }
        if (! str_ends_with($request->url(), '/task-events')) {
            return $up ? Http::response(['accepted' => true, 'scheduleKnown' => true, 'stackKnown' => true, 'taskEventBatches' => $batches], 202) : Http::failedConnection()($request);
        }

        $sent[] = $told($request->data());

        return $up ? Http::response(['accepted' => true, 'known' => true], 202) : Http::failedConnection()($request);
    });

    return $sent;
}

/**
 * SkyLock said, in its answer to the last minute report, that it takes task
 * events in batches: from here on the scheduler notes them for the report.
 */
function skyLockTakesBatches(): void
{
    LocalState::put('taskEventBatches', true);
    app()->forgetInstance(TaskEvents::class);
}

/**
 * A file on the pretend server (the test sets `$this->root` and points ServerFiles::$root at it).
 */
function serverFile(string $path, string $contents = ''): void
{
    $full = test()->root.$path;
    @mkdir(dirname($full), recursive: true);
    file_put_contents($full, $contents);
}

function ubuntuServer(): void
{
    serverFile('/etc/os-release', "NAME=\"Ubuntu\"\nVERSION_ID=\"22.04\"\nID=ubuntu\nPRETTY_NAME=\"Ubuntu 22.04.5 LTS\"\nVERSION_CODENAME=jammy\nUBUNTU_CODENAME=jammy\n");
    serverFile('/etc/machine-id', "0123456789abcdef0123456789abcdef\n");
    serverFile('/var/lib/update-notifier/updates-available', "\n12 updates can be applied immediately.\n4 of these updates are standard security updates.\nTo see these additional updates run: apt list --upgradable\n");
    serverFile('/var/run/reboot-required', "*** System restart required ***\n");
    serverFile('/var/run/reboot-required.pkgs', "linux-image-5.15.0-126-generic\nlinux-base\n");
    serverFile('/proc/version_signature', "Ubuntu 5.15.0-125.135-generic 5.15.167\n");
    touch(test()->root.'/var/run/reboot-required', strtotime('2026-10-30 02:05:00 UTC'));
    serverFile('/etc/apt/apt.conf.d/20auto-upgrades', "APT::Periodic::Update-Package-Lists \"1\";\nAPT::Periodic::Unattended-Upgrade \"1\";\n");
    serverFile('/var/lib/dpkg/status', packageList(packageEntry('nginx', '1.28.1-1~jammy', 'NGINX Packaging <nginx-packaging@f5.com>')));
    // nginx, started since its program was installed.
    serverFile('/usr/sbin/nginx', 'the program');
    serverFile('/run/nginx.pid', "2197\n");
    touch(test()->root.'/run/nginx.pid', time() + 5);
    // From 0.7: what it listens on, what runs, whether automatic updates ran, and what was installed by hand.
    tcpSockets([['0.0.0.0', 22], ['0.0.0.0', 443], ['127.0.0.1', 3306], ['::', 443], ['10.124.0.7', 6379], ['10.124.0.7', 3306, '01']]);
    serverProcess(1, 'systemd', 0, 1);
    serverProcess(2197, 'nginx');
    serverProcess(2198, 'nginx', 2197);
    serverProcess(3001, 'sentinel-daemon');
    serverFile('/etc/ufw/ufw.conf', "# /etc/ufw/ufw.conf\nENABLED=yes\nLOGLEVEL=low\n");
    foreach (['update-success-stamp' => '2026-12-04 06:12:00', 'unattended-upgrades-stamp' => '2026-12-04 06:40:00', 'upgrade-stamp' => '2026-12-03 06:41:00'] as $stamp => $at) {
        serverFile("/var/lib/apt/periodic/{$stamp}");
        touch(test()->root."/var/lib/apt/periodic/{$stamp}", (int) strtotime("{$at} UTC"));
    }
    serverFile('/usr/local/bin/sentinel-tool', 'a program someone downloaded');
    serverFile('/usr/local/bin/composer', 'another');
    serverFile('/var/lib/dpkg/info/sentinel-client-billing-agent.list', "/.\n/opt\n/opt/sentinel-agent\n/usr/share/doc/sentinel-client-billing-agent\n");
    // What its sources offer: Ubuntu's archive, nginx's own, and two of the client's own that must never be named.
    packageSource('archive.ubuntu.com_ubuntu', 'jammy', 'main', 'Ubuntu', listEntry('adduser', '3.137ubuntu1', 'all')."\n".listEntry('zlib1g', '1:1.3.dfsg-3.1ubuntu2', builtFrom: 'zlib'));
    packageSource('archive.ubuntu.com_ubuntu', 'jammy-updates', 'main', 'Ubuntu', listEntry('zlib1g', '1:1.3.dfsg-3.1ubuntu2.3', builtFrom: 'zlib (1:1.3.dfsg-3.1ubuntu2.3)'));
    packageSource('nginx.org_packages_ubuntu', 'jammy', 'nginx', 'nginx', listEntry('nginx', '1.28.1-1~jammy')."\n".listEntry('nginx', '1.28.2-1~jammy'), release: 'Release', lineEnd: "\r\n");
    packageSource('apt.sentinel-client.example_ubuntu', 'jammy', 'main', 'Ubuntu', listEntry('sentinel-client-billing-agent', '4.2.0-sentinel1'));
    packageSource('ppa.launchpadcontent.net_sentinel-client_tools_ubuntu', 'jammy', 'main', 'LP-PPA-sentinel-client-tools', listEntry('sentinel-client-billing-agent', '4.3.0-sentinel1'));
}

/**
 * The kernel's table of TCP sockets, as /proc/net/tcp and tcp6 print it:
 * each address as hex in the machine's own byte order. A socket is
 * [address, port], listening unless a third value gives another state
 * ('01' is a connection).
 *
 * @param  list<array{0: string, 1: int, 2?: string}>  $sockets
 */
function tcpSockets(array $sockets): void
{
    $tables = ['tcp' => [], 'tcp6' => []];
    foreach ($sockets as $socket) {
        $bytes = (string) inet_pton($socket[0]);
        $words = pack('S', 1) === "\x01\x00" ? array_map(strrev(...), str_split($bytes, 4)) : str_split($bytes, 4);
        $table = strlen($bytes) === 4 ? 'tcp' : 'tcp6';
        $tables[$table][] = sprintf('%4d: %s:%04X %s:0000 %s 00000000:00000000 00:00000000 00000000   101        0 9651437 1 0000000000000000 100 0 0 10 0', count($tables[$table]), strtoupper(bin2hex(implode('', $words))), $socket[1], str_repeat('0', strlen($bytes) * 2), $socket[2] ?? '0A');
    }

    foreach ($tables as $table => $lines) {
        serverFile("/proc/net/{$table}", implode("\n", ['  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode', ...$lines])."\n");
    }
}

/** When the pretend server booted. */
const BOOTED = 1795000000;

/**
 * A process on the pretend server, as the kernel describes it, started so
 * many seconds after boot. Its command line and environment are there too,
 * and must never be read.
 */
function serverProcess(int $id, string $name, int $parent = 1, int $secondsAfterBoot = 60, string $cgroup = "0::/system.slice/some.service\n"): void
{
    serverFile('/proc/stat', "cpu  4705 356 584 3699176 23060 0 21 0 0 0\nintr 114930548 113199788 3 0 5 263\nctxt 1990473\nbtime ".BOOTED."\nprocesses 2915\n");
    serverFile("/proc/{$id}/stat", "{$id} ({$name}) S {$parent} {$id} {$id} 0 -1 4194368 528 0 0 0 0 1 0 0 20 0 1 0 ".($secondsAfterBoot * 100)." 303632384 1316 18446744073709551615 1 1 0 0 0 0 0 1073745920 402746903 0 0 0 17 1 0 0 0 0 0\n");
    serverFile("/proc/{$id}/cgroup", $cgroup);
    serverFile("/proc/{$id}/cmdline", "/usr/sbin/sentinel-command\0--password=sentinel-argument\0");
    serverFile("/proc/{$id}/environ", "APP_KEY=sentinel-variable\0");
}

/**
 * The file a program wrote its process id to when it started.
 */
function processIdFile(string $path, int $id, ?int $writtenAt = null): void
{
    serverFile($path, "{$id}\n");
    touch(test()->root.$path, $writtenAt ?? BOOTED + 60);
}

/**
 * One entry of the package manager's list, as dpkg writes it.
 */
function packageEntry(string $package, string $version, string $maintainer, string $status = 'install ok installed'): string
{
    return "Package: {$package}\nStatus: {$status}\nPriority: optional\nSection: httpd\nInstalled-Size: 1340\nMaintainer: {$maintainer}\nArchitecture: amd64\nVersion: {$version}\nDescription: sentinel-description of {$package}\n";
}

/**
 * A server's package list around the entries given: ordinary packages, and
 * one of the client's own that must never leave the server.
 */
function packageList(string ...$entries): string
{
    return implode("\n", [
        packageEntry('adduser', '3.137ubuntu1', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>'),
        packageEntry('sentinel-client-billing-agent', '4.2.0-sentinel1', 'Sentinel Ops <ops@sentinel-client.example>'),
        ...$entries,
        packageEntry('zlib1g', '1:1.3.dfsg-3.1ubuntu2.1', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>'),
    ]);
}

/**
 * apt's saved list of what a release's security pocket offers, for one
 * component and architecture, beside the Release file that says whose
 * archive it is.
 */
function securityPocket(string $entries, string $component = 'main', string $architecture = 'amd64', string $origin = 'Ubuntu', string $source = 'security.ubuntu.com_ubuntu'): void
{
    serverFile("/var/lib/apt/lists/{$source}_dists_jammy-security_InRelease", "-----BEGIN PGP SIGNED MESSAGE-----\nHash: SHA512\n\nOrigin: {$origin}\nLabel: {$origin}\nSuite: jammy-security\nVersion: 22.04\nCodename: jammy\n");
    serverFile("/var/lib/apt/lists/{$source}_dists_jammy-security_{$component}_binary-{$architecture}_Packages", $entries);
}

/**
 * One entry of a list apt saves from a source. Its description goes on
 * over lines that start with a space, as long ones do.
 */
function listEntry(string $package, string $version, string $architecture = 'amd64', ?string $builtFrom = null): string
{
    return "Package: {$package}\nArchitecture: {$architecture}\nVersion: {$version}\n".($builtFrom === null ? '' : "Source: {$builtFrom}\n")."Priority: optional\nSection: libs\nMaintainer: Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>\nDescription: sentinel-description of {$package}\n Package: not a field, part of the description\n .\n Version: 0.0\n";
}

/**
 * apt's saved list of what one source offers, for one suite, component and
 * architecture, beside the release file that says whose it is. `$at` is the
 * source's host and path as apt writes them into the file's name.
 */
function packageSource(string $at, string $suite, string $component, string $origin, string $entries, string $architecture = 'amd64', string $release = 'InRelease', string $lineEnd = "\n"): void
{
    serverFile("/var/lib/apt/lists/{$at}_dists_{$suite}_{$release}", implode($lineEnd, ['-----BEGIN PGP SIGNED MESSAGE-----', 'Hash: SHA512', '', "Origin: {$origin}", "Label: {$origin}", "Suite: {$suite}", 'Codename: sentinel-codename', '']));
    serverFile("/var/lib/apt/lists/{$at}_dists_{$suite}_{$component}_binary-{$architecture}_Packages", $entries);
}

/**
 * One installed package, as dpkg's own list has it.
 */
function installedPackage(string $package, string $version, string $architecture = 'amd64', string $status = 'install ok installed'): string
{
    return "Package: {$package}\nStatus: {$status}\nPriority: optional\nSection: sentinel-section\nInstalled-Size: 1340\nMaintainer: Sentinel Ops <ops@sentinel-client.example>\nArchitecture: {$architecture}\nSource: sentinel-source-package\nVersion: {$version}\nDescription: sentinel-description of {$package}\n";
}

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

/**
 * What it reads about patching on an Ubuntu server. Called directly, so it
 * runs anywhere: telling which system this is reads /etc, which is Linux only.
 *
 * @return array<string, mixed>|null
 */
function ubuntuPatching(): ?array
{
    return Closure::bind(fn (): ?array => Stack::patching('ubuntu'), null, Stack::class)();
}

/**
 * A made-up sign-in token of a kind, by how that kind starts: built when the
 * test runs, so nothing shaped like a real key is ever written out in this
 * repository (GuardrailsTest reads for one). It carries the canary word, so
 * a test can tell that none of it left.
 */
function madeUpToken(string $start, int $length = 36): string
{
    return $start.substr(str_repeat('sentinelSENTINEL0123456789', 4), 0, $length);
}
