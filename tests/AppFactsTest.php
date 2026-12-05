<?php

use BlackAirplane\SkyLockReporter\AppFacts;
use BlackAirplane\SkyLockReporter\Dashboards;

/*
 * What 0.7 says a deploy left in the app: Composer's dev-only packages and
 * what's at the top of public/. Dashboards have their own file.
 */

beforeEach(function () {
    $this->public = sys_get_temp_dir().'/skylock-public-'.bin2hex(random_bytes(4));
    mkdir($this->public, recursive: true);
    app()->usePublicPath($this->public);
    // What `laravel new` puts there.
    foreach (['index.php', '.htaccess', 'robots.txt', 'favicon.ico'] as $file) {
        file_put_contents("{$this->public}/{$file}", '');
    }
    mkdir("{$this->public}/build");
});

afterEach(function () {
    AppFacts::$installed = null;
    exec('rm -rf '.escapeshellarg($this->public));
});

it('counts the dev-only packages Composer installed, and names only the tools on its list', function () {
    AppFacts::$installed = [
        'laravel/framework' => false,
        // Telescope as a requirement is someone's choice, not a deploy that forgot --no-dev.
        'laravel/telescope' => false,
        'barryvdh/laravel-debugbar' => true,
        'phpunit/phpunit' => true,
        'spatie/ray' => true,
        'spatie/laravel-ray' => true,
        'sentinel-client/internal-dev-kit' => true,
        'sebastian/diff' => true,
    ];

    $app = AppFacts::collect();

    expect($app['devPackages'])->toBe(6)
        ->and($app['devTools'])->toBe(['debugbar', 'phpunit', 'ray'])
        ->and(json_encode($app))->not->toContain('sentinel')
        ->and(json_encode($app))->not->toContain('sebastian');
});

it('says none when the deploy left dev packages out', function () {
    AppFacts::$installed = ['laravel/framework' => false, 'laravel/horizon' => false];

    expect(AppFacts::collect())->toMatchArray(['devPackages' => 0, 'devTools' => []]);
});

it('reads what was installed from Composer’s own record', function () {
    // This package's own tests are run with its dev packages installed, Pest and PHPUnit among them.
    $app = AppFacts::collect();

    expect($app['devPackages'])->toBeGreaterThan(5)
        ->and($app['devTools'])->toContain('phpunit');
});

it('says nothing of dashboards the app doesn’t have', function () {
    if (class_exists('Laravel\\Telescope\\Telescope', false) || class_exists('Laravel\\Horizon\\Horizon', false) || class_exists('Laravel\\Pulse\\Pulse', false)) {
        $this->markTestSkipped('The dashboards’ tests have already loaded theirs.');
    }

    expect(Dashboards::installed())->toBe([])
        ->and(AppFacts::collect()['dashboards'])->toBe([]);
});

it('finds nothing at the top of public/ in an app as Laravel makes it', function () {
    symlink(sys_get_temp_dir(), "{$this->public}/storage");

    expect(AppFacts::collect()['public'])->toBe(['envFile' => false, 'gitFolder' => false, 'phpFiles' => 0, 'known' => [], 'dumps' => 0]);
});

it('says what’s at the top of public/ that shouldn’t be, as counts and kinds and never a name', function () {
    foreach (['.env.backup', 'adminer-4.8.1.php', 'info.php', 'sentinel-old-index.php', 'INDEX.PHP', 'sentinel-export.sql.gz', 'sentinel-site.zip', 'db.SQL', 'sitemap.xml.gz', 'app.js', 'sentinel-notes.txt'] as $file) {
        file_put_contents("{$this->public}/{$file}", 'sentinel-contents');
    }
    mkdir("{$this->public}/.git");
    mkdir("{$this->public}/phpmyadmin");
    // Only the top: what's further down is the app's to arrange.
    mkdir("{$this->public}/downloads");
    file_put_contents("{$this->public}/downloads/sentinel-brochure.zip", '');
    file_put_contents("{$this->public}/build/manifest.php", '');

    $public = AppFacts::collect()['public'];

    expect($public)->toBe(['envFile' => true, 'gitFolder' => true, 'phpFiles' => 3, 'known' => ['adminer', 'phpinfo', 'phpmyadmin'], 'dumps' => 3])
        ->and(json_encode($public))->not->toContain('sentinel');
});

it('doesn’t count the health check Laravel Cloud puts in public/ itself, and counts a file by that name anywhere else', function () {
    file_put_contents("{$this->public}/healthz-TGFyYXZlbCBDbG91ZCAK.php", '');

    // On a server, nothing puts that file there but a person.
    expect(AppFacts::collect()['public']['phpFiles'])->toBe(1);

    // Laravel Cloud gives every app it runs this log channel, which is how the reporter knows where it is.
    config(['logging.channels.laravel-cloud-socket' => ['driver' => 'monolog']]);
    file_put_contents("{$this->public}/sentinel-shell.php", '');
    file_put_contents("{$this->public}/healthz-sentinel.php", '');

    // Only that one name: the two beside it are still counted.
    expect(AppFacts::collect()['public'])->toBe(['envFile' => false, 'gitFolder' => false, 'phpFiles' => 2, 'known' => [], 'dumps' => 0]);
});

it('tells an environment file from a file that only starts like one', function (string $file, bool $found) {
    file_put_contents("{$this->public}/{$file}", '');

    expect(AppFacts::collect()['public']['envFile'])->toBe($found);
})->with([
    ['.env', true],
    ['.env.production', true],
    ['.ENV', true],
    ['.environment-notes', false],
    ['env.js', false],
]);

it('says it couldn’t look when there’s no public folder to list', function () {
    app()->usePublicPath($this->public.'/missing');

    expect(AppFacts::collect()['public'])->toBeNull();
});
