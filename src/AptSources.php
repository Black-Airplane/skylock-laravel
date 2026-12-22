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
     * Where Ubuntu's own Pro client keeps what Ubuntu Pro offers a server
     * that isn't attached to it: apt's lists again, in a folder of their
     * own, refreshed with the rest. It's where the sign-in message gets "22
     * additional security updates can be applied with ESM Apps". Checked on
     * a real Ubuntu 24.04. A server that has Pro keeps those lists with
     * apt's others, and nothing here.
     */
    public const PRO_LISTS = '/var/lib/ubuntu-advantage/apt-esm/var/lib/apt/lists';

    /** Ubuntu Pro's sources, which are the only ones that folder holds. */
    public const PRO = ['ubuntu-pro-infra', 'ubuntu-pro-apps'];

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
     * A source apt last refreshed this long before the newest was left
     * behind. A refresh takes minutes, and the nightly one runs every day.
     */
    private const LEFT_BEHIND_SECONDS = 86400;

    /** No server has more sources than this to name. */
    private const MOST_NAMED = 20;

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
     * The sources apt didn't refresh when it last refreshed the others, by
     * each one's release file (the copy apt keeps beside its lists). apt
     * puts every source's file there again on each refresh, changed or not,
     * so one left a day behind the newest is one it couldn't refresh: the
     * source renamed itself, its key ran out, or it's gone. The server then
     * hears of nothing new from it, and nothing else says so: apt's own
     * "refreshed" stamp is touched when any source answers.
     *
     * A public source is named, with the day it was last refreshed. Any
     * other is counted. Null when there are no release files to see.
     *
     * @return array{named: list<array{id: string, suite: string, since: string}>, unnamed: int}|null
     */
    public static function notRefreshed(): ?array
    {
        /** @var array<string, int> $refreshed when each source's release file was last put there, by where it's from */
        $refreshed = [];
        foreach (ServerFiles::matching(self::LISTS.'/*Release') ?? [] as $path) {
            $placed = ServerFiles::placedAtPath($path);
            if ($placed !== null && preg_match('/^(.+)_(?:In)?Release$/', basename($path), $from) === 1) {
                $refreshed[$from[1]] = max($refreshed[$from[1]] ?? 0, $placed);
            }
        }
        if ($refreshed === []) {
            return null;
        }

        $newest = max($refreshed);
        $named = [];
        $unnamed = 0;
        foreach ($refreshed as $from => $placed) {
            if ($placed >= $newest - self::LEFT_BEHIND_SECONDS) {
                continue;
            }

            $id = preg_match('/^(.+)_dists_([^_]+)$/', $from, $parts) === 1 && preg_match(self::WORD, $parts[2]) === 1 ? self::id($parts[1], $parts[2]) : null;
            if ($id === null || count($named) >= self::MOST_NAMED) {
                $unnamed++;
            } else {
                $named[] = ['id' => $id, 'suite' => $parts[2], 'since' => gmdate('Y-m-d', $placed)];
            }
        }
        usort($named, fn (array $a, array $b): int => [$a['id'], $a['suite']] <=> [$b['id'], $b['suite']]);

        return ['named' => $named, 'unnamed' => $unnamed];
    }

    /**
     * The id of the public source a suite's lists are from, or null when
     * they aren't from one: somewhere not in the table, or in the table and
     * its release file says it's something else. The release file is only
     * opened for a host and path the table has.
     */
    public static function id(string $at, string $suite, string $lists = self::LISTS): ?string
    {
        foreach (self::SOURCES as $id => $source) {
            if (preg_match($source['at'], $at) !== 1) {
                continue;
            }

            $release = ServerFiles::read("{$lists}/{$at}_dists_{$suite}_InRelease") ?? ServerFiles::read("{$lists}/{$at}_dists_{$suite}_Release");

            // nginx.org ends its lines the way Windows does.
            return preg_match('/^Origin: (.+?)[ \r]*$/m', (string) $release, $origin) === 1 && in_array($origin[1], $source['origin'], true) ? $id : null;
        }

        return null;
    }
}
