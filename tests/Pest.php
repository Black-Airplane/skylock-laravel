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
function listEntry(string $package, string $version, string $architecture = 'amd64'): string
{
    return "Package: {$package}\nArchitecture: {$architecture}\nVersion: {$version}\nPriority: optional\nSection: libs\nMaintainer: Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>\nDescription: sentinel-description of {$package}\n Package: not a field, part of the description\n .\n Version: 0.0\n";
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
