<?php

namespace BlackAirplane\SkyLockReporter;

/**
 * The public places a server's packages come from, as a fixed table: where
 * each is, and what its own release file calls it. A package's name leaves
 * the server only when one of these carries it, because then the name is
 * already public.
 *
 * A source counts only when its host, its path and its `Origin` all match.
 * A host alone isn't enough (a Launchpad PPA can be anyone's, and its name
 * can name a client), and neither is an `Origin`, which any private mirror
 * can claim. Every other source is counted and never named, and its lists
 * are never opened.
 *
 * Each entry was checked against the source itself (what apt names its
 * lists, and the `Origin` its release file gives) before it was added. A
 * mirror that couldn't be reached to check isn't here: a server that uses
 * one has its packages counted, not named, until it is.
 */
final class AptSources
{
    /** apt's copy of what each source offers, saved by every `apt update`. */
    public const LISTS = '/var/lib/apt/lists';

    /**
     * Each source's id, where it is (its host and path as apt writes them
     * into a list's file name, `/` as `_`), and the `Origin` its release
     * file gives.
     */
    private const SOURCES = [
        // Canonical's archive on any of its own hosts (a cloud's regional copy included), and three mirrors of it.
        'ubuntu' => [
            'at' => '/^(?:(?:[a-z0-9-]+\.)*ubuntu\.com_ubuntu(?:-ports)?|mirrors\.digitalocean\.com_ubuntu|mirrors\.linode\.com_ubuntu|mirrors(?:\.edge)?\.kernel\.org_ubuntu)$/',
            'origin' => ['Ubuntu'],
        ],
        // Ubuntu Pro's extended security maintenance.
        'ubuntu-pro-infra' => ['at' => '/^esm\.ubuntu\.com_infra_ubuntu$/', 'origin' => ['UbuntuESM']],
        'ubuntu-pro-apps' => ['at' => '/^esm\.ubuntu\.com_apps_ubuntu$/', 'origin' => ['UbuntuESMApps']],
        'pgdg' => ['at' => '/^apt\.postgresql\.org_pub_repos_apt$/', 'origin' => ['apt.postgresql.org']],
        'redis' => ['at' => '/^packages\.redis\.io_deb$/', 'origin' => ['packages.redis.io']],
        'nginx' => ['at' => '/^nginx\.org_packages_(?:mainline_)?ubuntu$/', 'origin' => ['nginx']],
        // Ondřej Surý's PHP packages at his own address, where they moved when his PPA was frozen,
        'sury-php' => ['at' => '/^packages\.sury\.org_php$/', 'origin' => ['deb.sury.org']],
        // and in that PPA, on Launchpad or the mirror of it the first real server had (ppa.setup-php.com), and no
        // other PPA: a PPA's name can be a client's.
        'ondrej-php' => ['at' => '/^(?:ppa\.launchpad(?:content)?\.net|ppa\.setup-php\.com)_ondrej_php_ubuntu$/', 'origin' => ['LP-PPA-ondrej-php']],
        // apt writes the `_` in NodeSource's own path (node_22.x) as %5f.
        'nodesource' => ['at' => '/^deb\.nodesource\.com_node%5f\d{1,2}\.x$/i', 'origin' => ['. nodistro']],
        'docker' => ['at' => '/^download\.docker\.com_linux_ubuntu$/', 'origin' => ['Docker']],
        'mysql' => ['at' => '/^repo\.mysql\.com_apt_ubuntu$/', 'origin' => ['MySQL']],
        'mariadb' => [
            'at' => '/^(?:dlm\.mariadb\.com_repo_mariadb-server_[0-9.]{1,8}_repo_ubuntu|(?:mirror|deb|archive)\.mariadb\.org_(?:repo_)?[0-9.]{1,8}_ubuntu)$/',
            'origin' => ['MariaDB'],
        ],
        // The two agents DigitalOcean puts on a droplet, for its console and its graphs, each from its own source.
        'digitalocean' => [
            'at' => '/^(?:repos-droplet\.digitalocean\.com_apt_droplet-agent|repos\.insights\.digitalocean\.com_apt_do-agent)$/',
            'origin' => ['. main'],
        ],
    ];

    /** A suite or a component, as the sources above name theirs (`noble-security`, `main`, `17`). */
    private const WORD = '/^[a-z0-9][a-z0-9.+-]{0,39}$/i';

    /**
     * What a list's file name says of where it's from: the source's host
     * and path, its suite and its component. Null for a name that isn't a
     * package list in apt's usual layout, which no source above uses.
     *
     * @return array{at: string, suite: string, component: string}|null
     */
    public static function named(string $file): ?array
    {
        if (preg_match('/^(.+)_dists_([^_]+)_([^_]+)_binary-[a-z0-9]+_Packages$/', $file, $parts) !== 1
            || preg_match(self::WORD, $parts[2]) !== 1 || preg_match(self::WORD, $parts[3]) !== 1) {
            return null;
        }

        return ['at' => $parts[1], 'suite' => $parts[2], 'component' => $parts[3]];
    }

    /**
     * The id of the public source a suite's lists are from, or null when
     * they aren't from one: somewhere not in the table, or in the table and
     * its release file says it's something else. The release file is only
     * opened for a host and path the table has.
     */
    public static function id(string $at, string $suite): ?string
    {
        foreach (self::SOURCES as $id => $source) {
            if (preg_match($source['at'], $at) !== 1) {
                continue;
            }

            $release = ServerFiles::read(self::LISTS."/{$at}_dists_{$suite}_InRelease") ?? ServerFiles::read(self::LISTS."/{$at}_dists_{$suite}_Release");

            // nginx.org ends its lines the way Windows does.
            return preg_match('/^Origin: (.+?)[ \r]*$/m', (string) $release, $origin) === 1 && in_array($origin[1], $source['origin'], true) ? $id : null;
        }

        return null;
    }
}
