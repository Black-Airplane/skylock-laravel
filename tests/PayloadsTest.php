<?php

use BlackAirplane\SkyLockReporter\Packages;
use BlackAirplane\SkyLockReporter\ServerFiles;
use BlackAirplane\SkyLockReporter\TaskEvents;
use BlackAirplane\SkyLockReporter\WebRuntime;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Everything the reporter sends, field by field. This is the list in the
 * README's "What it sends", as a test: a field that isn't here fails it, so
 * sending something new means adding it here, and to the README and
 * SkyLock's SECURITY.md, on purpose.
 */

const SENT = [
    'POST health' => [
        'phpVersion', 'laravelVersion', 'packageVersion', 'debug', 'production', 'errorMonitoring',
        'checks.*.name', 'checks.*.status', 'checks.*.value', 'checks.*.unit',
        'stackHash', 'stackCollectedAt',
        // From 0.7: the hash of the server's package list as it was last sent, to ask whether SkyLock has it.
        'packagesHash',
    ],
    // From 0.7, an Ubuntu server's packages: only the ones a public source carries are named.
    'PUT packages' => [
        'schema',
        'sources.*.id', 'sources.*.suite', 'sources.*.component',
        'packages.*.name', 'packages.*.version', 'packages.*.arch', 'packages.*.from', 'packages.*.from.*', 'packages.*.sourcePackage',
        'packages.*.newer.*.from', 'packages.*.newer.*.version', 'packages.*.held',
        'unlisted', 'unknownSources',
    ],
    'PUT stack' => [
        'schema',
        'os', 'os.type', 'os.id', 'os.version', 'os.container',
        'patching', 'patching.securityUpdates', 'patching.restartPending', 'patching.restartPendingSince', 'patching.restartForKernel',
        'patching.kernel', 'patching.kernel.version', 'patching.kernel.flavour', 'patching.autoUpdates', 'patching.extendedSupport',
        'php.cli', 'php.web', 'php.webSapi',
        'installed', 'installed.nginx.version', 'installed.nginx.packager', 'installed.nginx.running',
        'laravel',
        'database', 'database.product', 'database.version', 'database.build', 'database.provider',
        'cache', 'cache.product', 'cache.version', 'cache.provider',
        'deployedCommit', 'hosting', 'serverKey', 'errorMonitoring', 'collectedAt',
        // From 0.7: whether automatic updates ran, and how many packages are held.
        'patching.listsRefreshedOn', 'patching.autoUpdatesRanOn', 'patching.autoUpdatesSucceededOn', 'patching.held',
        // What the server listens on and runs: port numbers, one of four words, names from a fixed list, times and counts.
        'server', 'server.listening', 'server.listening.*.port', 'server.listening.*.scope', 'server.ufw',
        'server.processes', 'server.processes.*.name', 'server.processes.*.variant', 'server.processes.*.startedAt', 'server.processes.*.startedAtLatest', 'server.processes.*.programChangedAt',
        'server.handInstalledPrograms',
        // What a deploy left in the app: counts, yes or no, and names from fixed lists.
        'app', 'app.devPackages', 'app.devTools', 'app.devTools.*',
        'app.dashboards', 'app.dashboards.*.name', 'app.dashboards.*.enabled', 'app.dashboards.*.open', 'app.dashboards.*.defaultPath',
        'app.public', 'app.public.envFile', 'app.public.gitFolder', 'app.public.phpFiles', 'app.public.known', 'app.public.known.*', 'app.public.dumps',
        // From 0.8: what stops updates quietly. Days, counts, and a source's id from the reporter's own table.
        'patching.listsRefreshedCleanlyOn', 'patching.halfInstalled',
        'patching.sourcesNotRefreshed', 'patching.sourcesNotRefreshed.named', 'patching.sourcesNotRefreshed.named.*.id', 'patching.sourcesNotRefreshed.named.*.suite', 'patching.sourcesNotRefreshed.named.*.since', 'patching.sourcesNotRefreshed.unnamed',
        // The server's memory: sizes, a count and a day.
        'server.memory', 'server.memory.totalMb', 'server.memory.swapMb', 'server.memory.oomKills', 'server.memory.bootedOn',
        // Whether the app's database account is a superuser: yes or no.
        'database.superuser',
        // The kind of token in the git remote, from a fixed list, and whether everyone can read its file.
        'app.git', 'app.git.remoteToken', 'app.git.configReadableByAll',
        // This app's workers: a word from a fixed list, counts and times.
        'app.workers', 'app.workers.deployedAt', 'app.workers.running', 'app.workers.running.*.kind', 'app.workers.running.*.count', 'app.workers.running.*.stale', 'app.workers.running.*.oldestStartedAt',
        // How many failed jobs it keeps, and the day of the oldest.
        'app.failedJobs', 'app.failedJobs.count', 'app.failedJobs.oldestOn',
    ],
    'PUT schedule' => ['tasks.*.key', 'tasks.*.label', 'tasks.*.expression', 'tasks.*.timezone'],
    'POST task-events' => ['key', 'event', 'reason', 'durationMs'],
    // From 0.6, what the scheduler noted, sent by the minute report: the same fields, and an id made for the batch.
    'POST task-events/batch' => ['events.*.id', 'events.*.key', 'events.*.event', 'events.*.reason', 'events.*.durationMs'],
];

/**
 * Every field in a payload, as a path: `checks.*.name`. An empty or missing
 * part is its own path (`patching`), so "nothing to say" is allowed for too.
 *
 * @param  array<mixed>  $data
 * @return list<string>
 */
function fieldsIn(array $data, string $prefix = ''): array
{
    $fields = [];
    foreach ($data as $key => $value) {
        $path = $prefix.(is_int($key) ? '*' : $key);
        $fields = is_array($value) && $value !== [] ? [...$fields, ...fieldsIn($value, $path.'.')] : [...$fields, $path];
    }

    return array_values(array_unique($fields));
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/skylock-payloads-'.bin2hex(random_bytes(4));
    mkdir($this->root, recursive: true);
    ServerFiles::$root = $this->root;
    WebRuntime::forget();
});

afterEach(function () {
    ServerFiles::$root = '';
    exec('rm -rf '.escapeshellarg($this->root));
});

it('sends these fields to these six places, and nothing else', function () {
    reporterConfigured();
    ubuntuServer();
    // The client's own rebuild of a public package: its name is public, its version isn't.
    serverFile('/var/lib/dpkg/status', packageList(packageEntry('nginx', '1.28.1-1~jammy', 'NGINX Packaging <nginx-packaging@f5.com>'), packageEntry('zlib1g-dev', '1:1.3.dfsg-3.1sentinel2', 'Sentinel Ops <ops@sentinel-client.example>', 'hold ok installed')));
    packageSource('archive.ubuntu.com_ubuntu', 'jammy-security', 'main', 'Ubuntu', listEntry('zlib1g-dev', '1:1.3.dfsg-3.1ubuntu2.3', builtFrom: 'zlib'));
    config(['cache.default' => 'file', 'sentry.dsn' => 'https://sentinel-dsn@o1.ingest.sentry.io/1', 'app.key' => 'base64:sentinel-app-key']);
    // Everything a web request carries, none of which may leave the app.
    request()->server->set('SERVER_SOFTWARE', 'nginx/1.28.1 sentinel-build-host');
    request()->headers->set('X-Forwarded-For', 'sentinel-visitor');
    WebRuntime::sample(always: true);
    $schedule = app(Schedule::class);
    $schedule->command('backup:run --password=sentinel-argument')->daily();
    $schedule->exec('API_KEY=sentinel-variable /home/forge/sentinel-path/bin/sync.sh')->hourly();
    $batches = new ArrayObject(['taken' => false]);
    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/ingest/health')
        ? Http::response(['accepted' => true, 'scheduleKnown' => false, 'stackKnown' => false, 'packagesKnown' => false, 'taskEventBatches' => $batches['taken']], 202)
        : Http::response(['accepted' => true, 'known' => true], 202));
    $task = collect($schedule->events())->first(fn ($event): bool => str_contains((string) $event->command, 'backup:run'));
    $runs = function () use ($task): void {
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 1.5));
        event(new ScheduledTaskFailed($task, new RuntimeException('connection to sentinel-host.internal refused')));
        event(new ScheduledTaskSkipped($task));
    };

    // Sent one at a time, then noted and sent by the minute report once SkyLock takes batches.
    $this->artisan('skylock:report')->assertSuccessful();
    $runs();
    $batches['taken'] = true;
    $this->artisan('skylock:report')->assertSuccessful();
    app()->forgetInstance(TaskEvents::class);
    $runs();
    $this->artisan('skylock:report')->assertSuccessful();

    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0]);
    $to = fn (Request $request): string => $request->method().' '.str_replace('https://skylock.example/api/ingest/', '', $request->url());

    // Which system this is comes from /etc, which is Linux only: anywhere else there's no package list to send.
    $places = collect(array_keys(SENT))->reject(fn (string $place): bool => $place === 'PUT packages' && PHP_OS_FAMILY !== 'Linux');
    expect($sent->map($to)->unique()->sort()->values()->all())->toBe($places->sort()->values()->all());

    foreach ($sent as $request) {
        expect(array_diff(fieldsIn($request->data()), SENT[$to($request)]))->toBe([], $to($request))
            ->and($request->body())->not->toContain('sentinel')
            // Nothing rides along beside the body either.
            ->and(array_diff(array_map(strtolower(...), array_keys($request->headers())), ['authorization', 'accept', 'content-type', 'content-length', 'user-agent', 'host']))->toBe([])
            ->and($request->header('User-Agent')[0] ?? '')->toStartWith('GuzzleHttp/')
            ->and(parse_url($request->url(), PHP_URL_QUERY))->toBeNull();
    }

    // The top of each payload is exactly this, whatever the server it ran on.
    $first = fn (string $place): array => $sent->first(fn (Request $request): bool => $to($request) === $place)->data();
    expect(array_keys($first('POST health')))->toBe(['phpVersion', 'laravelVersion', 'packageVersion', 'debug', 'production', 'errorMonitoring', 'checks', 'stackHash', 'stackCollectedAt'])
        ->and(array_keys($first('PUT stack')))->toBe(['schema', 'os', 'patching', 'php', 'installed', 'laravel', 'database', 'cache', 'deployedCommit', 'hosting', 'serverKey', 'errorMonitoring', 'server', 'app', 'collectedAt'])
        ->and(array_keys($sent->last(fn (Request $request): bool => $to($request) === 'POST health')->data()))->toBe(PHP_OS_FAMILY === 'Linux'
            ? ['phpVersion', 'laravelVersion', 'packageVersion', 'debug', 'production', 'errorMonitoring', 'checks', 'stackHash', 'stackCollectedAt', 'packagesHash']
            : ['phpVersion', 'laravelVersion', 'packageVersion', 'debug', 'production', 'errorMonitoring', 'checks', 'stackHash', 'stackCollectedAt'])
        ->and(array_keys($first('PUT schedule')))->toBe(['tasks'])
        ->and(collect($first('PUT schedule')['tasks'])->pluck('label')->all())->toBe(['backup:run', 'sync.sh'])
        ->and($sent->filter(fn (Request $request): bool => $to($request) === 'POST task-events')->map(fn (Request $request): array => array_keys($request->data()))->values()->all())->toBe([
            ['key', 'event'],
            ['key', 'event', 'durationMs'],
            ['key', 'event'],
            ['key', 'event', 'reason'],
        ])
        // When it was noted stays on the server.
        ->and(array_keys($first('POST task-events/batch')))->toBe(['events'])
        ->and(array_map(array_keys(...), $first('POST task-events/batch')['events']))->toBe([
            ['id', 'key', 'event'],
            ['id', 'key', 'event', 'durationMs'],
            ['id', 'key', 'event'],
            ['id', 'key', 'event', 'reason'],
        ]);
});

it('sends these fields about an Ubuntu server’s packages, and nothing else', function () {
    // Called directly, so it's checked on any system.
    ubuntuServer();
    serverFile('/var/lib/dpkg/status', packageList(packageEntry('nginx', '1.28.1-1~jammy', 'NGINX Packaging <nginx-packaging@f5.com>'), packageEntry('zlib1g-dev', '1:1.3.dfsg-3.1sentinel2', 'Sentinel Ops <ops@sentinel-client.example>', 'hold ok installed')));
    packageSource('archive.ubuntu.com_ubuntu', 'jammy-security', 'main', 'Ubuntu', listEntry('zlib1g-dev', '1:1.3.dfsg-3.1ubuntu2.3', builtFrom: 'zlib'));

    $list = (array) Packages::list();

    expect(array_diff(fieldsIn($list), SENT['PUT packages']))->toBe([])
        // Every field there is, so none is added without this test hearing of it.
        ->and(array_diff(SENT['PUT packages'], fieldsIn($list)))->toBe([])
        ->and(array_keys($list))->toBe(['schema', 'sources', 'packages', 'unlisted', 'unknownSources'])
        ->and(json_encode($list))->not->toContain('sentinel')
        ->and($list['packages'])->toBe([
            // Sources in order: nginx's own, then Ubuntu's security, updates and release pockets.
            ['name' => 'adduser', 'version' => '3.137ubuntu1', 'arch' => 'amd64', 'from' => [3]],
            ['name' => 'nginx', 'version' => '1.28.1-1~jammy', 'arch' => 'amd64', 'from' => [0], 'newer' => [['from' => 0, 'version' => '1.28.2-1~jammy']]],
            ['name' => 'zlib1g', 'version' => '1:1.3.dfsg-3.1ubuntu2.1', 'arch' => 'amd64', 'from' => [], 'sourcePackage' => 'zlib', 'newer' => [['from' => 2, 'version' => '1:1.3.dfsg-3.1ubuntu2.3']]],
            ['name' => 'zlib1g-dev', 'version' => null, 'arch' => 'amd64', 'from' => [], 'sourcePackage' => 'zlib', 'newer' => [['from' => 1, 'version' => '1:1.3.dfsg-3.1ubuntu2.3']], 'held' => true],
        ])
        // The client's own package and its two sources: counted.
        ->and($list['unlisted'])->toBe(1)
        ->and($list['unknownSources'])->toBe(2);
});

it('sends these fields about an Ubuntu server’s patching, and nothing else', function () {
    // Called directly, so it's checked on any system: telling which one this is reads /etc, which is Linux only.
    ubuntuServer();

    expect(array_diff(fieldsIn(['patching' => ubuntuPatching()]), SENT['PUT stack']))->toBe([])
        ->and(array_keys((array) ubuntuPatching()))->toBe(['securityUpdates', 'restartPending', 'restartPendingSince', 'restartForKernel', 'kernel', 'autoUpdates', 'extendedSupport', 'listsRefreshedOn', 'autoUpdatesRanOn', 'autoUpdatesSucceededOn', 'held', 'listsRefreshedCleanlyOn', 'sourcesNotRefreshed', 'halfInstalled']);
});

it('sends the web PHP only as a version and a SAPI name, whatever the cache holds', function (mixed $kept, ?array $read) {
    config(['cache.default' => 'file']);
    cache()->put(WebRuntime::CACHE_KEY, $kept, 60);

    expect(WebRuntime::read())->toBe($read);
})->with([
    'what 0.4 wrote' => [['version' => '8.4.12', 'sapi' => 'fpm-fcgi'], ['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'at' => 0]],
    'what it writes' => [['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'at' => 1795000000], ['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'at' => 1795000000]],
    'what 0.5.0 wrote, with a web server it no longer keeps' => [['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'server' => ['product' => 'nginx', 'version' => '1.28.1', 'build' => null], 'at' => 1795000000], ['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'at' => 1795000000]],
    'a distribution’s version' => [['version' => '8.3.6-1ubuntu0.1', 'sapi' => 'apache2handler'], ['version' => '8.3.6-1ubuntu0.1', 'sapi' => 'apache2handler', 'at' => 0]],
    'words where the time should be' => [['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'at' => 'sentinel'], ['version' => '8.4.12', 'sapi' => 'fpm-fcgi', 'at' => 0]],
    'a host where the version should be' => [['version' => 'db-7.internal/secret', 'sapi' => 'fpm-fcgi'], null],
    'words where the SAPI should be' => [['version' => '8.4.12', 'sapi' => 'connection refused'], null],
    'something else entirely' => ['8.4.12', null],
]);
