<?php

use BlackAirplane\SkyLockReporter\AptSources;
use BlackAirplane\SkyLockReporter\LocalState;
use BlackAirplane\SkyLockReporter\Packages;
use BlackAirplane\SkyLockReporter\ServerFiles;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The server's package list (0.7): which installed packages are named,
 * which are only counted, and when it's built and sent. Read from a pretend
 * server's files, so it runs on any system; CI holds the same list against
 * a real Ubuntu's own apt (RealServerTest).
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/skylock-packages-'.bin2hex(random_bytes(4));
    mkdir($this->root, recursive: true);
    ServerFiles::$root = $this->root;
});

afterEach(function () {
    ServerFiles::$root = '';
    Packages::$release = null;
    exec('rm -rf '.escapeshellarg($this->root));
});

function installed(string ...$packages): void
{
    serverFile('/var/lib/dpkg/status', implode("\n", $packages));
}

/**
 * The list's packages by name, to read one at a time.
 *
 * @return array<string, array<string, mixed>>
 */
function namedPackages(): array
{
    return array_column((array) (Packages::list()['packages'] ?? []), null, 'name');
}

/**
 * A server Ubuntu's own archive and PostgreSQL's serve, with a held
 * package, one behind in each source, and one of the client's own.
 */
function serverWithPackages(): void
{
    serverFile('/etc/os-release', "NAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\nID=ubuntu\nVERSION_CODENAME=noble\n");
    installed(
        installedPackage('adduser', '3.137ubuntu1', 'all'),
        installedPackage('curl', '8.5.0-2ubuntu10.6', status: 'hold ok installed'),
        installedPackage('libc6', '2.39-0ubuntu8'),
        installedPackage('openssl', '3.0.13-0ubuntu3.6'),
        installedPackage('postgresql-17', '17.7-1.pgdg24.04+1'),
        installedPackage('sentinel-client-billing-agent', '4.2.0-sentinel1'),
        // Removed, with its settings left behind: not installed.
        installedPackage('apache2', '2.4.58-1ubuntu8', status: 'deinstall ok config-files'),
    );
    packageSource('archive.ubuntu.com_ubuntu', 'noble', 'main', 'Ubuntu', implode("\n", [
        listEntry('adduser', '3.137ubuntu1', 'all'),
        listEntry('apache2', '2.4.58-1ubuntu8'),
        listEntry('curl', '8.5.0-2ubuntu10'),
        listEntry('libc6', '2.39-0ubuntu8', builtFrom: 'glibc'),
        listEntry('openssl', '3.0.13-0ubuntu3'),
        listEntry('never-installed', '1.0-1'),
    ]));
    packageSource('security.ubuntu.com_ubuntu', 'noble-security', 'main', 'Ubuntu', implode("\n", [
        listEntry('curl', '8.5.0-2ubuntu10.6'),
        listEntry('libc6', '2.39-0ubuntu8.6', builtFrom: 'glibc (2.39-0ubuntu8.6)'),
        listEntry('openssl', '3.0.13-0ubuntu3.6'),
    ]));
    packageSource('apt.postgresql.org_pub_repos_apt', 'noble-pgdg', 'main', 'apt.postgresql.org', listEntry('postgresql-17', '17.12-1.pgdg24.04+1', builtFrom: 'postgresql-17'), release: 'Release');
}

it('names each installed package a public source carries, with where its version is and what’s newer', function () {
    serverWithPackages();

    expect(Packages::list())->toBe([
        'schema' => 1,
        'sources' => [
            ['id' => 'pgdg', 'suite' => 'noble-pgdg', 'component' => 'main'],
            ['id' => 'ubuntu', 'suite' => 'noble-security', 'component' => 'main'],
            ['id' => 'ubuntu', 'suite' => 'noble', 'component' => 'main'],
        ],
        'packages' => [
            ['name' => 'adduser', 'version' => '3.137ubuntu1', 'arch' => 'all', 'from' => [2]],
            ['name' => 'curl', 'version' => '8.5.0-2ubuntu10.6', 'arch' => 'amd64', 'from' => [1], 'held' => true],
            // Behind: no source has the installed version any more, and the security pocket has a newer one.
            ['name' => 'libc6', 'version' => '2.39-0ubuntu8', 'arch' => 'amd64', 'from' => [2], 'sourcePackage' => 'glibc', 'newer' => [['from' => 1, 'version' => '2.39-0ubuntu8.6']]],
            ['name' => 'openssl', 'version' => '3.0.13-0ubuntu3.6', 'arch' => 'amd64', 'from' => [1]],
            // A source nothing installs from automatically: this is the update SkyLock couldn't see.
            ['name' => 'postgresql-17', 'version' => '17.7-1.pgdg24.04+1', 'arch' => 'amd64', 'from' => [], 'newer' => [['from' => 0, 'version' => '17.12-1.pgdg24.04+1']]],
        ],
        // The client's own package: counted.
        'unlisted' => 1,
        'unknownSources' => 0,
    ]);
});

/**
 * What Ubuntu's Pro client keeps on a server that doesn't have Ubuntu Pro:
 * apt's lists for Pro's sources, in a folder of its own.
 */
function proOffers(string $suite, string $entries, string $origin = 'UbuntuESMApps', string $at = 'esm.ubuntu.com_apps_ubuntu'): void
{
    $lists = AptSources::PRO_LISTS;
    serverFile("{$lists}/{$at}_dists_{$suite}_InRelease", "Origin: {$origin}\nLabel: {$origin}\nSuite: {$suite}\n");
    serverFile("{$lists}/{$at}_dists_{$suite}_main_binary-amd64_Packages", $entries);
}

it('says what Ubuntu Pro has for the server’s packages when the server doesn’t have Pro, as a source it isn’t attached to', function () {
    // "22 additional security updates can be applied with ESM Apps", at sign-in, on a server SkyLock read as up to date.
    serverWithPackages();
    proOffers('noble-apps-security', listEntry('curl', '8.5.0-2ubuntu10.6+esm1')."\n".listEntry('never-installed', '1.0-1+esm1'));
    proOffers('noble-apps-updates', '');

    $list = Packages::list();

    expect($list['sources'])->toBe([
        ['id' => 'pgdg', 'suite' => 'noble-pgdg', 'component' => 'main'],
        ['id' => 'ubuntu-pro-apps', 'suite' => 'noble-apps-security', 'component' => 'main', 'unattached' => true],
        ['id' => 'ubuntu-pro-apps', 'suite' => 'noble-apps-updates', 'component' => 'main', 'unattached' => true],
        ['id' => 'ubuntu', 'suite' => 'noble-security', 'component' => 'main'],
        ['id' => 'ubuntu', 'suite' => 'noble', 'component' => 'main'],
    ])
        ->and(array_column($list['packages'], null, 'name')['curl'])
        ->toBe(['name' => 'curl', 'version' => '8.5.0-2ubuntu10.6', 'arch' => 'amd64', 'from' => [3], 'newer' => [['from' => 1, 'version' => '8.5.0-2ubuntu10.6+esm1']], 'held' => true])
        // Nothing else about the list changes.
        ->and(array_column($list['packages'], 'name'))->toBe(['adduser', 'curl', 'libc6', 'openssl', 'postgresql-17'])
        ->and($list['unknownSources'])->toBe(0);
});

it('takes from that folder only what is Ubuntu Pro’s, and leaves it out whole when it can’t be read like the rest', function (Closure $server, bool $said) {
    serverWithPackages();
    proOffers('noble-apps-security', listEntry('curl', '8.5.0-2ubuntu10.6+esm1'));
    $server($this->root.AptSources::PRO_LISTS);

    $list = Packages::list();

    expect(in_array('ubuntu-pro-apps', array_column($list['sources'], 'id'), true))->toBe($said)
        // The rest of the list is sent as before.
        ->and(array_column($list['packages'], 'name'))->toBe(['adduser', 'curl', 'libc6', 'openssl', 'postgresql-17'])
        ->and($list['unknownSources'])->toBe(0)
        ->and(json_encode($list))->not->toContain('sentinel');
})->with([
    'as the Pro client leaves it' => [fn (string $lists) => null, true],
    'another source’s list is there too' => [fn (string $lists) => proOffers('noble', listEntry('curl', '9.9-sentinel1'), 'Sentinel', 'apt.sentinel-client.example_ubuntu'), true],
    'a list that says it’s Pro’s from somewhere else' => [function (string $lists) {
        unlink($lists.'/esm.ubuntu.com_apps_ubuntu_dists_noble-apps-security_main_binary-amd64_Packages');
        proOffers('noble-apps-security', listEntry('curl', '9.9-sentinel1'), 'UbuntuESMApps', 'apt.sentinel-client.example_ubuntu');
    }, false],
    'its release file says it’s something else' => [fn (string $lists) => file_put_contents($lists.'/esm.ubuntu.com_apps_ubuntu_dists_noble-apps-security_InRelease', "Origin: Sentinel\n"), false],
    'one of its lists is compressed' => [fn (string $lists) => file_put_contents($lists.'/esm.ubuntu.com_apps_ubuntu_dists_noble-apps-updates_main_binary-amd64_Packages.xz', 'compressed'), false],
    'one of its lists can’t be read' => [fn (string $lists) => chmod($lists.'/esm.ubuntu.com_apps_ubuntu_dists_noble-apps-security_main_binary-amd64_Packages', 0000), false],
]);

it('lists Ubuntu Pro once on a server that has it, from apt’s own lists', function () {
    serverWithPackages();
    packageSource('esm.ubuntu.com_apps_ubuntu', 'noble-apps-security', 'main', 'UbuntuESMApps', listEntry('curl', '8.5.0-2ubuntu10.6+esm1'));
    // The Pro client's own copy, left from before the server was attached.
    proOffers('noble-apps-security', listEntry('curl', '8.5.0-2ubuntu10.6+esm1'));

    expect(array_values(array_filter(Packages::list()['sources'], fn (array $source): bool => $source['id'] === 'ubuntu-pro-apps')))
        ->toBe([['id' => 'ubuntu-pro-apps', 'suite' => 'noble-apps-security', 'component' => 'main']]);
});

it('builds the list again when what Ubuntu Pro offers changes', function () {
    linuxOnly();
    serverWithPackages();
    $before = Packages::fingerprint();
    proOffers('noble-apps-security', listEntry('curl', '8.5.0-2ubuntu10.6+esm1'));

    expect(Packages::fingerprint())->not->toBe($before);
});

it('counts what isn’t public and never names it: a package, a source, a version', function () {
    serverWithPackages();
    installed(
        installedPackage('adduser', '3.137ubuntu1', 'all'),
        // The client's rebuild of a public package: the name is public, the version isn't.
        installedPackage('openssl', '3.0.13-0sentinel2'),
        installedPackage('sentinel-client-billing-agent', '4.2.0-sentinel1'),
        installedPackage('sentinel-client-tools', '1.0'),
        installedPackage('sentinel-flat-thing', '2.0'),
    );
    // A private mirror that says it's Ubuntu's, a PPA of the client's own, and a repository with no suites.
    packageSource('apt.sentinel-client.example_ubuntu', 'noble', 'main', 'Ubuntu', listEntry('sentinel-client-billing-agent', '4.2.0-sentinel1')."\n".listEntry('adduser', '9.9-sentinel9', 'all'));
    packageSource('ppa.launchpadcontent.net_sentinel-client_tools_ubuntu', 'noble', 'main', 'LP-PPA-sentinel-client-tools', listEntry('sentinel-client-tools', '1.0'));
    serverFile('/var/lib/apt/lists/apt.sentinel-client.example_flat_._Packages', listEntry('sentinel-flat-thing', '2.0'));

    $list = Packages::list();

    expect($list['packages'])->toBe([
        ['name' => 'adduser', 'version' => '3.137ubuntu1', 'arch' => 'all', 'from' => [2]],
        ['name' => 'openssl', 'version' => null, 'arch' => 'amd64', 'from' => [], 'newer' => [['from' => 1, 'version' => '3.0.13-0ubuntu3.6'], ['from' => 2, 'version' => '3.0.13-0ubuntu3']]],
    ])
        ->and($list['unlisted'])->toBe(3)
        ->and($list['unknownSources'])->toBe(3)
        ->and(array_column($list['sources'], 'id'))->toBe(['pgdg', 'ubuntu', 'ubuntu'])
        ->and(json_encode($list))->not->toContain('sentinel');
});

it('sends a version no source has any more when it’s made of the words they use for the package', function (string $installed, ?string $sent, array $newer) {
    installed(installedPackage('openssl', $installed));
    packageSource('archive.ubuntu.com_ubuntu', 'noble-updates', 'main', 'Ubuntu', listEntry('openssl', '3.0.13-0ubuntu3.6')."\n".listEntry('openssl', '1:3.0.13+dfsg-0ubuntu3.4'));

    $package = namedPackages()['openssl'];

    expect($package['version'])->toBe($sent)
        ->and($package['from'])->toBe([])
        ->and(array_column($package['newer'] ?? [], 'version'))->toBe($newer);
})->with([
    'an earlier update' => ['3.0.13-0ubuntu3.2', '3.0.13-0ubuntu3.2', ['1:3.0.13+dfsg-0ubuntu3.4']],
    'one still being phased in' => ['2:3.0.14-0ubuntu1', '2:3.0.14-0ubuntu1', []],
    'a letter on its own, which names no one' => ['3.0.13a-0ubuntu3', '3.0.13a-0ubuntu3', ['1:3.0.13+dfsg-0ubuntu3.4']],
    'the same words in another order' => ['3.0.13+dfsg1-1ubuntu1~UBUNTU', '3.0.13+dfsg1-1ubuntu1~UBUNTU', ['1:3.0.13+dfsg-0ubuntu3.4']],
    'a word of someone’s own' => ['3.0.13-0ubuntu3.2+sentinel1', null, ['1:3.0.13+dfsg-0ubuntu3.4']],
    'a word that only starts like theirs' => ['3.0.13-0ubuntux3', null, ['1:3.0.13+dfsg-0ubuntu3.4']],
    'two letters, which could be someone’s initials' => ['3.0.13-0ubuntu3+ba1', null, ['1:3.0.13+dfsg-0ubuntu3.4']],
    'something that isn’t a version' => ['3.0 (sentinel build)', null, ['1:3.0.13+dfsg-0ubuntu3.4']],
]);

it('takes the source package’s name from the public source, never from the server', function () {
    installed(installedPackage('libc6', '2.39-0ubuntu8'), installedPackage('zlib1g', '1:1.3.dfsg-3.1ubuntu2'));
    packageSource('archive.ubuntu.com_ubuntu', 'noble', 'main', 'Ubuntu', listEntry('libc6', '2.39-0ubuntu8', builtFrom: 'glibc')."\n".listEntry('zlib1g', '1:1.3.dfsg-3.1ubuntu2', builtFrom: 'Not A Name'));
    // The newest public version says what it's built from now.
    packageSource('archive.ubuntu.com_ubuntu', 'noble-updates', 'main', 'Ubuntu', listEntry('libc6', '2.39-0ubuntu8.6', builtFrom: 'glibc-renamed (2.39-0ubuntu8.6)'));

    expect(namedPackages()['libc6']['sourcePackage'])->toBe('glibc-renamed')
        ->and(namedPackages()['zlib1g'])->not->toHaveKey('sourcePackage')
        ->and(json_encode(Packages::list()))->not->toContain('sentinel');
});

it('holds each architecture’s package against the lists for that architecture', function () {
    installed(
        installedPackage('libc6', '2.39-0ubuntu8'),
        installedPackage('libc6', '2.39-0ubuntu8', 'i386'),
        installedPackage('tzdata', '2025a-0ubuntu0.24.04', 'all'),
    );
    packageSource('archive.ubuntu.com_ubuntu', 'noble-updates', 'main', 'Ubuntu', listEntry('libc6', '2.39-0ubuntu8.6')."\n".listEntry('tzdata', '2025b-0ubuntu0.24.04', 'all'));
    packageSource('archive.ubuntu.com_ubuntu', 'noble-updates', 'main', 'Ubuntu', listEntry('libc6', '2.39-0ubuntu8', 'i386')."\n".listEntry('tzdata', '2025b-0ubuntu0.24.04', 'all'), architecture: 'i386');

    expect(Packages::list()['packages'])->toBe([
        ['name' => 'libc6', 'version' => '2.39-0ubuntu8', 'arch' => 'amd64', 'from' => [], 'newer' => [['from' => 0, 'version' => '2.39-0ubuntu8.6']]],
        ['name' => 'libc6', 'version' => '2.39-0ubuntu8', 'arch' => 'i386', 'from' => [0]],
        ['name' => 'tzdata', 'version' => '2025a-0ubuntu0.24.04', 'arch' => 'all', 'from' => [], 'newer' => [['from' => 0, 'version' => '2025b-0ubuntu0.24.04']]],
    ])
        // One source, whichever architectures it lists.
        ->and(Packages::list()['sources'])->toBe([['id' => 'ubuntu', 'suite' => 'noble-updates', 'component' => 'main']]);
});

it('knows a public source by where it is and what its own release file calls it, both', function (string $at, string $suite, string $component, string $origin, ?string $id, string $lineEnd = "\n") {
    installed(installedPackage('nginx', '1.28.1-1~noble'));
    packageSource($at, $suite, $component, $origin, listEntry('nginx', '1.28.1-1~noble'), lineEnd: $lineEnd);

    $list = Packages::list();

    expect(array_column($list['sources'], 'id'))->toBe($id === null ? [] : [$id])
        ->and($list['unknownSources'])->toBe($id === null ? 1 : 0)
        ->and($list['unlisted'])->toBe($id === null ? 1 : 0)
        ->and(AptSources::id($at, $suite))->toBe($id);
})->with([
    'Ubuntu’s archive' => ['archive.ubuntu.com_ubuntu', 'noble-updates', 'main', 'Ubuntu', 'ubuntu'],
    'its security host' => ['security.ubuntu.com_ubuntu', 'noble-security', 'universe', 'Ubuntu', 'ubuntu'],
    'a cloud’s copy of it' => ['us-east-1.ec2.archive.ubuntu.com_ubuntu', 'noble', 'main', 'Ubuntu', 'ubuntu'],
    'the one for ARM' => ['ports.ubuntu.com_ubuntu-ports', 'noble', 'main', 'Ubuntu', 'ubuntu'],
    'DigitalOcean’s mirror' => ['mirrors.digitalocean.com_ubuntu', 'noble', 'main', 'Ubuntu', 'ubuntu'],
    'Linode’s mirror' => ['mirrors.linode.com_ubuntu', 'noble', 'main', 'Ubuntu', 'ubuntu'],
    'kernel.org’s mirror' => ['mirrors.edge.kernel.org_ubuntu', 'noble', 'main', 'Ubuntu', 'ubuntu'],
    'Ubuntu Pro, for the system' => ['esm.ubuntu.com_infra_ubuntu', 'noble-infra-security', 'main', 'UbuntuESM', 'ubuntu-pro-infra'],
    'Ubuntu Pro, for applications' => ['esm.ubuntu.com_apps_ubuntu', 'noble-apps-security', 'main', 'UbuntuESMApps', 'ubuntu-pro-apps'],
    'PostgreSQL’s own' => ['apt.postgresql.org_pub_repos_apt', 'noble-pgdg', 'main', 'apt.postgresql.org', 'pgdg'],
    'Redis’s own' => ['packages.redis.io_deb', 'noble', 'main', 'packages.redis.io', 'redis'],
    'nginx’s own, whose release file ends its lines as Windows does' => ['nginx.org_packages_ubuntu', 'noble', 'nginx', 'nginx', 'nginx', "\r\n"],
    'nginx’s mainline' => ['nginx.org_packages_mainline_ubuntu', 'noble', 'nginx', 'nginx', 'nginx'],
    'Ondřej’s PHP, at his own address' => ['packages.sury.org_php', 'noble', 'main', 'deb.sury.org', 'sury-php'],
    'Ondřej’s PHP, in the PPA it moved from' => ['ppa.launchpadcontent.net_ondrej_php_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-php', 'ondrej-php'],
    'that PPA, on the mirror the first real server had' => ['ppa.setup-php.com_ondrej_php_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-php', 'ondrej-php'],
    'NodeSource, whose path apt writes with %5f' => ['deb.nodesource.com_node%5f22.x', 'nodistro', 'main', '. nodistro', 'nodesource'],
    'Docker' => ['download.docker.com_linux_ubuntu', 'noble', 'stable', 'Docker', 'docker'],
    'MySQL’s own' => ['repo.mysql.com_apt_ubuntu', 'noble', 'mysql-8.4-lts', 'MySQL', 'mysql'],
    'MariaDB’s own' => ['dlm.mariadb.com_repo_mariadb-server_11.4_repo_ubuntu', 'noble', 'main', 'MariaDB', 'mariadb'],
    'DigitalOcean’s agent for a droplet’s console' => ['repos-droplet.digitalocean.com_apt_droplet-agent', 'main', 'main', '. main', 'digitalocean'],
    'DigitalOcean’s agent for a droplet’s graphs' => ['repos.insights.digitalocean.com_apt_do-agent', 'main', 'main', '. main', 'digitalocean'],
    // Where it is isn't enough,
    'Ubuntu’s host, and a release file that says otherwise' => ['archive.ubuntu.com_ubuntu', 'noble', 'main', 'Sentinel', null],
    'PostgreSQL’s host under another name' => ['apt.postgresql.org_pub_repos_apt', 'noble-pgdg', 'main', 'Ubuntu', null],
    // and neither is what it calls itself.
    'a private mirror that says it’s Ubuntu' => ['apt.sentinel-client.example_ubuntu', 'noble', 'main', 'Ubuntu', null],
    'a host that only ends like Ubuntu’s' => ['notubuntu.com_ubuntu', 'noble', 'main', 'Ubuntu', null],
    'a host that only starts like Ubuntu’s' => ['archive.ubuntu.com.sentinel.example_ubuntu', 'noble', 'main', 'Ubuntu', null],
    'another path on Ubuntu’s host' => ['archive.ubuntu.com_sentinel', 'noble', 'main', 'Ubuntu', null],
    'someone else’s PPA' => ['ppa.launchpadcontent.net_sentinel-client_php_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-php', null],
    'someone else’s PPA on the mirror' => ['ppa.setup-php.com_sentinel-client_php_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-php', null],
    'Ondřej’s other PPAs on the mirror' => ['ppa.setup-php.com_ondrej_nginx_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-nginx', null],
    'anything else at DigitalOcean’s addresses' => ['repos-droplet.digitalocean.com_apt_sentinel-client', 'main', 'main', '. main', null],
    'a DigitalOcean agent’s address, and a release file that says otherwise' => ['repos.insights.digitalocean.com_apt_do-agent', 'main', 'main', 'Sentinel', null],
    // Not checked against the source itself yet, so not in the table: counted until it is.
    'a mirror nobody could reach to check' => ['mirror.hetzner.com_ubuntu_packages', 'noble', 'main', 'Ubuntu', null],
    'Ondřej’s other PPAs' => ['ppa.launchpadcontent.net_ondrej_nginx_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-nginx', null],
    'the other packages at Ondřej’s address' => ['packages.sury.org_nginx', 'noble', 'main', 'deb.sury.org', null],
    // apt names these lists after the file its mirrors are listed in, so nothing says whose they are.
    'an archive reached through a list of mirrors in a file' => ['_etc_apt_apt-mirrors.txt', 'noble', 'main', 'Ubuntu', null],
    'a PPA that only starts like Ondřej’s' => ['ppa.launchpadcontent.net_ondrej_php-sentinel_ubuntu', 'noble', 'main', 'LP-PPA-ondrej-php', null],
]);

it('never opens the lists of a source that isn’t a public one', function () {
    installed(installedPackage('nginx', '1.28.1-1~noble'));
    packageSource('archive.ubuntu.com_ubuntu', 'noble', 'main', 'Ubuntu', listEntry('nginx', '1.24.0-2ubuntu7'));
    packageSource('apt.sentinel-client.example_ubuntu', 'noble', 'main', 'Ubuntu', listEntry('nginx', '1.28.1-1~noble'));
    // Nobody can read either file: opening one would fail the whole list.
    foreach (['noble_InRelease', 'noble_main_binary-amd64_Packages'] as $file) {
        chmod($this->root.'/var/lib/apt/lists/apt.sentinel-client.example_ubuntu_dists_'.$file, 0000);
    }

    expect(Packages::list())->toMatchArray(['unknownSources' => 1, 'unlisted' => 0])
        // What the private source has of a public package says nothing: the name is Ubuntu's, and the version is nobody's it knows.
        ->and(namedPackages()['nginx'])->toBe(['name' => 'nginx', 'version' => null, 'arch' => 'amd64', 'from' => []]);
})->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'Root reads any file.');

it('says nothing rather than part of a list', function (Closure $server) {
    installed(installedPackage('openssl', '3.0.13-0ubuntu3.6'));
    packageSource('archive.ubuntu.com_ubuntu', 'noble', 'main', 'Ubuntu', listEntry('openssl', '3.0.13-0ubuntu3.6'));
    expect(Packages::list())->not->toBeNull();

    $server($this->root);

    expect(Packages::list())->toBeNull();
})->with([
    'apt keeps its lists compressed, as Docker’s images do' => [fn (string $root) => rename($root.'/var/lib/apt/lists/archive.ubuntu.com_ubuntu_dists_noble_main_binary-amd64_Packages', $root.'/var/lib/apt/lists/archive.ubuntu.com_ubuntu_dists_noble_main_binary-amd64_Packages.lz4')],
    'one list of several is compressed' => [fn (string $root) => file_put_contents($root.'/var/lib/apt/lists/archive.ubuntu.com_ubuntu_dists_noble_universe_binary-amd64_Packages.xz', 'compressed')],
    'apt has no lists' => [fn (string $root) => unlink($root.'/var/lib/apt/lists/archive.ubuntu.com_ubuntu_dists_noble_main_binary-amd64_Packages')],
    'dpkg’s list isn’t there' => [fn (string $root) => unlink($root.'/var/lib/dpkg/status')],
    'nothing is installed' => [fn (string $root) => file_put_contents($root.'/var/lib/dpkg/status', installedPackage('openssl', '3.0.13-0ubuntu3.6', status: 'deinstall ok config-files'))],
]);

it('sends only these fields about a package, from these values', function () {
    serverWithPackages();
    packageSource('apt.sentinel-client.example_ubuntu', 'noble', 'main', 'Ubuntu', listEntry('sentinel-client-billing-agent', '4.2.0-sentinel1'));
    $list = (array) Packages::list();

    expect(array_keys($list))->toBe(['schema', 'sources', 'packages', 'unlisted', 'unknownSources'])
        ->and(json_encode($list))->not->toContain('sentinel');
    foreach ($list['packages'] as $package) {
        expect(array_diff(array_keys($package), ['name', 'version', 'arch', 'from', 'sourcePackage', 'newer', 'held']))->toBe([])
            ->and($package['name'])->toMatch('/^[a-z0-9][a-z0-9+.-]*$/');
    }
});

/**
 * The minute report against a SkyLock that answers the health report with
 * `$known` for the package list, and the package list with `$status`.
 * Returns the requests it has seen, by "METHOD path".
 */
function skyLockTakingPackages(ArrayObject $known, int $status = 202): Closure
{
    Http::fake(fn (Request $request) => match (true) {
        str_ends_with($request->url(), '/api/ingest/health') => Http::response(['accepted' => true, 'scheduleKnown' => true, 'stackKnown' => true, ...$known->getArrayCopy()], 202),
        str_ends_with($request->url(), '/api/ingest/packages') => Http::response(['accepted' => $status < 300], $status),
        default => Http::response(['accepted' => true], 202),
    });

    return fn (string $place): array => Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->method().' '.str_replace('https://skylock.example/api/ingest/', '', $request->url()) === $place)
        ->values()->all();
}

function linuxOnly(): void
{
    if (PHP_OS_FAMILY !== 'Linux') {
        test()->markTestSkipped('Reading /etc is Linux only.');
    }
}

it('asks SkyLock whether it has the server’s package list, and sends it only when it doesn’t', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $known = new ArrayObject(['packagesKnown' => false]);
    $sent = skyLockTakingPackages($known);

    // Nothing built yet, so nothing to ask about: SkyLock says it has none, and gets it.
    $this->artisan('skylock:report')->assertSuccessful();
    expect($sent('POST health')[0]->data())->not->toHaveKey('packagesHash')
        ->and($sent('PUT packages'))->toHaveCount(1)
        ->and($sent('PUT packages')[0]->data())->toBe(Packages::list());

    // From then on the health report asks by the hash of exactly what was sent.
    $hash = sha1($sent('PUT packages')[0]->body());
    $known['packagesKnown'] = true;
    $this->artisan('skylock:report')->assertSuccessful();
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('POST health')[1]->data()['packagesHash'])->toBe($hash)
        ->and($sent('POST health')[2]->data()['packagesHash'])->toBe($hash)
        ->and($sent('PUT packages'))->toHaveCount(1);

    // SkyLock lost it (or another server's list replaced it): sent again, without reading the server again.
    $known['packagesKnown'] = false;
    file_put_contents($this->root.'/var/lib/apt/lists/security.ubuntu.com_ubuntu_dists_noble-security_main_binary-amd64_Packages.lz4', 'would stop a new list being built');
    touch($this->root.'/var/lib/apt/lists/security.ubuntu.com_ubuntu_dists_noble-security_main_binary-amd64_Packages.lz4', filemtime($this->root.'/var/lib/dpkg/status'));
    LocalState::put('packages', [...LocalState::get('packages'), 'fingerprint' => Packages::fingerprint()]);
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toHaveCount(2)
        ->and(sha1($sent('PUT packages')[1]->body()))->toBe($hash);
});

it('reads neither the server nor the kept list while SkyLock has it and nothing has changed', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $known = new ArrayObject(['packagesKnown' => false]);
    $sent = skyLockTakingPackages($known);
    $this->artisan('skylock:report')->assertSuccessful();
    $known['packagesKnown'] = true;
    $hash = Packages::hash();

    // Gone, and a list that would stop a new one being built: neither matters to a minute with nothing to send.
    unlink(LocalState::listPath());
    chmod($this->root.'/var/lib/dpkg/status', 0000);
    $this->artisan('skylock:report')->assertSuccessful();
    chmod($this->root.'/var/lib/dpkg/status', 0644);

    expect($sent('PUT packages'))->toHaveCount(1)
        ->and($sent('POST health')[1]->data()['packagesHash'])->toBe($hash)
        ->and(LocalState::keptList())->toBeNull()
        ->and(Packages::isCurrent((string) $hash))->toBeTrue()
        ->and(Packages::isCurrent(sha1('another list')))->toBeFalse();

    // SkyLock no longer has it: built again, since the kept one is gone, and sent.
    $known['packagesKnown'] = false;
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toHaveCount(2)
        ->and(sha1($sent('PUT packages')[1]->body()))->toBe($hash);
});

it('builds the list again when the reporter itself is another release, which may read the same server differently', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $known = new ArrayObject(['packagesKnown' => false]);
    $sent = skyLockTakingPackages($known);
    Packages::$release = 'v0.7.0-beta.1@0cbea30';
    $this->artisan('skylock:report')->assertSuccessful();
    $known['packagesKnown'] = true;
    $first = sha1($sent('PUT packages')[0]->body());

    // Something only reading the server again would see, with every file's time as it was: a newer release that
    // knows a source the older one didn't changes what's read the same way.
    $status = $this->root.'/var/lib/dpkg/status';
    $written = (int) filemtime($status);
    file_put_contents($status, str_replace('17.7-1.pgdg24.04+1', '17.12-1.pgdg24.04+1', (string) file_get_contents($status)));
    touch($status, $written);
    clearstatcache();
    $this->artisan('skylock:report')->assertSuccessful();

    // The same release keeps what it built.
    expect($sent('PUT packages'))->toHaveCount(1)
        ->and($sent('POST health')[1]->data()['packagesHash'])->toBe($first);

    // The app is deployed with the next release: the list is built again that minute. SkyLock has the old one, and gets the new.
    Packages::$release = 'v0.7.0-beta.2@632730a';
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('POST health')[2]->data()['packagesHash'])->toBe($first)
        ->and($sent('PUT packages'))->toHaveCount(2)
        ->and(sha1($sent('PUT packages')[1]->body()))->not->toBe($first)
        ->and(json_encode($sent('PUT packages')[1]->data()))->toContain('17.12-1.pgdg24.04+1');
});

it('builds the list again when the server’s packages or apt’s lists change, and sends what changed', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $known = new ArrayObject(['packagesKnown' => false]);
    $sent = skyLockTakingPackages($known);
    $this->artisan('skylock:report')->assertSuccessful();
    $known['packagesKnown'] = true;
    $first = sha1($sent('PUT packages')[0]->body());

    // PostgreSQL is upgraded: dpkg's list changes.
    $status = $this->root.'/var/lib/dpkg/status';
    file_put_contents($status, str_replace('17.7-1.pgdg24.04+1', '17.12-1.pgdg24.04+1', (string) file_get_contents($status)));
    touch($status, time() + 60);
    $this->artisan('skylock:report')->assertSuccessful();

    // The report asked about the list it had; SkyLock has that one, and gets the new one.
    expect($sent('POST health')[1]->data()['packagesHash'])->toBe($first)
        ->and($sent('PUT packages'))->toHaveCount(2)
        ->and(array_column($sent('PUT packages')[1]->data()['packages'], null, 'name')['postgresql-17'])->toBe(['name' => 'postgresql-17', 'version' => '17.12-1.pgdg24.04+1', 'arch' => 'amd64', 'from' => [0]]);

    // `apt update` finds a newer openssl: a list changes.
    $second = sha1($sent('PUT packages')[1]->body());
    $list = $this->root.'/var/lib/apt/lists/security.ubuntu.com_ubuntu_dists_noble-security_main_binary-amd64_Packages';
    file_put_contents($list, listEntry('openssl', '3.0.13-0ubuntu3.7'), FILE_APPEND);
    touch($list, time() + 120);
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('POST health')[2]->data()['packagesHash'])->toBe($second)
        ->and($sent('PUT packages'))->toHaveCount(3)
        ->and(array_column($sent('PUT packages')[2]->data()['packages'], null, 'name')['openssl']['newer'])->toBe([['from' => 1, 'version' => '3.0.13-0ubuntu3.7']]);

    // `apt update` finds nothing that matters to what's installed: read again, the same list, not sent.
    file_put_contents($list, listEntry('never-installed', '2.0-1'), FILE_APPEND);
    touch($list, time() + 180);
    $this->artisan('skylock:report')->assertSuccessful();
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toHaveCount(3)
        ->and($sent('POST health')[4]->data()['packagesHash'])->toBe(sha1($sent('PUT packages')[2]->body()));
});

it('neither reads nor sends the package list for a SkyLock that doesn’t ask for it', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $sent = skyLockTakingPackages(new ArrayObject);

    $this->artisan('skylock:report')->assertSuccessful();
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toBe([])
        ->and($sent('POST health')[1]->data())->not->toHaveKey('packagesHash')
        ->and(LocalState::get('packages'))->toBeNull()
        ->and(LocalState::keptList())->toBeNull();
});

it('sends no package list from a container, another system, or when it can’t tell', function (Closure $server) {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $server($this->root);
    $sent = skyLockTakingPackages(new ArrayObject(['packagesKnown' => false]));

    $this->artisan('skylock:report')->assertSuccessful();
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toBe([])
        ->and($sent('POST health')[1]->data())->not->toHaveKey('packagesHash')
        ->and(LocalState::keptList())->toBeNull();
})->with([
    'a container' => [fn (string $root) => touch($root.'/.dockerenv')],
    'Debian' => [fn (string $root) => file_put_contents($root.'/etc/os-release', "ID=debian\nVERSION_ID=\"12\"\n")],
    'lists apt keeps compressed' => [fn (string $root) => file_put_contents($root.'/var/lib/apt/lists/archive.ubuntu.com_ubuntu_dists_noble_universe_binary-amd64_Packages.lz4', 'compressed')],
]);

it('doesn’t send a list SkyLock read and refused again, until it changes', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $sent = skyLockTakingPackages(new ArrayObject(['packagesKnown' => false]), status: 422);

    $this->artisan('skylock:report')->assertSuccessful();
    $this->artisan('skylock:report')->assertSuccessful();
    expect($sent('PUT packages'))->toHaveCount(1);

    $status = $this->root.'/var/lib/dpkg/status';
    file_put_contents($status, str_replace('17.7-1.pgdg24.04+1', '17.12-1.pgdg24.04+1', (string) file_get_contents($status)));
    touch($status, time() + 60);
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toHaveCount(2);
});

it('sends it again after SkyLock was busy or couldn’t be reached', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $sent = skyLockTakingPackages(new ArrayObject(['packagesKnown' => false]), status: 503);

    $this->artisan('skylock:report')->assertSuccessful();
    $this->artisan('skylock:report')->assertSuccessful();

    expect($sent('PUT packages'))->toHaveCount(2);
});

it('keeps the list where only the app’s user can read it, and builds it again when that’s gone', function () {
    linuxOnly();
    serverWithPackages();

    $built = Packages::current();

    expect($built['hash'])->toBe(sha1((string) json_encode($built['list'])))
        ->and(Packages::hash())->toBe($built['hash'])
        ->and(fileperms(LocalState::listPath()) & 0777)->toBe(0600)
        ->and(json_decode((string) LocalState::keptList(), true))->toBe($built['list'])
        ->and((string) file_get_contents(LocalState::path()))->not->toContain('postgresql');

    // Someone cleared the folder, or changed what's kept: not sent as it is.
    file_put_contents(LocalState::listPath(), json_encode([...$built['list'], 'unlisted' => 99]));
    expect(Packages::current())->toBe($built);
    unlink(LocalState::listPath());
    expect(Packages::current())->toBe($built)
        ->and(LocalState::keptList())->not->toBeNull();
});

it('shows in skylock:test how much of the package list is sent, and every row when asked', function () {
    linuxOnly();
    reporterConfigured();
    serverWithPackages();
    $sent = skyLockTakingPackages(new ArrayObject(['packagesKnown' => false]));

    $this->artisan('skylock:test')
        ->expectsOutputToContain('Packages named, each one a public source carries')
        ->expectsOutputToContain('Packages counted, never named')
        ->doesntExpectOutputToContain('17.12-1.pgdg24.04+1 in pgdg noble-pgdg/main')
        ->assertSuccessful();
    expect($sent('PUT packages'))->toHaveCount(1);

    $this->artisan('skylock:test --packages')
        ->expectsOutputToContain('17.12-1.pgdg24.04+1 in pgdg noble-pgdg/main')
        ->expectsOutputToContain('libc6 (glibc)')
        ->doesntExpectOutputToContain('sentinel')
        ->assertSuccessful();
});

it('says in skylock:test when there is no package list to send', function () {
    reporterConfigured();
    skyLockTakingPackages(new ArrayObject(['packagesKnown' => false]));

    $this->artisan('skylock:test')->expectsOutputToContain('none sent: not an Ubuntu server of its own')->assertSuccessful();
});
