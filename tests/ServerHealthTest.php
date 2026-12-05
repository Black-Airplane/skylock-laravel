<?php

use BlackAirplane\SkyLockReporter\AppFacts;
use BlackAirplane\SkyLockReporter\ServerFiles;
use BlackAirplane\SkyLockReporter\Stack;
use BlackAirplane\SkyLockReporter\Workers;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What 0.8 reads that 0.7 didn't: whether apt could refresh every source
 * and dpkg left nothing half installed, automatic updates as all of apt's
 * settings have them, the server's memory, a token in the git remote, this
 * app's workers and which deploy they're from, and two things asked of the
 * app's own database. Each from a pretend server's files, so they run on
 * any system; CI holds them against a real Ubuntu (RealServerTest).
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/skylock-health-'.bin2hex(random_bytes(4));
    mkdir($this->root, recursive: true);
    ServerFiles::$root = $this->root;
    $this->git = base_path('.git');
});

afterEach(function () {
    ServerFiles::$root = '';
    ServerFiles::$placed = [];
    Workers::$app = null;
    exec('rm -rf '.escapeshellarg($this->root).' '.escapeshellarg($this->git));
});

/**
 * When apt last put a source's release file in its lists, which a test can't set on the file itself.
 */
function refreshed(string $at, string $suite, string $when, string $release = 'InRelease'): void
{
    ServerFiles::$placed[test()->root."/var/lib/apt/lists/{$at}_dists_{$suite}_{$release}"] = (int) strtotime("{$when} UTC");
}

/**
 * The checkout the app runs from, with one remote at this address.
 */
function gitRemote(string $address, int $mode = 0644): void
{
    @mkdir(test()->git, recursive: true);
    file_put_contents(test()->git.'/config', "[core]\n\trepositoryformatversion = 0\n[remote \"origin\"]\n\turl = {$address}\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n[branch \"main\"]\n\tremote = origin\n");
    chmod(test()->git.'/config', $mode);
}

/**
 * @return array{remoteToken: string, configReadableByAll: bool|null}|null
 */
function gitFacts(): ?array
{
    return AppFacts::collect()['git'];
}

/**
 * One of this user's processes on the pretend server: the folder it runs
 * in, and its command line as the kernel keeps it.
 *
 * @param  list<string>  $command
 */
function workerProcess(int $id, string $in, array $command, int $secondsAfterBoot = 60): void
{
    serverProcess($id, 'php', 1, $secondsAfterBoot);
    serverFile("/proc/{$id}/cmdline", implode("\0", $command)."\0");
    symlink($in, test()->root."/proc/{$id}/cwd");
}

it('reads whether automatic updates are on from all of apt’s settings, the last to say winning', function (array $files, bool $on) {
    foreach ($files as $path => $contents) {
        serverFile($path, $contents);
    }

    expect(ubuntuPatching()['autoUpdates'])->toBe($on);
})->with([
    'the one file Ubuntu writes' => [['/etc/apt/apt.conf.d/20auto-upgrades' => "APT::Periodic::Update-Package-Lists \"1\";\nAPT::Periodic::Unattended-Upgrade \"1\";\n"], true],
    'switched off there' => [['/etc/apt/apt.conf.d/20auto-upgrades' => "APT::Periodic::Update-Package-Lists \"1\";\nAPT::Periodic::Unattended-Upgrade \"0\";\n"], false],
    'switched off by a later file' => [[
        '/etc/apt/apt.conf.d/20auto-upgrades' => "APT::Periodic::Unattended-Upgrade \"1\";\n",
        '/etc/apt/apt.conf.d/99-local' => "// Patched by hand on this one.\nAPT::Periodic::Unattended-Upgrade \"0\";\n",
    ], false],
    'switched on by a later file' => [[
        '/etc/apt/apt.conf.d/10periodic' => "APT::Periodic::Unattended-Upgrade \"0\";\n",
        '/etc/apt/apt.conf.d/20auto-upgrades' => "APT::Periodic::Unattended-Upgrade \"1\";\n",
    ], true],
    'apt.conf itself, read after the folder' => [[
        '/etc/apt/apt.conf.d/20auto-upgrades' => "APT::Periodic::Unattended-Upgrade \"1\";\n",
        '/etc/apt/apt.conf' => "APT::Periodic::Unattended-Upgrade \"0\";\n",
    ], false],
    'written the other way apt allows' => [['/etc/apt/apt.conf.d/50-cloud' => "APT {\n  Periodic {\n    Update-Package-Lists \"1\";\n    Unattended-Upgrade \"1\"; /* nightly */\n  };\n};\n"], true],
    'half and half' => [['/etc/apt/apt.conf.d/50-cloud' => "APT::Periodic { Unattended-Upgrade \"7\"; };\n"], true],
    'a copy a package upgrade left behind, which apt passes over' => [[
        '/etc/apt/apt.conf.d/20auto-upgrades' => "APT::Periodic::Unattended-Upgrade \"0\";\n",
        '/etc/apt/apt.conf.d/20auto-upgrades.dpkg-old' => "APT::Periodic::Unattended-Upgrade \"1\";\n",
        '/etc/apt/apt.conf.d/99zz.disabled' => "APT::Periodic::Unattended-Upgrade \"1\";\n",
    ], false],
    'commented out' => [['/etc/apt/apt.conf.d/20auto-upgrades' => "// APT::Periodic::Unattended-Upgrade \"1\";\n# APT::Periodic::Unattended-Upgrade \"1\";\n/* APT::Periodic::Unattended-Upgrade \"1\"; */\nAcquire::http::Proxy \"http://sentinel-proxy.example:3128//\";\n"], false],
    'never said' => [['/etc/apt/apt.conf.d/01-vendor-ubuntu' => "Acquire::Changelogs::AlwaysOnline \"true\";\n"], false],
    'no settings at all' => [[], false],
]);

it('counts the packages dpkg left half installed, and names none', function () {
    ubuntuServer();

    expect(ubuntuPatching())->halfInstalled->toBe(0);

    serverFile('/var/lib/dpkg/status', packageList(
        packageEntry('nginx', '1.28.1-1~jammy', 'NGINX Packaging <nginx-packaging@f5.com>'),
        packageEntry('sentinel-client-agent', '1.0', 'Sentinel Ops <ops@sentinel-client.example>', 'install ok half-configured'),
        packageEntry('libssl3', '3.0.2-0ubuntu1.20', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>', 'install ok unpacked'),
        packageEntry('postgresql-17', '17.7-1.pgdg24.04+1', 'Debian PostgreSQL Maintainers', 'install reinst-required half-installed'),
        packageEntry('man-db', '2.10.2-1', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>', 'install ok triggers-pending'),
        // Held, and removed with its config kept: neither is partway through anything.
        packageEntry('redis-server', '5:7.0.15-1', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>', 'hold ok installed'),
        packageEntry('apache2', '2.4.52-1ubuntu4', 'Ubuntu Developers <ubuntu-devel-discuss@lists.ubuntu.com>', 'deinstall ok config-files'),
    ));

    expect(ubuntuPatching())
        ->halfInstalled->toBe(4)
        ->held->toBe(1)
        ->and(json_encode(ubuntuPatching()))->not->toContain('sentinel');

    unlink($this->root.'/var/lib/dpkg/status');

    expect(ubuntuPatching())->halfInstalled->toBeNull();
});

it('says the day apt’s refresh last ended with no error, which isn’t the day some source last answered', function () {
    ubuntuServer();

    expect(ubuntuPatching())
        ->listsRefreshedOn->toBe('2026-12-04')
        // No such stamp: the nightly refresh has never ended cleanly here, or the server keeps none.
        ->listsRefreshedCleanlyOn->toBeNull();

    serverFile('/var/lib/apt/periodic/update-stamp');
    touch($this->root.'/var/lib/apt/periodic/update-stamp', (int) strtotime('2026-11-20 06:12:00 UTC'));

    expect(ubuntuPatching())
        ->listsRefreshedOn->toBe('2026-12-04')
        ->listsRefreshedCleanlyOn->toBe('2026-11-20');
});

it('names the public sources apt left behind when it last refreshed the others, and counts the rest', function () {
    ubuntuServer();
    packageSource('apt.postgresql.org_pub_repos_apt', 'jammy-pgdg', 'main', 'apt.postgresql.org', listEntry('postgresql-17', '17.12-1.pgdg22.04+1'));

    // Every source refreshed together, as on a healthy server.
    expect(ubuntuPatching()['sourcesNotRefreshed'])->toBe(['named' => [], 'unnamed' => 0]);

    refreshed('archive.ubuntu.com_ubuntu', 'jammy', '2026-12-05 06:12:00');
    refreshed('archive.ubuntu.com_ubuntu', 'jammy-updates', '2026-12-05 06:12:01');
    // Less than a day behind is the same refresh, or a mirror that was slow that night.
    refreshed('nginx.org_packages_ubuntu', 'jammy', '2026-12-04 06:30:00', 'Release');
    refreshed('apt.postgresql.org_pub_repos_apt', 'jammy-pgdg', '2026-12-02 06:11:00');
    refreshed('apt.sentinel-client.example_ubuntu', 'jammy', '2026-11-20 06:11:00');
    refreshed('ppa.launchpadcontent.net_sentinel-client_tools_ubuntu', 'jammy', '2026-12-05 06:12:00');

    $behind = ubuntuPatching()['sourcesNotRefreshed'];

    expect($behind)->toBe(['named' => [['id' => 'pgdg', 'suite' => 'jammy-pgdg', 'since' => '2026-12-02']], 'unnamed' => 1])
        ->and(json_encode($behind))->not->toContain('sentinel');

    // nginx's own, a week on.
    refreshed('nginx.org_packages_ubuntu', 'jammy', '2026-11-28 06:30:00', 'Release');

    expect(ubuntuPatching()['sourcesNotRefreshed']['named'])->toBe([
        ['id' => 'nginx', 'suite' => 'jammy', 'since' => '2026-11-28'],
        ['id' => 'pgdg', 'suite' => 'jammy-pgdg', 'since' => '2026-12-02'],
    ]);
});

it('says it can’t tell which sources were left behind when apt keeps no release files', function () {
    serverFile('/etc/os-release', "ID=ubuntu\nVERSION_ID=\"24.04\"\n");

    expect(ubuntuPatching()['sourcesNotRefreshed'])->toBeNull();
});

it('says how much memory the server has, and how often it ran out since it started', function () {
    serverProcess(1, 'systemd', 0, 1);
    serverFile('/proc/meminfo', "MemTotal:         857332 kB\nMemFree:           61224 kB\nMemAvailable:     212400 kB\nSwapCached:            0 kB\nSwapTotal:       1048572 kB\nSwapFree:         412000 kB\n");
    serverFile('/proc/vmstat', "nr_free_pages 15306\npgfault 918273\noom_kill 3\nthp_fault_alloc 0\n");

    expect(stackReads('memory'))->toBe(['totalMb' => 837, 'swapMb' => 1023, 'oomKills' => 3, 'bootedOn' => gmdate('Y-m-d', BOOTED)]);

    // An older kernel keeps no count, and a server with no swap says so.
    serverFile('/proc/meminfo', "MemTotal:        8131612 kB\nMemAvailable:    5212400 kB\nSwapTotal:             0 kB\nSwapFree:              0 kB\n");
    serverFile('/proc/vmstat', "nr_free_pages 15306\n");

    expect(stackReads('memory'))->toBe(['totalMb' => 7941, 'swapMb' => 0, 'oomKills' => null, 'bootedOn' => gmdate('Y-m-d', BOOTED)]);

    unlink($this->root.'/proc/meminfo');

    expect(stackReads('memory'))->toBeNull();
});

it('says what kind of token the git remote carries, and never the token', function (string $address, string $kind) {
    gitRemote($address);

    $git = gitFacts();

    expect($git)->toBe(['remoteToken' => $kind, 'configReadableByAll' => true])
        ->and(json_encode($git))->not->toContain('sentinel');
})->with(fn (): array => [
    // Each token is made up when the test runs (madeUpToken): one written out here would look like a real key
    // to anything that scans this repository.
    'a personal GitHub token' => ['https://'.madeUpToken('ghp_').'@github.com/sentinel-client/portal.git', 'github-personal'],
    'a fine-grained one' => ['https://sentinel-person:'.madeUpToken('github_pat_', 40).'@github.com/sentinel-client/portal.git', 'github-personal'],
    'a GitHub sign-in token' => ['https://sentinel-person:'.madeUpToken('gho_').'@github.com/sentinel-client/portal.git', 'github-oauth'],
    'a GitHub App’s, as a deploy tool writes it' => ['https://x-access-token:'.madeUpToken('ghs_').'@github.com/sentinel-client/portal.git', 'github-app'],
    'a GitHub App’s for one person, written before the colon' => ['https://'.madeUpToken('ghu_').':x-oauth-basic@github.com/sentinel-client/portal.git', 'github-app-user'],
    'a GitLab token' => ['https://oauth2:'.madeUpToken('glpat-', 20).'@gitlab.com/sentinel-client/portal.git', 'gitlab-personal'],
    'a password, or a token of a kind it doesn’t know' => ['https://sentinel-person:sentinel-password@git.sentinel-client.example/portal.git', 'other'],
    'only who signs in' => ['https://sentinel-person@bitbucket.org/sentinel-client/portal.git', 'none'],
    'no sign-in at all' => ['https://github.com/sentinel-client/portal.git', 'none'],
    'over SSH, with a key' => ['git@github.com:sentinel-client/portal.git', 'none'],
]);

it('says whether every account on the server can read the file the remote is in', function () {
    gitRemote('https://x-access-token:'.madeUpToken('gho_').'@github.com/sentinel-client/portal.git', 0600);

    expect(gitFacts())->toBe(['remoteToken' => 'github-oauth', 'configReadableByAll' => false]);

    chmod($this->git.'/config', 0640);

    expect(gitFacts()['configReadableByAll'])->toBeFalse();

    chmod($this->git.'/config', 0644);

    expect(gitFacts()['configReadableByAll'])->toBeTrue();
});

it('says nothing of a remote where the app isn’t a git checkout', function () {
    expect(gitFacts())->toBeNull();
});

it('finds this app’s workers by the folder they run in, and says which are from before the deploy', function () {
    serverProcess(1, 'systemd', 0, 1);
    $site = $this->root.'/home/forge/portal';
    mkdir("{$site}/releases/20261201", recursive: true);
    mkdir("{$site}/releases/20261205");
    symlink("{$site}/releases/20261205", "{$site}/current");
    Workers::$app = "{$site}/current";
    $live = realpath("{$site}/releases/20261205");
    $earlier = dirname($live).'/20261201';

    workerProcess(4001, $live, ['php8.4', 'artisan', 'queue:work', 'redis', '--queue=sentinel-queue', '--sleep=3'], 500);
    workerProcess(4002, $live, ['/usr/bin/php', "{$live}/artisan", 'queue:work', '--queue=sentinel-queue'], 480);
    // Started for the deploy before, and never told to stop.
    workerProcess(3001, $earlier, ['php8.4', 'artisan', 'queue:work', 'redis'], 100);
    workerProcess(3002, $earlier, ['php8.4', 'artisan', 'horizon'], 90);
    // In a deploy that has since been cleared away.
    workerProcess(2001, dirname($live).'/20261120 (deleted)', ['php8.4', 'artisan', 'reverb:start', '--port=8080'], 20);
    // Not a worker: someone's shell, a command that ends, and Horizon's own children.
    workerProcess(5001, $live, ['bash']);
    workerProcess(5002, $live, ['php', 'artisan', 'sentinel:import', '--secret=sentinel-argument']);
    workerProcess(5003, $live, ['php8.4', 'artisan', 'horizon:work', 'redis']);
    // Another app's worker, and a process that says nothing of where it runs (another user's).
    workerProcess(6001, $this->root.'/home/forge/sentinel-other-app', ['php8.4', 'artisan', 'queue:work']);
    serverProcess(7001, 'php');

    $workers = Workers::running();

    expect($workers)->toBe([
        'deployedAt' => isoTime((int) lstat("{$site}/current")['mtime']),
        'running' => [
            ['kind' => 'queue:work', 'count' => 3, 'stale' => 1, 'oldestStartedAt' => isoTime(BOOTED + 100)],
            ['kind' => 'horizon', 'count' => 1, 'stale' => 1, 'oldestStartedAt' => isoTime(BOOTED + 90)],
            ['kind' => 'reverb:start', 'count' => 1, 'stale' => 1, 'oldestStartedAt' => isoTime(BOOTED + 20)],
        ],
    ])->and(json_encode($workers))->not->toContain('sentinel');
});

it('tells an old worker by when it started, where a deploy changes the one folder in place', function () {
    serverProcess(1, 'systemd', 0, 1);
    $app = $this->root.'/home/forge/portal';
    mkdir("{$app}/.git/logs", recursive: true);
    Workers::$app = $app;
    $app = realpath($app);

    workerProcess(4001, $app, ['php8.4', 'artisan', 'queue:work'], 500);
    workerProcess(4002, $app, ['php8.4', 'artisan', 'queue:work'], 100);
    workerProcess(4003, "{$app}/public", ['php8.4', '../artisan', 'octane:start'], 600);

    // Nothing says when it was deployed: there's no telling.
    expect(Workers::running())->toBe([
        'deployedAt' => null,
        'running' => [
            ['kind' => 'queue:work', 'count' => 2, 'stale' => null, 'oldestStartedAt' => isoTime(BOOTED + 100)],
            ['kind' => 'octane:start', 'count' => 1, 'stale' => null, 'oldestStartedAt' => isoTime(BOOTED + 600)],
        ],
    ]);

    // The checkout last moved between the two workers' starts.
    file_put_contents("{$app}/.git/logs/HEAD", "0000 1111 Sentinel Person <sentinel@sentinel-client.example> 1795000300 +0000\tpull: Fast-forward\n");
    touch("{$app}/.git/logs/HEAD", BOOTED + 300);

    $workers = Workers::running();

    expect($workers)->toBe([
        'deployedAt' => isoTime(BOOTED + 300),
        'running' => [
            ['kind' => 'queue:work', 'count' => 2, 'stale' => 1, 'oldestStartedAt' => isoTime(BOOTED + 100)],
            ['kind' => 'octane:start', 'count' => 1, 'stale' => 0, 'oldestStartedAt' => isoTime(BOOTED + 600)],
        ],
    ])->and(json_encode($workers))->not->toContain('sentinel');
});

it('says no workers run only when it could look, and can’t tell when it couldn’t', function () {
    Workers::$app = $this->root;

    // Nothing of the kernel's to read: not Linux, or hidden from PHP.
    expect(Workers::running())->toBeNull();

    serverProcess(1, 'systemd', 0, 1);

    expect(Workers::running())->toBe(['deployedAt' => null, 'running' => []]);
});

it('asks the database one thing about the app’s own account, and takes yes or no for an answer', function (string $product, mixed $row, ?bool $superuser) {
    $asked = [];
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('selectOne')->andReturnUsing(function (string $sql) use (&$asked, $row) {
        $asked[] = $sql;

        return $row;
    });

    $answer = Closure::bind(fn (): ?bool => Stack::superuser($connection, $product), null, Stack::class)();

    expect($answer)->toBe($superuser)
        ->and($asked)->each->toStartWith('select ')
        ->and(implode(' ', $asked))->not->toMatch('/\b(insert|update|delete|drop|alter|create\s+(?!user\'))\b/i');
})->with([
    'PostgreSQL, a superuser' => ['postgresql', (object) ['answer' => 1], true],
    'PostgreSQL, an account of its own' => ['postgresql', (object) ['answer' => 0], false],
    'PostgreSQL, answering as text' => ['postgresql', (object) ['answer' => '1'], true],
    'MySQL, an account that can reconfigure the server' => ['mysql', (object) ['answer' => 2], true],
    'MySQL, an account of its own' => ['mysql', (object) ['answer' => '0'], false],
    'MariaDB' => ['mariadb', (object) ['answer' => 1], true],
    'no answer' => ['postgresql', null, null],
    'SQLite has no accounts' => ['sqlite', (object) ['answer' => 1], null],
]);

it('counts the failed jobs the app keeps and the day of the oldest, and reads none of them', function () {
    config(['queue.failed' => ['driver' => 'database-uuids', 'database' => null, 'table' => 'failed_jobs']]);
    Schema::create('failed_jobs', function ($table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });

    expect(stackReads('failedJobs'))->toBe(['count' => 0, 'oldestOn' => null]);

    foreach (['2026-04-11 09:30:00', '2026-12-01 02:00:07', '2026-08-19 14:12:55'] as $i => $at) {
        DB::table('failed_jobs')->insert(['uuid' => "sentinel-uuid-{$i}", 'connection' => 'redis', 'queue' => 'sentinel-queue', 'payload' => '{"job":"sentinel-job"}', 'exception' => 'SentinelException: sentinel-message', 'failed_at' => $at]);
    }

    $failed = stackReads('failedJobs');

    expect($failed)->toBe(['count' => 3, 'oldestOn' => '2026-04-11'])
        ->and(json_encode($failed))->not->toContain('sentinel');
});

it('says nothing of failed jobs that aren’t kept in a table it can count', function (array $kept) {
    config(['queue.failed' => $kept]);

    expect(stackReads('failedJobs'))->toBeNull();
})->with([
    'kept nowhere' => [['driver' => 'null', 'table' => 'failed_jobs']],
    'switched off' => [['driver' => null, 'table' => 'failed_jobs']],
    'kept in a file' => [['driver' => 'file', 'path' => '/tmp/sentinel-failed']],
    'kept in DynamoDB' => [['driver' => 'dynamodb', 'table' => 'failed_jobs']],
    'no table named' => [['driver' => 'database']],
]);

it('sends nothing about failed jobs when their table isn’t there, and carries on', function () {
    config(['queue.failed' => ['driver' => 'database-uuids', 'table' => 'sentinel_missing_table']]);

    // As the stack reads every fact: one that can't be read is null, never an error.
    expect(Closure::bind(fn (): mixed => Stack::attempt(Stack::failedJobs(...)), null, Stack::class)())->toBeNull();
});
